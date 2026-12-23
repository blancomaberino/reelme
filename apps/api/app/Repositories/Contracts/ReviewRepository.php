<?php

namespace App\Repositories\Contracts;

use App\Models\Place;
use App\Models\Review;
use App\Models\User;
use Illuminate\Support\Collection;

/** Reviews written in the app. One hidden by moderation is never listed or counted. */
interface ReviewRepository
{
    /**
     * A place's reviews with their authors, newest first.
     *
     * @return Collection<int, Review>
     */
    public function newestOf(Place $place, int $take, ?int $beforeId = null): Collection;

    /**
     * Someone's first review of a place. If there is one already it comes back
     * untouched, with `wasRecentlyCreated` false.
     */
    public function createOnce(Place $place, User $author, int $rating, ?string $body): Review;

    /** Someone's only review of a place, new or rewritten. A hidden one stays hidden. */
    public function write(Place $place, User $author, int $rating, ?string $body): Review;

    /** False when they had none. */
    public function deleteOf(Place $place, User $author): bool;

    /**
     * Read from the reviews each time, never from a counter.
     *
     * @return array{value: float|null, count: int}
     */
    public function rating(Place $place): array;

    /** Once per person: a repeat changes nothing. */
    public function report(Review $review, User $reporter, string $reason): void;
}
