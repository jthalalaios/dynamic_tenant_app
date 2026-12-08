<?php

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Http\Controllers\Controller;
use App\Http\Requests\Media\ProductImageUploadRequest;
use App\Http\Resources\ProductResource;
use App\Media\MediaLibrary;
use App\Models\Product;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * A product's picture (products.update). Separate from the JSON product endpoints: the form
 * saves the product, then uploads the picture, so a failed upload never loses the product.
 */
class ProductImageController extends Controller implements HasMiddleware
{
    public function __construct(private readonly MediaLibrary $media) {}

    public static function middleware(): array
    {
        return [new Middleware('permission:products.update')];
    }

    public function store(ProductImageUploadRequest $request, Product $product): ProductResource
    {
        $this->media->attach($product, 'image', $request->collection(), $request->upload(), $request->user());

        return new ProductResource($product);
    }

    public function destroy(Product $product): ProductResource
    {
        $this->media->detach($product, 'image');

        return new ProductResource($product);
    }
}
