<?php

use App\Authorization\PermissionSynchronizer;
use App\Enums\TenantType;
use App\Models\ChatRoom;
use App\Models\Media;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Client;

/*
| Large workspaces: keyset-paginated chat directory, stable admin user pages,
| the bulk member seeder, the multi-replica deploy step and proxy trust.
*/

beforeEach(function () {
    $this->clinic = $this->createTenant(TenantType::Doctor);
    $this->admin = $this->createUser($this->clinic, 'admin');
});

/**
 * Walk every page of the chat directory, following meta.next_cursor.
 *
 * @return list<array{id: int, name: string, is_admin: bool}>
 */
function walkDirectory($test, string $query = ''): array
{
    $members = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = $test->getJson('/api/v1/chat/members?per_page=4'.$query.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk();
        expect(count($response->json('data')))->toBeLessThanOrEqual(4);
        $members = [...$members, ...$response->json('data')];
        $cursor = $response->json('meta.next_cursor');
        expect(++$pages)->toBeLessThan(50);
    } while ($cursor !== null);

    return $members;
}

describe('chat member directory', function () {
    it('pages through every member once, in (name, id) order, with repeated names', function () {
        // Five members share one name: the id tie-breaker keeps the cursor unique
        $twins = collect(range(1, 5))->map(fn () => tap($this->createUser($this->clinic, 'member'))->update(['name' => 'Same Name']));
        $others = collect(['Zoe', 'Adam', 'Mia'])->map(fn ($name) => tap($this->createUser($this->clinic, 'member'))->update(['name' => $name]));
        $this->createUser($this->clinic); // no role: cannot chat, never listed

        $members = walkDirectory($this->actingAsUser($this->admin));

        $expected = collect([$this->admin->fresh(), ...$twins->map->fresh(), ...$others->map->fresh()])
            ->sortBy([['name', 'asc'], ['id', 'asc']])
            ->map(fn (User $u) => $u->id)
            ->values()
            ->all();

        expect(collect($members)->pluck('id')->all())->toBe($expected)
            ->and(collect($members)->firstWhere('id', $this->admin->id)['is_admin'])->toBeTrue()
            ->and(array_keys($members[0]))->toBe(['id', 'name', 'is_admin']);
    });

    it('searches by name and keeps a room’s audience', function () {
        $this->actingAsUser($this->admin)->getJson('/api/v1/chat/rooms')->assertOk();
        $adminsRoom = ChatRoom::query()->withoutGlobalScopes()->where('tenant_id', $this->clinic->id)->where('slug', 'admins')->firstOrFail();
        $match = tap($this->createUser($this->clinic, 'member'))->update(['name' => 'Katerina Papadopoulou']);
        tap($this->createUser($this->clinic, 'member'))->update(['name' => 'Nikos Georgiou']);

        $found = walkDirectory($this->actingAsUser($this->admin), '&search=papado');
        expect(collect($found)->pluck('id')->all())->toBe([$match->id]);

        // The admins-only room never lists members, whatever the search ("ou" matches all three)
        $this->admin->update(['name' => 'Ada Loukas']);
        $inAdminsRoom = walkDirectory($this->actingAsUser($this->admin), "&room={$adminsRoom->id}&search=ou");
        expect(collect($inAdminsRoom)->pluck('id')->all())->toBe([$this->admin->id]);
    });

    it('caps the page size and validates the query', function () {
        $this->actingAsUser($this->admin)->getJson('/api/v1/chat/members?per_page=101')->assertUnprocessable();
        $this->actingAsUser($this->admin)->getJson('/api/v1/chat/members?search='.str_repeat('a', 101))->assertUnprocessable();
        // A tampered cursor is just "start from the beginning", never an error or an injection
        $this->actingAsUser($this->admin)->getJson('/api/v1/chat/members?cursor='.urlencode("' OR 1=1 --"))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->admin->id);
    });

    it('never lists members of another workspace', function () {
        $shop = $this->createTenant(TenantType::Marketplace);
        $stranger = $this->createUser($shop, 'member');

        $ids = collect(walkDirectory($this->actingAsUser($this->admin)))->pluck('id');
        expect($ids)->not->toContain($stranger->id);
    });
});

describe('admin user list', function () {
    it('gives stable, non-overlapping pages when names repeat', function () {
        collect(range(1, 7))->each(fn () => tap($this->createUser($this->clinic, 'member'))->update(['name' => 'Alex Smith']));

        $page = fn (int $n) => $this->actingAsUser($this->admin)->getJson("/api/v1/admin/users?per_page=3&page={$n}")->assertOk();
        $ids = collect(range(1, 3))->flatMap(fn ($n) => $page($n)->json('data.*.id'));

        expect($ids)->toHaveCount(8)
            ->and($ids->unique())->toHaveCount(8)
            ->and($page(1)->json('meta.total'))->toBe(8);
    });

    it('renders only the listed fields and the roles', function () {
        $user = $this->actingAsUser($this->admin)->getJson('/api/v1/admin/users')->assertOk()->json('data.0');

        expect(array_keys($user))->toBe(['id', 'name', 'email', 'timezone', 'locale', 'currency', 'is_active', 'last_login_at', 'created_at', 'avatar', 'roles'])
            ->and($user['roles'][0])->toHaveKeys(['id', 'name', 'slug', 'is_admin', 'is_system']);
    });
});

