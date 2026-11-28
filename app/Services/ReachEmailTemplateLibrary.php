<?php

namespace App\Services;

use App\Models\EmailLog;

/**
 * ReachEmailTemplateLibrary
 *
 * Premium, responsive, table-based HTML baseline for Reach emails.
 *
 * Notes:
 * - Templates are stored as raw HTML in the DB (not Blade).
 * - Tokens like {{gym_name}} are replaced at send-time by ReachEmailPersonalization.
 */
class ReachEmailTemplateLibrary
{
    public static function starterEmailHtml(): string
    {
        return self::buildBrandedEmailBlocks(
            preheader: 'A quick update from {{gym_name}}',
            eyebrow: 'Announcement',
            headline: 'A quick update from {{gym_name}}',
            greeting: 'Hi {{member_first_name}},',
            lead: "Here’s what’s new. One clear message + one clear action is usually what performs best.",
            bullets: [
                'Highlight one thing that matters (new class, new equipment, schedule update).',
                'Make the next step obvious (book, show up, reply with a goal).',
                'Keep it human. Short beats clever.',
            ],
            highlightTitle: 'Quick win',
            highlightBody: 'Reply with your goal for this week and we’ll suggest a simple plan.',
            ctaText: 'View schedule',
            ctaUrl: '{{gym_website}}',
            footerLine: 'You’re receiving this because you’re a member of {{gym_name}}.'
        );
    }

