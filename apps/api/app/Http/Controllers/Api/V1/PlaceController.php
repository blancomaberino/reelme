<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PlaceStatus;
use App\Http\ApiResponse;
use App\Http\Controllers\Api\V1\Concerns\PaginatesPlaces;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceIndexRequest;
use App\Http\Requests\PlaceShowRequest;
use App\Http\Requests\PlaceSourcesRequest;
use App\Http\Resources\PlaceResource;
use App\Http\Resources\PlaceSourceResource;
use App\Models\Place;
use App\Models\PlaceSource;
use App\Repositories\Contracts\CardDiscountRepository;
use App\Repositories\Contracts\PlaceRepository;
use App\Repositories\Contracts\UserPlaceTagRepository;
use App\Services\Moderation\BlockUsers;
use App\Support\KeysetCursor;
use App\Support\KeysetPage;
use App\Support\Places\PlaceOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Public places surface (T-030, 03 §2.6): browse index with filters, place
 * detail (`?include=sources,offers`), and the attribution sources list.
 *
 * Visibility matches the map (T-029's documented deviation from "active
 * only"): `pending` places are on the map from their first auto-publish, so
 * they are browsable here too — `status` is exposed for client styling.
 * Merged places redirect (single hop) to their survivor on show and never
 * appear in the index.
 */
class PlaceController extends Controller
{
    use PaginatesPlaces;

    /** Cap the embedded/aggregated sources so a very popular place stays bounded. */
    private const SOURCE_CAP = 24;

    /** Embedded native reviews on ?include=reviews; page the rest via /reviews. */
    private const REVIEW_CAP = 10;

    /** Embedded live offers on ?include=offers; page the rest via /offers (T-042). */
    private const OFFER_CAP = 10;

    public function index(PlaceIndexRequest $request, PlaceRepository $places): JsonResponse
    {
        $filters = $request->filters(now());
        $nearby = $request->nearby();

        return $this->placesPage(
            PlaceOrder::by($request->sort(), $nearby),
            '',
            $request->validated('cursor'),
            $request->limit(),
            fn (PlaceOrder $order, int $take) => $places->browse($filters, $nearby, $order, $take),
        );
    }

    /**
     * Distinct card/bank/wallet discount labels across visible places (T-079) —
     * the facet source for the map's "filter by card" chips, ordered by how many
     * places offer each. `card` is the same display label {@see Place::discountCard()}
     * computes (resolved issuer → scheme → @handle), so a returned value feeds
     * straight back into `?card=`.
     */
    public function paymentCards(CardDiscountRepository $discounts): JsonResponse
    {
        // The facet unnests every snapshot that mentions a discount — cache it: the
        // set only shifts as extractions publish and imported discounts change, and
        // clients poll it on a 10-min staleTime. A short TTL keeps it fresh enough.
        $data = Cache::remember('places:payment-cards', now()->addMinutes(5), function () use ($discounts) {
            return $discounts->cardFacet(40);
        });

        return ApiResponse::collection($data);
    }

    public function show(
        PlaceShowRequest $request,
        Place $place,
        CardDiscountRepository $discounts,
        UserPlaceTagRepository $privateTags,
    ): JsonResponse {
        $meta = [];

        // A merged place is a tombstone: follow the (single-hop, per 02 §3.8)
        // pointer and answer with the survivor, flagged so clients can update
        // their canonical reference.
        if ($place->merged_into_place_id !== null || $place->status === PlaceStatus::Merged) {
            $terminal = Place::query()->find($place->merged_into_place_id);
            if ($terminal === null || $terminal->merged_into_place_id !== null || $terminal->status === PlaceStatus::Merged) {
                Log::warning('places.merged_chain_not_single_hop', ['place_id' => $place->id]);
                abort(404);
            }
            $meta['redirected_from'] = $place->slug;
            $place = $terminal;
        }

        abort_unless(in_array($place->status, [PlaceStatus::Pending, PlaceStatus::Active], true), 404);

        $includes = $request->includes();
        $withSources = in_array('sources', $includes, true);

        // Sources are always loaded for tag aggregation; their relations only
        // matter to the ?include=sources embed. Reviews reduce to aggregates —
        // never load the rows (unbounded as T-059 reviews accumulate).
        // Blocked accounts drop out of the EMBED too, not just the paginated
        // /sources list (T-054). They are the same attribution rendered on the
        // same screen; filtering one and not the other means the name reappears
        // the moment the client asks for `?include=sources`.
        $invisible = app(BlockUsers::class)->invisibleTo($request->user('sanctum')?->id);

        $place->load([
            // `dishes` is always loaded, not only for the embed: the tag
            // aggregation reads it for every request (T-157).
            'sources' => fn ($q) => $q
                ->with('dishes')
                ->when($withSources, fn ($qq) => $qq->with(self::attribution()))
                ->when($invisible !== [], fn ($qq) => $qq
                    ->whereHas('share', fn ($sq) => $sq->whereNotIn('shares.user_id', $invisible)))
                ->orderByDesc('is_primary')->orderBy('id')->limit(self::SOURCE_CAP),
            // Cached external review summaries (T-082) — read by the Trustpilot
            // ReviewSource driver; eager-loaded so `review_sources[]` costs no N+1.
            'externalReviews',
        ]);
        $discounts->loadCurrentFor($place);
        // Hidden (moderated) reviews never count toward the public aggregate.
        $place->loadCount(['reviews' => fn ($q) => $q->visible()])
            ->loadAvg(['reviews' => fn ($q) => $q->visible()], 'rating');

        // Live offers only (T-042): `active()` evaluates the validity window, so
        // an offer whose `ends_at` passed overnight drops out even though its
        // status column still says `active`.
        if (in_array('offers', $includes, true)) {
            $place->load([
                'offers' => fn ($q) => $q->active()->orderByDesc('id')->limit(self::OFFER_CAP),
            ]);
        }

        if (in_array('reviews', $includes, true)) {
            $place->load([
                'reviews' => fn ($q) => $q->visible()->with('user')
                    ->orderByDesc('id')->limit(self::REVIEW_CAP),
            ]);
        }

        // Private per-user tags (T-064): attach the caller's own labels for the
        // owner-only `my_tags` field. Guests get null → the key is omitted, so
        // one user's annotations can never leak to another. Optional auth is
        // resolved via the sanctum guard (the route itself is public).
        $viewer = $request->user('sanctum');
        $myTags = $viewer !== null ? $privateTags->pinnedBy($viewer, $place) : null;

        return ApiResponse::item((new PlaceResource($place))->withIncludes($includes)->withMyTags($myTags), $meta);
    }

    public function sources(PlaceSourcesRequest $request, Place $place): JsonResponse
    {
        // Unlike show(), a merged tombstone 404s here rather than redirecting:
        // clients must refresh the canonical place from show() (which carries
        // meta.redirected_from) before paging its sub-resources.
        abort_unless(
            $place->merged_into_place_id === null
            && in_array($place->status, [PlaceStatus::Pending, PlaceStatus::Active], true),
            404,
        );

        $limit = $request->limit();
        $cursor = KeysetCursor::decode($request->validated('cursor'), 'sources', 1);

        $query = $place->sources()
            ->with([...self::attribution(), 'dishes'])
            ->orderBy('id');

        // A blocked account's contribution drops out of the attribution list
        // (T-054). The PLACE stays — it is community data with many sources,
        // and removing a restaurant from the map because one blocked account
        // also shared it would punish the blocker. But their name appearing
        // under it is exactly what blocking is supposed to stop. Mirrored in
        // show()'s embed above, which renders the same attribution.
        $invisible = app(BlockUsers::class)->invisibleTo($request->user('sanctum')?->id);
        if ($invisible !== []) {
            $query->whereHas('share', fn ($q) => $q->whereNotIn('shares.user_id', $invisible));
        }

        if ($cursor !== null) {
            $query->where('id', '>', KeysetCursor::intKey($cursor[0]));
        }

        $page = KeysetPage::query($query, $limit, 'sources', fn (PlaceSource $last) => [$last->id]);

        return ApiResponse::page(PlaceSourceResource::collection($page->items), $page);
    }

    /**
     * What {@see PlaceSourceResource} shows of the video and who shared it.
     *
     * @return array<int|string, string|callable>
     */
    private static function attribution(): array
    {
        return [
            'sourcePost' => fn ($q) => $q->forCard(),
            'sourcePost.influencer',
            'sourcePost.mediaAssets' => fn ($q) => $q->thumbnails(),
            'share.user',
        ];
    }
}
