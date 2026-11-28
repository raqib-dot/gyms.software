<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactInquiryRequest;
use App\Http\Requests\RegistrationWaitlistRequest;
use App\Mail\EnquiryAcknowledgementMail;
use App\Models\Enquiry;
use App\Models\User;
use App\Notifications\EnquiryReceivedNotification;
use App\Services\LocaleResolver;
use App\Support\ContactFormThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * The gyms.software contact page, plus the homepage "Notify me when
 * registration is open" form.
 *
 * Submissions become rows in `enquiries`, which software admins work from
 * Admin -> Enquiries. Nothing is forwarded to a shared mailbox any more; the
 * only email that leaves here is the acknowledgement to the sender.
 */
class ContactController extends Controller
{
    public function show(Request $request): View
    {
        $contactSubmitToken = (string) Str::uuid();
        $request->session()->put('contact_submit_token', $contactSubmitToken);

        $resolver = app(LocaleResolver::class);
        $localeSegment = $resolver->toUrlSegment(app()->getLocale());
        $turnstileActive = $this->turnstileIsActive();
        $contactCopy = (array) __('contact-page.text');
        $contactText = fn (string $text) => $contactCopy[$text] ?? $text;
        $topicLabels = [
            Enquiry::TOPIC_SALES => 'Sales enquiries',
            Enquiry::TOPIC_PRODUCT_SUPPORT => 'Product support',
            Enquiry::TOPIC_PARTNERSHIPS => 'Partnerships',
            Enquiry::TOPIC_GENERAL => 'General enquiries',
        ];

        return view('legal.contact', [
            'contactSubmitToken' => $contactSubmitToken,
            'contactPayload' => [
                'submitUrl' => route('contact.submit.localized', ['locale' => $localeSegment], absolute: false),
                'submitToken' => $contactSubmitToken,
                'locale' => $localeSegment,
                'messageMaxLength' => 1000,
                'topics' => array_map(fn (string $topic) => [
                    'value' => $topic,
                    'label' => $contactText($topicLabels[$topic]),
                ], Enquiry::TOPICS),
                'turnstile' => [
                    'enabled' => $turnstileActive,
                    'sitekey' => $turnstileActive ? (string) config('services.cloudflare_turnstile.sitekey') : '',
                ],
                // Only details the platform can actually stand behind. There is
                // no published phone line and no social accounts, so the page
                // does not invent either.
                'contactEmail' => (string) config('services.enquiries.reply_to'),
                'officeLines' => array_map($contactText, ['London, United Kingdom', 'Remote-first team']),
                'urls' => [
                    'register' => route('register', absolute: false),
                    'pricing' => route('pricing.localized', ['locale' => $localeSegment], absolute: false),
                    'features' => route('features.localized', ['locale' => $localeSegment], absolute: false),
                    'solutions' => route('solutions.localized', ['locale' => $localeSegment], absolute: false),
                    'resources' => route('resources.localized', ['locale' => $localeSegment], absolute: false),
                    // The support centre lives behind a sign-in; route('login')
                    // is a 404 stub in this app, so point at the gym login.
                    'support' => route('gym.login', absolute: false),
                ],
                'csrf' => csrf_token(),
            ],
        ]);
    }

