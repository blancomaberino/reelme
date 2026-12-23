<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Opening or accepting a group invite. The token travels in the BODY: it is a
 * working credential, and a URL is what access logs and Sentry keep.
 */
class GroupInviteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['token' => ['required', 'string', 'max:64']];
    }
}
