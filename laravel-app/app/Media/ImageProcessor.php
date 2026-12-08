<?php

namespace App\Media;

use GdImage;

/**
 * Turns an uploaded file into WebP variants with GD.
 *
 * Safety comes from the order of the steps:
 *  1. the header is read first (getimagesize): unknown formats and pixel bombs are refused
 *     before a single pixel is decoded, so memory stays bounded (~4 bytes per pixel);
 *  2. only JPEG, PNG, WebP and GIF are decoded (animated WebP fails to decode and is refused,
 *     a GIF keeps its first frame);
 *  3. every variant is re-encoded from pixels: metadata (EXIF, GPS, comments) and anything
 *     appended to the file never reach the disk.
 */
class ImageProcessor
{
    private const DECODERS = [
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG => 'imagecreatefrompng',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
        IMAGETYPE_GIF => 'imagecreatefromgif',
    ];

    public function __construct(
        private readonly int $maxMegapixels,
        private readonly int $maxDimension,
        private readonly int $quality,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (int) config('media.max_megapixels'),
            (int) config('media.max_dimension'),
            (int) config('media.quality'),
        );
    }

    /**
     * @param  array<string, array{0: int, 1: int, 2: 'cover'|'contain'}>  $variants
     */
    public function process(string $path, array $variants, int $minDimension = 1): ProcessedImage
    {
        $info = @getimagesize($path);

        if ($info === false) {
            throw InvalidImage::unreadable();
        }

        [$width, $height, $type] = $info;

        if (! isset(self::DECODERS[$type])) {
            throw InvalidImage::unsupported();
        }

        $this->guardDimensions($width, $height, $minDimension);

        $image = $this->decode($path, $type);

        if ($type === IMAGETYPE_JPEG) {
            $image = $this->orient($image, $path);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $encoded = [];

        foreach ($variants as $name => [$boxWidth, $boxHeight, $fit]) {
            $resized = $fit === 'cover'
                ? $this->cover($image, $width, $height, $boxWidth, $boxHeight)
                : $this->contain($image, $width, $height, $boxWidth, $boxHeight);

            $encoded[$name] = new EncodedVariant($this->encode($resized), imagesx($resized), imagesy($resized));
            unset($resized);
        }

        return new ProcessedImage($info['mime'], $width, $height, $encoded);
    }

    /**
     * Header dimensions only: cheap, and decided before any memory is spent on decoding.
     */
    public function guardDimensions(int $width, int $height, int $minDimension = 1): void
    {
        if ($width < 1 || $height < 1) {
            throw InvalidImage::unreadable();
        }

        if ($width * $height > $this->maxMegapixels * 1_000_000 || max($width, $height) > $this->maxDimension) {
            throw InvalidImage::tooManyPixels($this->maxMegapixels);
        }

        if (min($width, $height) < $minDimension) {
            throw InvalidImage::tooSmall($minDimension);
        }
    }

    private function decode(string $path, int $type): GdImage
    {
        // @: a corrupt file is a GD warning (an exception in Laravel); a false return covers it
        $image = @(self::DECODERS[$type])($path);

        if (! $image instanceof GdImage) {
            throw InvalidImage::unreadable();
        }

        // Palette images (GIF, 8-bit PNG) resample badly and cannot be encoded to WebP
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * Phones store photos sideways and record the rotation in EXIF: apply it to the pixels,
     * since the stored WebP carries no metadata.
     */
    private function orient(GdImage $image, string $path): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        // imagerotate turns counter-clockwise: -90 is a quarter turn clockwise
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if (! $rotated instanceof GdImage) {
            return $image;
        }

        match ($orientation) {
            2, 5, 7 => imageflip($rotated, IMG_FLIP_HORIZONTAL),
            4 => imageflip($rotated, IMG_FLIP_VERTICAL),
            default => null,
        };

        return $rotated;
    }

    /**
     * Fill the box exactly, cropping the overflow around the centre.
     */
    private function cover(GdImage $source, int $width, int $height, int $boxWidth, int $boxHeight): GdImage
    {
        // Largest crop with the box's aspect ratio that fits in the source
        $scale = min($width / $boxWidth, $height / $boxHeight);
        $cropWidth = max(1, (int) round($boxWidth * $scale));
        $cropHeight = max(1, (int) round($boxHeight * $scale));
        $x = intdiv($width - $cropWidth, 2);
        $y = intdiv($height - $cropHeight, 2);

        // Never upscale: a source smaller than the box gives a smaller (same-ratio) variant
        $targetWidth = min($boxWidth, $cropWidth);
        $targetHeight = min($boxHeight, $cropHeight);

        return $this->resample($source, $x, $y, $cropWidth, $cropHeight, $targetWidth, $targetHeight);
    }

    /**
     * Fit entirely inside the box, keeping the aspect ratio.
     */
    private function contain(GdImage $source, int $width, int $height, int $boxWidth, int $boxHeight): GdImage
    {
        $scale = min(1, $boxWidth / $width, $boxHeight / $height);

        return $this->resample(
            $source, 0, 0, $width, $height,
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        );
    }

    private function resample(GdImage $source, int $x, int $y, int $width, int $height, int $targetWidth, int $targetHeight): GdImage
    {
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));

        imagecopyresampled($target, $source, 0, 0, $x, $y, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }

    private function encode(GdImage $image): string
    {
        $stream = fopen('php://temp', 'w+b');

        try {
            if (! imagewebp($image, $stream, $this->quality)) {
                throw InvalidImage::unreadable();
            }

            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
