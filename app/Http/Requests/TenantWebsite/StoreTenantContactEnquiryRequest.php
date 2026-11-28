<?php

namespace App\Http\Requests\TenantWebsite;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreTenantContactEnquiryRequest extends FormRequest
{
    /**
     * Fields that arrived as bytes that are not UTF-8.
     *
     * @var list<string>
     */
    private array $invalidEncodingFields = [];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A client that posts Latin-1 bytes would otherwise get as far as the
        // insert, where MySQL refuses them: the visitor sees a server error
        // and the enquiry is lost. Clean the value so the refilled form carries
        // no broken bytes, and remember the field so it is asked for again.
        foreach (['full_name', 'email', 'phone', 'subject', 'message'] as $field) {
            $value = $this->input($field);

            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $this->invalidEncodingFields[] = $field;
                $this->merge([$field => mb_scrub($value, 'UTF-8')]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'subject' => ['required', 'string', 'max:180'],
            'message' => ['required', 'string', 'max:5000'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ($this->invalidEncodingFields as $field) {
                $validator->errors()->add($field, (string) __('website.notices.unreadable_text'));
            }
        });
    }
}
