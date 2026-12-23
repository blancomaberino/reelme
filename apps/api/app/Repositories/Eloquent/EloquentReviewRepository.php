<?php

namespace App\Repositories\Eloquent;

use App\Models\Place;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\User;
use App\Repositories\Contracts\ReviewRepository;
use Illuminate\Support\Collection;

final class EloquentReviewRepository implements ReviewRepository
{
    public function newestOf(Place $place, int $take, ?int $beforeId = null): Collection
    {
        return $place->reviews()
            ->visible()
            ->with('user')
            ->when($beforeId !== null, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit($take)
            ->get();
    }

    public function createOnce(Place $place, User $author, int $rating, ?string $body): Review
    {
        return Review::query()->firstOrCreate(
            ['place_id' => $place->id, 'user_id' => $author->id],
            ['rating' => $rating, 'body' => $body],
        );
    }

    public function write(Place $place, User $author, int $rating, ?string $body): Review
    {
        return Review::query()->updateOrCreate(
            ['place_id' => $place->id, 'user_id' => $author->id],
            ['rating' => $rating, 'body' => $body],
        );
    }

    public function deleteOf(Place $place, User $author): bool
    {
        return $place->reviews()->where('user_id', $author->id)->delete() > 0;
    }

    public function rating(Place $place): array
    {
        $row = $place->reviews()
            ->visible()
            ->toBase()
            ->selectRaw('count(*) AS c, avg(rating) AS a')
            ->first();
        $count = (int) ($row->c ?? 0);

        return ['value' => $count > 0 ? round((float) $row->a, 1) : null, 'count' => $count];
    }

    public function report(Review $review, User $reporter, string $reason): void
    {
        ReviewReport::query()->firstOrCreate(
            ['review_id' => $review->id, 'user_id' => $reporter->id],
            ['reason' => $reason],
        );
    }
}
