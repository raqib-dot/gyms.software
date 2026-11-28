<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, Resend and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'gocardless' => [
        'access_token' => env('GOCARDLESS_ACCESS_TOKEN'),
        // GoCardlessService expects a boolean "sandbox" flag.
        'sandbox' => strtolower((string) env('GOCARDLESS_ENV', 'sandbox')) !== 'live',
        'webhook_secret' => env('GOCARDLESS_WEBHOOK_SECRET', ''),
        'webhook_secret_sandbox' => env('GOCARDLESS_WEBHOOK_SECRET_SANDBOX', ''),
        'webhook_secret_live' => env('GOCARDLESS_WEBHOOK_SECRET_LIVE', ''),
        'partner_client_id' => env('GOCARDLESS_PARTNER_CLIENT_ID', ''),
        'partner_client_secret' => env('GOCARDLESS_PARTNER_CLIENT_SECRET', ''),
        'partner_scope' => env('GOCARDLESS_PARTNER_SCOPE', 'read_write'),
        'authorize_base_sandbox' => env('GOCARDLESS_AUTHORIZE_BASE_SANDBOX', 'https://connect-sandbox.gocardless.com/oauth/authorize'),
        'authorize_base_live' => env('GOCARDLESS_AUTHORIZE_BASE_LIVE', 'https://connect.gocardless.com/oauth/authorize'),
        'access_token_url_sandbox' => env('GOCARDLESS_ACCESS_TOKEN_URL_SANDBOX', 'https://connect-sandbox.gocardless.com/oauth/access_token'),
        'access_token_url_live' => env('GOCARDLESS_ACCESS_TOKEN_URL_LIVE', 'https://connect.gocardless.com/oauth/access_token'),
        'api_base_sandbox' => env('GOCARDLESS_API_BASE_SANDBOX', 'https://api-sandbox.gocardless.com'),
        'api_base_live' => env('GOCARDLESS_API_BASE_LIVE', 'https://api.gocardless.com'),
        'onboarding_base_sandbox' => env('GOCARDLESS_ONBOARDING_BASE_SANDBOX', 'https://verify-sandbox.gocardless.com'),
        'onboarding_base_live' => env('GOCARDLESS_ONBOARDING_BASE_LIVE', 'https://verify.gocardless.com'),
        'force_http_client' => filter_var(env('GOCARDLESS_FORCE_HTTP_CLIENT', false), FILTER_VALIDATE_BOOLEAN),
        'app_fees_enabled' => filter_var(env('GOCARDLESS_APP_FEES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'app_fee_percent' => (float) env('GOCARDLESS_APP_FEE_PERCENT', 0),
        'app_fee_fixed_minor' => (int) env('GOCARDLESS_APP_FEE_FIXED_MINOR', 0),
        'app_fee_max_minor' => (int) env('GOCARDLESS_APP_FEE_MAX_MINOR', 0),
        'success_plus_enabled' => filter_var(env('GOCARDLESS_SUCCESS_PLUS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'protect_plus_enabled' => filter_var(env('GOCARDLESS_PROTECT_PLUS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'protect_plus_mandate_verify' => (string) env('GOCARDLESS_PROTECT_PLUS_MANDATE_VERIFY', 'recommended'),
        'outbound_payments_enabled' => filter_var(env('GOCARDLESS_OUTBOUND_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'tide' => [
        'url' => env('TIDE_API_URL', 'https://api.tide.co/v1'),
        'api_key' => env('TIDE_API_KEY'),
        'account_id' => env('TIDE_ACCOUNT_ID'),
        'webhook_secret' => env('TIDE_WEBHOOK_SECRET'),
        'environment' => env('TIDE_ENV', 'sandbox'),
    ],

    'cloudflare_turnstile' => [
        'enabled' => env('CLOUDFLARE_TURNSTILE_ENABLED', false),
        'sitekey' => env('CLOUDFLARE_SITEKEY'),
        'secret' => env('CLOUDFLARE_SECRETKEY'),
    ],

    // Public contact-form enquiries. reply_to is both the address shown on the
    // contact page and the one the sender's mail client answers to when they
    // reply to our acknowledgement, so the two can never disagree.
    'enquiries' => [
        'reply_to' => env('ENQUIRIES_REPLY_TO', 'hello@gyms.software'),

        // Mail arriving at these addresses becomes an enquiry instead of a
        // Reach conversation. No mailbox is needed per address: the platform
        // catch-all alias (@domain -> the reply mailbox) already delivers them,
        // and this is matched against the recipient headers. Comma separated;
        // empty means "just the advertised reply_to address".
        'inbox_addresses' => env('ENQUIRIES_INBOX_ADDRESSES', ''),
    ],

    // External biometric engine API (used by App\Services\BiometricService)
    'biometric' => [
        'url' => env('BIOMETRIC_URL'),
        'api_key' => env('BIOMETRIC_API_KEY'),
        'local_service_url' => env('BIOMETRIC_LOCAL_SERVICE_URL', 'http://127.0.0.1:8766'),
        'timeout' => (int) env('BIOMETRIC_TIMEOUT', 30),
        'match_threshold' => (float) env('BIOMETRIC_MATCH_THRESHOLD', 0.92),
        'match_margin' => (float) env('BIOMETRIC_MATCH_MARGIN', 0.08),
        'unclear_retry_min_score' => (float) env('BIOMETRIC_UNCLEAR_RETRY_MIN_SCORE', 0.25),
        'base64_tolerance' => (int) env('BIOMETRIC_BASE64_TOLERANCE', 32),
    ],

    // Stripe platform billing (charging gym owners)
    'stripe' => [
        // Important: FILTER_VALIDATE_BOOLEAN correctly handles strings like "false"/"true".
        'billing_enabled' => filter_var(env('STRIPE_BILLING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'key' => (string) env('STRIPE_KEY', ''),
        'secret' => (string) env('STRIPE_SECRET', ''),
        'webhook_secret' => (string) env('STRIPE_WEBHOOK_SECRET', ''),
    ],

    // Stripe Connect partner configuration (gym-owner member payments)
    'stripe_connect' => [
        'enabled' => filter_var(env('STRIPE_CONNECT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'partner_client_id' => (string) env('STRIPE_CONNECT_PARTNER_CLIENT_ID', ''),
        'partner_client_secret' => (string) env('STRIPE_CONNECT_PARTNER_CLIENT_SECRET', ''),
        'partner_scope' => (string) env('STRIPE_CONNECT_PARTNER_SCOPE', 'read_write'),
        'authorize_base_sandbox' => (string) env('STRIPE_CONNECT_AUTHORIZE_BASE_SANDBOX', 'https://connect.stripe.com/oauth/authorize'),
        'authorize_base_live' => (string) env('STRIPE_CONNECT_AUTHORIZE_BASE_LIVE', 'https://connect.stripe.com/oauth/authorize'),
        'token_url_sandbox' => (string) env('STRIPE_CONNECT_TOKEN_URL_SANDBOX', 'https://connect.stripe.com/oauth/token'),
        'token_url_live' => (string) env('STRIPE_CONNECT_TOKEN_URL_LIVE', 'https://connect.stripe.com/oauth/token'),
        'webhook_secret_sandbox' => (string) env('STRIPE_CONNECT_WEBHOOK_SECRET_SANDBOX', ''),
        'webhook_secret_live' => (string) env('STRIPE_CONNECT_WEBHOOK_SECRET_LIVE', ''),
    ],

    // Stripe accounts the platform creates for gyms (Stripe Accounts v2), as
    // opposed to the OAuth route above where the owner connects an account
    // they already have. Ships off with no fee, like every other integration.
    'stripe_accounts' => [
        'enabled' => filter_var(env('STRIPE_ACCOUNTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // The platform's cut of a member payment taken on a gym's account:
        // a percentage of the charge, plus an optional flat part, capped if
        // set. Off, or all zero, means the platform takes nothing. The flat
        // part and the cap are in the smallest unit of the charge currency
        // (pence, cents), matching the GoCardless app-fee settings.
        //
        // These are fallbacks: Admin → Stripe Connect → Platform fee saves
        // the same five values as settings, which win when present.
        'application_fee_enabled' => filter_var(env('STRIPE_ACCOUNTS_APPLICATION_FEE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'application_fee_percent' => (float) env('STRIPE_ACCOUNTS_APPLICATION_FEE_PERCENT', 0),
        'application_fee_fixed_minor' => (int) env('STRIPE_ACCOUNTS_APPLICATION_FEE_FIXED_MINOR', 0),
        'application_fee_max_minor' => (int) env('STRIPE_ACCOUNTS_APPLICATION_FEE_MAX_MINOR', 0),

        // Off: only accounts the platform created for a gym pay the fee. On:
        // gyms that connected a Stripe account of their own pay it too.
        'application_fee_own_accounts' => filter_var(env('STRIPE_ACCOUNTS_APPLICATION_FEE_OWN_ACCOUNTS', false), FILTER_VALIDATE_BOOLEAN),

        // Signing secret for the v2 event destination that delivers account
        // capability changes. Separate from STRIPE_WEBHOOK_SECRET: v2 events
        // arrive at their own endpoint with their own secret.
        'event_secret' => (string) env('STRIPE_ACCOUNTS_EVENT_SECRET', ''),
    ],

    // Card readers a gym takes payments on in the building. Nothing to switch
    // on: a gym has readers once it registers one, and the only thing worth
    // tuning is how long a kiosk waits at the "tap your card" screen before it
    // gives up and offers another go. Stripe publishes no recommended value.
    'stripe_terminal' => [
        'payment_timeout_seconds' => (int) env('STRIPE_TERMINAL_PAYMENT_TIMEOUT_SECONDS', 120),
        // A handheld reader is slower to use than a countertop one: it has to
        // be passed across a desk, and a WisePad 3 asks for a PIN.
        'mobile_payment_timeout_seconds' => (int) env('STRIPE_TERMINAL_MOBILE_PAYMENT_TIMEOUT_SECONDS', 240),
    ],

    'twilio' => [
        'account_sid' => (string) env('TWILIO_ACCOUNT_SID', ''),
        'auth_token' => (string) env('TWILIO_AUTH_TOKEN', ''),
        'webhook_base_url' => (string) env('TWILIO_WEBHOOK_BASE_URL', ''),
        'platform_sender' => (string) env('TWILIO_PLATFORM_SENDER', ''),
        'platform_messaging_service_sid' => (string) env('TWILIO_PLATFORM_MESSAGING_SERVICE_SID', ''),
    ],

    'paypal' => [
        'client_id' => (string) env('PAYPAL_CLIENT_ID', ''),
        'secret' => (string) env('PAYPAL_SECRET', ''),
        'base_url' => (string) env('PAYPAL_BASE_URL', ''),
        'base_url_sandbox' => (string) env('PAYPAL_BASE_URL_SANDBOX', 'https://api-m.sandbox.paypal.com'),
        'base_url_live' => (string) env('PAYPAL_BASE_URL_LIVE', 'https://api-m.paypal.com'),
    ],

    'mailcast' => [
        'enabled' => filter_var(env('MAILCAST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => (string) env('MAILCAST_BASE_URL', 'https://mailcast.co'),
        'api_token' => (string) env('MAILCAST_API_TOKEN', ''),
        'timeout' => (int) env('MAILCAST_TIMEOUT', 15),
    ],

    // Platform tag on the public marketing pages. Saved values from Software
    // Admin → Integrations take precedence; blank keeps the tag off.
    'google_analytics' => [
        'enabled' => filter_var(env('GOOGLE_ANALYTICS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'measurement_id' => (string) env('GOOGLE_ANALYTICS_MEASUREMENT_ID', ''),
    ],

    'mailcow' => [
        'provisioning' => [
            'enabled' => filter_var(env('MAILCOW_PROVISIONING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'auto_provision_tenant_domains' => filter_var(env('MAILCOW_AUTO_PROVISION_TENANT_DOMAINS', false), FILTER_VALIDATE_BOOLEAN),
            'base_url' => (string) env('MAILCOW_API_BASE_URL', ''),
            'api_key' => (string) env('MAILCOW_API_KEY', ''),
            'timeout' => (int) env('MAILCOW_API_TIMEOUT', 20),
            'mx_host' => (string) env('MAILCOW_MX_HOST', ''),
            'server_ipv4' => (string) env('MAILCOW_SERVER_IPV4', ''),
            'server_ipv6' => (string) env('MAILCOW_SERVER_IPV6', ''),
            'smtp_tlsa_value' => (string) env('MAILCOW_SMTP_TLSA_VALUE', ''),
            'reply_local_part' => (string) env('MAILCOW_TENANT_REPLY_LOCAL_PART', 'reply'),
            'catch_all_enabled' => filter_var(env('MAILCOW_TENANT_CATCH_ALL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'mailbox_quota_mb' => (int) env('MAILCOW_TENANT_MAILBOX_QUOTA_MB', 1024),
            'mailbox_password' => (string) env('MAILCOW_TENANT_MAILBOX_PASSWORD', ''),
            'platform_outbound_local_part' => (string) env('MAILCOW_PLATFORM_OUTBOUND_LOCAL_PART', 'noreply'),
            'platform_outbound_from_name' => (string) env('MAILCOW_PLATFORM_OUTBOUND_FROM_NAME', 'Gyms Software'),
            'local_parts' => array_values(array_filter(array_map(
                static fn (string $value): string => trim($value),
                explode(',', (string) env('MAILCOW_TENANT_LOCAL_PARTS', 'reply')),
            ))),
            'aliases' => [
                'support' => 'reply',
            ],
        ],
    ],

    'member_wallet' => [
        'apple' => [
            'enabled' => filter_var(env('MEMBER_WALLET_APPLE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'pass_url' => (string) env('MEMBER_WALLET_APPLE_PASS_URL', ''),
        ],
        'google' => [
            'enabled' => filter_var(env('MEMBER_WALLET_GOOGLE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'pass_url' => (string) env('MEMBER_WALLET_GOOGLE_PASS_URL', ''),
        ],
        'settings' => [
            'enabled' => filter_var(env('MEMBER_WALLET_SETTINGS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'path' => (string) env('MEMBER_WALLET_SETTINGS_PATH', ''),
        ],
    ],
];
