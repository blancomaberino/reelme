<?php

namespace App\Repositories\Eloquent;

use App\Enums\ClaimStatus;
use App\Models\PlaceEditSuggestion;
use App\Models\User;
use App\Repositories\Contracts\PlaceEditSuggestionRepository;
use Illuminate\Support\Collection;

final class EloquentPlaceEditSuggestionRepository implements PlaceEditSuggestionRepository
{
    public function pendingAtVenuesOf(User $operator, int $limit): Collection
    {
        return PlaceEditSuggestion::query()
            ->pending()
            ->whereIn('place_id', $operator->placeClaims()
                ->select('place_id')
                ->where('status', ClaimStatus::Verified))
            ->with('place:id,name,slug')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
