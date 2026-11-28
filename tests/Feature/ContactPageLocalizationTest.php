<?php

namespace Tests\Feature;

use App\Http\Controllers\ContactController;
use App\Http\Requests\ContactInquiryRequest;
use App\Models\Enquiry;
use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ContactPageLocalizationTest extends TestCase
{
    public function test_every_locale_has_complete_contact_copy_and_placeholders(): void
    {
        $source = (require lang_path('en/contact-page.php'))['text'];
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $path = lang_path($locale.'/contact-page.php');
            $this->assertFileExists($path, $locale);
            $text = (require $path)['text'];
            $this->assertSame(array_keys($source), array_keys($text), $locale);
            foreach ($source as $key => $value) {
                $this->assertIsString($text[$key]);
                $this->assertNotSame('', trim($text[$key]), $locale.': '.$key);
                preg_match_all('/:[a-z_]+/', $value, $expected);
                preg_match_all('/:[a-z_]+/', $text[$key], $actual);
                sort($expected[0]);
                sort($actual[0]);
                $this->assertSame($expected[0], $actual[0], $locale.': '.$key);
            }
            if ($locale !== 'en') {
                $this->assertNotSame($source['Send message'], $text['Send message'], $locale);
                $this->assertNotSame($source['We’re here'], $text['We’re here'], $locale);
            }
        }
    }

    public function test_contact_validation_uses_the_active_language(): void
    {
        app()->setLocale('fr');
        app('translator')->addLines(['contact-page.text' => [
            'Please tell us your first name.' => 'Prénom requis.',
            'Your session has expired. Refresh the page and try again.' => 'Session expirée.',
            'Please enter at least :min characters for :attribute.' => ':attribute : au moins :min caractères.',
            'last name' => 'nom',
        ]], 'fr');
        $request = new ContactInquiryRequest;
        $validator = Validator::make(['last_name' => 'A'], $request->rules(), $request->messages(), $request->attributes());
        $this->assertFalse($validator->passes());
        $this->assertSame('Prénom requis.', $validator->errors()->first('first_name'));
        $this->assertSame('Session expirée.', $validator->errors()->first('submission_token'));
        $this->assertSame('nom : au moins 2 caractères.', $validator->errors()->first('last_name'));
    }

    public function test_public_topics_are_translated_without_changing_submission_identifiers(): void
    {
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            app()->setLocale($locale);
            $copy = (require lang_path($locale.'/contact-page.php'))['text'];
            $request = Request::create('/contact');
            $request->setLaravelSession(app('session.store'));
            $payload = app(ContactController::class)->show($request)->getData()['contactPayload'];
            $this->assertSame(Enquiry::TOPICS, array_column($payload['topics'], 'value'));
            $this->assertSame(array_map(fn ($key) => $copy[$key], ['Sales enquiries', 'Product support', 'Partnerships', 'General enquiries']), array_column($payload['topics'], 'label'));
            $this->assertSame([$copy['London, United Kingdom'], $copy['Remote-first team']], $payload['officeLines']);
            $this->assertSame('/'.app(LocaleResolver::class)->toUrlSegment($locale).'/contact', $payload['submitUrl']);
        }
    }

    public function test_rate_limit_errors_preserve_the_contact_language(): void
    {
        foreach (['fr', 'ja', 'ms'] as $locale) {
            app()->setLocale('en');
            $request = Request::create('/'.$locale.'/contact', 'POST');
            $route = (new Route(['POST'], '{locale}/contact', fn () => null))->bind($request);
            $request->setRouteResolver(fn () => $route);
            $limits = RateLimiter::limiter('contact-form')($request);
            $response = ($limits[0]->responseCallback)($request, ['Retry-After' => 60]);
            $this->assertSame(route('contact.localized', ['locale' => $locale]), $response->getTargetUrl());
            $copy = (require lang_path($locale.'/contact-page.php'))['text'];
            $this->assertSame($copy['Too many messages. Please wait a few minutes and try again.'], session('error'));
            $this->assertSame('60', $response->headers->get('Retry-After'));
        }
    }

    public function test_missing_and_rejected_security_checks_are_translated(): void
    {
        app()->instance('env', 'production');
        config()->set('services.cloudflare_turnstile', ['enabled' => true, 'sitekey' => 'test', 'secret' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => false])]);
        $request = new ContactInquiryRequest;
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            app()->setLocale($locale);
            $copy = (require lang_path($locale.'/contact-page.php'))['text'];
            foreach ([null, 'rejected-token'] as $token) {
                $validator = Validator::make(['cf-turnstile-response' => $token], $request->rules(), $request->messages(), $request->attributes());
                $this->assertSame([$copy['Please complete the security check before sending.']], $validator->errors()->get('cf-turnstile-response'));
            }
        }
        Http::assertSentCount(count(app(LocaleResolver::class)->supportedLocales()));
    }
}
