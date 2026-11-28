<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Rules\ValidFingerprintTemplate;

class CheckInFingerprintRequest extends FormRequest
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
            'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate()],
            'scanner_id' => ['nullable', 'string', 'max:100'],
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
            'fingerprint_data.required' => 'Please place your finger on the scanner.',
            'fingerprint_data.min' => 'Invalid fingerprint data. Please try again.',
        ];
    }
}