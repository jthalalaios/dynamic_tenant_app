<?php

namespace Database\Seeders;

use App\Authorization\PermissionSynchronizer;
use App\Enums\AppointmentReason;
use App\Enums\AppointmentStatus;
use App\Enums\TenantType;
use App\Media\Demo\DemoPictures;
use App\Media\MediaCollection;
use App\Media\MediaLibrary;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Marketplace\OrderService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Demo clinic + demo shop. Every account's password is "password".
 *
 * Every demo account and product gets a generated picture, stored through the same pipeline as
 * an upload. Pictures are added to records that have none, so rerunning this seeder on an
 * existing database fills them in without touching anything else. With DEMO_BULK_MEMBERS set,
 * `users:bulk-seed` then adds that many members (with pictures) to each workspace.
 */
class DemoTenantSeeder extends Seeder
{
    private const CATALOGUE = [
        ['AUR-001', 'Aurora Headphones', 'audio', 12900, 24],
        ['PUL-002', 'Pulse Smartwatch', 'wearables', 19900, 6],
        ['NIM-003', 'Nimbus Desk Lamp', 'home', 4900, 41],
        ['VOY-004', 'Voyager Backpack', 'accessories', 8900, 0],
        ['ECH-005', 'Echo Bluetooth Speaker', 'audio', 7900, 15],
        ['ORB-006', 'Orbit Fitness Band', 'wearables', 5900, 32],
        // Imported items priced in their supplier's currency: orders convert them
        ['ZEN-007', 'Zen Travel Mug', 'home', 2499, 50, 'USD'],
        ['LUM-008', 'Lumen E-Reader', 'accessories', 11900, 12, 'GBP'],
    ];

    public function __construct(
        private readonly PermissionSynchronizer $synchronizer,
        private readonly TenantContext $context,
        private readonly MediaLibrary $media,
        private readonly DemoPictures $pictures,
    ) {}

    public function run(): void
    {
        $clinic = $this->tenant('Acme Clinic', 'acme-clinic', TenantType::Doctor, 'Europe/Athens');
        $clinicUsers = [
            // A doctor who is also an administrator, a doctor who is not, and front desk staff
            $this->user($clinic, 'Dr. Alice Admin', 'admin@clinic.test', ['admin', 'doctor']),
            $this->user($clinic, 'Dr. Bob House', 'doctor@clinic.test', ['doctor']),
            $this->user($clinic, 'Rita Reception', 'reception@clinic.test', ['receptionist']),
            // A patient with an account: sees and acts on their own visits only
            $this->user($clinic, 'Paula Patient', 'patient@clinic.test', ['member']),
        ];

        $this->context->runAs($clinic, fn () => $this->seedClinic($clinicUsers[1]));
        $this->context->runAs($clinic, fn () => $this->linkDemoPatient($clinicUsers[3]));

        $shop = $this->tenant('Acme Market', 'acme-market', TenantType::Marketplace, 'Europe/Athens');
        $this->user($shop, 'Mia Admin', 'admin@market.test', ['admin']);
        $manager = $this->user($shop, 'Max Manager', 'manager@market.test', ['manager']);
        $this->user($shop, 'Sam Sales', 'sales@market.test', ['sales']);

        $this->context->runAs($shop, fn () => $this->seedShop($manager));
        $this->context->runAs($shop, fn () => $this->seedProductPictures());

        $this->call(ChatDemoSeeder::class);

        $this->seedBulkMembers();
    }

    /**
     * Large workspaces for pagination / load testing (DEMO_BULK_MEMBERS per workspace).
     */
    private function seedBulkMembers(): void
    {
        $count = (int) config('tenancy.demo.bulk_members');

        if ($count < 1) {
            return;
        }

        $arguments = ['count' => $count, '--no-interaction' => true];

        // Through the seeding command when there is one, so its progress shows in the boot log
        $this->command !== null
            ? $this->command->call('users:bulk-seed', $arguments)
            : Artisan::call('users:bulk-seed', $arguments);
    }

