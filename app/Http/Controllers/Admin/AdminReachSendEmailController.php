<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ReachCampaignMail;
use App\Models\ReachEmailTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Support\ReachConversationWorkspacePayload;
use App\Support\ReachMailWorkspacePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class AdminReachSendEmailController extends Controller
{
    use ReadsScalarQueryInput;

    public function index(Request $request): View
    {
        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->orderBy('name')
            ->get(['uuid', 'name', 'subject', 'html']);

        return view('admin.reach.send-email.index', [
            'workspacePayload' => ReachMailWorkspacePayload::make([
                'mode' => 'compose',
                'scope' => 'admin',
                'csrfToken' => csrf_token(),
                'conversationPayload' => [
                    'scope' => 'admin',
                    'folder' => 'inbox',
                    'search' => '',
                    'showAdminColumns' => true,
                    'routes' => [
                        'index' => route('admin.reach.conversations.index'),
                        'show' => ReachConversationWorkspacePayload::conversationRouteTemplate('admin.reach.conversations.show'),
                        'reply' => null,
                        'attachment' => ReachConversationWorkspacePayload::attachmentRouteTemplate('admin.reach.conversations.attachments.download'),
                    ],
                    'conversations' => [],
                    'selectedConversation' => null,
                ],
                'compose' => [
                    'routes' => [
                        'send' => route('admin.reach.send-email.send'),
                        'search' => route('admin.reach.send-email.search'),
                        'templates' => route('admin.reach.templates.index'),
                    ],
                    'templates' => $templates,
                    'old' => [
                        'subject' => $request->old('subject', ''),
                        'body' => $request->old('body', ''),
                        'recipientIds' => $request->old('recipient_ids', []),
                    ],
                    'settings' => [
                        'fromEmail' => $this->resolveMailSetting('mail_from_address'),
                        'replyToEmail' => $this->resolveMailSetting('mail_reply_to_address'),
                    ],
                ],
            ]),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim($this->scalarInput($request, 'q', ''));

        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $users = User::query()
            ->withoutGlobalScope('gym')
            ->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%");
            })
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'email', 'role']);

        return response()->json($users->map(fn ($u) => [
            'id' => $u->id,
            'name' => (string) ($u->name ?? $u->email),
            'email' => (string) $u->email,
            'role' => (string) ($u->role ?? ''),
        ]));
    }

    public function send(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'recipient_ids' => ['required', 'array', 'min:1', 'max:100'],
            'recipient_ids.*' => ['required', 'integer', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:50000'],
        ]);

        $recipients = User::query()
            ->withoutGlobalScope('gym')
            ->whereIn('id', $validated['recipient_ids'])
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'name', 'email']);

        if ($recipients->isEmpty()) {
            return back()->withErrors(['recipient_ids' => 'No valid recipients found.'])->withInput();
        }

        $subject = $validated['subject'];
        $bodyHtml = nl2br(e($validated['body']));
        $wrappedHtml = '<!doctype html><html><head><meta charset="utf-8"></head>'
            . '<body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;'
            . 'color:#111827;font-size:15px;line-height:1.7;max-width:600px;margin:0 auto;padding:24px;">'
            . $bodyHtml
            . '</body></html>';

        $sent = 0;
        foreach ($recipients as $recipient) {
            try {
                $unsubscribeUrl = URL::temporarySignedRoute('email.unsubscribe', now()->addYear(), [
                    'email' => $recipient->email,
                    'scope' => 'platform',
                    'campaign' => 'direct-send',
                ]);

                // From the platform even when the recipient is a gym owner
                // whose gym has its own mailbox, so replies reach us.
                Mail::to((string) $recipient->email, (string) ($recipient->name ?? $recipient->email))
                    ->send((new ReachCampaignMail($subject, $wrappedHtml, $unsubscribeUrl))
                        ->with(\App\Services\GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true));
                $sent++;
            } catch (\Throwable) {
                // continue to remaining recipients
            }
        }

        return redirect()
            ->route('admin.reach.send-email.index')
            ->with('success', "Email sent to {$sent} recipient" . ($sent === 1 ? '' : 's') . '.');
    }

    private function resolveMailSetting(string $key): string
    {
        $fallback = $key === 'mail_from_address'
            ? (string) (config('mail.from.address', '') ?? '')
            : (string) (config('mail.reply_to.address', '') ?? '');

        return trim((string) (Setting::get($key, $fallback) ?? ''));
    }
}
