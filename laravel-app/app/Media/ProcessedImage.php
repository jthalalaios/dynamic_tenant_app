<?php

namespace App\Media;

/**
 * The outcome of ImageProcessor: the source's format and oriented size, and its encoded variants.
 */
final readonly class ProcessedImage
{
    /**
     * @param  array<string, EncodedVariant>  $variants
     */
    public function __construct(
        public string $originalMime,
        public int $width,
        public int $height,
        public array $variants,
    ) {}

    public function storedSize(): int
    {
        return array_sum(array_map(fn (EncodedVariant $variant) => strlen($variant->bytes), $this->variants));
    }
}
