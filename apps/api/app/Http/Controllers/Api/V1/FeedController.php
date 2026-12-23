<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\FeedRequest;
use App\Http\Resources\FeedItemResource;
use App\Services\Feed\PublishedShareFeed;
use Illuminate\Http\JsonResponse;

/**
 * Discovery feed (T-034, 03 §2.8): reverse-chronological published shares.
 * `scope=global` is public; `scope=following` needs an account. The pages come
 * from {@see PublishedShareFeed} (shared with the T-036
 * profile share lists).
 *
 * Place visibility matches every other public surface (pending + active,
 * never merged) — the spec's "active only" has the same documented
 * deviation as the map (T-029): a first auto-publish stays pending.
 */
class FeedController extends Controller
{
    public function index(FeedRequest $request, PublishedShareFeed $feed): JsonResponse
    {
        $scope = $request->scope();
        $me = $request->user('sanctum');
        $cursor = $request->validated('cursor');

        if ($scope === 'following') {
            abort_unless($me !== null, 401);

            $page = $feed->following($me, $cursor, $request->limit());
        } else {
            $page = $feed->everyone($me, $cursor, $request->limit());
        }

        return ApiResponse::page(
            FeedItemResource::collection($page->items),
            $page,
            ['scope' => $scope],
        );
    }
}
