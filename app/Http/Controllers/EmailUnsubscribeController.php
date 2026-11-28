<?php

namespace App\Http\Controllers;

use App\Models\EmailSuppression;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EmailUnsubscribeController extends Controller
{
    public function __invoke(Request $request, EmailRecipientComplianceService $compliance): Response
    {
        $email = strtolower(trim((string) $request->query('email', '')));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            abort(404);
        }

        $safeEmail = e($email);

        // Opening the link must not unsubscribe anyone: mail filters fetch
        // every link in an email before the person sees it. A GET only shows
        // a button that posts back to this same signed link.
        if (! $request->isMethod('post')) {
            $action = e($request->url().'?'.$request->server->get('QUERY_STRING'));

            return $this->page('Unsubscribe from marketing emails', <<<HTML
      <h1>Stop marketing emails?</h1>
      <p>Press the button and we'll stop sending marketing emails to {$safeEmail}. This covers every gym that uses Gyms Software. It also stops the emails a gym sends by itself, such as welcome, renewal and membership-ending emails.</p>
      <p>You'll still get receipts, password resets and sign-in codes.</p>
      <form method="post" action="{$action}">
        <input type="hidden" name="confirm" value="1">
        <button type="submit">Unsubscribe</button>
      </form>
HTML);
        }

        $compliance->suppress(
            email: $email,
            reason: EmailSuppression::REASON_UNSUBSCRIBE,
            source: 'unsubscribe_link',
            metadata: array_filter([
                'scope' => $request->query('scope'),
                'campaign' => $request->query('campaign'),
                'gym' => $request->query('gym'),
                'method' => $request->method(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ], static fn ($value): bool => $value !== null && $value !== ''),
        );

        // A mail provider's one-click POST (the List-Unsubscribe header) has
        // no person looking at the answer. Only the button above sends
        // `confirm`.
        if (! $request->post('confirm')) {
            return response()->noContent();
        }

        // Say what the suppression really does: it is kept per address, not
        // per gym, so it stops Reach email from every gym, and it covers
        // Reach automation emails as well as campaigns (see
        // EmailRecipientComplianceService::isBulkMail). Account email such as
        // receipts, password resets and sign-in codes still goes out.

        return $this->page('Email unsubscribed', <<<HTML
      <h1>You have been unsubscribed.</h1>
      <p>We won't send marketing emails to {$safeEmail} any more. This covers every gym that uses Gyms Software. It also stops the emails a gym sends by itself, such as welcome, renewal and membership-ending emails.</p>
      <p>You'll still get receipts, password resets and sign-in codes.</p>
HTML);
    }

    private function page(string $title, string $body): Response
    {
        return response(<<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$title}</title>
  <style>
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; background: #f5f7fb; color: #111827; }
    main { min-height: 100vh; display: grid; place-items: center; padding: 24px; }
    section { max-width: 480px; width: 100%; background: #fff; border: 1px solid #e5e7eb; border-radius: 18px; padding: 32px; box-shadow: 0 16px 40px rgba(15, 23, 42, .08); }
    h1 { margin: 0 0 12px; font-size: 28px; line-height: 1.2; }
    p { margin: 0; color: #4b5563; line-height: 1.6; }
    p + p { margin-top: 12px; }
    form { margin: 24px 0 0; }
    button { border: 0; border-radius: 10px; padding: 12px 20px; background: #006bff; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  </style>
</head>
<body>
  <main>
    <section>
{$body}
    </section>
  </main>
</body>
</html>
HTML);
    }
}
