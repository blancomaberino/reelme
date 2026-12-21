<?php

namespace App\Repositories\Contracts;

use App\Models\User;

/** The cards, banks and wallets each person says they use. */
interface PaymentCardRepository
{
    /** What the `cards` filter takes at most. */
    public const int MAX = 50;

    /**
     * Take some off and add others, one entry per card whatever its case. Doing it
     * twice changes nothing. Those past the limit are not added: the answer is what
     * was kept.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return list<string>
     */
    public function change(User $user, array $add, array $remove): array;
}
