<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\UserPlaceTagRequest;
use App\Http\Resources\UserPlaceTagResource;
use App\Models\Place;
use App\Models\UserPlaceTag;
use App\Repositories\Contracts\UserPlaceTagRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Private per-user place tags (T-064). Strictly personal annotations pinned to
 * a place (e.g. "visitar a las 5"). Every route is owner-scoped: a tag that
 * isn't the caller's 404s (never 403 — no existence oracle), and the listing
 * only ever contains the caller's own labels. These are NEVER aggregated into
 * the public discovery tags (TagController) or exposed to other users.
 */
class UserPlaceTagController extends Controller
{
    public function __construct(private readonly UserPlaceTagRepository $tags) {}

    /** List the caller's private tags for a place (most recent first). */
    public function index(Request $request, Place $place): JsonResponse
    {
        return $this->respond($request, $place);
    }

    /** Add a private tag to a place (idempotent per (user, place, label)). */
    public function store(UserPlaceTagRequest $request, Place $place): JsonResponse
    {
        $created = $this->tags->pin($request->user(), $place, (string) $request->validated('label'));

        return $this->respond($request, $place, $created ? 201 : 200);
    }

    /** Remove one of the caller's private tags from a place. */
    public function destroy(Request $request, Place $place, UserPlaceTag $tag): JsonResponse
    {
        // A tag not owned by the caller (or not on this place) is indistinguishable
        // from a missing one.
        abort_unless($this->tags->unpin($request->user(), $place, $tag), 404);

        return $this->respond($request, $place);
    }

    /** Echo back the caller's full, current tag list for the place. */
    private function respond(Request $request, Place $place, int $status = 200): JsonResponse
    {
        $tags = $this->tags->pinnedBy($request->user(), $place);

        return ApiResponse::item(UserPlaceTagResource::collection($tags), [], $status);
    }
}
