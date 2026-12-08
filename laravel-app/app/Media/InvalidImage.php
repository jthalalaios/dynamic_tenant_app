<?php

namespace App\Media;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The file passed validation but cannot become a stored image (corrupt, animated, too many pixels,
 * over the workspace quota...). Rendered like a validation error on the `image` field, so forms
 * show it next to the picker.
 */
class InvalidImage extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'invalid_image')
    {
        parent::__construct($message);
    }

    public static function unreadable(): self
    {
        return new self(__('messages.image_unreadable'));
    }

    public static function unsupported(): self
    {
        return new self(__('messages.image_unsupported'));
    }

    public static function tooManyPixels(int $megapixels): self
    {
        return new self(__('messages.image_too_many_pixels', ['max' => $megapixels]));
    }

    public static function tooSmall(int $min): self
    {
        return new self(__('messages.image_too_small', ['min' => $min]));
    }

    public static function quotaExceeded(): self
    {
        return new self(__('messages.media_quota_exceeded'), 'media_quota_exceeded');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'errors' => ['image' => [$this->getMessage()]],
        ], 422);
    }
}
