<?php

namespace App\Repositories\Contracts;

use App\Models\PlaceEditSuggestion;
use App\Models\User;
use Illuminate\Support\Collection;

interface PlaceEditSuggestionRepository
{
    /**
     * Suggestions awaiting a decision at the places this person runs, newest
     * first, each with its place's id, name and slug. Running a place means a verified claim, asked
     * every time: a revoked one stops showing them at once.
     *
     * @return Collection<int, PlaceEditSuggestion>
     */
    public function pendingAtVenuesOf(User $operator, int $limit): Collection;
}
