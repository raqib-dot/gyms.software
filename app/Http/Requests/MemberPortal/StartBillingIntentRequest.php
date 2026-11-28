<?php

namespace App\Http\Requests\MemberPortal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartBillingIntentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->role === 'member';
    }

    public function rules(): array
    {
        $gymId = (int) ($this->user()?->gym_id ?? 0);

        return [
            'plan_id' => [
                'nullable',
                'integer',
                Rule::exists('membership_plans', 'id')->where(fn ($query) => $query
                    ->where('gym_id', $gymId)
                    ->where('is_active', true)
                    ->where('is_visible', true)
                    ->whereNull('deleted_at')),
            ],
        ];
    }
}
