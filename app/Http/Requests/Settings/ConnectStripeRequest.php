<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConnectStripeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->canManageGym();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'environment' => ['nullable', 'string', Rule::in(['sandbox', 'live'])],
        ];
    }
}

