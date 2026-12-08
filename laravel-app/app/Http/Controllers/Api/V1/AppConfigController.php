<?php

namespace App\Http\Controllers\Api\V1;

use App\Currency\Currency;
use App\Enums\TenantType;
use App\Http\Controllers\Controller;
use App\Media\MediaCollection;
use App\Models\Tenant;
use App\Tenancy\Themes;
use App\Tenancy\Workspaces;
use Illuminate\Http\JsonResponse;

/**
 * Public bootstrap info for frontends: which themes this backend serves and
 * which auth features are on. A multi frontend uses it to only offer the
 * enabled themes; a standalone one to confirm its theme is served.
 */
class AppConfigController extends Controller
{
    public function __invoke(Themes $themes, Workspaces $workspaces): JsonResponse
    {
        // The workspace each theme's sign-ups join, by display name ("You will join Acme Clinic")
        $names = collect($themes->enabled())->mapWithKeys(fn (TenantType $type) => [
            $type->value => Tenant::query()->where('slug', $workspaces->slugFor($type))->value('name')
                ?? config("tenancy.workspaces.{$type->value}.name"),
        ]);

        return response()->json([
            'themes' => array_map(fn (TenantType $type) => $type->value, $themes->enabled()),
            'workspaces' => $names,
            'theme' => $themes->requested()?->value,
            'locales' => config('tenancy.locales'),
            // Amounts are integers in minor units: format them with exactly `decimals` digits
            'currency' => [
                'base' => Currency::base()->code,
                'supported' => Currency::all(),
            ],
            // Image uploads: clients check these before sending (the API enforces them anyway)
            'uploads' => [
                'max_file_kb' => (int) config('media.max_file_kb'),
                'max_request_kb' => (int) config('media.max_request_kb'),
                'mime_types' => config('media.mime_types'),
                'max_megapixels' => (int) config('media.max_megapixels'),
                'min_dimension' => collect(MediaCollection::cases())
                    ->mapWithKeys(fn (MediaCollection $c) => [$c->value => $c->minDimension()]),
            ],
            'features' => [
                'registration' => true,
                'email_verification' => (bool) config('tenancy.auth.verify_email'),
            ],
        ]);
    }
}