    private function seedProductPictures(): void
    {
        if (! DemoPictures::available()) {
            return;
        }

        $products = Product::query()
            ->whereIn('sku', array_column(self::CATALOGUE, 0))
            ->whereNull('image_media_id')
            ->get();

        foreach ($products as $product) {
            $this->attachPicture($product, 'image', MediaCollection::Product, $this->pictures->product($product->sku, $product->category));
        }
    }

    /**
     * Best effort: demo pictures are decoration, so an unreachable media disk (e.g. an S3 bucket
     * not configured yet) is a warning, never a failed first boot.
     */
    private function attachPicture(Model $owner, string $relation, MediaCollection $collection, string $path): void
    {
        try {
            $this->media->attach($owner, $relation, $collection, $path);
        } catch (Throwable $e) {
            report($e);
            $this->command?->warn("Demo picture skipped ({$e->getMessage()}).");
        } finally {
            @unlink($path);
        }
    }

    private function tenant(string $name, string $slug, TenantType $type, string $timezone): Tenant
    {
        $tenant = Tenant::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $name, 'type' => $type, 'timezone' => $timezone, 'locale' => 'en'],
        );

        $this->synchronizer->provisionTenantRoles($tenant);

        return $tenant;
    }

    /**
     * @param  list<string>  $roles
     */
    private function user(Tenant $tenant, string $name, string $email, array $roles): User
    {
        $user = User::query()->withoutGlobalScopes()->firstOrCreate(
            ['email' => $email],
            ['tenant_id' => $tenant->id, 'name' => $name, 'password' => 'password', 'email_verified_at' => now()],
        );

        $user->syncRoles(
            Role::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereIn('slug', $roles)->pluck('id')->all()
        );

        if ($user->avatar_media_id === null && DemoPictures::available()) {
            $this->attachPicture($user, 'avatar', MediaCollection::Avatar, $this->pictures->avatar($email));
        }

        return $user;
    }

    private function seedClinic(User $doctor): void
    {
        if (Patient::query()->exists()) {
            return;
        }

        $patients = Patient::factory()->count(12)->create(['tenant_id' => $this->context->id()]);
        $startOfDay = now('Europe/Athens')->setTime(9, 0);
        $reasons = AppointmentReason::cases();
        // Visit fees per reason, in EUR minor units
        $fees = ['consultation' => 6000, 'follow_up' => 3500, 'new_patient' => 8000, 'exam' => 4500];

        foreach ($patients->take(8)->values() as $i => $patient) {
            Appointment::factory()->create([
                'tenant_id' => $this->context->id(),
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'scheduled_at' => $startOfDay->copy()->addMinutes(30 * $i)->utc(),
                'reason' => $reasons[$i % count($reasons)],
                'status' => $i < 2 ? AppointmentStatus::Completed : AppointmentStatus::Scheduled,
                'fee_cents' => $fees[$reasons[$i % count($reasons)]->value] ?? 5000,
                'currency' => 'EUR',
            ]);
        }
    }

    /**
     * Links the demo patient account to a record with a visit still waiting, once. Also runs on
     * databases seeded before accounts could be linked.
     */
    private function linkDemoPatient(User $account): void
    {
        if (Patient::query()->withTrashed()->where('user_id', $account->id)->exists()) {
            return;
        }

        $patient = Patient::query()
            ->whereNull('user_id')
            ->whereHas('appointments', fn ($q) => $q->where('status', AppointmentStatus::Scheduled))
            ->orderBy('id')
            ->first();

        $patient?->forceFill(['user_id' => $account->id, 'email' => $account->email])->save();
    }

    private function seedShop(User $manager): void
    {
        if (Product::query()->exists()) {
            return;
        }

        $products = collect(self::CATALOGUE)->map(fn (array $p) => Product::query()->create([
            'sku' => $p[0], 'name' => $p[1], 'category' => $p[2], 'price_cents' => $p[3], 'stock' => $p[4], 'currency' => $p[5] ?? 'EUR',
        ]));

        app(OrderService::class)->place([
            'customer_name' => 'Jane Customer',
            'customer_email' => 'jane@example.com',
            'items' => [
                ['product_id' => $products[0]->id, 'quantity' => 1],
                ['product_id' => $products[2]->id, 'quantity' => 2],
            ],
        ], $manager);
    }
}
