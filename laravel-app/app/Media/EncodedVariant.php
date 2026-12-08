<?php

namespace App\Media;

/**
 * One stored size of an image, encoded as WebP.
 */
final readonly class EncodedVariant
{
    public function __construct(
        public string $bytes,
        public int $width,
        public int $height,
    ) {}
}
