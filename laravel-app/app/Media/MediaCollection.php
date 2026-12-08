<?php

namespace App\Media;

/**
 * What an image is for; picks its minimum size and stored variants (config/media.php).
 */
enum MediaCollection: string
{
    case Avatar = 'avatar';
    case Product = 'product';

    /**
     * @return array<string, array{0: int, 1: int, 2: 'cover'|'contain'}>
     */
    public function variants(): array
    {
        return config("media.collections.{$this->value}.variants");
    }

    public function minDimension(): int
    {
        return (int) config("media.collections.{$this->value}.min_dimension", 1);
    }
}
