<?php

namespace App\Services\Admin;

use App\Authorization\PermissionCache;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Caches the team list's total (the COUNT behind the paginator) per workspace and filter.
 *
 * Every page of the Team list needs the total, and with 100k members that COUNT (with a trigram
 * search or a role filter) costs far more than fetching the 15 rows themselves. It only changes
 * when members are added, removed or renamed, or roles are assigned, so it is cached until then.
 *
 * Invalidation is version based, like PermissionCache: the key carries the workspace's member
 * version (bumped on member create / delete / rename) and its ACL version (bumped on any role
 * or assignment change, which the role filter depends on). A Redis outage falls back to
 * counting in the database.
 */
class UserDirectoryCache
{
    /** Backstop for writes that bypass the model events (raw SQL, manual fixes) */
    private const TTL_SECONDS = 300;

    public function __construct(
        private readonly Cache $cache,
        private readonly PermissionCache $acl,
    ) {}

    /**
     * @param  array<string, scalar|null>  $filters  everything that changes the count
     * @param  Closure(): int  $count
     */
    public function total(int $tenantId, array $filters, Closure $count): int
    {
        return (int) rescue(function () use ($tenantId, $filters, $count) {
            ksort($filters);
            $key = sprintf(
                'users:total:t%d:v%d:a%d:%s',
                $tenantId,
                $this->version($tenantId),
                $this->acl->version($tenantId),
                hash('xxh128', json_encode($filters, JSON_THROW_ON_ERROR)),
            );

            return $this->cache->remember($key, self::TTL_SECONDS, $count);
        }, $count, report: false);
    }

    public function flushTenant(?int $tenantId): void
    {
        if ($tenantId === null) {
            return;
        }

        rescue(function () use ($tenantId) {
            $key = $this->versionKey($tenantId);

            // add() is a no-op when the key exists, so increment always has a base to work from
            $this->cache->add($key, 1);
            $this->cache->increment($key);
        }, report: false);
    }

    private function version(int $tenantId): int
    {
        return (int) $this->cache->get($this->versionKey($tenantId), 1);
    }

    private function versionKey(int $tenantId): string
    {
        return "users:total:t{$tenantId}:version";
    }
}
