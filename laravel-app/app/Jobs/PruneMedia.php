<?php

namespace App\Jobs;

use App\Media\MediaPruner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes replaced images once the grace period is over, if nothing uses them any more.
 * Dispatched delayed by MediaLibrary; anything it misses is swept by `media:prune` hourly.
 */
class PruneMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(public readonly array $ids) {}

    public function handle(MediaPruner $pruner): void
    {
        $pruner->prune($this->ids);
    }
}
