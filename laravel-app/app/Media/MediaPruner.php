<?php

namespace App\Media;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes images nothing references any more (config('media.references')), together with their
 * files.
 *
 * An image is only eligible once it has been untouched for the grace period: storing or re-using
 * an image touches it, so one that was just uploaded, or that an identical upload is about to
 * re-use, is never taken away before its owner points at it. The DELETE repeats every condition,
 * so a row that changed between the scan and the delete is skipped, and the files go only after
 * the row is gone: a crash in between can orphan a directory, never break an image.
 */
class MediaPruner
{
    public function __construct(private readonly MediaLibrary $library) {}

    /**
     * @param  list<int>|null  $ids  only these candidates (null = the whole table)
     * @return int images deleted
     */
    public function prune(?array $ids = null, int $batch = 500): int
    {
        $cutoff = now()->subMinutes((int) config('media.prune_grace_minutes'));
        $deleted = 0;
        $afterId = 0;

        do {
            $candidates = $this->unreferenced(DB::table('media'), $cutoff)
                ->select(['id', 'tenant_id', 'disk', 'directory'])
                ->when($ids !== null, fn (Builder $q) => $q->whereIn('id', $ids))
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit($batch)
                ->get();

            foreach ($candidates as $media) {
                $afterId = $media->id;

                if ($this->unreferenced(DB::table('media')->where('id', $media->id), $cutoff)->delete() === 0) {
                    continue;
                }

                rescue(fn () => Storage::disk($media->disk)->deleteDirectory($media->directory));
                $this->library->forgetUsage((int) $media->tenant_id);
                $deleted++;
            }
        } while ($candidates->count() === $batch);

        return $deleted;
    }

    private function unreferenced(Builder $query, Carbon $cutoff): Builder
    {
        $query->where('media.updated_at', '<', $cutoff);

        foreach (config('media.references') as ['table' => $table, 'column' => $column]) {
            $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from($table)->whereColumn("{$table}.{$column}", 'media.id'));
        }

        return $query;
    }
}
