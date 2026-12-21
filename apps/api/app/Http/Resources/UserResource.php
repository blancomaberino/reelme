<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\AI\CuratedModels;
use App\Support\Countries;
use App\Support\RequestLocale;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            // IDs are string-typed in JSON (03-api-design §1). ULID prefixing
            // (usr_…) can land with the contracts work (T-005); cast now so the
            // mobile client types don't churn.
            'id' => (string) $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'avatar_path' => $this->avatar_path,
            'bio' => $this->bio,
            'birthdate' => $this->birthdate?->toDateString(),
            // Age is derived so it never goes stale in storage.
            'age' => $this->birthdate?->age,
            'favorite_topics' => $this->favorite_topics ?? [],
            'favorite_foods' => $this->favorite_foods ?? [],
            'is_influencer' => $this->is_influencer,
            'is_restaurant_owner' => $this->is_restaurant_owner,
            'is_admin' => $this->is_admin,
            'is_public' => $this->is_public,
            // Store the code, serve the name (T-110 decision 2): clients round-trip
            // `country_code` and display `country_name`, which follows the request
            // locale — so no build ships a country dataset of its own.
            'country_code' => $this->country_code,
            'country_name' => Countries::name($this->country_code, RequestLocale::resolve($request)),
            // A pin to a model of a remote driver that is no longer active is
            // routed as `auto` (ModelRouter) — so it is served as auto (null)
            // too, or the picker shows no option selected at all.
            'preferred_analysis_model' => app(CuratedModels::class)->isRetired((string) $this->preferred_analysis_model)
                ? null
                : $this->preferred_analysis_model,
            'stripe_connect_onboarded' => $this->stripe_connect_onboarded_at !== null,
            'email_verified_at' => $this->email_verified_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
