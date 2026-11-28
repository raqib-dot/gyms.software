<?php

namespace App\Http\Controllers\TenantWebsite;

use App\Http\Controllers\Controller;
use App\Http\Requests\TenantWebsite\StoreTenantContactEnquiryRequest;
use App\Models\Gym;
use App\Models\SupportTicket;
use App\Services\LocaleResolver;
use App\Services\MemberSupportCaseNotifier;
use App\Support\ContactFormThrottle;
use App\Support\TenantHostContext;
use App\Support\Website\WebsiteTemplateRegistry;
use App\Support\Website\WebsiteViewModelBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class PublicContactEnquiryController extends Controller
{
    public function store(
        StoreTenantContactEnquiryRequest $request,
        MemberSupportCaseNotifier $notifier,
    ): RedirectResponse {
        [$gym] = $this->resolvePublishedContactContext();
        $validated = $request->validated();

        [$ticket, $message] = DB::transaction(function () use ($gym, $validated): array {
            $ticket = SupportTicket::query()->create([
                'gym_id' => $gym->id,
                'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
                'created_by' => null,
                'requester_user_id' => null,
                'requester_name' => trim((string) ($validated['full_name'] ?? '')),
                'requester_email' => strtolower(trim((string) ($validated['email'] ?? ''))),
                'requester_phone' => trim((string) ($validated['phone'] ?? '')),
                'subject' => trim((string) ($validated['subject'] ?? '')),
                'priority' => SupportTicket::PRIORITY_NORMAL,
                'category' => 'general',
                'impact_level' => 'single_user',
                'status' => SupportTicket::STATUS_OPEN,
                'notify_via_email' => true,
                'last_reply_at' => now(),
            ]);

            $message = $ticket->messages()->create([
                'user_id' => null,
                'body' => trim((string) ($validated['message'] ?? ''))
                    . "\n\n---\nEmail consent: essential accepted; marketing "
                    . ((bool) ($validated['marketing_consent'] ?? false) ? 'accepted' : 'not accepted') . '.',
                'is_staff_reply' => false,
                'attachments' => [],
            ]);

            return [$ticket, $message];
        });

        // Only an accepted enquiry counts towards the sender's rate limit.
        ContactFormThrottle::markAccepted();

        $ticket->loadMissing('gym', 'requester');
        $notifier->notifyGymRespondersOfCreated($ticket, $message);

        // Go straight to the locale-prefixed page. The bare /contact is bounced
        // by TenantLocalePrefixRedirect, and that extra request uses up the
        // flash, so the visitor never saw the confirmation and sent it again.
        // The unprefixed post goes back to the language of the page it came
        // from, not the gym's default.
        $resolver = app(LocaleResolver::class);
        $locale = ContactFormThrottle::pageLocale($request)
            ?? $resolver->normalizeToSupported(app()->getLocale())
            ?? app()->getLocale();

        return redirect()
            ->to($request->getSchemeAndHttpHost() . '/' . $resolver->toUrlSegment($locale) . '/contact')
            ->with('success', (string) __('website.notices.enquiry_sent', [], $locale));
    }

    /**
     * @return array{0: Gym, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function resolvePublishedContactContext(): array
    {
        $hostContext = app(TenantHostContext::class);
        abort_if($hostContext->isMasterHost(), 404);
        abort_if($hostContext->isUnknownHost() || !$hostContext->gym instanceof Gym, 404);

        $gym = $hostContext->gym;
        abort_unless($this->websiteIsPublished($gym), 404);

        $registry = app(WebsiteTemplateRegistry::class);
        $template = $registry->resolve((string) data_get($gym->settings, 'website.template_key'));
        $website = app(WebsiteViewModelBuilder::class)->build($gym, $template);

        abort_unless((bool) data_get($website, 'pages.contact.visible', false), 404);

        return [$gym, $template, $website];
    }

    private function websiteIsPublished(Gym $gym): bool
    {
        return $gym->hasFeature('website')
            && strtolower((string) data_get($gym->settings, 'website.status', 'draft')) === 'published';
    }
}
