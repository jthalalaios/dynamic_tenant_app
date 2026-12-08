<?php

namespace App\Http\Requests\Media;

use App\Http\Requests\ApiRequest;
use App\Media\ImageProcessor;
use App\Media\InvalidImage;
use App\Media\MediaCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

/**
 * One image in the multipart field `image`.
 *
 * Checked here, before any decoding: a real upload (not a path or a string), the size limit,
 * the format sniffed from the content (never the name or the client's Content-Type; SVG is
 * refused), and the header dimensions (minimum side, pixel-bomb guard). ImageProcessor checks
 * the same again when it decodes, so the rules hold for every caller, not just this request.
 */
abstract class ImageUploadRequest extends ApiRequest
{
    abstract public function collection(): MediaCollection;

    public function rules(): array
    {
        $min = $this->collection()->minDimension();
        $max = (int) config('media.max_dimension');

        return [
            // bail: one clear reason per file (a PDF is "not an image", not also "wrong size")
            'image' => [
                'bail',
                'required',
                File::image()->types(config('media.extensions'))->max((int) config('media.max_file_kb')),
                Rule::dimensions()->minWidth($min)->minHeight($min)->maxWidth($max)->maxHeight($max),
            ],
        ];
    }

    /**
     * Pixel count, from the header: refuse an image too big to decode safely with a field error.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $file = $this->file('image');

                if ($validator->errors()->isNotEmpty() || ! $file instanceof UploadedFile) {
                    return;
                }

                [$width, $height] = @getimagesize((string) $file->getRealPath()) ?: [0, 0];

                try {
                    app(ImageProcessor::class)->guardDimensions((int) $width, (int) $height);
                } catch (InvalidImage $e) {
                    $validator->errors()->add('image', $e->getMessage());
                }
            },
        ];
    }

    public function messages(): array
    {
        $unsupported = __('messages.image_unsupported');

        return [
            'image.required' => __('messages.image_required'),
            // PHP could not receive the file (interrupted upload, server temp dir full)
            'image.uploaded' => __('messages.image_upload_failed'),
            'image.image' => $unsupported,
            'image.mimes' => $unsupported,
            'image.max' => __('messages.image_too_large', ['max' => intdiv((int) config('media.max_file_kb'), 1024)]),
            'image.dimensions' => __('messages.image_dimensions', [
                'min' => $this->collection()->minDimension(),
                'max' => (int) config('media.max_dimension'),
            ]),
        ];
    }

    public function upload(): UploadedFile
    {
        return $this->file('image');
    }
}
