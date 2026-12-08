<?php

namespace App\Http\Requests\Media;

use App\Media\MediaCollection;

class ProductImageUploadRequest extends ImageUploadRequest
{
    public function collection(): MediaCollection
    {
        return MediaCollection::Product;
    }
}
