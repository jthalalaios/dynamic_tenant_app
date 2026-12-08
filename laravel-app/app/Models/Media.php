<?php

namespace App\Models;

use App\Media\MediaCollection;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * A stored image: its WebP variants live at {disk}:{directory}/{variant}.webp.
 * Rows are written by App\Media\MediaLibrary and removed by App\Media\MediaPruner only
 * (nothing is mass assignable).
 */
class Media extends Model
{
    use BelongsToTenant;

    protected $table = 'media';

    protected function casts(): array
    {
        return [
            'collection' => MediaCollection::class,
            'original_size' => 'integer',
            'stored_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'variants' => 'array',
        ];
    }

    public function path(string $variant): string
    {
        return "{$this->directory}/{$variant}.webp";
    }

    /**
     * Public URL of every variant. Pure string work for local and S3 disks (no I/O), so it is
     * cheap on list pages.
     *
     * @return array<string, string>
     */
    public function urls(): array
    {
        $disk = Storage::disk($this->disk);
        $urls = [];

        foreach (array_keys($this->variants ?? []) as $variant) {
            $urls[$variant] = $disk->url($this->path($variant));
        }

        return $urls;
    }
}
