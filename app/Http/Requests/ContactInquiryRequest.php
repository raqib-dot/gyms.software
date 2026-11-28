<?php

namespace App\Http\Requests;

use App\Models\Enquiry;
use App\Rules\ValidCloudflareTurnstile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The public gyms.software contact form.
 *
 * Field names match the form on /contact: first name, last name, email
 * address, a subject picked from the enquiry types, and the message.
 */
class ContactInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Fields that arrived as bytes that are not UTF-8.
     *
     * @var list<string>
     */
    private array $invalidEncodingFields = [];

    protected function prepareForValidation(): void
    {
        // A client that posts Latin-1 bytes would otherwise get as far as the
        // insert, where MySQL refuses them with a server error. Clean the value
        // so nothing downstream (old input, the error response) carries broken
        // bytes, and remember the field so validation can ask for it again.
        foreach (['first_name', 'last_name', 'email', 'message'] as $field) {
            $value = $this->input($field);

            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $this->invalidEncodingFields[] = $field;
                $this->merge([$field => mb_scrub($value, 'UTF-8')]);
            }
        }

        $this->merge([
            'submission_token' => $this->trimmed('submission_token'),
            'first_name' => $this->trimmed('first_name'),
            'last_name' => $this->trimmed('last_name'),
            'email' => strtolower($this->trimmed('email')),
            'topic' => $this->trimmed('topic'),
            'message' => $this->trimmed('message'),
        ]);
    }

    public function rules(): array
    {
        $turnstileEnforced = $this->turnstileIsEnforced();

        return [
            'submission_token' => ['required', 'string', 'uuid'],
            'first_name' => ['required', 'string', 'min:2', 'max:60'],
            'last_name' => ['required', 'string', 'min:2', 'max:60'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'topic' => ['required', 'string', Rule::in(Enquiry::TOPICS)],
            'message' => ['nullable', 'string', 'max:1000'],
            'cf-turnstile-response' => [
                Rule::requiredIf($turnstileEnforced),
                Rule::when($turnstileEnforced, [new ValidCloudflareTurnstile((string) $this->ip())]),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ($this->invalidEncodingFields as $field) {
                $validator->errors()->add(
                    $field,
                    str_replace(':attribute', $this->attributes()[$field] ?? $field, $this->messages()['string']),
                );
            }
        });
    }

    /**
     * The two name fields are stored as one column, so callers do not have to
     * repeat the joining rule.
     */
    public function fullName(): string
    {
        return trim($this->string('first_name').' '.$this->string('last_name'));
    }

    public function messages(): array
    {
        $copy = (array) __('contact-page.text');
        $messages = [
            'first_name.required' => 'Please tell us your first name.',
            'last_name.required' => 'Please tell us your last name.',
            'email.required' => 'We need an email address to reply to.',
            'email.email' => 'That email address does not look right.',
            'topic.required' => 'Pick the subject that best matches what you need.',
            'topic.in' => 'Pick the subject that best matches what you need.',
            'message.max' => 'Please keep the message under 1000 characters.',
            'cf-turnstile-response.required' => 'Please complete the security check before sending.',
            'cf-turnstile-response.'.ValidCloudflareTurnstile::class => 'Please complete the security check before sending.',
            'submission_token.required' => 'Your session has expired. Refresh the page and try again.',
            'submission_token.uuid' => 'Your session has expired. Refresh the page and try again.',
            'min' => 'Please enter at least :min characters for :attribute.',
            'max' => 'Please use no more than :max characters for :attribute.',
            'string' => 'Please enter valid text for :attribute.',
        ];

        return array_map(fn (string $message) => $copy[$message] ?? $message, $messages);
    }

    public function attributes(): array
    {
        $copy = (array) __('contact-page.text');
        $attributes = [
            'first_name' => 'first name',
            'last_name' => 'last name',
            'topic' => 'subject',
            'cf-turnstile-response' => 'security check',
            'email' => 'email address',
            'message' => 'message',
            'submission_token' => 'submission token',
        ];

        return array_map(fn (string $attribute) => $copy[$attribute] ?? $attribute, $attributes);
    }

    /**
     * Turnstile only guards the form once an admin has actually configured it.
     * Local and test runs skip it so the form stays usable without keys.
     */
    private function turnstileIsEnforced(): bool
    {
        return (bool) config('services.cloudflare_turnstile.enabled', false)
            && trim((string) config('services.cloudflare_turnstile.sitekey', '')) !== ''
            && ! app()->environment(['local', 'testing']);
    }

    private function trimmed(string $key): string
    {
        $value = $this->input($key);

        return is_string($value) ? trim($value) : '';
    }
}
