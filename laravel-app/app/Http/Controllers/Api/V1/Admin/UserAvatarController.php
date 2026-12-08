<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Media\AvatarUploadRequest;
use App\Http\Resources\UserResource;
use App\Media\MediaLibrary;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * A team member's picture, set by someone allowed to edit members (users.update). The member
 * is resolved inside the workspace (tenant scope), so another workspace's member is a 404.
 */
class UserAvatarController extends Controller implements HasMiddleware
{
    public function __construct(private readonly MediaLibrary $media) {}

    public static function middleware(): array
    {
        return [new Middleware('permission:users.update')];
    }

    public function store(AvatarUploadRequest $request, User $user): UserResource
    {
        $this->media->attach($user, 'avatar', $request->collection(), $request->upload(), $request->user());

        return new UserResource($user->load('roles'));
    }

    public function destroy(Request $request, User $user): UserResource
    {
        $this->media->detach($user, 'avatar');

        return new UserResource($user->load('roles'));
    }
}
