<?php

namespace App\Media\Demo;

use GdImage;
use RuntimeException;

/**
 * Generated pictures for demo data, drawn with GD (no network, no bundled assets):
 * symmetric pattern avatars and simple product shots tinted by category.
 *
 * Deterministic: the same seed always gives the same PNG bytes, so seeding twice re-uses the
 * stored images (MediaLibrary deduplicates by checksum) instead of storing copies.
 * Each method returns a temporary PNG path; the caller deletes it.
 */
class DemoPictures
{
    /** Product hue per demo category (others get one from their name) */
    private const CATEGORY_HUES = ['audio' => 212, 'wearables' => 276, 'home' => 32, 'accessories' => 152];

    public static function available(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagewebp');
    }

    /**
     * 512×512 avatar: a 5×5 pattern mirrored left to right, kept inside the circle the UI crops to.
     */
    public function avatar(string $seed): string
    {
        $hash = md5($seed);
        $hue = hexdec(substr($hash, 0, 3)) % 360;
        $size = 512;
        $cell = 68;
        $offset = intdiv($size - 5 * $cell, 2);

        $image = imagecreatetruecolor($size, $size);
        imagefill($image, 0, 0, $this->color($image, $hue, 0.55, 0.92));
        $ink = $this->color($image, $hue, 0.55, 0.45);

        for ($row = 0; $row < 5; $row++) {
            for ($col = 0; $col < 3; $col++) {
                if (hexdec($hash[3 + $row * 3 + $col]) % 2 === 0) {
                    continue;
                }

                foreach (array_unique([$col, 4 - $col]) as $x) {
                    imagefilledrectangle(
                        $image,
                        $offset + $x * $cell, $offset + $row * $cell,
                        $offset + ($x + 1) * $cell - 1, $offset + ($row + 1) * $cell - 1,
                        $ink,
                    );
                }
            }
        }

        return $this->save($image);
    }

    /**
     * 1200×900 product shot: soft gradient, a floor shadow and a shape picked by the seed.
     */
    public function product(string $seed, ?string $category = null): string
    {
        $hash = md5($seed);
        $hue = self::CATEGORY_HUES[$category] ?? hexdec(substr(md5((string) $category), 0, 3)) % 360;
        [$width, $height] = [1200, 900];

        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, true);

        // Vertical gradient, light to a slightly deeper tint
        for ($y = 0; $y < $height; $y++) {
            $t = $y / ($height - 1);
            imageline($image, 0, $y, $width - 1, $y, $this->color($image, $hue, 0.6, 0.95 - 0.12 * $t));
        }

        $cx = intdiv($width, 2);
        $cy = 420;
        $shadow = imagecolorallocatealpha($image, 0, 0, 0, 100);
        imagefilledellipse($image, $cx, 760, 560, 70, $shadow);

        $main = $this->color($image, ($hue + hexdec($hash[0]) * 4) % 360, 0.65, 0.5);
        $light = $this->color($image, $hue, 0.7, 0.72);
        $dark = $this->color($image, $hue, 0.55, 0.32);

        match (hexdec($hash[1]) % 4) {
            // Sphere with a highlight
            0 => [imagefilledellipse($image, $cx, $cy, 440, 440, $main), imagefilledellipse($image, $cx - 80, $cy - 90, 120, 120, $light)],
            // Ring
            1 => [imagefilledellipse($image, $cx, $cy, 460, 460, $main), imagefilledellipse($image, $cx, $cy, 230, 230, $light)],
            // Device: rounded body with a screen
            2 => [$this->roundedRectangle($image, $cx - 170, $cy - 250, $cx + 170, $cy + 250, 48, $dark), $this->roundedRectangle($image, $cx - 140, $cy - 210, $cx + 140, $cy + 190, 24, $light)],
            // Box with a lid band
            default => [$this->roundedRectangle($image, $cx - 260, $cy - 190, $cx + 260, $cy + 230, 36, $main), imagefilledrectangle($image, $cx - 260, $cy - 120, $cx + 260, $cy - 70, $dark)],
        };

        // A few sparkles, placed by the seed
        for ($i = 0; $i < 6; $i++) {
            $x = 80 + hexdec(substr($hash, 2 + $i * 2, 2)) * 4;
            $y = 60 + hexdec(substr($hash, 14 + $i * 2, 2)) * 2;
            imagefilledellipse($image, $x % $width, $y % 300, 18, 18, $light);
        }

        return $this->save($image);
    }

    private function roundedRectangle(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        imagefilledrectangle($image, $x1 + $radius, $y1, $x2 - $radius, $y2, $color);
        imagefilledrectangle($image, $x1, $y1 + $radius, $x2, $y2 - $radius, $color);

        foreach ([[$x1 + $radius, $y1 + $radius], [$x2 - $radius, $y1 + $radius], [$x1 + $radius, $y2 - $radius], [$x2 - $radius, $y2 - $radius]] as [$x, $y]) {
            imagefilledellipse($image, $x, $y, $radius * 2, $radius * 2, $color);
        }
    }

    /**
     * HSL (h in degrees, s and l in 0..1) as a GD color.
     */
    private function color(GdImage $image, int $hue, float $saturation, float $lightness): int
    {
        $c = (1 - abs(2 * $lightness - 1)) * $saturation;
        $x = $c * (1 - abs(fmod($hue / 60, 2) - 1));
        $m = $lightness - $c / 2;

        [$r, $g, $b] = match (intdiv($hue % 360, 60)) {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return imagecolorallocate($image, (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    private function save(GdImage $image): string
    {
        $path = tempnam(sys_get_temp_dir(), 'demo-picture-');

        if ($path === false || ! imagepng($image, $path)) {
            throw new RuntimeException('Could not write a demo picture to the temporary directory.');
        }

        return $path;
    }
}
