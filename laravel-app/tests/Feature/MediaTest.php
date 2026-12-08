<?php

use App\Enums\TenantType;
use App\Jobs\PruneMedia;
use App\Media\ImageProcessor;
use App\Media\InvalidImage;
use App\Media\MediaCollection;
use App\Media\MediaLibrary;
use App\Media\MediaPruner;
use App\Models\Media;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| Image uploads: validation before decoding, re-encoding to WebP variants, workspace isolation,
| permissions, deduplication, pruning, quotas and the queries list pages run.
*/

beforeEach(function () {
    config(['media.disk' => 'public']);
    Storage::fake('public');
    // The pruner job is dispatched delayed; tests run it explicitly when they need it
    Queue::fake([PruneMedia::class]);

    $this->clinic = $this->createTenant(TenantType::Doctor);
    $this->admin = $this->createUser($this->clinic, 'admin');
});

/**
 * A JPEG with an EXIF APP1 segment holding only the Orientation tag.
 */
function jpegWithOrientation(int $width, int $height, int $orientation): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, imagecolorallocate($image, 200, 40, 40));
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();

    // TIFF header (little endian), one IFD entry: 0x0112 Orientation, SHORT, count 1
    $tiff = "II*\x00".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0);
    $app1 = "Exif\x00\x00".$tiff;

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
}

/**
 * A real UploadedFile: unlike UploadedFile::fake(), whose MIME type comes from the file name,
 * its type is sniffed from the content, as for an actual upload.
 */
function realUpload(string $name, string $content, string $clientMime): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upload-test-');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, $clientMime, null, test: true);
}

/**
 * A PNG on disk for the library's path API. (A fake UploadedFile deletes its file as soon as the
 * object is garbage collected, so its path cannot outlive it.)
 */
function imagePath(int $width, int $height): string
{
    $path = tempnam(sys_get_temp_dir(), 'media-test-');
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, intdiv($width, 3), $height, imagecolorallocate($image, $width % 256, $height % 256, 90));
    // Distinct bytes per call: equal files would be deduplicated into one image
    imagesetpixel($image, $width - 1, $height - 1, random_int(0, 0xFFFFFF));
    imagepng($image, $path);

    return $path;
}

function storedVariant(Media $media, string $variant): string
{
    return Storage::disk('public')->get($media->path($variant));
}

describe('own avatar', function () {
    it('stores WebP variants and returns them in the session', function () {
        $response = $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('me.jpg', 1200, 800)], ['Accept' => 'application/json'])
            ->assertOk();

        $avatar = $response->json('data.user.avatar');
        expect(array_keys($avatar['urls']))->toBe(['sm', 'md', 'lg'])
            ->and($avatar['width'])->toBe(1200)
            ->and($avatar['height'])->toBe(800);

        $media = Media::query()->sole();
        expect($this->admin->fresh()->avatar_media_id)->toBe($media->id)
            ->and($media->directory)->toStartWith("media/{$this->clinic->id}/avatar/");

        // "cover": square crops at the configured sizes, never upscaled
        foreach (['sm' => 96, 'md' => 256, 'lg' => 512] as $variant => $size) {
            $bytes = storedVariant($media, $variant);
            expect(substr($bytes, 0, 4).substr($bytes, 8, 4))->toBe('RIFFWEBP')
                ->and(getimagesizefromstring($bytes)[0])->toBe($size)
                ->and(getimagesizefromstring($bytes)[1])->toBe($size);
        }
    });

    it('re-encodes from pixels: bytes appended to the file and EXIF never reach the disk', function () {
        $jpeg = jpegWithOrientation(300, 300, 1).'<?php echo "payload"; ?>';

        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->createWithContent('me.jpg', $jpeg)], ['Accept' => 'application/json'])
            ->assertOk();

        $stored = storedVariant(Media::query()->sole(), 'lg');
        expect($stored)->not->toContain('payload')
            ->and($stored)->not->toContain('Exif');
    });

    it('applies the EXIF orientation to the pixels', function () {
        // Landscape pixels, "rotate 90° clockwise to display": the stored image is portrait
        $file = UploadedFile::fake()->createWithContent('phone.jpg', jpegWithOrientation(300, 200, 6));
        $product = Product::factory()->for($this->createTenant(TenantType::Marketplace))->create();
        $manager = $this->createUser($product->tenant, 'manager');

        $this->actingAsUser($manager)
            ->post("/api/v1/marketplace/products/{$product->id}/image", ['image' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.image.width', 200)
            ->assertJsonPath('data.image.height', 300);

        [$width, $height] = getimagesizefromstring(storedVariant(Media::query()->sole(), 'large'));
        expect([$width, $height])->toBe([200, 300]);
    });

    it('removes the picture', function () {
        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('me.png', 200, 200)], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAsUser($this->admin)->deleteJson('/api/v1/auth/profile/avatar')
            ->assertOk()
            ->assertJsonPath('data.user.avatar', null);

        expect($this->admin->fresh()->avatar_media_id)->toBeNull();
        Queue::assertPushed(PruneMedia::class, fn (PruneMedia $job) => $job->ids === [Media::query()->sole()->id]);
    });

    it('needs a verified email', function () {
        config(['tenancy.auth.verify_email' => true]);
        $unverified = $this->createUser($this->clinic, 'member');
        $unverified->forceFill(['email_verified_at' => null])->save();

        $this->actingAsUser($unverified)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('me.png', 200, 200)], ['Accept' => 'application/json'])
            ->assertForbidden();

        expect(Media::query()->count())->toBe(0);
    });
});

