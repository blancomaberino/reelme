<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\TagIndexRequest;
use App\Http\Resources\TagResource;
use App\Models\Tag;
use App\Repositories\Contracts\TagRepository;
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

        $page = $popular
            ? KeysetPage::fetch($request->limit(), $sort,
                fn (Tag $last) => [(int) $last->places_count, $last->id],
                fn (int $take) => $tags->mostUsed($prefix, $take, $cursor === null
                    ? null
                    : [KeysetCursor::intKey($cursor[0]), KeysetCursor::intKey($cursor[1])]))
            : KeysetPage::fetch($request->limit(), $sort,
                fn (Tag $last) => [$last->slug, $last->id],
                fn (int $take) => $tags->alphabetical($prefix, $take, $cursor === null
                    ? null
                    : [(string) $cursor[0], KeysetCursor::intKey($cursor[1])]));

        return ApiResponse::page(TagResource::collection($page->items), $page);
    }
}