describe('users:bulk-seed', function () {
    beforeEach(function () {
        app(PermissionSynchronizer::class)->syncPermissions();
        config(['media.disk' => 'public']);
        Storage::fake('public');
    });

    it('creates verified chat members in each workspace, and tops up on rerun', function () {
        $this->artisan('users:bulk-seed', ['count' => 11, '--chunk' => 4, '--avatars' => 0])->assertSuccessful();

        $bulk = fn () => User::query()->withoutGlobalScopes()->where('email', 'like', '%@bulk.%');
        $perTenant = $bulk()->get()->groupBy('tenant_id')->map->count()->sort()->values()->all();

        expect($bulk()->count())->toBe(22)
            ->and($perTenant)->toBe([11, 11])
            ->and($bulk()->whereNull('email_verified_at')->count())->toBe(0)
            ->and($bulk()->first()->hasPermission('chat.view'))->toBeTrue()
            ->and($bulk()->first()->roleSlugs())->toBe(['member']);

        // Idempotent: same count is a no-op, a bigger one only adds the difference
        $this->artisan('users:bulk-seed', ['count' => 11, '--avatars' => 0])->assertSuccessful();
        expect($bulk()->count())->toBe(22)
            ->and(DB::table('role_user')->whereIn('user_id', $bulk()->pluck('id'))->count())->toBe(22);

        $this->artisan('users:bulk-seed', ['count' => 14, '--avatars' => 0])->assertSuccessful();
        expect($bulk()->count())->toBe(28);
    });

    it('gives every member a picture from a shared pool, stored once even across reruns', function () {
        $this->artisan('users:bulk-seed', ['count' => 9, '--avatars' => 4, '--theme' => ['doctor']])->assertSuccessful();

        $bulk = fn () => User::query()->withoutGlobalScopes()->where('email', 'like', '%@bulk.%');
        expect($bulk()->whereNull('avatar_media_id')->count())->toBe(0)
            ->and($bulk()->distinct()->count('avatar_media_id'))->toBe(4)
            ->and(Media::query()->withoutGlobalScopes()->count())->toBe(4);

        // Generated pictures are deterministic: a rerun re-uses them, new members get them too
        $this->artisan('users:bulk-seed', ['count' => 12, '--avatars' => 4, '--theme' => ['doctor']])->assertSuccessful();
        expect($bulk()->whereNull('avatar_media_id')->count())->toBe(0)
            ->and(Media::query()->withoutGlobalScopes()->count())->toBe(4)
            ->and(count(Storage::disk('public')->allFiles()))->toBe(4 * 3);

        // Never more pictures than members
        $this->artisan('users:bulk-seed', ['count' => 2, '--avatars' => 50, '--theme' => ['marketplace']])->assertSuccessful();
        expect(Media::query()->withoutGlobalScopes()->count())->toBe(6);
    });

    it('fills a single workspace on request', function () {
        $this->artisan('users:bulk-seed', ['count' => 3, '--theme' => ['marketplace'], '--avatars' => 0])->assertSuccessful();

        $tenant = Tenant::query()->where('slug', config('tenancy.workspaces.marketplace.slug'))->firstOrFail();
        expect(User::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->count())->toBe(3);
    });

    it('refuses production unless forced, and unknown themes', function () {
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('users:bulk-seed', ['count' => 2])->assertFailed();

        $this->app->detectEnvironment(fn () => 'testing');
        $this->artisan('users:bulk-seed', ['count' => 2, '--theme' => ['nope']])->assertExitCode(2);
        expect(User::query()->withoutGlobalScopes()->where('email', 'like', '%@bulk.%')->count())->toBe(0);
    });
});

it('app:deploy is repeatable and creates a single personal access client', function () {
    $this->artisan('app:deploy')->assertSuccessful();
    $this->artisan('app:deploy')->assertSuccessful();

    $personal = Client::query()->get()->filter(fn (Client $c) => in_array('personal_access', $c->grant_types ?? [], true));
    expect($personal)->toHaveCount(1);
});

describe('trusted proxies', function () {
    beforeEach(function () {
        Route::get('/_proxy-probe', fn (Request $request) => [
            'ip' => $request->ip(),
            'host' => $request->getHost(),
            'secure' => $request->isSecure(),
        ]);
    });

    it('reads the client IP and scheme from a trusted proxy, never the forwarded host', function () {
        config(['trustedproxy.proxies' => '*']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
            ->get('/_proxy-probe')
            ->assertExactJson(['ip' => '203.0.113.9', 'host' => 'localhost', 'secure' => true]);
    });

    it('ignores forwarded headers when no proxy is trusted', function () {
        config(['trustedproxy.proxies' => null]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
            ->get('/_proxy-probe')
            ->assertExactJson(['ip' => '10.0.0.5', 'host' => 'localhost', 'secure' => false]);
    });
});

it('types Reverb numeric settings from string env vars (a string decay crashes every socket message)', function () {
    $vars = ['REVERB_APP_RATE_LIMIT_DECAY_SECONDS' => '60', 'REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS' => '30', 'REVERB_APP_ACTIVITY_TIMEOUT' => '30', 'REVERB_APP_MAX_CONNECTIONS' => '5000'];
    foreach ($vars as $name => $value) {
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        $app = (require config_path('reverb.php'))['apps']['apps'][0];
    } finally {
        foreach (array_keys($vars) as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    expect($app['rate_limiting']['decay_seconds'])->toBe(60)
        ->and($app['rate_limiting']['max_attempts'])->toBe(30)
        ->and($app['activity_timeout'])->toBe(30)
        ->and($app['max_connections'])->toBe(5000)
        ->and($app['ping_interval'])->toBeInt()
        ->and($app['max_message_size'])->toBeInt();
});
