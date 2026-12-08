<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\TenantType;
use App\Http\Controllers\Controller;
use App\Http\Resources\StorefrontProductResource;
use App\Models\Product;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\Themes;
use App\Tenancy\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shop's public catalogue: what guests browse and put in their (browser) cart before they
 * have an account. Active products of the shop workspace only, paginated.
 */
class CatalogController extends Controller
{
    /** Most products one `ids` lookup may ask for (a guest cart holds at most 50 lines) */
    private const MAX_IDS = 100;

    public function __construct(
        private readonly Themes $themes,
        private readonly Workspaces $workspaces,
        private readonly TenantContext $context,
    ) {}

    /**
     * Filters: `search` (name or SKU), `category`, `in_stock=1`, and `ids` (comma separated, to
     * refresh the products of a guest's cart in one call).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->context->set($this->shop());

        $ids = $request->filled('ids')
            ? array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $request->string('ids')))))), 0, self::MAX_IDS)
            : null;

        $products = Product::query()
            ->with('image')
            ->where('is_active', true)
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->when($request->string('search')->trim()->value(), fn ($q, string $term) => $q->where(
                fn ($q) => $q->whereLike('name', "%{$term}%")->orWhereLike('sku', "%{$term}%")
            ))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->value()))
            ->when($request->boolean('in_stock'), fn ($q) => $q->where('stock', '>', 0))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($ids !== null ? self::MAX_IDS : $this->perPage($request));

        return StorefrontProductResource::collection($products);
    }

    /**
     * The shop workspace, when this backend serves the shop theme to the calling frontend
     * (a clinic-only deployment or the clinic's standalone frontend get a 404).
     */
    private function shop(): Tenant
    {
        abort_unless($this->themes->allows(TenantType::Marketplace), Response::HTTP_NOT_FOUND, __('messages.route_not_found'));

        $tenant = Tenant::query()
            ->where('slug', $this->workspaces->slugFor(TenantType::Marketplace))
            ->where('is_active', true)
            ->first();

        abort_if($tenant === null, Response::HTTP_NOT_FOUND, __('messages.route_not_found'));

        return $tenant;
    }
}
