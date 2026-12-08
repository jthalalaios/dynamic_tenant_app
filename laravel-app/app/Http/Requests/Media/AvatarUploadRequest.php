<?php

namespace App\Http\Requests\Media;

use App\Media\MediaCollection;

class AvatarUploadRequest extends ImageUploadRequest
{
    public function collection(): MediaCollection
    {
        return MediaCollection::Avatar;
    }
}
