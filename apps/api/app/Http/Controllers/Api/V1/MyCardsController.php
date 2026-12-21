<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeMyCardsRequest;
use App\Models\User;
use App\Repositories\Contracts\PaymentCardRepository;
use Illuminate\Http\JsonResponse;

/**
 * PATCH /me/cards: the cards the caller uses. It takes what changed rather than the
 * whole list, so two phones saving at once keep each other's.
 *
 * Apart from `/me` on purpose: the app keeps that answer on the phone unencrypted,
 * and which banks somebody uses must not be in it.
 */
class MyCardsController extends Controller
{
    public function __invoke(ChangeMyCardsRequest $request, PaymentCardRepository $cards): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{add: list<string>, remove: list<string>} $changes */
        $changes = $request->validated();

        return ApiResponse::item(['cards' => $cards->change($user, $changes['add'], $changes['remove'])]);
    }
}
