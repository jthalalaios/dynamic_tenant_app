<?php

namespace App\Console\Commands;

use App\Authorization\PermissionCache;
use App\Enums\TenantType;
use App\Media\Demo\DemoPictures;
use App\Media\MediaCollection;
use App\Media\MediaLibrary;
use App\Models\Role;
use App\Models\Tenant;
use App\Services\Admin\UserDirectoryCache;
use App\Tenancy\Workspaces;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Fills the workspaces with chat members for load and pagination testing:
 * `php artisan users:bulk-seed 100000` (100k members in *each* workspace).
 *
 * - Idempotent: emails are deterministic (member{n}@bulk.{workspace}.test) and inserted with
 *   ON CONFLICT DO NOTHING, so a rerun tops up to the requested count instead of duplicating.
 * - Fast: one bcrypt hash shared by every row (hashing 100k passwords would take over an hour),
 *   multi-row inserts per chunk, one INSERT … SELECT for the role assignments.
 * - Pictures: every member gets one from a pool of generated avatars (--avatars), stored once
 *   through the normal media pipeline and shared, so 100k members cost a few hundred files.
 *   Assigned with set-based UPDATEs over id ranges, never row by row.
 * - No Faker: names come from fixed lists, so it also runs in production images built --no-dev.
 */
#[Signature('users:bulk-seed
    {count=100000 : Members to have in each selected workspace}
    {--theme=* : Workspaces to fill (doctor, marketplace); default: all}
    {--chunk=1000 : Rows per INSERT}
    {--avatars=120 : Distinct generated pictures shared by the members of a workspace (0 = no pictures)}
    {--password=password : Password shared by every seeded member}
    {--force : Allow running in production}')]
#[Description('Create (or top up to) N verified chat members with pictures in each workspace')]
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

    /** Rows per avatar UPDATE: bounded transactions and lock times on a live table */
    private const AVATAR_ID_RANGE = 20_000;

    public function handle(Workspaces $workspaces, PermissionCache $acl, UserDirectoryCache $directory, MediaLibrary $media, DemoPictures $pictures): int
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

        $avatars = max(0, (int) $this->option('avatars'));

        if ($avatars > 0 && ! DemoPictures::available()) {
            $this->components->warn('GD (with WebP) is not installed: members get no pictures.');
            $avatars = 0;
        }

        // One hash for every row: bcrypt is deliberately slow
        $password = Hash::make((string) $this->option('password'));

        foreach ($types as $type) {
            $tenant = $workspaces->for($type);

            $inserted = $this->seedTenant($tenant, $total, $chunk, $password);
            // Before the set-based statements below are planned: right after a bulk insert the
            // planner still believes the table is tiny and picks nested loops that are
            // quadratic at 100k rows (the role INSERT … SELECT ran for 10+ minutes without this)
            $this->analyze('users', 'role_user', 'media');
            $assigned = $this->assignMemberRole($tenant);
            $acl->flushTenant($tenant->id);

            // Never more pictures than members. Pictures are best effort: an unreachable media
            // disk leaves the members without one instead of failing the seed
            try {
                $pool = $this->avatarPool($tenant, min($avatars, $total), $media, $pictures);
            } catch (Throwable $e) {
                report($e);
                $this->components->warn("{$tenant->name}: no pictures ({$e->getMessage()}).");
                $pool = [];
            }
            $pictured = $this->assignAvatars($tenant, $pool);
            // Raw inserts bypass the model events that normally invalidate the cached team total
            $directory->flushTenant($tenant->id);

            $this->components->info("{$tenant->name}: {$inserted} new members ({$total} requested), {$assigned} role assignments, {$pictured} pictures assigned from a pool of ".count($pool).'.');
        }

        // Fresh planner statistics, so the new indexes are chosen right away
        $this->analyze('users', 'role_user', 'media');

        return self::SUCCESS;
    }

    private function analyze(string ...$tables): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ANALYZE '.implode(', ', $tables));
        }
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
     * Generated avatars stored through the media pipeline. Deterministic seeds: a rerun re-uses
     * the stored images (deduplicated by checksum) instead of adding copies.
     *
     * @return list<int> media ids
     */
    private function avatarPool(Tenant $tenant, int $size, MediaLibrary $media, DemoPictures $pictures): array
    {
        $ids = [];

        for ($i = 1; $i <= $size; $i++) {
            $path = $pictures->avatar("bulk:{$tenant->slug}:{$i}");

            try {
                $ids[] = $media->store($tenant->id, MediaCollection::Avatar, $path)->id;
            } finally {
                @unlink($path);
            }
        }

        return $ids;
    }

    /**
     * Members without a picture get pool[id mod size]: one set-based UPDATE per id range.
     * The CASE is plain SQL, so it runs on PostgreSQL and SQLite alike.
     *
     * @param  list<int>  $pool
     */
    private function assignAvatars(Tenant $tenant, array $pool): int
    {
        if ($pool === []) {
            return 0;
        }

        $members = fn () => DB::table('users')
            ->where('tenant_id', $tenant->id)
            ->where('email', 'like', "%@bulk.{$tenant->slug}.test")
            ->whereNull('avatar_media_id');

        $range = $members()->selectRaw('MIN(id) AS low, MAX(id) AS high')->first();

        if ($range?->low === null) {
            return 0;
        }

        $branches = collect($pool)->map(fn (int $mediaId, int $i) => "WHEN {$i} THEN {$mediaId}")->implode(' ');
        $case = DB::raw('CASE (id % '.count($pool).") {$branches} END");
        $updated = 0;

        for ($from = (int) $range->low; $from <= (int) $range->high; $from += self::AVATAR_ID_RANGE) {
            $updated += $members()
                ->whereBetween('id', [$from, $from + self::AVATAR_ID_RANGE - 1])
                ->update(['avatar_media_id' => $case]);
        }

        return $updated;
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
