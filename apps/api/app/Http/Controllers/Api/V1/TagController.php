<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\TagIndexRequest;
use App\Http\Resources\TagResource;
use App\Models\Tag;
use App\Repositories\Contracts\TagRepository;
use App\Support\AfterSlug;
use App\Support\BelowCount;
use App\Support\KeysetCursor;
use App\Support\KeysetPage;
use Illuminate\Http\JsonResponse;

/**
 * Public tags index (T-031, 03 §2.11): `?q=` prefix search on slug/name,
 * `?popular=1` orders by place-usage count. Keyset-cursor paginated like the
 * places index.
 */
class TagController extends Controller
{
    public function index(TagIndexRequest $request, TagRepository $tags): JsonResponse
    {
        $prefix = trim((string) $request->validated('q'));
        $popular = $request->popular();
        $sort = $popular ? 'tags-popular' : 'tags-alpha';
        $cursor = KeysetCursor::decode($request->validated('cursor'), $sort, 2);

        $rows = $popular
            ? fn (int $take) => $tags->mostUsed($prefix, $take, BelowCount::fromKeys($cursor))
            : fn (int $take) => $tags->alphabetical($prefix, $take, AfterSlug::fromKeys($cursor));

        $page = KeysetPage::fetch(
            $request->limit(),
            $sort,
            fn (Tag $last) => [$popular ? (int) $last->places_count : $last->slug, $last->id],
            $rows,
        );

        return ApiResponse::page(TagResource::collection($page->items), $page);
    }
}