    private static function buildPlatformAutomationWelcomeEmail(): string
    {
        return <<<'HTML'
<!doctype html>
<html lang="en" dir="ltr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Welcome</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f7fb;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f5f7fb;">
    <tr>
      <td align="center" style="padding:24px 12px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;">
          <tr>
            <td style="border:1px solid #e5e7eb;border-radius:22px;overflow:hidden;background-color:#ffffff;box-shadow:0 18px 50px rgba(15,23,42,.10);">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                  <td style="padding:22px 24px 20px 24px;background-color:#2563eb;">
                    <div style="font-family:Arial,sans-serif;font-size:11px;line-height:1.4;letter-spacing:0.08em;text-transform:uppercase;color:#dbeafe;font-weight:700;">Welcome</div>
                    <div style="padding-top:8px;font-family:Arial,sans-serif;font-size:30px;line-height:1.15;font-weight:700;color:#ffffff;">Welcome to {{platform_name}} - next steps for {{gym_name}}</div>
                  </td>
                </tr>
                <tr><td style="padding:24px 24px 0 24px;"><img src="{{gym_logo_url}}" alt="{{gym_name}} logo" style="display:block;max-width:180px;max-height:64px;width:auto;height:auto;border:0;"></td></tr>
                <tr><td style="padding:20px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#111827;">Hello {{owner_first_name}},</td></tr>
                <tr><td style="padding:18px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="height:1px;background-color:#e5e7eb;font-size:0;line-height:0;">&nbsp;</td></tr></table></td></tr>
                <tr><td style="padding:16px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">Welcome to {{platform_name}}. Your account for {{gym_name}} has been created and your onboarding workspace is ready.</td></tr>
                <tr><td style="padding:16px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;background-color:#f9fafb;border-radius:16px;"><tr><td style="padding:14px 16px;border-left:6px solid #2563eb;font-family:Arial,sans-serif;font-size:14px;line-height:1.7;color:#1e3a8a;"><strong>Important:</strong> Your trial is not active yet. To enable the 1-month trial features, go to Billing and select Trial Plan.</td></tr></table></td></tr>
                <tr><td style="padding:18px 24px 0 24px;"><table role="presentation" cellpadding="0" cellspacing="0"><tr><td bgcolor="#2563eb" style="border-radius:16px;background-color:#2563eb;"><a href="{{billing_url}}" style="display:inline-block;padding:14px 18px;font-family:Arial,sans-serif;font-size:15px;font-weight:700;line-height:1;color:#ffffff;text-decoration:none;">Go to Billing and start 1-month trial</a></td></tr></table></td></tr>
                <tr><td style="padding:12px 24px 0 24px;font-family:Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {{billing_url}}</td></tr>
                <tr><td style="padding:22px 24px 0 24px;font-family:Arial,sans-serif;font-size:18px;line-height:1.4;font-weight:700;color:#111827;">Next step</td></tr>
                <tr><td style="padding:10px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">Please complete your gym setup form so we can finalise your profile and apply your operational defaults.</td></tr>
                <tr><td style="padding:18px 24px 0 24px;"><table role="presentation" cellpadding="0" cellspacing="0"><tr><td bgcolor="#2563eb" style="border-radius:16px;background-color:#2563eb;"><a href="{{signup_form_url}}" style="display:inline-block;padding:14px 18px;font-family:Arial,sans-serif;font-size:15px;font-weight:700;line-height:1;color:#ffffff;text-decoration:none;">Complete gym setup</a></td></tr></table></td></tr>
                <tr><td style="padding:12px 24px 0 24px;font-family:Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {{signup_form_url}}</td></tr>
                <tr><td style="padding:22px 24px 0 24px;font-family:Arial,sans-serif;font-size:18px;line-height:1.4;font-weight:700;color:#111827;">Recommended first actions</td></tr>
                <tr><td style="padding:14px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="width:24px;padding:0 0 10px 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:#2563eb;">&#8226;</td><td style="padding:0 0 10px 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">Confirm your gym profile - business details, contact information, and branding.</td></tr><tr><td style="width:24px;padding:0 0 10px 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:#2563eb;">&#8226;</td><td style="padding:0 0 10px 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">Set up your plans - configure memberships and pricing tiers.</td></tr><tr><td style="width:24px;padding:0 0 10px 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:#2563eb;">&#8226;</td><td style="padding:0 0 10px 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">Invite your team - add staff users and permissions.</td></tr><tr><td style="width:24px;padding:0 0 0 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:#2563eb;">&#8226;</td><td style="padding:0 0 0 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">Enable operations - configure kiosks, check-in options, and key settings.</td></tr></table></td></tr>
                <tr><td style="padding:18px 24px 28px 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">If you need assistance at any stage, simply reply to this email and our team will help you quickly.</td></tr>
              </table>
            </td>
          </tr>
          <tr><td style="padding:16px 6px 0 6px;font-family:Arial,sans-serif;font-size:12px;line-height:1.7;color:#6b7280;">{{platform_name}} &bull; &copy; {{year}} {{platform_name}}</td></tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    private static function buildPlatformAutomationSignupEmail(): string
    {
        return self::buildPlatformEmailBlocks(
            preheader: 'Complete your gym setup',
            eyebrow: 'Action required',
            headline: 'Complete your gym setup',
            greeting: 'Hello {{owner_first_name}},',
            lead: 'This is a quick reminder to complete the setup form for {{gym_name}}. This allows us to finalise your onboarding and ensure your account is configured correctly.',
            bullets: [
                'Business profile details - address, contact, and branding.',
                'Membership configuration - plans and pricing structure.',
                'Staff setup - user access for your team.',
                'Operational preferences - check-in and kiosk settings.',
            ],
            highlightTitle: null,
            highlightBody: null,
            ctaText: 'Open setup form',
            ctaUrl: '{{signup_form_url}}',
            footerLine: '{{platform_name}}',
            sectionHeading: 'What to prepare',
            closingText: 'If you have already submitted the form, no further action is required. If not, please complete it at your earliest convenience.'
        );
    }

    private static function buildPlatformEmailBlocks(
        string $preheader,
        string $eyebrow,
        string $headline,
        string $greeting,
        string $lead,
        array $bullets,
        ?string $highlightTitle,
        ?string $highlightBody,
        string $ctaText,
        string $ctaUrl,
        string $footerLine,
        ?string $sectionHeading = null,
        ?string $closingText = null
    ): string {
        $accentHex = '#2563eb';

        $preheaderEsc = self::esc($preheader);
        $eyebrowEsc = self::esc($eyebrow);
        $headlineEsc = self::esc($headline);
        $greetingEsc = self::esc($greeting);
        $leadEsc = self::esc($lead);
        $ctaTextEsc = self::esc($ctaText);
        $ctaUrlEsc = self::esc($ctaUrl !== '' ? $ctaUrl : '#');
        $footerLineEsc = self::esc($footerLine);
        $sectionHeadingEsc = self::esc(trim((string) ($sectionHeading !== null ? $sectionHeading : ($bullets !== [] ? 'Key details' : ''))));
        $closingTextEsc = self::esc(trim((string) ($closingText !== null ? $closingText : 'Questions? Reply to this email and we\'ll help.')));

        $bulletsRows = '';
        foreach ($bullets as $bullet) {
            $bullet = is_string($bullet) ? trim($bullet) : '';
            if ($bullet === '') {
                continue;
            }

            $bulletEsc = nl2br(self::esc($bullet), false);

            $bulletsRows .= <<<HTML
<tr>
  <td style="width:24px;padding:0 0 10px 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:{$accentHex};">&#8226;</td>
  <td style="padding:0 0 10px 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">{$bulletEsc}</td>
</tr>
HTML;
        }

        $highlightHtml = '';
        $highlightTitle = is_string($highlightTitle) ? trim($highlightTitle) : '';
        $highlightBody = is_string($highlightBody) ? trim($highlightBody) : '';
        if ($highlightTitle !== '' || $highlightBody !== '') {
            $highlightTitleEsc = self::esc($highlightTitle);
            $highlightBodyEsc = nl2br(self::esc($highlightBody), false);

            $highlightHtml = <<<HTML
<tr>
  <td style="padding:16px 24px 0 24px;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e5e7eb;background-color:#f9fafb;border-radius:16px;">
      <tr>
        <td style="padding:14px 16px;border-left:6px solid {$accentHex};">
          <div style="font-family:Arial,sans-serif;font-size:12px;line-height:1.5;letter-spacing:0.08em;text-transform:uppercase;color:#6b7280;font-weight:700;">{$highlightTitleEsc}</div>
          <div style="margin-top:6px;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#111827;">{$highlightBodyEsc}</div>
        </td>
      </tr>
    </table>
  </td>
</tr>
HTML;
        }

        $bulletsHtml = '';
        if ($bulletsRows !== '') {
            $headingHtml = $sectionHeadingEsc !== ''
                ? <<<HTML
<tr><td style="padding:22px 24px 0 24px;font-family:Arial,sans-serif;font-size:18px;line-height:1.4;font-weight:700;color:#111827;">{$sectionHeadingEsc}</td></tr>
HTML
                : '';

            $bulletsHtml = <<<HTML
{$headingHtml}
<tr><td style="padding:14px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$bulletsRows}</table></td></tr>
HTML;
        }

        $closingHtml = $closingTextEsc !== ''
            ? <<<HTML
<tr><td style="padding:18px 24px 28px 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">{$closingTextEsc}</td></tr>
HTML
            : '';

        return <<<HTML
<!doctype html>
<html lang="en" dir="ltr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Email</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f7fb;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f5f7fb;">
    <tr>
      <td align="center" style="padding:24px 12px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;">
          <tr>
            <td style="border:1px solid #e5e7eb;border-radius:22px;overflow:hidden;background-color:#ffffff;box-shadow:0 18px 50px rgba(15,23,42,.10);">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                  <td style="padding:22px 24px 20px 24px;background-color:{$accentHex};">
                    <div style="font-family:Arial,sans-serif;font-size:11px;line-height:1.4;letter-spacing:0.08em;text-transform:uppercase;color:#dbeafe;font-weight:700;">{$eyebrowEsc}</div>
                    <div style="padding-top:8px;font-family:Arial,sans-serif;font-size:30px;line-height:1.15;font-weight:700;color:#ffffff;">{$headlineEsc}</div>
                  </td>
                </tr>
                <tr><td style="padding:24px 24px 0 24px;"><img src="{{gym_logo_url}}" alt="{{gym_name}} logo" style="display:block;max-width:180px;max-height:64px;width:auto;height:auto;border:0;"></td></tr>
                <tr><td style="padding:20px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#111827;">{$greetingEsc}</td></tr>
                <tr><td style="padding:18px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="height:1px;background-color:#e5e7eb;font-size:0;line-height:0;">&nbsp;</td></tr></table></td></tr>
                <tr><td style="padding:16px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">{$leadEsc}</td></tr>
                {$highlightHtml}
                <tr>
                  <td style="padding:18px 24px 0 24px;">
                    <table role="presentation" cellpadding="0" cellspacing="0">
                      <tr>
                        <td bgcolor="{$accentHex}" style="border-radius:16px;background-color:{$accentHex};">
                          <a href="{$ctaUrlEsc}" style="display:inline-block;padding:14px 18px;font-family:Arial,sans-serif;font-size:15px;font-weight:700;line-height:1;color:#ffffff;text-decoration:none;">{$ctaTextEsc}</a>
                        </td>
                      </tr>
                    </table>
                  </td>
                </tr>
                <tr><td style="padding:12px 24px 0 24px;font-family:Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {$ctaUrlEsc}</td></tr>
                {$bulletsHtml}
                {$closingHtml}
              </table>
            </td>
          </tr>
          <tr><td style="padding:16px 6px 0 6px;font-family:Arial,sans-serif;font-size:12px;line-height:1.7;color:#6b7280;">{$footerLineEsc} &bull; &copy; {{year}} {{platform_name}}</td></tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    private static function buildBrandedEmailBlocks(
        string $preheader,
        string $eyebrow,
        string $headline,
        string $greeting,
        string $lead,
        array $bullets,
        ?string $highlightTitle,
        ?string $highlightBody,
        string $ctaText,
        string $ctaUrl,
        string $footerLine,
        ?string $sectionHeading = null,
        ?string $closingText = null
    ): string {
        $preheaderEsc = self::esc($preheader);
        $eyebrowEsc = self::esc($eyebrow);
        $headlineEsc = self::esc($headline);
        $greetingEsc = self::esc($greeting);
        $leadEsc = self::esc($lead);
        $ctaTextEsc = self::esc($ctaText);
        $ctaUrlEsc = self::esc($ctaUrl !== '' ? $ctaUrl : '#');
        $footerLineEsc = self::esc($footerLine);
        $sectionHeadingEsc = self::esc(trim((string) ($sectionHeading !== null ? $sectionHeading : ($bullets !== [] ? 'Key details' : ''))));
        $closingTextEsc = self::esc(trim((string) ($closingText !== null ? $closingText : 'Questions? Reply to this email or contact us at {{gym_email}}.')));

        $bulletsRows = '';
        foreach ($bullets as $bullet) {
            $bullet = is_string($bullet) ? trim($bullet) : '';
            if ($bullet === '') {
                continue;
            }

            $bulletEsc = nl2br(self::esc($bullet), false);

            $bulletsRows .= <<<HTML
<tr>
  <td style="width:24px;padding:0 0 10px 0;vertical-align:top;font-family:Arial,sans-serif;font-size:18px;line-height:1.2;color:#111827;color:{{accent_color}};">&#8226;</td>
  <td style="padding:0 0 10px 0;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#374151;">{$bulletEsc}</td>
</tr>
HTML;
        }

        $highlightHtml = '';
        $highlightTitle = is_string($highlightTitle) ? trim($highlightTitle) : '';
        $highlightBody = is_string($highlightBody) ? trim($highlightBody) : '';
        if ($highlightTitle !== '' || $highlightBody !== '') {
            $highlightTitleEsc = self::esc($highlightTitle);
            $highlightBodyEsc = nl2br(self::esc($highlightBody), false);

            $highlightHtml = <<<HTML
<tr>
  <td style="padding:16px 24px 0 24px;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e5e7eb;background-color:#f9fafb;border-radius:16px;">
      <tr>
        <td style="padding:14px 16px;border-left:6px solid #111827;border-left:6px solid {{accent_color}};">
          <div style="font-family:Arial,sans-serif;font-size:12px;line-height:1.5;letter-spacing:0.08em;text-transform:uppercase;color:#6b7280;font-weight:700;">{$highlightTitleEsc}</div>
          <div style="margin-top:6px;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#111827;">{$highlightBodyEsc}</div>
        </td>
      </tr>
    </table>
  </td>
</tr>
HTML;
        }

        $bulletsHtml = '';
        if ($bulletsRows !== '') {
            $headingHtml = $sectionHeadingEsc !== ''
                ? <<<HTML
<tr><td style="padding:22px 24px 0 24px;font-family:Arial,sans-serif;font-size:18px;line-height:1.4;font-weight:700;color:#111827;">{$sectionHeadingEsc}</td></tr>
HTML
                : '';

            $bulletsHtml = <<<HTML
{$headingHtml}
<tr><td style="padding:14px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$bulletsRows}</table></td></tr>
HTML;
        }

        $closingHtml = $closingTextEsc !== ''
            ? <<<HTML
<tr><td style="padding:18px 24px 28px 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">{$closingTextEsc}</td></tr>
HTML
            : '';

        return <<<HTML
<!doctype html>
<html lang="en" dir="ltr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Email</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f7fb;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f5f7fb;">
    <tr>
      <td align="center" style="padding:24px 12px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;">
          <tr>
            <td style="border:1px solid #e5e7eb;border-radius:22px;overflow:hidden;background-color:#ffffff;box-shadow:0 18px 50px rgba(15,23,42,.10);">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                  <td style="padding:22px 24px 20px 24px;background-color:#111827;background-color:{{accent_color}};">
                    <div style="font-family:Arial,sans-serif;font-size:11px;line-height:1.4;letter-spacing:0.08em;text-transform:uppercase;color:#e5e7eb;font-weight:700;">{$eyebrowEsc}</div>
                    <div style="padding-top:8px;font-family:Arial,sans-serif;font-size:30px;line-height:1.15;font-weight:700;color:#ffffff;">{$headlineEsc}</div>
                  </td>
                </tr>
                <tr><td style="padding:24px 24px 0 24px;"><img src="{{gym_logo_url}}" alt="{{gym_name}} logo" style="display:block;max-width:180px;max-height:64px;width:auto;height:auto;border:0;"></td></tr>
                <tr><td style="padding:20px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.7;color:#111827;">{$greetingEsc}</td></tr>
                <tr><td style="padding:18px 24px 0 24px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="height:1px;background-color:#e5e7eb;font-size:0;line-height:0;">&nbsp;</td></tr></table></td></tr>
                <tr><td style="padding:16px 24px 0 24px;font-family:Arial,sans-serif;font-size:15px;line-height:1.8;color:#374151;">{$leadEsc}</td></tr>
                {$highlightHtml}
                <tr>
                  <td style="padding:18px 24px 0 24px;">
                    <table role="presentation" cellpadding="0" cellspacing="0">
                      <tr>
                        <td bgcolor="{{accent_color}}" style="border-radius:16px;background-color:#111827;background-color:{{accent_color}};">
                          <a href="{$ctaUrlEsc}" style="display:inline-block;padding:14px 18px;font-family:Arial,sans-serif;font-size:15px;font-weight:700;line-height:1;color:#ffffff;text-decoration:none;">{$ctaTextEsc}</a>
                        </td>
                      </tr>
                    </table>
                  </td>
                </tr>
                <tr><td style="padding:12px 24px 0 24px;font-family:Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {$ctaUrlEsc}</td></tr>
                {$bulletsHtml}
                {$closingHtml}
              </table>
            </td>
          </tr>
          <tr><td style="padding:16px 6px 0 6px;font-family:Arial,sans-serif;font-size:12px;line-height:1.7;color:#6b7280;">{$footerLineEsc}<br>{{gym_address}}<br><span style="color:#9ca3af;">&copy; {{year}} {{gym_name}}</span></td></tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * @return array<int, array{name: string, subject: string, html: string}>
     */
    public static function starterTemplates(): array
    {
        return [
            [
                'name' => 'Welcome — New member',
                'subject' => 'Welcome to {{gym_name}} — let’s get you started',
                'html' => self::buildBrandedEmailBlocks(
                    preheader: 'Welcome to {{gym_name}} — you’re officially in.',
                    eyebrow: 'Welcome',
                    headline: 'Welcome to {{gym_name}}',
                    greeting: 'Hi {{member_first_name}},',
                    lead: "You’re officially in. If you want, reply with your goal (strength, fat loss, consistency) and we’ll suggest a simple plan you can follow this week.",
                    bullets: [
                        'Show up once — momentum beats motivation.',
                        'Pick a simple goal for week 1 (e.g. 2 sessions).',
                        'Ask us anything — we’re here to help.',
                    ],
                    highlightTitle: 'Best next step',
                    highlightBody: 'Book your first session now. Getting it on the calendar makes it real.',
                    ctaText: 'See schedule',
                    ctaUrl: '{{gym_website}}',
                    footerLine: 'You’re receiving this because you just joined {{gym_name}}.'
                ),
            ],
            [
                'name' => 'Membership — Renewal successful',
                'subject' => 'Your membership renewed successfully',
                'html' => self::buildBrandedEmailBlocks(
                    preheader: 'Your membership has been renewed — thank you.',
                    eyebrow: 'Payment received',
                    headline: 'Membership renewed',
                    greeting: 'Hi {{member_first_name}},',
                    lead: "Your membership renewed successfully. Thanks for staying with us — let’s keep the streak going.",
                    bullets: [
                        'Want a plan? Reply with your goal and we’ll suggest a simple routine.',
                        'Try booking your sessions in advance to lock in the week.',
                    ],
                    highlightTitle: 'Keep the momentum',
                    highlightBody: 'Consistency compounds. Even one session this week is a win.',
                    ctaText: 'Book a session',
                    ctaUrl: '{{gym_website}}',
                    footerLine: 'Questions? Reply to this email and we’ll help.'
                ),
            ],
            [
                'name' => 'Membership — Expiring soon',
                'subject' => 'Your membership expires on {{membership_end_date}}',
                'html' => self::buildBrandedEmailBlocks(
                    preheader: 'Your membership expires soon — renew to keep access uninterrupted.',
                    eyebrow: 'Reminder',
                    headline: 'Your membership expires soon',
                    greeting: 'Hi {{member_first_name}},',
                    lead: "Your membership is currently set to end on {{membership_end_date}}. Renew now to keep your access uninterrupted.",
                    bullets: [
                        'Renew early to avoid last-minute surprises.',
                        'If you’re unsure which plan is best, reply and we’ll advise.',
                    ],
                    highlightTitle: 'Heads up',
                    highlightBody: 'If you already renewed, you can ignore this message.',
                    ctaText: 'Renew now',
                    ctaUrl: '{{gym_website}}',
                    footerLine: 'You’re receiving this because you’re a member of {{gym_name}}.'
                ),
            ],
            [
                'name' => 'Membership — Ended',
                'subject' => 'Your membership ended on {{membership_end_date}}',
                'html' => self::buildBrandedEmailBlocks(
                    preheader: 'We’d love to have you back whenever you’re ready.',
                    eyebrow: 'Account update',
                    headline: 'Your membership has ended',
                    greeting: 'Hi {{member_first_name}},',
                    lead: "Your membership ended on {{membership_end_date}}. We’d love to have you back — restarting is quick.",
                    bullets: [
                        'Reply if you want help choosing the right plan.',
                        'We can suggest a simple restart plan to get momentum back.',
                    ],
                    highlightTitle: 'No judgement',
                    highlightBody: 'If life got busy, restarting with 2 sessions/week is a great baseline.',
                    ctaText: 'Restart membership',
                    ctaUrl: '{{gym_website}}',
                    footerLine: 'Need help? Reply to this email and our team will assist.'
                ),
            ],
            [
                'name' => 'Announcement — General update',
                'subject' => 'A quick update from {{gym_name}}',
                'html' => self::starterEmailHtml(),
            ],
        ];
    }

    /**
     * Starter templates for software-admin Reach (platform -> gym owners).
     *
     * @return array<int, array{name: string, subject: string, html: string}>
     */
    public static function adminStarterTemplates(): array
    {
        return [
            [
                'name' => 'Platform Announcement',
                'subject' => 'A quick update from {{platform_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'An update from {{platform_name}} for {{gym_name}}',
                    eyebrow: 'Platform update',
                    headline: 'A quick update for {{gym_name}}',
                    greeting: 'Hi {{owner_first_name}},',
                    lead: 'We’ve shipped improvements designed to help you retain members and keep operations smooth — with less admin work.',
                    bullets: [
                        'Faster day-to-day workflows and fewer clicks for common tasks.',
                        'Better member communication foundations (simple, effective, repeatable).',
                        'Small UX improvements that add up over time.',
                    ],
                    highlightTitle: 'Retention mindset',
                    highlightBody: 'One clear message + one clear action performs best. Keep it short and human.',
                    ctaText: 'Open dashboard',
                    ctaUrl: '#',
                    footerLine: 'You’re receiving this because you’re the owner of {{gym_name}} on {{platform_name}}.'
                ),
            ],
            [
                'name' => 'Welcome — New Gym Owner',
                'subject' => 'Welcome to {{platform_name}} — let’s get your first win',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'Welcome to {{platform_name}} — a quick setup checklist to get value fast.',
                    eyebrow: 'Welcome',
                    headline: 'Let’s get {{gym_name}} set up',
                    greeting: 'Hi {{owner_first_name}},',
                    lead: 'Welcome to {{platform_name}}. Here’s the fastest path to real value (and happier members) in the first week.',
                    bullets: [
                        'Finish your gym profile so your branding is consistent everywhere.',
                        'Add staff users so your team can operate without sharing logins.',
                        'Enable Reach and start with one simple template: one message, one action.',
                    ],
                    highlightTitle: 'Pro tip',
                    highlightBody: 'The best retention lever is consistency. Automations help you stay consistent without extra work.',
                    ctaText: 'Continue setup',
                    ctaUrl: '#',
                    footerLine: 'You’re receiving this because you’re setting up {{gym_name}} on {{platform_name}}.'
                ),
            ],
            [
                'name' => 'Subscription Reminder',
                'subject' => '{{platform_name}} subscription check-in for {{gym_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'A quick subscription check-in for {{gym_name}}.',
                    eyebrow: 'Subscription',
                    headline: 'Subscription check-in',
                    greeting: 'Hi {{owner_first_name}},',
                    lead: 'A quick reminder to review your current setup so you’re getting the best ROI from {{platform_name}}.',
                    bullets: [
                        'Keep member comms simple: one message, one action, sent consistently.',
                        'Use reporting weekly to spot churn risk early (attendance drop-offs).',
                        'Make it easy for staff to operate (reduce friction, increase follow-through).',
                    ],
                    highlightTitle: 'If you’re stuck',
                    highlightBody: 'Reply to this email with your #1 operational headache — we’ll suggest the quickest fix inside the platform.',
                    ctaText: 'Review settings',
                    ctaUrl: '#',
                    footerLine: 'You’re receiving this because you’re the owner of {{gym_name}} on {{platform_name}}.'
                ),
            ],
            [
                'name' => 'Feature Announcement',
                'subject' => 'New in {{platform_name}}: {{feature_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'A new feature is available in {{platform_name}} for {{gym_name}}.',
                    eyebrow: 'New feature',
                    headline: 'New: {{feature_name}}',
                    greeting: 'Hi {{owner_first_name}},',
                    lead: 'We’ve introduced a new feature designed to save time and improve member experience at {{gym_name}}.',
                    bullets: [
                        'Clear benefit statement (what it improves, what it removes).',
                        'Low-effort adoption path (set it once, it keeps working).',
                        'Measurable outcome (time saved, fewer missed follow-ups).',
                    ],
                    highlightTitle: 'Make it stick',
                    highlightBody: 'Roll it out with one small process change for staff — habits beat announcements.',
                    ctaText: 'Try it now',
                    ctaUrl: '#',
                    footerLine: 'You’re receiving this because you’re the owner of {{gym_name}} on {{platform_name}}.'
                ),
            ],
            self::gymInvitationTemplate(),
        ];
    }

    public const GYM_INVITATION_TEMPLATE_NAME = 'Gym Invitation';

    /**
     * The email Admin → Gyms → Invite gym picks first. Its button carries
     * {{invite_url}}, the one link that gets the invited address through
     * /register while signups are closed.
     *
     * @return array{name: string, subject: string, html: string}
     */
    public static function gymInvitationTemplate(): array
    {
        return [
            'name' => self::GYM_INVITATION_TEMPLATE_NAME,
            'subject' => 'You’re invited to set up {{gym_name}} on {{platform_name}}',
            'html' => file_get_contents(__DIR__.'/../../resources/emails/gym-invitation.html'),
        ];
    }

    public static function isOriginalGymInvitationHtml(string $html): bool
    {
        // Fingerprint previous shipped starters, normalising Windows/Linux line endings.
        // A name or editor-state check alone can overwrite manually edited HTML.
        return in_array(hash('sha256', str_replace("\r\n", "\n", trim($html))), [
            '1c2c7f70d0dcecb1854bd0ac21b64993848982fdb3c393cfcb7ed0c4d8dfb9d7',
            '8d365a995a036af64dced5e86dc987609452d16508ad340e1c4aa5d757c451ce',
            'c4eaeffd9f607190c90e01129fc57455d4699a1a2f160a4be7c0e8d39be26760',
            '51c178d9fb614fa76cb01479524aeb56c4cb86c643a644ea222ff190fa2fca6d',
            'cca0ed2c408eb25ffbe22978eacec2fd8ddcbe7d716c31f8b35ae1c879812c51',
        ], true);
    }

    /**
     * Default templates for gym-owner automations (gym -> members/staff).
     *
     * These are created automatically so Automations can be usable out of the box.
     *
     * @return array<int, array{automation_key: string, name: string, subject: string, html: string}>
     */
    public static function gymAutomationTemplates(): array
    {
        return [
            [
                'automation_key' => EmailLog::TYPE_STAFF_INVITE,
                'name' => 'Automation — Staff invitation',
                'subject' => 'You’re invited to {{gym_name}} — staff access',
                'html' => self::buildBrandedEmailBlocks(
                    preheader: 'You’ve been invited to join {{gym_name}}',
                    eyebrow: 'Staff invite',
                    headline: 'You’re invited to join {{gym_name}}',
                    greeting: 'Hi {{invited_first_name}},',
                    lead: 'You’ve been invited by {{invited_by_email}} to join {{gym_name}} on {{platform_name}} as {{invited_role}}. Accept your invitation before the expiry time below.',
                    bullets: [
                        'Accept invite: {{invite_accept_url}}',
                        'Email: {{invited_email}}',
                        'Role: {{invited_role}}',
                        'Invite expires: {{invite_expires_at}}',
                    ],
                    highlightTitle: 'Next step',
                    highlightBody: 'Set your password when you open the invite link.',
                    ctaText: 'Accept invitation',
                    ctaUrl: '{{invite_accept_url}}',
                    footerLine: 'If you weren’t expecting this invite, you can ignore this email.'
                ),
            ],
        ];
    }

    /**
     * Default templates for platform-level automations (software admin -> gym owners).
     *
     * These are created automatically so Automations can be usable out of the box.
     *
     * @return array<int, array{automation_key: string, name: string, subject: string, html: string}>
     */
    public static function adminAutomationTemplates(): array
    {
        return [
            [
                'automation_key' => 'gym_welcome',
                'name' => 'Automation - Gym welcome email',
                'subject' => 'Welcome to {{platform_name}} - activate your 1-month trial for {{gym_name}}',
                'html' => self::buildPlatformAutomationWelcomeEmail(),
            ],
            [
                'automation_key' => 'signup_form',
                'name' => 'Automation - Signup form link',
                'subject' => 'Action required: complete your {{gym_name}} setup',
                'html' => self::buildPlatformAutomationSignupEmail(),
            ],
            [
                'automation_key' => 'registration_otp',
                'name' => 'Automation - Registration OTP',
                'subject' => 'Your verification code for {{platform_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'Use this verification code to continue setup.',
                    eyebrow: 'Secure verification',
                    headline: 'Your verification code for {{platform_name}}',
                    greeting: 'Hello {{owner_first_name}},',
                    lead: 'Use this one-time verification code to continue your gym setup and confirm your email address.',
                    bullets: [
                        'Verification code: {{registration_otp_code}}',
                        'Expires in {{registration_otp_expires_in_minutes}} minutes.',
                        'Never share this code with anyone.',
                    ],
                    highlightTitle: 'Next step',
                    highlightBody: 'Return to the registration wizard and enter the code exactly as shown.',
                    ctaText: 'Continue setup',
                    ctaUrl: '{{signup_form_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Verification checklist',
                    closingText: 'If you did not request this code, you can ignore this email.'
                ),
            ],
            [
                'automation_key' => 'registration_callback_success',
                'name' => 'Automation - Registration callback success',
                'subject' => 'Registration confirmed for {{gym_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'Registration confirmed for {{gym_name}}.',
                    eyebrow: 'Registration update',
                    headline: 'Registration confirmed for {{gym_name}}',
                    greeting: 'Hello {{owner_first_name}},',
                    lead: 'Your card setup was confirmed successfully and your registration details are now ready for onboarding review.',
                    bullets: [
                        'Owner: {{owner_full_name}}',
                        'Gym: {{gym_name}}',
                        'Selected package: {{package_name}}',
                        'Callback time: {{callback_occurred_at}}',
                    ],
                    highlightTitle: 'Next step',
                    highlightBody: 'You can continue onboarding from your dashboard while we finalise the rest of your setup.',
                    ctaText: 'Open dashboard',
                    ctaUrl: '{{action_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Confirmation details',
                    closingText: 'If anything looks wrong, reply to this email and our team will help quickly.'
                ),
            ],
            [
                'automation_key' => 'registration_callback_failure',
                'name' => 'Automation - Registration callback failure',
                'subject' => 'Action needed: registration issue for {{gym_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'Registration issue for {{gym_name}}.',
                    eyebrow: 'Action required',
                    headline: 'Registration issue for {{gym_name}}',
                    greeting: 'Hello {{owner_first_name}},',
                    lead: 'We could not confirm the registration checkout callback yet. No charge was taken, but your setup still needs attention.',
                    bullets: [
                        'Owner: {{owner_full_name}}',
                        'Gym: {{gym_name}}',
                        'Selected package: {{package_name}}',
                        'System message: {{callback_user_message}}',
                    ],
                    highlightTitle: 'Next step',
                    highlightBody: 'Return to the package step and try card setup again, or reply to this email if you need help.',
                    ctaText: 'Review billing setup',
                    ctaUrl: '{{billing_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Issue summary',
                    closingText: 'If you already resolved this, you can ignore this message.'
                ),
            ],
            [
                'automation_key' => 'onboarding_reminder',
                'name' => 'Automation - Onboarding reminder',
                'subject' => 'Reminder: complete onboarding for {{gym_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'Complete onboarding for {{gym_name}}.',
                    eyebrow: 'Reminder',
                    headline: 'Complete onboarding for {{gym_name}}',
                    greeting: 'Hello {{owner_first_name}},',
                    lead: 'A few final setup tasks are still outstanding. Completing onboarding will activate the right defaults and prepare your account for launch.',
                    bullets: [
                        'Finish your gym profile and branding.',
                        'Review plans and billing setup.',
                        'Invite staff and confirm permissions.',
                        'Check kiosks, check-in, and operational settings.',
                    ],
                    highlightTitle: 'Why this matters',
                    highlightBody: 'Complete onboarding to avoid delays when your team begins using the platform.',
                    ctaText: 'Complete onboarding',
                    ctaUrl: '{{signup_form_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Outstanding steps',
                    closingText: 'If you need help with any step, reply to this email and we will guide you through it.'
                ),
            ],
            [
                'automation_key' => 'cluster_heartbeat_alert',
                'name' => 'Automation - Cluster heartbeat alert',
                'subject' => '[Cluster] {{cluster_alert_subject_suffix}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: 'A cluster node requires attention.',
                    eyebrow: 'Cluster alert',
                    headline: 'Cluster heartbeat alert',
                    greeting: 'Hello team,',
                    lead: 'A cluster node requires attention based on heartbeat monitoring.',
                    bullets: [
                        'Node: {{cluster_node_name}}',
                        'Region: {{cluster_node_region}}',
                        'Health status: {{cluster_health_status}}',
                        'Outage started: {{cluster_outage_started_at}}',
                    ],
                    highlightTitle: 'Alert summary',
                    highlightBody: '{{cluster_alert_summary}}',
                    ctaText: 'Open cluster dashboard',
                    ctaUrl: '{{action_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Incident details',
                    closingText: 'This template is used for operational alerts and recoveries.'
                ),
            ],
            [
                'automation_key' => 'membership_activated',
                'name' => 'Automation - Membership activated',
                'subject' => '{{gym_name}} trial activated on {{platform_name}}',
                'html' => self::buildPlatformEmailBlocks(
                    preheader: '{{gym_name}} trial activated on {{platform_name}}.',
                    eyebrow: 'Membership active',
                    headline: '{{gym_name}} trial activated on {{platform_name}}',
                    greeting: 'Hello {{owner_first_name}},',
                    lead: 'Your onboarding is complete and the trial is now active. You can continue setup, invite staff, and start using the platform immediately.',
                    bullets: [
                        'Package: {{package_name}}',
                        'Trial length: {{trial_days}} days',
                        'Trial end date: {{trial_end_date}}',
                        'Activated at: {{membership_activated_at}}',
                    ],
                    highlightTitle: 'Next step',
                    highlightBody: 'Open your dashboard and continue setup whenever you are ready.',
                    ctaText: 'Open dashboard',
                    ctaUrl: '{{action_url}}',
                    footerLine: '{{platform_name}}',
                    sectionHeading: 'Activation details',
                    closingText: 'Need help? Reply to this email and our team will help quickly.'
                ),
            ],
        ];

        $welcomeHtml = <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Welcome</title>
  <style>
    body { margin: 0; padding: 0; background: #f5f7fb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
    .wrap { padding: 24px 12px; }
    .card { max-width: 640px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 18px; overflow: hidden; }
    .header { padding: 22px 22px 16px 22px; background: #2563eb; color: #ffffff; }
    .header .eyebrow { letter-spacing: .12em; font-size: 12px; text-transform: uppercase; opacity: .8; }
    .header .title { margin-top: 8px; font-size: 22px; font-weight: 800; }
    .content { padding: 22px; color: #111827; }
    .content p { margin: 0 0 14px 0; color: #374151; line-height: 1.7; }
    .content h3 { margin: 18px 0 10px 0; font-size: 16px; font-weight: 800; color: #111827; }
    .content ul { margin: 8px 0 14px 18px; padding: 0; color: #374151; line-height: 1.7; }
    .content li { margin: 0 0 8px 0; }
    .btn { display: inline-block; background: #2563eb; color: #ffffff !important; text-decoration: none; padding: 14px 18px; border-radius: 14px; font-weight: 800; }
    .footer { padding: 16px 22px; background: #f9fafb; color: #6b7280; font-size: 12px; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <div class="header">
        <div class="eyebrow">Welcome</div>
        <div class="title">Welcome to {{platform_name}} — next steps for {{gym_name}}</div>
      </div>
      <div class="content">
        <p style="margin-bottom:18px;"><img src="{{gym_logo_url}}" alt="{{gym_name}} logo" style="max-width:180px;max-height:64px;height:auto;width:auto;"></p>
        <p><strong>Hello {{owner_first_name}},</strong></p>
        <p>Welcome to <strong>{{platform_name}}</strong>. Your account for <strong>{{gym_name}}</strong> has been created and your onboarding workspace is ready.</p>

        <p style="margin:14px 0;padding:12px 14px;border:1px solid #dbeafe;background:#eff6ff;border-radius:10px;color:#1e3a8a;">
          <strong>Important:</strong> Your trial is not active yet. To enable the 1-month trial features, go to Billing and select <strong>Trial Plan</strong>.
        </p>

        <p><a class="btn" href="{{billing_url}}">Go to Billing and start 1-month trial</a></p>
        <p style="font-size:13px;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {{billing_url}}</p>

        <h3>Next Step</h3>
        <p>Please complete your gym setup form so we can finalise your profile and apply your operational defaults.</p>
        <p><a class="btn" href="{{signup_form_url}}">Complete gym setup</a></p>
        <p style="font-size:13px;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {{signup_form_url}}</p>

        <h3>Recommended first actions</h3>
        <ul>
          <li><strong>Confirm your gym profile</strong> — business details, contact information, and branding.</li>
          <li><strong>Set up your plans</strong> — configure memberships and pricing tiers.</li>
          <li><strong>Invite your team</strong> — add staff users and permissions.</li>
          <li><strong>Enable operations</strong> — configure kiosks, check-in options, and key settings.</li>
        </ul>
        <p>If you need assistance at any stage, simply reply to this email and our team will help you quickly.</p>
      </div>
      <div class="footer">
        {{platform_name}} • &copy; {{year}} {{platform_name}}
      </div>
    </div>
  </div>
</body>
</html>
HTML;

        $signupHtml = <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Complete setup</title>
  <style>
    body { margin: 0; padding: 0; background: #f5f7fb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
    .wrap { padding: 24px 12px; }
    .card { max-width: 640px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 18px; overflow: hidden; }
    .header { padding: 22px; background: #2563eb; color: #ffffff; }
    .header .eyebrow { letter-spacing: .12em; font-size: 12px; text-transform: uppercase; opacity: .8; }
    .header .title { margin-top: 8px; font-size: 22px; font-weight: 800; }
    .content { padding: 22px; color: #111827; }
    .content p { margin: 0 0 14px 0; color: #374151; line-height: 1.7; }
    .content h3 { margin: 18px 0 10px 0; font-size: 16px; font-weight: 800; color: #111827; }
    .content ul { margin: 8px 0 14px 18px; padding: 0; color: #374151; line-height: 1.7; }
    .content li { margin: 0 0 8px 0; }
    .btn { display: inline-block; background: #2563eb; color: #ffffff !important; text-decoration: none; padding: 14px 18px; border-radius: 14px; font-weight: 800; }
    .footer { padding: 16px 22px; background: #f9fafb; color: #6b7280; font-size: 12px; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <div class="header">
        <div class="eyebrow">Action required</div>
        <div class="title">Complete your gym setup</div>
      </div>
      <div class="content">
        <p style="margin-bottom:18px;"><img src="{{gym_logo_url}}" alt="{{gym_name}} logo" style="max-width:180px;max-height:64px;height:auto;width:auto;"></p>
        <p>Hello {{owner_first_name}},</p>
        <p>This is a quick reminder to complete the setup form for <strong>{{gym_name}}</strong>. This allows us to finalise your onboarding and ensure your account is configured correctly.</p>
        <p><a class="btn" href="{{signup_form_url}}">Open setup form</a></p>
        <p style="font-size:13px;color:#6b7280;">If the button does not open, copy and paste this URL into your browser: {{signup_form_url}}</p>

        <h3>What to prepare</h3>
        <ul>
          <li><strong>Business profile details</strong> — address, contact, and branding.</li>
          <li><strong>Membership configuration</strong> — plans and pricing structure.</li>
          <li><strong>Staff setup</strong> — user access for your team.</li>
          <li><strong>Operational preferences</strong> — check-in and kiosk settings.</li>
        </ul>
        <p>If you have already submitted the form, no further action is required. If not, please complete it at your earliest convenience.</p>
      </div>
      <div class="footer">
        {{platform_name}} • &copy; {{year}} {{platform_name}}
      </div>
    </div>
  </div>
</body>
</html>
HTML;

        return [
            [
                'automation_key' => 'gym_welcome',
                'name' => 'Automation — Gym welcome email',
                'subject' => 'Welcome to {{platform_name}} — activate your 1-month trial for {{gym_name}}',
                'html' => self::buildPlatformAutomationWelcomeEmail(),
            ],
            [
                'automation_key' => 'signup_form',
                'name' => 'Automation — Signup form link',
                'subject' => 'Action required: complete your {{gym_name}} setup',
                'html' => self::buildPlatformAutomationSignupEmail(),
            ],
        ];
    }

    private static function buildPlatformEmail(
        string $preheader,
        string $eyebrow,
        string $headline,
        string $greeting,
        string $lead,
        array $bullets,
        ?string $highlightTitle,
        ?string $highlightBody,
        string $ctaText,
        string $ctaUrl,
        string $footerLine
    ): string {
        $accentHex = '#2563eb';

        $preheaderEsc = self::esc($preheader);
        $eyebrowEsc = self::esc($eyebrow);
        $headlineEsc = self::esc($headline);
        $greetingEsc = self::esc($greeting);
        $leadEsc = self::esc($lead);
        $ctaTextEsc = self::esc($ctaText);
        $ctaUrlEsc = self::esc($ctaUrl !== '' ? $ctaUrl : '#');
        $footerLineEsc = self::esc($footerLine);

        $bulletsRows = '';
        foreach ($bullets as $bullet) {
            $bullet = is_string($bullet) ? trim($bullet) : '';
            if ($bullet === '') {
                continue;
            }

            $bulletEsc = self::esc($bullet);

            $bulletsRows .= <<<HTML
<tr>
  <td style="padding:0 0 10px 0;vertical-align:top;width:26px;">
    <div class="reach-check" style="background:{$accentHex};">&check;</div>
  </td>
  <td style="padding:0 0 10px 0;color:#374151;font-size:15px;line-height:1.65;">{$bulletEsc}</td>
</tr>
HTML;
        }

        $highlightHtml = '';
        $highlightTitle = is_string($highlightTitle) ? trim($highlightTitle) : '';
        $highlightBody = is_string($highlightBody) ? trim($highlightBody) : '';
        if ($highlightTitle !== '' || $highlightBody !== '') {
            $highlightTitleEsc = self::esc($highlightTitle);
            $highlightBodyEsc = self::esc($highlightBody);

            $highlightHtml = <<<HTML
<tr>
  <td style="padding:0 26px 18px 26px;" class="px">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-radius:16px;overflow:hidden;border:1px solid #e5e7eb;background:#f9fafb;">
      <tr>
        <td style="padding:16px 16px 14px 16px;border-left:6px solid {$accentHex};">
          <div style="font-size:13px;letter-spacing:.12em;text-transform:uppercase;color:#6b7280;font-weight:800;">{$highlightTitleEsc}</div>
          <div style="margin-top:6px;font-size:15px;line-height:1.65;color:#111827;">{$highlightBodyEsc}</div>
        </td>
      </tr>
    </table>
  </td>
</tr>
HTML;
        }

        return <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Email</title>
  <style>
    body { margin: 0; padding: 0; background: #f5f7fb; }
    table { border-collapse: collapse; }
    a { color: inherit; }

    .reach-accent { background: {$accentHex}; }
    .reach-pill {
      display: inline-block;
      padding: 6px 10px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 800;
      letter-spacing: .12em;
      text-transform: uppercase;
      color: {$accentHex};
      background: rgba(37, 99, 235, 0.08);
    }
    .reach-btn {
      display: inline-block;
      padding: 14px 18px;
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
      font-size: 15px;
      font-weight: 800;
      line-height: 1;
      color: #ffffff !important;
      text-decoration: none;
      border-radius: 16px;
      background: {$accentHex};
    }

    .reach-check {
      width: 18px;
      height: 18px;
      border-radius: 999px;
      background: {$accentHex};
      color: #ffffff;
      font-size: 12px;
      line-height: 18px;
      text-align: center;
      font-weight: 800;
    }

    @media only screen and (max-width: 640px) {
      .container { width: 100% !important; }
      .px { padding-left: 18px !important; padding-right: 18px !important; }
      .h1 { font-size: 24px !important; }
    }
  </style>
</head>
<body style="margin:0;padding:0;background:#f5f7fb;">
  <div style="display:none;font-size:1px;color:#f5f7fb;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;">{$preheaderEsc}</div>

  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f5f7fb;">
    <tr>
      <td align="center" style="padding:26px 12px;">
        <table role="presentation" class="container" width="640" cellspacing="0" cellpadding="0" border="0" style="width:640px;max-width:640px;">
          <tr>
            <td style="padding:0 0 14px 0;">
              <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.4;color:#6b7280;">
                <span style="font-weight:900;color:#111827;">{{platform_name}}</span>
                <span style="padding:0 10px;color:#d1d5db;">•</span>
                <span class="reach-pill">{$eyebrowEsc}</span>
              </div>
              <div style="margin-top:6px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.4;color:#9ca3af;">
                For <span style="font-weight:800;color:#111827;">{{gym_name}}</span>
              </div>
            </td>
          </tr>

          <tr>
            <td style="border-radius:22px;overflow:hidden;border:1px solid #e5e7eb;background:#ffffff;box-shadow:0 18px 50px rgba(15,23,42,.10);">
              <div class="reach-accent" style="height:8px;background:{$accentHex};"></div>

              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                <tr>
                  <td style="padding:26px 26px 10px 26px;" class="px">
                    <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.65;color:#111827;">{$greetingEsc}</div>
                    <h1 class="h1" style="margin:12px 0 0 0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:32px;line-height:1.12;color:#0b1220;letter-spacing:-.03em;">{$headlineEsc}</h1>
                    <div style="margin-top:10px;height:1px;background:#e5e7eb;"></div>
                  </td>
                </tr>

                <tr>
                  <td style="padding:14px 26px 6px 26px;" class="px">
                    <p style="margin:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#374151;font-size:15px;line-height:1.8;">{$leadEsc}</p>
                  </td>
                </tr>

                <tr>
                  <td style="padding:10px 26px 8px 26px;" class="px">
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                      {$bulletsRows}
                    </table>
                  </td>
                </tr>

                {$highlightHtml}

                <tr>
                  <td style="padding:8px 26px 28px 26px;" class="px">
                    <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                      <tr>
                        <td bgcolor="{$accentHex}" style="border-radius:16px;background:{$accentHex};">
                          <a href="{$ctaUrlEsc}" class="reach-btn" style="background:{$accentHex};">{$ctaTextEsc}</a>
                        </td>
                      </tr>
                    </table>

                    <div style="margin-top:14px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">
                      Questions? Reply to this email and we’ll help.
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <tr>
            <td style="padding:16px 6px 0 6px;">
              <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:1.7;color:#6b7280;">
                {$footerLineEsc}<br>
                <span style="color:#9ca3af;">&copy; {{year}} {{platform_name}}</span>
              </div>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    private static function buildBrandedEmail(
        string $preheader,
        string $eyebrow,
        string $headline,
        string $greeting,
        string $lead,
        array $bullets,
        ?string $highlightTitle,
        ?string $highlightBody,
        string $ctaText,
        string $ctaUrl,
        string $footerLine
    ): string {
        $preheaderEsc = self::esc($preheader);
        $eyebrowEsc = self::esc($eyebrow);
        $headlineEsc = self::esc($headline);
        $greetingEsc = self::esc($greeting);
        $leadEsc = self::esc($lead);
        $ctaTextEsc = self::esc($ctaText);
        $ctaUrlEsc = self::esc($ctaUrl !== '' ? $ctaUrl : '#');
        $footerLineEsc = self::esc($footerLine);

        $bulletsRows = '';
        foreach ($bullets as $bullet) {
            $bullet = is_string($bullet) ? trim($bullet) : '';
            if ($bullet === '') {
                continue;
            }

            $bulletEsc = self::esc($bullet);

            $bulletsRows .= <<<HTML
<tr>
  <td style="padding:0 0 10px 0;vertical-align:top;width:26px;">
    <div class="reach-check" style="background:#111827;background:{{accent_color}};">&check;</div>
  </td>
  <td style="padding:0 0 10px 0;color:#374151;font-size:15px;line-height:1.65;">{$bulletEsc}</td>
</tr>
HTML;
        }

        $highlightHtml = '';
        $highlightTitle = is_string($highlightTitle) ? trim($highlightTitle) : '';
        $highlightBody = is_string($highlightBody) ? trim($highlightBody) : '';
        if ($highlightTitle !== '' || $highlightBody !== '') {
            $highlightTitleEsc = self::esc($highlightTitle);
            $highlightBodyEsc = self::esc($highlightBody);

            $highlightHtml = <<<HTML
<tr>
  <td style="padding:0 26px 18px 26px;" class="px">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-radius:16px;overflow:hidden;border:1px solid #e5e7eb;background:#f9fafb;">
      <tr>
        <td style="padding:16px 16px 14px 16px;border-left:6px solid #111827;border-left:6px solid {{accent_color}};">
          <div style="font-size:13px;letter-spacing:.12em;text-transform:uppercase;color:#6b7280;font-weight:800;">{$highlightTitleEsc}</div>
          <div style="margin-top:6px;font-size:15px;line-height:1.65;color:#111827;">{$highlightBodyEsc}</div>
        </td>
      </tr>
    </table>
  </td>
</tr>
HTML;
        }

        return <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Email</title>
  <style>
    /* Base styles (also used by the in-app editor preview). */
    body { margin: 0; padding: 0; background: #f5f7fb; }
    table { border-collapse: collapse; }
    a { color: inherit; }

    .reach-accent { background: #2563eb; }
    .reach-pill {
      display: inline-block;
      padding: 6px 10px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 800;
      letter-spacing: .12em;
      text-transform: uppercase;
      color: #2563eb;
      background: rgba(37, 99, 235, 0.08);
    }
    .reach-btn {
      display: inline-block;
      padding: 14px 18px;
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
      font-size: 15px;
      font-weight: 800;
      line-height: 1;
      color: #ffffff !important;
      text-decoration: none;
      border-radius: 16px;
      background: #2563eb;
    }

    .reach-check {
      width: 18px;
      height: 18px;
      border-radius: 999px;
      background: #2563eb;
      color: #ffffff;
      font-size: 12px;
      line-height: 18px;
      text-align: center;
      font-weight: 800;
    }

    @media only screen and (max-width: 640px) {
      .container { width: 100% !important; }
      .px { padding-left: 18px !important; padding-right: 18px !important; }
      .h1 { font-size: 24px !important; }
    }
  </style>
</head>
<body style="margin:0;padding:0;background:#f5f7fb;">
  <div style="display:none;font-size:1px;color:#f5f7fb;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;">{$preheaderEsc}</div>

  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f5f7fb;">
    <tr>
      <td align="center" style="padding:26px 12px;">
        <table role="presentation" class="container" width="640" cellspacing="0" cellpadding="0" border="0" style="width:640px;max-width:640px;">
          <tr>
            <td style="padding:0 0 14px 0;">
              <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                <tr>
                  <td style="padding:0 0 12px 0;">
                    <img src="{{gym_logo_url}}" alt="{{gym_name}}" style="width:300px;height:190px;object-fit:contain;display:block;" width="300" height="190">
                  </td>
                </tr>
                <tr>
                  <td>
                    <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.4;color:#6b7280;">
                      <span style="font-weight:900;color:#111827;">{{gym_name}}</span>
                      <span style="padding:0 10px;color:#d1d5db;">•</span>
                      <span class="reach-pill" style="color:#111827;background:rgba(17, 24, 39, 0.08);">{$eyebrowEsc}</span>
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <tr>
            <td style="border-radius:22px;overflow:hidden;border:1px solid #e5e7eb;background:#ffffff;box-shadow:0 18px 50px rgba(15,23,42,.10);">
              <!-- Accent strip -->
              <div class="reach-accent" style="height:8px;background:#111827;background:{{accent_color}};"></div>

              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                <tr>
                  <td style="padding:26px 26px 10px 26px;" class="px">
                    <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.65;color:#111827;">{$greetingEsc}</div>
                    <h1 class="h1" style="margin:12px 0 0 0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:32px;line-height:1.12;color:#0b1220;letter-spacing:-.03em;">{$headlineEsc}</h1>
                    <div style="margin-top:10px;height:1px;background:#e5e7eb;"></div>
                  </td>
                </tr>

                <tr>
                  <td style="padding:14px 26px 6px 26px;" class="px">
                    <p style="margin:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#374151;font-size:15px;line-height:1.8;">{$leadEsc}</p>
                  </td>
                </tr>

                <tr>
                  <td style="padding:10px 26px 8px 26px;" class="px">
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                      {$bulletsRows}
                    </table>
                  </td>
                </tr>

                {$highlightHtml}

                <tr>
                  <td style="padding:8px 26px 28px 26px;" class="px">
                    <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                      <tr>
                        <td bgcolor="{{accent_color}}" style="border-radius:16px;background:#111827;background:{{accent_color}};">
                          <a href="{$ctaUrlEsc}" class="reach-btn" style="background:#111827;background:{{accent_color}};">{$ctaTextEsc}</a>
                        </td>
                      </tr>
                    </table>

                    <div style="margin-top:14px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.7;color:#6b7280;">
                      Questions? Reply to this email or contact us at <span style="white-space:nowrap;font-weight:700;">{{gym_email}}</span>.
                    </div>
                    <div style="margin-top:10px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:1.7;color:#9ca3af;">
                      Tip: keep emails short. One message, one action.
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <tr>
            <td style="padding:16px 6px 0 6px;">
              <div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:1.7;color:#6b7280;">
                {$footerLineEsc}<br>
                {{gym_address}}<br>
                <span style="color:#9ca3af;">&copy; {{year}} {{gym_name}}</span>
              </div>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * @return array<int, array{name: string, subject: string, html: string}>
     */
    private static function defaultDefinitionsForScope(?int $gymId): array
    {
        return $gymId === null
            ? array_merge(self::adminStarterTemplates(), self::adminAutomationTemplates())
            : array_merge(self::starterTemplates(), self::gymAutomationTemplates());
    }

    public static function canonicalTemplateName(string $name): string
    {
        $normalized = trim($name);
        $normalized = str_replace(["\u{00A0}", "\u{2007}", "\u{202F}"], ' ', $normalized);
        $normalized = str_replace(["\u{2014}", "\u{2013}", 'â€”', 'â€“'], ' - ', $normalized);
        $normalized = preg_replace('/\s+-\s+/', ' - ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * @return array<int, string>
     */
    public static function templateNameVariants(string $name): array
    {
        $canonical = self::canonicalTemplateName($name);
        $variants = [
            trim($name),
            $canonical,
        ];

        if (str_contains($canonical, ' - ')) {
            foreach ([' — ', ' – ', ' â€” ', ' â€“ '] as $separator) {
                $variants[] = str_replace(' - ', $separator, $canonical);
            }
        }

        $variants = array_map(static fn ($value) => trim((string) $value), $variants);
        $variants = array_values(array_unique(array_filter($variants, static fn ($value) => $value !== '')));

        return $variants;
    }

    /**
     * @return array{name: string, subject: string, html: string}|null
     */
    public static function defaultDefinitionForTemplateScope(?int $gymId, string $name): ?array
    {
        $canonicalName = self::canonicalTemplateName($name);

        foreach (self::defaultDefinitionsForScope($gymId) as $definition) {
            if (self::canonicalTemplateName((string) ($definition['name'] ?? '')) === $canonicalName) {
                return [
                    'name' => (string) $definition['name'],
                    'subject' => (string) $definition['subject'],
                    'html' => (string) $definition['html'],
                ];
            }
        }

        return null;
    }

    public static function fallbackSubjectForTemplate(?int $gymId, ?string $name): ?string
    {
        $templateName = trim((string) ($name ?? ''));
        if ($templateName === '') {
            return null;
        }

        $definition = self::defaultDefinitionForTemplateScope($gymId, $templateName);
        $subject = trim((string) ($definition['subject'] ?? ''));

        return $subject !== '' ? $subject : $templateName;
    }

    public static function defaultTemplateNeedsBlockUpgrade(?int $gymId, string $name, ?string $html): bool
    {
        if (self::defaultDefinitionForTemplateScope($gymId, $name) === null) {
            return false;
        }

        $html = is_string($html) ? trim($html) : '';
        if ($html === '') {
            return false;
        }

        foreach ([
            '.wrap { padding: 24px 12px; }',
            '.card { max-width: 640px;',
            '.header .eyebrow',
            '.content h3',
            'display:none;overflow:hidden;opacity:0;max-height:0;max-width:0;font-size:1px;line-height:1px;',
            '.reach-pill {',
            '.reach-btn {',
            '.reach-check {',
            'class="reach-pill"',
            'class="reach-btn"',
            'class="reach-check"',
            'class="container"',
            'class="px"',
            'class="h1"',
            '<!-- Accent strip -->',
            'display:inline-block;padding:6px 10px;border-radius:999px;background-color:#dbeafe;color:#1d4ed8;font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;',
            'display:inline-block;margin-left:10px;padding:6px 10px;border-radius:999px;background-color:#f3f4f6;border:1px solid #e5e7eb;color:#111827;font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;',
            'padding:20px 24px 22px 24px;background-color:#2563eb;',
            'padding:20px 24px 22px 24px;background-color:#111827;background-color:{{accent_color}};',
            'height:8px;background-color:#2563eb;font-size:0;line-height:0;',
            'height:8px;background-color:#111827;background-color:{{accent_color}};font-size:0;line-height:0;',
        ] as $marker) {
            if (str_contains($html, $marker)) {
                return true;
            }
        }

        return false;
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
