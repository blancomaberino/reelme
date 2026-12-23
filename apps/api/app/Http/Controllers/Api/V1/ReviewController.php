<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PlaceStatus;
use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceSourcesRequest;
use App\Http\Requests\ReviewUpsertRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Place;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Repositories\Contracts\ReviewRepository;
use App\Support\KeysetPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Native reviews (T-059, 03 §2.6): public list per place, authenticated
 * one-review-per-user write/delete, and a report endpoint feeding the
 * Filament moderation queue. `rating.app` on the place detail aggregates the
 * same table at read time, so it is consistent under concurrent writes by
 * construction — there is no counter cache to drift.
 */
class ReviewController extends Controller
{
    public function __construct(private readonly ReviewRepository $reviews) {}

    public function index(PlaceSourcesRequest $request, Place $place): JsonResponse
    {
        $this->assertVisible($place);

        $page = KeysetPage::newestIds(
            $request->validated('cursor'),
            $request->limit(),
            'reviews',
            fn (int $take, ?int $beforeId) => $this->reviews->newestOf($place, $take, $beforeId),
        );

        return ApiResponse::page(ReviewResource::collection($page->items), $page);
    }

    /** POST — create; 409 when the caller already reviewed this place. */
    public function store(ReviewUpsertRequest $request, Place $place): JsonResponse
    {
        $this->assertVisible($place);

        $review = $this->reviews->createOnce($place, $request->user(), ...$this->content($request));

        if (! $review->wasRecentlyCreated) {
            abort(409, 'You have already reviewed this place — use PUT to update it.');
        }

        return $this->reviewResponse($request, $place, $review, 201);
    }

    /**
     * PUT — idempotent upsert of the caller's single review.
     *
     * Deliberate shadowban semantics: if the caller's review was hidden by
     * moderation, the upsert still succeeds and the row stays hidden
     * ({@see ReviewRepository::write}) — the author gets no signal that they were
     * moderated, and remediated content is unhidden manually in Filament.
     */
    public function upsert(ReviewUpsertRequest $request, Place $place): JsonResponse
    {
        $this->assertVisible($place);

        $review = $this->reviews->write($place, $request->user(), ...$this->content($request));

        return $this->reviewResponse($request, $place, $review, 200);
    }

    public function destroy(Request $request, Place $place): JsonResponse
    {
        $this->assertVisible($place);

        abort_unless($this->reviews->deleteOf($place, $request->user()), 404, 'You have no review for this place.');

        return ApiResponse::noContent($this->ratingMeta($place));
    }

    /** Report someone's review — once per user, idempotent on repeat. */
    public function report(Request $request, Review $review): JsonResponse
    {
        abort_if($review->is_hidden, 404);
        // Same visibility rule as every other review route: reviews of
        // merged/tombstoned places are not a public surface.
        $place = $review->place;
        abort_if($place === null, 404);
        $this->assertVisible($place);

        $validated = $request->validate([
            'reason' => ['required', Rule::in(ReviewReport::REASONS)],
        ]);

        // Reporting your own review makes no sense — treat as a no-op success.
        if ($review->user_id !== $request->user()->id) {
            $this->reviews->report($review, $request->user(), $validated['reason']);
        }

        return ApiResponse::item(['reported' => true]);
    }

    /** @return array{rating: int, body: string|null} */
    private function content(ReviewUpsertRequest $request): array
    {
        return ['rating' => (int) $request->validated('rating'), 'body' => $request->validated('body')];
    }

    private function reviewResponse(Request $request, Place $place, Review $review, int $status): JsonResponse
    {
        $review->setRelation('user', $request->user());

        return ApiResponse::item(new ReviewResource($review), $this->ratingMeta($place), $status);
    }

    /** @return array{rating: array{app: array{value: float|null, count: int}}} */
    private function ratingMeta(Place $place): array
    {
        return ['rating' => ['app' => $this->reviews->rating($place)]];
    }

    private function assertVisible(Place $place): void
    {
        abort_unless(
            $place->merged_into_place_id === null
            && in_array($place->status, [PlaceStatus::Pending, PlaceStatus::Active], true),
            404,
        );
    }
}
