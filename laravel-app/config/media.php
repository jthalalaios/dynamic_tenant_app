<?php

/*
|--------------------------------------------------------------------------
| Media (uploaded images)
|--------------------------------------------------------------------------
|
| Every upload is decoded, auto-oriented and re-encoded to WebP at fixed sizes (App\Media):
| the original bytes are never stored or served, so EXIF/GPS metadata is dropped and a file
| that only pretends to be an image cannot be delivered. Files are written once under a fresh
| ULID directory, so their URLs are immutable and cached forever by nginx / a CDN.
|
| Limits, outermost first (keep them in this order):
|   nginx client_max_body_size = PHP post_max_size = UPLOAD_MAX_REQUEST_SIZE_MB   (docker-compose.yml)
|   one image                                       = UPLOAD_MAX_FILE_SIZE_MB      (validated here)
|
*/

return [

    // Any Laravel disk: "public" in Docker Compose (served by nginx from storage/app/public),
    // "s3" (or any S3-compatible store) when several hosts serve the API, e.g. Kubernetes
    'disk' => env('MEDIA_DISK', 'public'),

    // Directory on the disk: {root}/{tenant id}/{collection}/{ulid}/{variant}.webp
    'root' => 'media',

    // One image, in kilobytes (Laravel's File::max unit)
    'max_file_kb' => max(1, (int) env('UPLOAD_MAX_FILE_SIZE_MB', 10)) * 1024,

    // Whole request, for clients only (nginx and PHP enforce it); defaults to the file limit + 2 MB
    'max_request_kb' => max(1, (int) env('UPLOAD_MAX_REQUEST_SIZE_MB', (int) env('UPLOAD_MAX_FILE_SIZE_MB', 10) + 2)) * 1024,

    // Accepted formats, checked against the file's content (never its name or the client's MIME)
    'extensions' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
    'mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],

    // Decompression-bomb guard, read from the header before decoding: GD needs ~4 bytes per
    // pixel, so 25 MP is ~100 MB of memory (PHP_MEMORY_LIMIT must leave room for it)
    'max_megapixels' => max(1, (int) env('MEDIA_MAX_MEGAPIXELS', 25)),

    // Longest side accepted, whatever the pixel count (panoramas)
    'max_dimension' => 12000,

    // WebP quality of the stored variants (0-100)
    'quality' => min(100, max(1, (int) env('MEDIA_WEBP_QUALITY', 82))),

    // Total stored bytes per workspace (all variants); 0 = unlimited
    'tenant_quota_mb' => max(0, (int) env('MEDIA_TENANT_QUOTA_MB', 5120)),

    // An unreferenced image is deleted only after it has been untouched this long, so an upload
    // between "stored" and "attached" (or re-using an identical image) can never lose its file
    'prune_grace_minutes' => max(1, (int) env('MEDIA_PRUNE_GRACE_MINUTES', 15)),

    // Columns that reference media.id. The pruner keeps any image one of them still points at
    // (soft-deleted rows included: a restored product gets its picture back)
    'references' => [
        ['table' => 'users', 'column' => 'avatar_media_id'],
        ['table' => 'products', 'column' => 'image_media_id'],
    ],

    // Per collection: the smallest side accepted, and the variants stored, as
    // name => [width, height, fit]; "cover" crops to exactly that box, "contain" fits inside it.
    // Never upscaled: a smaller source gives a smaller variant.
    'collections' => [
        'avatar' => [
            'min_dimension' => 64,
            'variants' => [
                'sm' => [96, 96, 'cover'],
                'md' => [256, 256, 'cover'],
                'lg' => [512, 512, 'cover'],
            ],
        ],
        'product' => [
            'min_dimension' => 200,
            'variants' => [
                'thumb' => [160, 160, 'cover'],
                'card' => [640, 480, 'cover'],
                'large' => [1600, 1600, 'contain'],
            ],
        ],
    ],

];
