<?php

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\PaymentCardRepository;
use Illuminate\Support\Facades\DB;

final class EloquentPaymentCardRepository implements PaymentCardRepository
{
    public function change(User $user, array $add, array $remove): array
    {
        if ($add === [] && $remove === []) {
            return $user->payment_cards ?? [];
        }

        return DB::transaction(function () use ($user, $add, $remove): array {
            // Two phones can save at once.
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $key = static fn (string $card): string => mb_strtolower($card);
            $gone = array_map($key, $remove);
            $saved = $locked->payment_cards ?? [];

            $cards = collect($saved)
                ->reject(fn (string $card): bool => in_array($key($card), $gone, true))
                ->concat($add)
                ->uniqueStrict($key)
                ->take(self::MAX)
                ->values()
                ->all();

            if ($cards !== $saved) {
                // Not fillable: only this writes them. Quietly, because nothing else
                // about the person changed and the search index has no cards.
                $locked->forceFill(['payment_cards' => $cards])->saveQuietly();
            }

            return $cards;
        });
    }
}
