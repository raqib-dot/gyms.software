<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckInPinRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Kiosk endpoint - no auth required
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'gym_id' => ['required', 'integer', 'exists:gyms,id'],
            'pin' => ['required', 'string', 'size:5', 'regex:/^[0-9]{5}$/'],
        ];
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
            'pin.required' => 'Please enter your PIN.',
            'pin.size' => 'PIN must be exactly 5 digits.',
            'pin.regex' => 'PIN must contain only numbers.',
        ];
    }
}