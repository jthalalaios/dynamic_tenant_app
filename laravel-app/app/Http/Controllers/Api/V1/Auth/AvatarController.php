<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Media\AvatarUploadRequest;
use App\Http\Resources\SessionResource;
use App\Media\MediaLibrary;
use Illuminate\Http\Request;

/**
 * The signed-in user's own picture. Answers with the session payload, so the navbar and the
 * settings page refresh from one response.
 */
class AvatarController extends Controller
{
    public function __construct(private readonly MediaLibrary $media) {}

    public function store(AvatarUploadRequest $request): SessionResource
    {
        $user = $request->user();
        $this->media->attach($user, 'avatar', $request->collection(), $request->upload(), $user);

        return new SessionResource($user->load('tenant'));
    }

    public function destroy(Request $request): SessionResource
    {
        $user = $request->user();
        $this->media->detach($user, 'avatar');

        return new SessionResource($user->load('tenant'));
    }
}
