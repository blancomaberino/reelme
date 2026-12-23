<?php

namespace App\Repositories\Eloquent;

use App\Enums\ShareStatus;
use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Place;
use App\Models\User;
use App\Repositories\Contracts\PlaceRepository;
use App\Support\Places\Nearby;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use App\Support\Places\PlaceScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentPlaceRepository implements PlaceRepository
{
    public function browse(PlaceFilters $filters, ?Nearby $nearby, PlaceOrder $order, int $take): Collection
    {
        $query = Place::query()->within(PlaceScope::everybody())->selectSummary();

        if ($nearby !== null) {
            $query->withDistanceFrom($nearby->point)->withinRadiusOf($nearby->point, $nearby->metres);
        }

        return $query->matching($filters)->inOrder($order)->limit($take)->get();
    }

    public function listed(PlaceScope $scope, PlaceFilters $filters, PlaceOrder $order, int $take): Collection
    {
        return $this->cards($scope, $filters, $order, $take)->get();
    }

    public function collectionOf(User $user, PlaceFilters $filters, PlaceOrder $order, int $take): Collection
    {
        return $this->cards(PlaceScope::mine($user), $filters, $order, $take)
            // A place they hid is not in the scope, so nothing is checked per share here.
            ->selectRaw(
                '(select ps.share_id from place_sources ps '
                .'join shares s on s.id = ps.share_id '
                .'where ps.place_id = places.id and s.user_id = ? and s.status = ? '
                .'order by s.id desc limit 1) as mine_share_id',
                [$user->id, ShareStatus::Published->value],
            )
            ->selectRaw(
                'exists (select 1 from place_list_items pli '
                .'join place_lists pl on pl.id = pli.place_list_id '
                .'where pli.place_id = places.id and pl.user_id = ? and not pl.is_group) as mine_saved',
                [$user->id],
            )
            ->get();
    }

    public function countUpTo(int $limit, PlaceScope $scope): int
    {
        // Counted through a capped subquery, so the database stops there too.
        return DB::query()
            ->fromSub(Place::query()->within($scope)->select('places.id')->limit($limit), 'capped')
            ->count();
    }

    public function facetsOf(User $user): array
    {
        $distinct = fn (string $column): array => Place::query()
            ->within(PlaceScope::mine($user))
            ->whereNotNull("places.{$column}")
            ->distinct()
            ->orderBy("places.{$column}")
            ->pluck("places.{$column}")
            ->all();

        return ['countries' => $distinct('country_code'), 'types' => $distinct('cuisine_primary')];
    }

    private function cards(PlaceScope $scope, PlaceFilters $filters, PlaceOrder $order, int $take): PlaceQueryBuilder
    {
        return Place::query()
            ->within($scope)
            ->selectSummary()
            ->withPoster()
            // Always, not only when filtering by it, so the card can show it.
            ->withActiveOfferFlag()
            ->matching($filters)
            ->inOrder($order)
            ->limit($take);
    }
}
