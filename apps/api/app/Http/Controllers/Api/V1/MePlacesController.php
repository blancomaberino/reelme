<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ClaimStatus;
use App\Http\ApiResponse;
use App\Http\Controllers\Api\V1\Concerns\PaginatesPlaces;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceListingRequest;
use App\Http\Resources\PlaceSummaryResource;
use App\Http\Resources\TagResource;
use App\Models\HiddenPlace;
use App\Models\Place;
use App\Models\PlaceListItem;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\User;
use App\Repositories\Contracts\PlaceRepository;
use App\Repositories\Contracts\TagRepository;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The personal "my places" list (T-071, ADR-071) — `GET /me/places`. The
 * filterable list view (country, type, tags) of the same personal collection
 * the home map shows: places I shared (not soft-hidden) ∪ places I saved. This
 * replaces the removed global chronological feed as the app's browse surface.
 */
class MePlacesController extends Controller
{
    use PaginatesPlaces;

    public function __construct(private readonly PlaceRepository $places) {}

    public function index(PlaceListingRequest $request): JsonResponse
    {
        $user = $request->user();

        return $this->placeListResponse(
            $request,
            fn (PlaceFilters $filters, PlaceOrder $order, int $take) => $this->places->collectionOf($user, $filters, $order, $take),
        );
    }

    /**
     * The discovery-tag facet of my places (ADR-084) — `GET /me/places/tags`.
     * The tags actually attached to my places (same `mine` scope as the list),
     * each with how many of my places carry it, most-used first. Powers the tag
     * filter autocomplete: a bounded, complete candidate set (unlike the global
     * popular catalog), so filtering can't offer a tag that matches zero of my
     * places. Grouped by slug — the filter matches on slug, so a term that
     * exists under two kinds (e.g. "pizza" as cuisine and dish) is one entry.
     */
    public function tags(Request $request, TagRepository $tags): JsonResponse
    {
        return ApiResponse::collection(TagResource::collection($tags->inCollectionOf($request->user())));
    }

    /**
     * The country + type facets of my places — `GET /me/places/facets` (T-088).
     * Distinct, non-null `country_code` and `cuisine_primary` over the SAME `mine`
     * scope the list view applies, computed across the FULL collection (not a
     * single loaded page), so the filter chips never omit a country/category the
     * user demonstrably has. Mirrors {@see tags()}: facet and results can't disagree.
     */
    public function facets(Request $request): JsonResponse
    {
        return ApiResponse::item($this->places->facetsOf($request->user()));
    }

    /**
     * The venues I OPERATE — places I hold a verified claim on (T-041/T-042).
     *
     * A different sense of "mine" from every other route on this controller,
     * which mean "places I shared or saved". Kept separate rather than folded in
     * as a filter for exactly that reason: an operator is usually not a diner at
     * their own restaurant, and conflating the two would put their workplace in
     * their personal collection.
     *
     * Unpaginated: an operator has a handful of venues, and the offer-management
     * screen needs all of them at once to name the place each offer belongs to.
     */
    public function venues(Request $request): JsonResponse
    {
        $places = Place::query()
            ->publiclyVisible()
            ->whereIn('id', DB::table('place_claims')
                ->select('place_id')
                ->where('user_id', $request->user()->id)
                ->where('status', ClaimStatus::Verified->value))
            ->selectSummary()
            ->orderBy('name')
            ->get();

        return ApiResponse::collection(PlaceSummaryResource::collection($places));
    }

