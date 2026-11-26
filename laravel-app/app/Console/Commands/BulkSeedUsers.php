<?php

namespace App\Console\Commands;

use App\Authorization\PermissionCache;
use App\Enums\TenantType;
use App\Models\Role;
use App\Models\Tenant;
use App\Tenancy\Workspaces;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Fills the workspaces with chat members for load and pagination testing:
 * `php artisan users:bulk-seed 100000`.
 *
 * - Idempotent: emails are deterministic (member{n}@bulk.{workspace}.test) and inserted with
 *   ON CONFLICT DO NOTHING, so a rerun tops up to the requested count instead of duplicating.
 * - Fast: one bcrypt hash shared by every row (hashing 100k passwords would take over an hour),
 *   multi-row inserts per chunk, one INSERT … SELECT for the role assignments.
 * - No Faker: names come from fixed lists, so it also runs in production images built --no-dev.
 */
#[Signature('users:bulk-seed
    {count=100000 : Total members to have across the selected workspaces}
    {--theme=* : Workspaces to fill (doctor, marketplace); default: all}
    {--chunk=1000 : Rows per INSERT}
    {--password=password : Password shared by every seeded member}
    {--force : Allow running in production}')]
#[Description('Create (or top up to) N verified chat members, split evenly across the workspaces')]
class BulkSeedUsers extends Command
{
    private const FIRST_NAMES = [
        'Alex', 'Maria', 'Nikos', 'Eleni', 'John', 'Sofia', 'George', 'Anna', 'Dimitris', 'Katerina',
        'Michael', 'Laura', 'Chris', 'Irene', 'Peter', 'Helen', 'Kostas', 'Despina', 'Paul', 'Zoe',
        'Yannis', 'Emma', 'Lucas', 'Olivia', 'Stavros', 'Mia', 'Thomas', 'Chloe', 'Andreas', 'Ava',
    ];

    private const LAST_NAMES = [
        'Papadopoulos', 'Smith', 'Georgiou', 'Johnson', 'Nikolaou', 'Brown', 'Karagiannis', 'Garcia',
        'Vlachos', 'Miller', 'Oikonomou', 'Davis', 'Pappas', 'Wilson', 'Makris', 'Moore', 'Alexiou',
        'Taylor', 'Christou', 'Anderson', 'Dimitriou', 'Thomas', 'Ioannou', 'Martin', 'Antoniou', 'Lee',
    ];

    public function handle(Workspaces $workspaces, PermissionCache $acl): int
    {
        if ($this->laravel->isProduction() && ! $this->option('force')) {
            $this->components->error('Refusing to seed test members in production (pass --force to override).');

            return self::FAILURE;
        }

        $total = (int) $this->argument('count');
        $chunk = max(1, min((int) $this->option('chunk'), 5000));

        if ($total < 1) {
            $this->components->error('count must be at least 1.');

            return self::INVALID;
        }

        $themes = $this->option('theme') ?: array_map(fn (TenantType $type) => $type->value, TenantType::cases());
        $types = [];
        foreach ($themes as $theme) {
            $type = TenantType::tryFrom($theme);
            if ($type === null) {
                $this->components->error("Unknown theme '{$theme}'.");

                return self::INVALID;
            }
            $types[] = $type;
        }

        // One hash for every row: bcrypt is deliberately slow
        $password = Hash::make((string) $this->option('password'));
        $share = intdiv($total, count($types));
        $remainder = $total % count($types);

        foreach ($types as $index => $type) {
            $tenant = $workspaces->for($type);
            $target = $share + ($index < $remainder ? 1 : 0);

            $inserted = $this->seedTenant($tenant, $target, $chunk, $password);
            $assigned = $this->assignMemberRole($tenant);
            $acl->flushTenant($tenant->id);

            $this->components->info("{$tenant->name}: {$inserted} new members ({$target} requested), {$assigned} role assignments.");
        }

        if (DB::getDriverName() === 'pgsql') {
            // Fresh planner statistics, so the new indexes are chosen right away
            DB::statement('ANALYZE users');
            DB::statement('ANALYZE role_user');
        }

        return self::SUCCESS;
    }

    private function seedTenant(Tenant $tenant, int $target, int $chunk, string $password): int
    {
        $inserted = 0;
        $now = Carbon::now();
        $bar = $this->output->createProgressBar($target);
        $bar->setFormat("  {$tenant->slug} %current%/%max% [%bar%] %percent:3s%%");

        for ($start = 1; $start <= $target; $start += $chunk) {
            $rows = [];

            for ($n = $start, $end = min($target, $start + $chunk - 1); $n <= $end; $n++) {
                // Spread sign-up dates over a year, deterministically
                $createdAt = $now->copy()->subMinutes(($n * 7919) % 525_600);

                $rows[] = [
                    'tenant_id' => $tenant->id,
                    'name' => $this->nameFor($n),
                    'email' => "member{$n}@bulk.{$tenant->slug}.test",
                    'email_verified_at' => $createdAt,
                    'password' => $password,
                    'is_active' => true,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            }

            $inserted += DB::table('users')->insertOrIgnore($rows);
            $bar->advance(count($rows));
        }

        $bar->finish();
        $this->newLine();

        return $inserted;
    }

    /**
     * Bulk members join as the registration role (chat-only Member), like a real sign-up.
     */
    private function assignMemberRole(Tenant $tenant): int
    {
        $roleId = Role::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('slug', config('tenancy.registration.role'))
            ->value('id');

        if ($roleId === null) {
            $this->components->warn("{$tenant->name} has no '".config('tenancy.registration.role')."' role; members get no role.");

            return 0;
        }

        return DB::table('role_user')->insertUsing(
            ['role_id', 'user_id'],
            DB::table('users')
                ->selectRaw('?, users.id', [$roleId])
                ->where('users.tenant_id', $tenant->id)
                ->where('users.email', 'like', "%@bulk.{$tenant->slug}.test")
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('role_user')
                    ->whereColumn('role_user.user_id', 'users.id')
                    ->where('role_user.role_id', $roleId)),
        );
    }

    /**
     * 30 × 26 × 100 distinct names: realistic duplicates for the (name, id) ordering.
     */
    private function nameFor(int $n): string
    {
        $first = self::FIRST_NAMES[$n % count(self::FIRST_NAMES)];
        $last = self::LAST_NAMES[intdiv($n, count(self::FIRST_NAMES)) % count(self::LAST_NAMES)];

        return sprintf('%s %s %02d', $first, $last, intdiv($n, count(self::FIRST_NAMES) * count(self::LAST_NAMES)) % 100);
    }
}