describe('validation, before any decoding', function () {
    it('refuses what is not an accepted image', function (Closure $file, string $message) {
        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => $file()], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            // One reason, the real one
            ->assertJsonPath('errors.image', [$message]);

        expect(Media::query()->count())->toBe(0)
            ->and(Storage::disk('public')->allFiles())->toBe([]);
    })->with([
        'svg with a script' => [
            fn () => realUpload('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><script>alert(1)</script></svg>', 'image/svg+xml'),
            'Only JPEG, PNG, WebP and GIF pictures are accepted.',
        ],
        'php named .jpg, sent as image/jpeg' => [
            fn () => realUpload('x.jpg', '<?php system($_GET["c"]); ?>', 'image/jpeg'),
            'Only JPEG, PNG, WebP and GIF pictures are accepted.',
        ],
        'pdf' => [
            fn () => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
            'Only JPEG, PNG, WebP and GIF pictures are accepted.',
        ],
        'too small for an avatar' => [
            fn () => UploadedFile::fake()->image('x.png', 32, 32),
            'Each side of the picture must be between 64 and 12000 pixels.',
        ],
        'no file' => [
            fn () => null,
            'Choose a picture to upload.',
        ],
    ]);

    it('refuses a pixel bomb from its header', function () {
        config(['media.max_megapixels' => 1]);

        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('bomb.png', 1100, 1000)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'This picture is too large to process (at most 1 megapixels). Please resize it and try again.');
    });

    it('refuses a file over the size limit', function () {
        config(['media.max_file_kb' => 1024]);

        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('big.jpg', 300, 300)->size(1025)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'The picture must not be larger than 1 MB.');
    });

    it('refuses an image the processor cannot decode, as a field error', function () {
        // A valid PNG header on truncated data: passes the header checks, fails decoding
        $png = (string) file_get_contents(imagePath(300, 300));

        expect(fn () => app(MediaLibrary::class)->store($this->clinic->id, MediaCollection::Avatar, tap(tempnam(sys_get_temp_dir(), 't'), fn ($p) => file_put_contents($p, substr($png, 0, 60)))))
            ->toThrow(InvalidImage::class);

        expect(Media::query()->count())->toBe(0)
            ->and(Storage::disk('public')->allFiles())->toBe([]);
    });

    it('enforces the workspace storage quota', function () {
        config(['media.tenant_quota_mb' => 1]);
        DB::table('media')->insert([
            'tenant_id' => $this->clinic->id, 'collection' => 'avatar', 'disk' => 'public', 'directory' => 'media/x',
            'checksum' => str_repeat('a', 64), 'original_mime' => 'image/png', 'original_size' => 1, 'width' => 1, 'height' => 1,
            'stored_size' => 1024 * 1024, 'variants' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsUser($this->admin)
            ->post('/api/v1/auth/profile/avatar', ['image' => UploadedFile::fake()->image('me.png', 200, 200)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'media_quota_exceeded');
    });
});

describe('team member pictures', function () {
    it('lets users.update holders set a member picture, inside their workspace only', function () {
        $member = $this->createUser($this->clinic, 'member');
        $receptionist = $this->createUser($this->clinic, 'receptionist');
        $outsider = $this->createUser($this->createTenant(TenantType::Marketplace), 'member');
        $image = fn () => ['image' => UploadedFile::fake()->image('m.png', 300, 300)];

        $this->actingAsUser($this->admin)
            ->post("/api/v1/admin/users/{$member->id}/avatar", $image(), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.id', $member->id)
            ->assertJsonStructure(['data' => ['avatar' => ['id', 'width', 'height', 'urls' => ['sm', 'md', 'lg']]]]);

        // No users.update permission
        $this->actingAsUser($receptionist)
            ->post("/api/v1/admin/users/{$member->id}/avatar", $image(), ['Accept' => 'application/json'])
            ->assertForbidden();

        // Another workspace's member does not exist from here
        $this->actingAsUser($this->admin)
            ->post("/api/v1/admin/users/{$outsider->id}/avatar", $image(), ['Accept' => 'application/json'])
            ->assertNotFound();

        expect($outsider->fresh()->avatar_media_id)->toBeNull()
            ->and(Media::query()->withoutGlobalScopes()->count())->toBe(1);
    });

    it('lists members with their pictures in a constant number of queries', function () {
        $library = app(MediaLibrary::class);
        $pool = collect(range(1, 3))->map(fn ($i) => $library->store($this->clinic->id, MediaCollection::Avatar, imagePath(100 + $i, 100)));
        User::factory()->count(8)->for($this->clinic)->withRoles('member')->create()
            ->each(fn (User $u, int $i) => $u->forceFill(['avatar_media_id' => $pool[$i % 3]->id])->save());

        $queries = function (int $perPage) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsUser($this->admin)->getJson("/api/v1/admin/users?per_page={$perPage}")->assertOk();

            return count(DB::getQueryLog());
        };

        // Warm-up: the first request also builds the ACL snapshot and caches the team total
        $queries(1);
        $small = $queries(2);
        $large = $queries(9);
        $page = $this->actingAsUser($this->admin)->getJson('/api/v1/admin/users?per_page=9')->json('data');

        expect($large)->toBe($small)
            ->and(collect($page)->whereNotNull('avatar')->count())->toBe(8)
            ->and(collect($page)->firstWhere('id', $this->admin->id)['avatar'])->toBeNull();
    });
});

describe('product pictures', function () {
    beforeEach(function () {
        $this->shop = $this->createTenant(TenantType::Marketplace);
        $this->product = Product::factory()->for($this->shop)->create();
    });

    it('lets managers set and remove a product picture', function () {
        $manager = $this->createUser($this->shop, 'manager');

        $this->actingAsUser($manager)
            ->post("/api/v1/marketplace/products/{$this->product->id}/image", ['image' => UploadedFile::fake()->image('p.jpg', 2000, 1000)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['image' => ['urls' => ['thumb', 'card', 'large']]]]);

        $media = Media::query()->withoutGlobalScopes()->sole();
        expect(getimagesizefromstring(storedVariant($media, 'thumb'))[0])->toBe(160)
            ->and(array_slice(getimagesizefromstring(storedVariant($media, 'card')), 0, 2))->toBe([640, 480])
            // "contain": fits the 1600 box, keeps the 2:1 ratio
            ->and(array_slice(getimagesizefromstring(storedVariant($media, 'large')), 0, 2))->toBe([1600, 800]);

        $this->actingAsUser($manager)->getJson('/api/v1/marketplace/products')
            ->assertJsonPath('data.0.image.id', $media->id);

        $this->actingAsUser($manager)->deleteJson("/api/v1/marketplace/products/{$this->product->id}/image")
            ->assertOk()
            ->assertJsonPath('data.image', null);
    });

    it('refuses sales associates (no products.update) and pictures below the product minimum', function () {
        $this->actingAsUser($this->createUser($this->shop, 'sales'))
            ->post("/api/v1/marketplace/products/{$this->product->id}/image", ['image' => UploadedFile::fake()->image('p.jpg', 400, 400)], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->actingAsUser($this->createUser($this->shop, 'manager'))
            ->post("/api/v1/marketplace/products/{$this->product->id}/image", ['image' => UploadedFile::fake()->image('p.jpg', 150, 150)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'Each side of the picture must be between 200 and 12000 pixels.');
    });
});

describe('deduplication and pruning', function () {
    it('stores identical uploads once per workspace and collection', function () {
        $path = imagePath(300, 300);
        $library = app(MediaLibrary::class);

        $first = $library->store($this->clinic->id, MediaCollection::Avatar, $path);
        $second = $library->store($this->clinic->id, MediaCollection::Avatar, $path);
        $otherCollection = $library->store($this->clinic->id, MediaCollection::Product, $path);
        $otherWorkspace = $library->store($this->createTenant(TenantType::Marketplace)->id, MediaCollection::Avatar, $path);

        expect($second->id)->toBe($first->id)
            ->and($otherCollection->id)->not->toBe($first->id)
            ->and($otherWorkspace->id)->not->toBe($first->id)
            ->and(Media::query()->withoutGlobalScopes()->count())->toBe(3);
    });

    it('prunes an image once nobody uses it and the grace period has passed, files included', function () {
        $library = app(MediaLibrary::class);
        $other = $this->createUser($this->clinic, 'member');
        $shared = imagePath(300, 300);

        // Two members share one image; the admin then replaces theirs
        $media = $library->attach($this->admin, 'avatar', MediaCollection::Avatar, $shared);
        $library->attach($other, 'avatar', MediaCollection::Avatar, $shared);
        $library->attach($this->admin, 'avatar', MediaCollection::Avatar, imagePath(300, 300));
        Queue::assertPushed(PruneMedia::class, fn (PruneMedia $job) => $job->ids === [$media->id]);

        $this->travel(config('media.prune_grace_minutes') + 1)->minutes();

        // Still used by the other member: kept
        expect(app(MediaPruner::class)->prune([$media->id]))->toBe(0);

        $library->detach($other, 'avatar');
        expect(app(MediaPruner::class)->prune())->toBe(1)
            ->and(Media::query()->find($media->id))->toBeNull()
            ->and(Storage::disk('public')->exists($media->path('lg')))->toBeFalse()
            // The admin's current picture is untouched
            ->and(Storage::disk('public')->exists($this->admin->fresh()->avatar->path('lg')))->toBeTrue();
    });

    it('never prunes within the grace period, so a just-stored image survives until attached', function () {
        $media = app(MediaLibrary::class)->store($this->clinic->id, MediaCollection::Avatar, imagePath(300, 300));

        expect(app(MediaPruner::class)->prune())->toBe(0);

        // Re-using an identical image refreshes it as well
        $this->travel(config('media.prune_grace_minutes') + 1)->minutes();
        app(MediaLibrary::class)->store($this->clinic->id, MediaCollection::Avatar, Storage::disk('public')->path($media->path('lg')));
        expect(app(MediaPruner::class)->prune())->toBe(1);

        $this->artisan('media:prune')->assertSuccessful();
    });

    it('keeps a soft-deleted product’s picture, so restoring it brings the picture back', function () {
        $shop = $this->createTenant(TenantType::Marketplace);
        $product = Product::factory()->for($shop)->create();
        app(MediaLibrary::class)->attach($product, 'image', MediaCollection::Product, imagePath(300, 300));
        $product->delete();

        $this->travel(config('media.prune_grace_minutes') + 1)->minutes();

        expect(app(MediaPruner::class)->prune())->toBe(0);
    });
});

it('publishes the upload limits to clients', function () {
    $this->getJson('/api/v1/app')
        ->assertOk()
        ->assertJsonPath('uploads.max_file_kb', config('media.max_file_kb'))
        ->assertJsonPath('uploads.mime_types', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
        ->assertJsonPath('uploads.min_dimension.avatar', 64)
        ->assertJsonPath('uploads.min_dimension.product', 200);
});

it('caches the team total until members or roles change', function () {
    $this->createUser($this->clinic, 'member');
    $total = fn () => $this->actingAsUser($this->admin)->getJson('/api/v1/admin/users')->json('meta.total');

    expect($total())->toBe(2);

    // Written behind the model's back: the cached total does not move...
    DB::table('users')->insert(['tenant_id' => $this->clinic->id, 'name' => 'Raw', 'email' => 'raw@x.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    expect($total())->toBe(2);

    // ...until a member is added through the app (or removed / renamed, or roles change)
    $this->createUser($this->clinic, 'member');
    expect($total())->toBe(4);
});

it('checks image headers in the processor too, for every caller', function () {
    $processor = new ImageProcessor(maxMegapixels: 1, maxDimension: 500, quality: 80);

    expect(fn () => $processor->guardDimensions(600, 100))->toThrow(InvalidImage::class)
        ->and(fn () => $processor->guardDimensions(1001, 1000))->toThrow(InvalidImage::class)
        ->and(fn () => $processor->guardDimensions(50, 50, minDimension: 64))->toThrow(InvalidImage::class);

    $processor->guardDimensions(400, 400, minDimension: 64);
});
