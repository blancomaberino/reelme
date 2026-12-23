<?php

namespace App\Http\Requests;

use App\Models\PlaceList;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create/update a place list (T-062). `name` required on create, optional on a
 * partial update; `is_public` optional. `is_group` is decided at creation: turning
 * a personal list into a group later would hand its notes to whoever joins.
 */
class PlaceListRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $list = $this->route('list');

        // Ahead of validation, so an invalid body cannot tell somebody else's list
        // (422) from a missing one (404).
        abort_if($user !== null && $list instanceof PlaceList && ! $list->isOwnedBy($user), 404);

        return $user !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:1', 'max:120'],
            'is_public' => ['sometimes', 'boolean'],
            'is_group' => $this->isMethod('post') ? ['sometimes', 'boolean'] : ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $list = $this->route('list');
            $isGroup = $list instanceof PlaceList ? $list->is_group : $this->boolean('is_group');

            if ($isGroup && $this->boolean('is_public')) {
                $validator->errors()->add('is_public', 'A group is private to its members.');
            }
        });
    }
}
