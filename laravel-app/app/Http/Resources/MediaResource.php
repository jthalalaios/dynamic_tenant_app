<?php

namespace App\Http\Resources;

use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A stored image: the URL of each variant (avatar: sm/md/lg, product: thumb/card/large) and the
 * source's size, so clients can reserve the right box before it loads.
 *
 * @mixin Media
 */
class MediaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'width' => $this->width,
            'height' => $this->height,
            'urls' => $this->urls(),
        ];
    }

    /**
     * For a nullable BelongsTo: the image, or null, always under the same key. The relation must
     * be eager loaded (list pages) or loaded here (single records), never lazily per row.
     */
    public static function forRelation(JsonResource $owner, string $relation): ?self
    {
        $model = $owner->resource;
        $model->loadMissing($relation);
        $media = $model->getRelation($relation);

        return $media ? new self($media) : null;
    }
}