    /**
     * Remove a place from my collection (T-071/T-073). `mode=hide` (default) is a
     * reversible per-place soft-hide of the pin — it stays in any lists it's in,
     * and only the aggregate map/"my places" hide it; re-sharing or re-saving
     * un-hides it. `mode=full` is permanent — it deletes my contribution (my
     * place_sources, and any of my shares thereby emptied) and un-saves it from
     * all my lists, so the place is fully out of my collection (re-share to get
     * it back). Removing from ONE list is a separate action (DELETE /me/lists/…).
     */
    public function destroy(Request $request, Place $place): Response
    {
        $user = $request->user();
        $mode = (string) ($request->validate([
            'mode' => ['nullable', Rule::in(['hide', 'full'])],
        ])['mode'] ?? 'hide');

        if ($mode === 'full') {
            $this->fullyRemove($user, $place);
        } else {
            HiddenPlace::firstOrCreate(['user_id' => $user->id, 'place_id' => $place->id]);
        }

        return response()->noContent();
    }

    /**
     * Permanently drop the caller's connection to a place: delete their
     * place_sources to it (per-place, so a multi-place post's siblings stay),
     * delete any of their shares left with no places, un-save from all their
     * lists (not from groups, which are other people's too), and clear any hide. Then recompute the (canonical) place's counters.
     */
    private function fullyRemove(User $user, Place $place): void
    {
        DB::transaction(function () use ($user, $place): void {
            $mySources = PlaceSource::query()
                ->where('place_id', $place->id)
                ->whereHas('share', fn ($q) => $q->where('user_id', $user->id))
                ->get();
            $shareIds = $mySources->pluck('share_id')->unique();

            // published_place_source_id is nullOnDelete, so this can't dangle it.
            PlaceSource::query()->whereIn('id', $mySources->pluck('id'))->delete();

            // A share left with no places (e.g. a single-place share) is fully gone.
            Share::query()->whereIn('id', $shareIds)->where('user_id', $user->id)
                ->whereDoesntHave('placeSources')->delete();

            // A surviving multi-place share whose PRIMARY was the removed pin now
            // has a null primary (nullOnDelete) — an invalid "published, no primary"
            // state that drops the whole share (and its live siblings) from the
            // feed/profile. Re-point it to a surviving published source.
            Share::query()->whereIn('id', $shareIds)->where('user_id', $user->id)
                ->whereNull('published_place_source_id')
                ->with(['placeSources' => fn ($q) => $q->whereNotNull('published_at')->orderByDesc('is_primary')->orderBy('id')])
                ->get()
                ->each(function (Share $share): void {
                    $primary = $share->placeSources->first();
                    if ($primary !== null) {
                        $primary->is_primary = true;
                        $primary->save();
                        $share->published_place_source_id = $primary->id;
                        $share->save();
                    }
                });

            PlaceListItem::query()->where('place_id', $place->id)
                ->whereHas('list', fn ($q) => $q->where('user_id', $user->id)->where('is_group', false))->delete();

            HiddenPlace::where('user_id', $user->id)->where('place_id', $place->id)->delete();
        });

        // Recompute the canonical place's counters from its remaining published
        // sources (other users may keep it) — shares_count AND the rolling avg
        // confidence, so a deleted source no longer skews it. If I was the last
        // source and no one saved it, the place is now an orphaned ghost pin →
        // tombstone it so it leaves the public map/search (T-073).
        if (($fresh = $place->fresh()) !== null) {
            $fresh->shares_count = $fresh->sources()->whereNotNull('published_at')->count();
            $fresh->avg_extraction_confidence = $this->avgConfidence($fresh->id);
            // Persist the counters; when the place is now orphaned this tombstones
            // it in the SAME write (its save carries the dirty counters), so the
            // orphan path is one UPDATE + one search sync, not two.
            if (! $fresh->tombstoneIfOrphaned()) {
                $fresh->save();
            }
        }
    }

    /** Rolling average of non-null model confidences across a place's sources. */
    private function avgConfidence(int $placeId): ?float
    {
        $avg = DB::table('place_sources')
            ->join('analysis_runs', 'analysis_runs.id', '=', 'place_sources.analysis_run_id')
            ->where('place_sources.place_id', $placeId)
            ->whereNotNull('analysis_runs.overall_confidence')
            ->avg('analysis_runs.overall_confidence');

        return $avg !== null ? (float) $avg : null;
    }
}
