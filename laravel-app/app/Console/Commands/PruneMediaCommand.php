<?php

namespace App\Console\Commands;

use App\Media\MediaPruner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('media:prune')]
#[Description('Delete images nothing references any more (after the grace period), with their files')]
class PruneMediaCommand extends Command
{
    public function handle(MediaPruner $pruner): int
    {
        $deleted = $pruner->prune();

        $this->components->info("{$deleted} unused image(s) deleted.");

        return self::SUCCESS;
    }
}
