<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Concerns\ResourcePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Admin\UserDirectoryCache;
use App\Services\Admin\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Routing\Controllers\HasMiddleware;

class UserController extends Controller implements HasMiddleware
{
    use ResourcePermissions;

    /** Columns UserResource renders, so list pages never read password hashes or tokens */
    private const LIST_COLUMNS = [
        'users.id', 'users.tenant_id', 'users.name', 'users.email', 'users.timezone', 'users.locale', 'users.currency',
        'users.is_active', 'users.last_login_at', 'users.created_at', 'users.avatar_media_id',
    ];

    /** Columns MediaResource renders */
    private const MEDIA_COLUMNS = ['media.id', 'media.disk', 'media.directory', 'media.width', 'media.height', 'media.variants'];

    private const ROLE_COLUMNS = ['roles.id', 'roles.name', 'roles.slug', 'roles.description', 'roles.is_admin', 'roles.is_system'];

    public function __construct(
        private readonly UserService $users,
        private readonly UserDirectoryCache $directory,
    ) {}

    public static function middleware(): array
    {
        return self::permissionMiddleware('users');
    }

    /**
     * The Team list, built for 100k+ members per workspace:
     *
     * - Only the columns UserResource renders are read, ordered by (name, id) so pages stay stable
     *   when names repeat; both match users_tenant_name_id_index, and the search is served by
     *   the trigram indexes (see the add_user_scaling_indexes migration).
     * - Deferred join: the page's ids are picked from that index alone (an index-only scan, no
     *   table reads for the skipped rows), then only those rows are fetched. The last page of
     *   100k members drops from ~230 ms (sort of every row) to ~12 ms.
     * - The total is cached in Redis per workspace and filter (UserDirectoryCache).
     * - Roles and pictures are eager loaded: two IN (...) queries per page, whatever its size.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $search = $request->string('search')->trim()->limit(100, '')->value();
        $roleId = $request->filled('role_id') ? $request->integer('role_id') : null;
        $perPage = $this->perPage($request);
        $page = Paginator::resolveCurrentPage();

        $filtered = User::query()
            ->when($search, fn ($q, string $term) => $q->where(
                fn ($q) => $q->whereLike('users.name', "%{$term}%")->orWhereLike('users.email', "%{$term}%")
            ))
            ->when($roleId !== null, fn ($q) => $q->whereHas('roles', fn ($q) => $q->whereKey($roleId)));

        $total = $this->directory->total(
            (int) tenant_id(),
            ['search' => mb_strtolower((string) $search), 'role_id' => $roleId],
            fn () => $filtered->clone()->toBase()->getCountForPagination(),
        );

        $pageIds = $filtered->clone()
            ->select('users.id')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->forPage($page, $perPage);

        $users = $total === 0 ? collect() : User::query()
            ->select(self::LIST_COLUMNS)
            ->with([
                'roles' => fn ($q) => $q->select(self::ROLE_COLUMNS),
                // Bulk members share a small pool of pictures: one IN (...) query per page
                'avatar' => fn ($q) => $q->select(self::MEDIA_COLUMNS),
            ])
            ->whereIn('users.id', $pageIds->toBase())
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->get();

        return UserResource::collection(new LengthAwarePaginator($users, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]));
    }

    public function store(UserRequest $request): JsonResponse
    {
        $user = $this->users->create($request->payload());

        return (new UserResource($user->load(['roles', 'avatar'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(User $user): UserResource
    {
        return new UserResource($user->load(['roles', 'avatar']));
    }

    public function update(UserRequest $request, User $user): UserResource
    {
        $user = $this->users->update($user, $request->user(), $request->payload());

        return new UserResource($user->load(['roles', 'avatar']));
    }

    public function destroy(Request $request, User $user): Response
    {
        $this->users->delete($user, $request->user());

        return response()->noContent();
    }
}
