<?php

namespace App\Http\Requests;

use App\Repositories\Contracts\PaymentCardRepository;
use Illuminate\Foundation\Http\FormRequest;

/** Which cards to add to the caller's and which to take off. Both empty only asks for the list. */
class ChangeMyCardsRequest extends FormRequest
{
    /**
     * The limits are those of the `cards` filter, so every saved list can be filtered by.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'add' => ['present', 'array', 'list', 'max:'.PaymentCardRepository::MAX],
            'add.*' => ['required', 'string', 'max:64'],
            'remove' => ['present', 'array', 'list', 'max:'.PaymentCardRepository::MAX],
            'remove.*' => ['required', 'string', 'max:64'],
        ];
    }
}
