<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Models\ChatRoom;
use App\Models\Role;
use App\Models\User;
use App\Services\Chat\ChatDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberController extends Controller
{
    public const DEFAULT_PAGE_SIZE = 50;

    public const MAX_PAGE_SIZE = 100;

    /**
     * Directory of the active team members who can use the chat (administrators, or a role
     * granting chat.view); with `?room={id}`, only those who may enter that room.
     *
     * A workspace can hold 100k+ members, so this is keyset paginated (`?cursor=`, from
     * meta.next_cursor) and searchable (`?search=`): every page costs the same index range
     * scan on (tenant_id, name, id), however deep, and no COUNT(*) is run. Online status
     * comes from the room presence channel, not from here.
     */
    public function __invoke(Request $request, ChatDirectory $directory): JsonResponse
    {
        $request->validate([
            'room' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE_SIZE],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);

        $room = $request->filled('room')
            ? ChatRoom::query()->accessibleBy($request->user())->with('roles:id')->findOrFail($request->integer('room'))
            : null;

        // The few qualifying roles are resolved first, then users are matched against those ids.
        // Written as nested whereHas (role → permissions), Postgres misestimates the semi-join
        // (~2k rows instead of every member) and sorts the whole workspace for each page; with a
        // literal id list it walks users_tenant_name_id_index in order and stops after one page.
        $chatRoleIds = Role::query()
            ->where(fn (Builder $q) => $q
                ->where('is_admin', true)
                ->orWhereHas('permissions', fn (Builder $permissions) => $permissions->where('name', 'chat.view')))
            ->pluck('id');

        // Who may enter the room, checked independently (any of the user's roles may grant it)
        $roomRoleIds = match ($room?->audience) {
            ChatRoom::AUDIENCE_ADMINS => Role::query()->where('is_admin', true)->pluck('id'),
            ChatRoom::AUDIENCE_ROLES => Role::query()
                ->where(fn (Builder $q) => $q->where('is_admin', true)->orWhereIn('id', $room->roles->pluck('id')))
                ->pluck('id'),
            default => null,
        };

        $holdsAnyOf = fn ($roleIds) => fn ($q) => $q->selectRaw('1')->from('role_user')
            ->whereColumn('role_user.user_id', 'users.id')
            ->whereIn('role_user.role_id', $roleIds->all());

        $page = User::query()
            ->select(['users.id', 'users.name'])
            ->where('is_active', true)
            ->whereExists($holdsAnyOf($chatRoleIds))
            ->when($roomRoleIds !== null, fn (Builder $q) => $q->whereExists($holdsAnyOf($roomRoleIds)))
            ->when($request->string('search')->trim()->value(), fn (Builder $q, string $term) => $q
                ->whereLike('users.name', "%{$term}%"))
            // The id tie-breaker makes the cursor unique: names repeat in large workspaces
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->cursorPaginate($request->integer('per_page', self::DEFAULT_PAGE_SIZE));

        return response()->json([
            'data' => collect($page->items())->map(fn (User $user) => $directory->card($user))->values(),
            'meta' => [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
            ],
        ]);
    }
}
