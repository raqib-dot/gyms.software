<?php

namespace App\Http\Requests;

use App\Rules\ValidCloudflareTurnstile;
use Illuminate\Support\Arr;

/**
 * The homepage "Notify me when registration is open" form.
 *
 * It is the contact form without the subject and the message, so it keeps
 * that form's name and email rules, error wording and security check, and
 * drops everything else.
 */
class RegistrationWaitlistRequest extends ContactInquiryRequest
{
    public function rules(): array
    {
        return Arr::only(parent::rules(), ['first_name', 'last_name', 'email', 'cf-turnstile-response']);
    }

    public function messages(): array
    {
        $copy = __('marketing-waitlist.text');
        $source = 'Please complete the security check before sending.';
        $securityMessage = is_array($copy) ? ($copy[$source] ?? $source) : $source;

        return array_replace(parent::messages(), [
            'cf-turnstile-response.required' => $securityMessage,
            'cf-turnstile-response.'.ValidCloudflareTurnstile::class => $securityMessage,
        ]);
    }
}