    public function store(ContactInquiryRequest $request, LocaleResolver $resolver): RedirectResponse|JsonResponse
    {
        $routeLocale = $resolver->normalizeToSupported($request->route('locale'));
        $localizedContactRoute = $routeLocale !== null
            ? route('contact.localized', ['locale' => $resolver->toUrlSegment($routeLocale)])
            : route('contact');

        $requestToken = (string) $request->input('submission_token');
        $sessionToken = (string) $request->session()->get('contact_submit_token', '');
        $consumedKey = 'contact_submit_consumed:'.sha1($requestToken);

        if ($sessionToken === '' || ! hash_equals($sessionToken, $requestToken)) {
            // A token we have already accepted means a genuine double submit
            // (back button, double click, a retried POST).
            if (Cache::get($consumedKey) === true) {
                return $this->respond(
                    $request,
                    $localizedContactRoute,
                    __('marketing.contact.success_duplicate'),
                    null,
                );
            }

            // Anything else is a token we never issued or one that a later GET
            // of /contact overwrote — opening the page in a second tab does
            // exactly that. Telling the sender "received" here would throw the
            // message away silently, so say what happened and log the content
            // so it is recoverable.
            Log::warning('Contact submission arrived with a token we do not recognise.', [
                'email' => strtolower(trim((string) $request->input('email', ''))),
                'ip' => $request->ip(),
                'had_session_token' => $sessionToken !== '',
            ]);

            return $this->respondUnrecognisedToken($request, $localizedContactRoute);
        }

        $request->session()->forget('contact_submit_token');
        Cache::put($consumedKey, true, now()->addHours(2));

        $validated = $request->validated();
        $body = trim((string) ($validated['message'] ?? ''));
        $fullName = $request->fullName();

        // The token is spent before the insert so two racing posts cannot both
        // get through. If the insert then fails, hand the token back:
        // otherwise the sender's retry is told "already received" for a
        // message that was never stored.
        try {
            $enquiry = $this->storeEnquiry($request, $resolver, $validated, $body, $fullName);
        } catch (Throwable $exception) {
            Cache::forget($consumedKey);
            $request->session()->put('contact_submit_token', $sessionToken);

            throw $exception;
        }

        // Only an accepted message counts towards the sender's rate limit.
        ContactFormThrottle::markAccepted();

        $this->notifySoftwareAdmins($enquiry, $body);
        $this->acknowledgeSender($enquiry);

        return $this->respond(
            $request,
            $localizedContactRoute,
            __('marketing.contact.success_sent'),
            $enquiry,
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function storeEnquiry(
        ContactInquiryRequest $request,
        LocaleResolver $resolver,
        array $validated,
        string $body,
        string $fullName,
    ): Enquiry {
        return DB::transaction(function () use ($validated, $request, $body, $fullName, $resolver): Enquiry {
            $enquiry = Enquiry::query()->create([
                'full_name' => $fullName,
                'email' => $validated['email'],
                'topic' => $validated['topic'],
                'subject' => Enquiry::topicLabel($validated['topic']),
                'status' => Enquiry::STATUS_NEW,
                'priority' => Enquiry::PRIORITY_NORMAL,
                'awaiting_reply_at' => now(),
                ...$this->senderContext($request, $resolver),
            ]);

            if ($body !== '') {
                $enquiry->messages()->create([
                    'user_id' => null,
                    'body' => $body,
                    'is_staff_reply' => false,
                    'is_internal_note' => false,
                ]);
            }

            return $enquiry;
        });
    }

    /**
     * The homepage "Notify me when registration is open" form.
     *
     * The sender leaves a name and an email address and no message, and that
     * opens an enquiry the team answers once registration opens. An address
     * that is already waiting gets the same answer again, with no second
     * enquiry and no second acknowledgement email, so the response does not
     * tell anyone who else is on the list.
     */
    public function joinRegistrationWaitlist(RegistrationWaitlistRequest $request, LocaleResolver $resolver): JsonResponse
    {
        $email = (string) $request->validated('email');

        $alreadyWaiting = Enquiry::query()
            ->where('topic', Enquiry::TOPIC_REGISTRATION_WAITLIST)
            ->where('email', $email)
            ->stillOpen()
            ->exists();

        if (! $alreadyWaiting) {
            $enquiry = Enquiry::query()->create([
                'full_name' => $request->fullName(),
                'email' => $email,
                'topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST,
                'subject' => Enquiry::topicLabel(Enquiry::TOPIC_REGISTRATION_WAITLIST),
                'status' => Enquiry::STATUS_NEW,
                'priority' => Enquiry::PRIORITY_NORMAL,
                'awaiting_reply_at' => now(),
                ...$this->senderContext($request, $resolver),
            ]);

            $this->notifySoftwareAdmins($enquiry, 'Wants an email when registration opens.');
            $this->acknowledgeSender($enquiry);
        }

        return response()->json(['message' => 'We will email you when registration opens.']);
    }

    /**
     * The page has been open long enough for its token to be superseded, so
     * ask for a reload instead of pretending the message got through.
     */
    private function respondUnrecognisedToken(
        Request $request,
        string $contactRoute,
    ): RedirectResponse|JsonResponse {
        $message = __('marketing.contact.stale_token');

        if ($request->wantsJson()) {
            return response()->json(['message' => $message], 409);
        }

        return redirect()->to($contactRoute)->with('error', $message);
    }

    private function respond(
        Request $request,
        string $contactRoute,
        string $message,
        ?Enquiry $enquiry,
    ): RedirectResponse|JsonResponse {
        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'reference' => $enquiry?->reference(),
            ]);
        }

        return redirect()
            ->to($contactRoute)
            ->with('success', $message)
            ->with('contact_submitted', true);
    }

    /**
     * Where the enquiry was sent from. A reply is the only email the sender
     * asked for, so marketing consent stays off.
     *
     * @return array<string, mixed>
     */
    private function senderContext(Request $request, LocaleResolver $resolver): array
    {
        return [
            'transactional_consent' => true,
            'marketing_consent' => false,
            'locale' => $resolver->toUrlSegment(app()->getLocale()),
            // Both headers are whatever the browser sent. Bytes that are not
            // UTF-8 would fail the insert and lose the enquiry, so scrub them.
            'source_url' => $this->cleanHeader($request->headers->get('referer')),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $this->cleanHeader($request->userAgent()), 1000, ''),
        ];
    }

    private function cleanHeader(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    /**
     * A dead mail transport must not lose an enquiry we have already stored.
     *
     * The address is not verified, so the acknowledgement never repeats what
     * the visitor typed; see EnquiryAcknowledgementMail.
     */
    private function acknowledgeSender(Enquiry $enquiry): void
    {
        try {
            Mail::to($enquiry->email)->send(new EnquiryAcknowledgementMail($enquiry));
        } catch (\Throwable $exception) {
            Log::warning('Enquiry acknowledgement email failed to send.', [
                'enquiry_id' => $enquiry->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function notifySoftwareAdmins(Enquiry $enquiry, string $body): void
    {
        try {
            $admins = User::query()
                ->withoutGlobalScope('gym')
                ->where('role', 'software_admin')
                ->get();

            if ($admins->isEmpty()) {
                return;
            }

            Notification::send($admins, new EnquiryReceivedNotification($enquiry, $body));
        } catch (\Throwable $exception) {
            Log::warning('Could not notify software admins about a new enquiry.', [
                'enquiry_id' => $enquiry->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function turnstileIsActive(): bool
    {
        return (bool) config('services.cloudflare_turnstile.enabled', false)
            && trim((string) config('services.cloudflare_turnstile.sitekey', '')) !== ''
            && ! app()->environment(['local', 'testing']);
    }
}
