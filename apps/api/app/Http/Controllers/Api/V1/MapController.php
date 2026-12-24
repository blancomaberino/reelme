<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MapPlacesRequest;
use App\Repositories\Contracts\PlaceListRepository;
use App\Services\Map\MapViewport;
use App\Support\Places\PlaceScope;
use Illuminate\Http\JsonResponse;

/**
 * Map read path (T-029, 03 §3.3): `GET /map/places` returns server-clustered
 * pins for a viewport bbox. The pin/cluster engine lives in
 * {@see MapViewport} (shared with the T-036 profile/influencer maps).
 *
 * Deviation from the M2 spec's "active only": a first auto-published source
 * leaves the place `pending` (unverified but, per 02 §3.8 / T-023, on the map
 * immediately). We include `pending` + `active` and expose `status` so the
 * client can style unverified pins; `merged`/tombstoned never appear.
 */
class MapController extends Controller
{
    public function __construct(private readonly PlaceListRepository $lists) {}

    public function places(MapPlacesRequest $request, MapViewport $viewport): JsonResponse
    {
        $user = $request->user('sanctum');
        $filter = (string) ($request->validated('filter') ?? 'all');
        $listId = $request->integer('list');

        // `following`/`mine` and the list filter are user-scoped — require auth.
        if ((in_array($filter, ['following', 'mine'], true) || $listId > 0) && $user === null) {
            abort(401, 'Authentication is required for this filter.');
        }

        // $user is there for the two that need it: guarded by the 401 above.
        $scope = match ($filter) {
            'following' => PlaceScope::followedBy($user),
            'mine' => PlaceScope::mine($user),
            default => PlaceScope::everybody(),
        };

        // A list the caller can open, a group included, keeps only its places.
        if ($listId > 0) {
            $list = $this->lists->findOpenTo($listId, $user);
            abort_if($list === null, 404);
            $scope = $scope->inList($list);
        }

        return $viewport->respond($request, $scope);
    }
}
