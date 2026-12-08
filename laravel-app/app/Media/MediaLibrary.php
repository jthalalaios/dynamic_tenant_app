<?php

namespace App\Media;

use App\Jobs\PruneMedia;
use App\Models\Media;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Stores images and attaches them to their owners (a user's avatar, a product's picture).
 *
 * - Deduplicated: identical bytes in the same workspace and collection are processed and stored
 *   once (sha256), and every owner points at that one row.
 * - Race-safe: the row is inserted with ON CONFLICT DO NOTHING, so two identical uploads at once
 *   keep one copy, and the insert never aborts a surrounding transaction.
 * - Never deletes eagerly: a replaced image is handed to the pruner, which only removes rows
 *   nobody references and nobody touched within the grace period (see MediaPruner).
 */
class MediaLibrary
{
    private const USAGE_TTL_SECONDS = 600;

    public function __construct(
        private readonly ImageProcessor $processor,
        private readonly Cache $cache,
    ) {}

    /**
     * Store the image and point the owner's BelongsTo relation (e.g. "avatar") at it.
     */
    public function attach(Model $owner, string $relation, MediaCollection $collection, UploadedFile|string $file, ?User $uploader = null): Media
    {
        $path = $file instanceof UploadedFile ? (string) $file->getRealPath() : $file;
        $column = $this->foreignKey($owner, $relation);

        $media = $this->store((int) $owner->getAttribute('tenant_id'), $collection, $path, $uploader?->getKey());

        $previous = $owner->getAttribute($column);
        $owner->forceFill([$column => $media->getKey()])->save();
        $owner->setRelation($relation, $media);

        $this->release($previous, $media->getKey());

        return $media;
    }

    public function detach(Model $owner, string $relation): void
    {
        $column = $this->foreignKey($owner, $relation);
        $previous = $owner->getAttribute($column);

        if ($previous !== null) {
            $owner->forceFill([$column => null])->save();
            $this->release($previous);
        }

        $owner->setRelation($relation, null);
    }

    /**
     * Process and store an image for a workspace, or re-use the identical one it already has.
     */
    public function store(int $tenantId, MediaCollection $collection, string $path, ?int $uploadedBy = null): Media
    {
        $checksum = @hash_file('sha256', $path);

        if ($checksum === false) {
            throw InvalidImage::unreadable();
        }

        if ($existing = $this->reuse($tenantId, $collection, $checksum)) {
            return $existing;
        }

        $image = $this->processor->process($path, $collection->variants(), $collection->minDimension());
        $this->guardQuota($tenantId, $image->storedSize());

        $diskName = (string) config('media.disk');
        $disk = Storage::disk($diskName);
        // A fresh directory per stored image: its URLs never change content, so they cache forever
        $directory = sprintf('%s/%d/%s/%s', config('media.root'), $tenantId, $collection->value, Str::lower((string) Str::ulid()));
        $now = now();

        try {
            foreach ($image->variants as $name => $variant) {
                $written = $disk->put("{$directory}/{$name}.webp", $variant->bytes, [
                    'visibility' => 'public',
                    // Object storage metadata (ignored by local disks, where nginx sets them)
                    'ContentType' => 'image/webp',
                    'CacheControl' => 'public, max-age=31536000, immutable',
                ]);

                if (! $written) {
                    throw new RuntimeException("Could not write {$directory}/{$name}.webp to the [{$diskName}] disk.");
                }
            }

            $inserted = DB::table('media')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'collection' => $collection->value,
                'disk' => $diskName,
                'directory' => $directory,
                'checksum' => $checksum,
                'original_mime' => $image->originalMime,
                'original_size' => (int) filesize($path),
                'width' => $image->width,
                'height' => $image->height,
                'stored_size' => $image->storedSize(),
                'variants' => json_encode(array_map(
                    fn (EncodedVariant $v) => ['width' => $v->width, 'height' => $v->height, 'size' => strlen($v->bytes)],
                    $image->variants,
                ), JSON_THROW_ON_ERROR),
                'uploaded_by' => $uploadedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            rescue(fn () => $disk->deleteDirectory($directory), report: false);

            throw $e;
        }

        if ($inserted === 0) {
            // The same image was stored by a concurrent request in the meantime: use that one
            rescue(fn () => $disk->deleteDirectory($directory), report: false);

            return $this->reuse($tenantId, $collection, $checksum)
                ?? throw new RuntimeException('A concurrent upload of the same image vanished; please retry.');
        }

        $this->forgetUsage($tenantId);

        return $this->query($tenantId, $collection, $checksum)->firstOrFail();
    }

    /**
     * Bytes the workspace stores (every variant of every image), cached in the shared store.
     * Falls back to the database when the cache is down.
     */
    public function usage(int $tenantId): int
    {
        $sum = fn () => (int) DB::table('media')->where('tenant_id', $tenantId)->sum('stored_size');

        return (int) rescue(
            fn () => $this->cache->remember($this->usageKey($tenantId), self::USAGE_TTL_SECONDS, $sum),
            $sum,
            report: false,
        );
    }

    public function forgetUsage(int $tenantId): void
    {
        rescue(fn () => $this->cache->forget($this->usageKey($tenantId)), report: false);
    }

    /**
     * The existing row, touched: a fresh updated_at keeps the pruner away from it until the
     * caller has attached it, even if nothing references it right now.
     */
    private function reuse(int $tenantId, MediaCollection $collection, string $checksum): ?Media
    {
        if ($this->query($tenantId, $collection, $checksum)->update(['updated_at' => now()]) === 0) {
            return null;
        }

        return $this->query($tenantId, $collection, $checksum)->first();
    }

    /**
     * @return Builder<Media>
     */
    private function query(int $tenantId, MediaCollection $collection, string $checksum): Builder
    {
        // Explicit tenant: works the same in requests, jobs and seeders
        return Media::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('collection', $collection->value)
            ->where('checksum', $checksum);
    }

    private function guardQuota(int $tenantId, int $bytes): void
    {
        $quota = (int) config('media.tenant_quota_mb') * 1024 * 1024;

        if ($quota > 0 && $this->usage($tenantId) + $bytes > $quota) {
            throw InvalidImage::quotaExceeded();
        }
    }

    /**
     * The replaced image may still be used by other owners (deduplicated): the pruner decides,
     * once the grace period has passed.
     */
    private function release(mixed $previous, ?int $current = null): void
    {
        if ($previous !== null && (int) $previous !== $current) {
            PruneMedia::dispatch([(int) $previous])
                ->delay(now()->addMinutes((int) config('media.prune_grace_minutes') + 1))
                ->afterCommit();
        }
    }

    private function foreignKey(Model $owner, string $relation): string
    {
        $belongsTo = $owner->{$relation}();

        if (! $belongsTo instanceof BelongsTo || ! $belongsTo->getRelated() instanceof Media) {
            throw new RuntimeException(sprintf('%s::%s() must be a BelongsTo relation to %s.', $owner::class, $relation, Media::class));
        }

        return $belongsTo->getForeignKeyName();
    }

    private function usageKey(int $tenantId): string
    {
        return "media:usage:t{$tenantId}";
    }
}
