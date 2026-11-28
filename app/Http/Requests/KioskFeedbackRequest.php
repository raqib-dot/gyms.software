<?php

namespace App\Http\Requests;

use App\Models\Gym;
use Illuminate\Foundation\Http\FormRequest;

class KioskFeedbackRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Kiosk endpoint - no auth required
    }

    protected function prepareForValidation(): void
    {
        // Backwards-compat: some clients pass gym_id in the body, others rely on the route param.
        if ($this->has('gym_id')) {
            return;
        }

        $routeGym = $this->route('gym');
        if ($routeGym instanceof Gym) {
            $this->merge(['gym_id' => $routeGym->id]);
            return;
        }

        if (is_numeric($routeGym)) {
            $this->merge(['gym_id' => (int) $routeGym]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $rules = [
            'rating' => ['required', 'integer', 'between:1,5'],
            'category' => ['required', 'string', 'in:facilities,cleanliness,staff,equipment,classes,general'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'anonymous' => ['nullable', 'boolean'],
            'member_id' => ['nullable', 'integer', 'exists:users,id'],
        ];

        // Legacy endpoint /api/feedback/kiosk/{gym} provides a gym route param (or gym_id in body).
        // We intentionally do NOT validate existence here so invalid gyms return a 404 via Gym::findOrFail.
        if ($this->route('gym') !== null || $this->has('gym_id')) {
            $rules = array_merge(['gym_id' => ['required', 'integer']], $rules);
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'gym_id.required' => 'Gym ID is required.',
            'gym_id.exists' => 'Invalid gym.',
            'rating.required' => 'Please select a rating.',
            'rating.between' => 'Rating must be between 1 and 5.',
            'category.required' => 'Please select a feedback category.',
            'category.in' => 'Invalid feedback category.',
            'comment.max' => 'Comment must not exceed 1000 characters.',
        ];
    }
}