<?php

namespace App\Repositories\Contracts;

/** The places somebody took off their own map. */
interface HiddenPlaceRepository
{
    /**
     * Put them back on this person's map. One that was not hidden is a no-op.
     *
     * @param  list<int>  $placeIds
     */
    public function unhide(int $userId, array $placeIds): void;
}
