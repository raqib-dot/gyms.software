<?php

return [
    'title' => 'Settings',
    'gym' => [
        'title' => 'Gym Settings',
        'subtitle' => 'Manage your gym\'s basic information and settings',
        'default_language' => 'Default Language',
    ],
    'profile' => [
        'title' => 'My Profile',
        'subtitle' => 'Manage your personal information and settings',
        'preferred_language' => 'Preferred Language',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'Not connected',
            'setup_required' => 'Setup required',
            'reconnect_required' => 'Reconnect required',
            'setup_pending' => 'Setup pending',
            'connected' => 'Connected',
            'verification_in_review' => 'Verification in review',
            'needs_credentials' => 'Needs credentials',
            'credentials_set' => 'Credentials set (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'Direct Debit for public checkout, member billing, and kiosk phone handoff.',
                'experience' => 'Remote bank debit',
                'mode' => 'Remote + handoff',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'Customer-present card collection for kiosk registration and staff-operated payment points.',
                'experience' => 'Customer-present card',
                'mode' => 'Customer-present',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'Remote checkout only for public website and member self-service surfaces.',
                'experience' => 'Remote wallet checkout',
                'mode' => 'Remote only',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'Public website',
            'member_portal' => 'Member portal',
            'kiosk_handoff' => 'Kiosk handoff',
            'customer_present' => 'Customer-present',
            'remote_only' => 'Remote only',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe supports customer-not-present checkout on remote surfaces and card collection on terminals.',
            'paypal_remote_only' => 'PayPal is intentionally excluded from kiosk registration terminals.',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'Billing connection storage is not available on this node yet.',
            'platform_gocardless_oauth_incomplete' => 'Platform partner OAuth still needs admin setup.',
            'platform_stripe_oauth_incomplete' => 'Platform Stripe partner OAuth still needs admin setup.',
            'gym_gocardless_not_connected' => 'This gym has not connected its own GoCardless account yet.',
            'gym_stripe_not_connected' => 'This gym has not connected its own Stripe account yet.',
            'gocardless_missing_access_token' => 'Connected account is missing an access token.',
            'gocardless_missing_creditor_id' => 'Connected account is missing a creditor identifier.',
            'stripe_missing_account_id' => 'Connected Stripe account is missing an account ID.',
            'stripe_missing_access_token' => 'Connected Stripe account is missing an access token.',
            'paypal_disabled' => 'PayPal is disabled globally for this gym.',
            'paypal_missing_credentials' => 'Both PayPal client ID and secret are required.',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardless connection record is missing an access token. Reconnect this gym account.',
            'gocardless_missing_creditor_id' => 'GoCardless connection record is missing a creditor ID. Reconnect this gym account.',
            'gocardless_pending' => 'GoCardless account setup is still pending. Finish onboarding in GoCardless before collecting payments.',
            'gocardless_additional_onboarding' => 'GoCardless connected, but additional onboarding steps are still required before payments can start.',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless connected, but this account still has no active Direct Debit scheme identifiers.',
            'gocardless_in_review' => 'GoCardless is still reviewing this account verification. Payments will unlock after approval.',
            'gocardless_more_details_required' => 'This GoCardless account still needs additional onboarding details before payments can start.',
            'stripe_incomplete_record' => 'Stripe connection record is incomplete. Reconnect Stripe for this gym.',
            'stripe_access_revoked' => 'Stripe rejected the stored access for this connection — it belongs to an old set of platform keys. Reconnect Stripe for this gym.',
            'stripe_incomplete_setup' => 'Stripe account setup is incomplete. Complete onboarding in Stripe before collecting payments.',
            'stripe_reported_reason' => 'Stripe reported: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'Biometric Engine',
                'description' => 'Fingerprint matching and duplicate detection via your per-gym engine endpoint.',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'Bring your own domain for your public gym URL and member-facing sign-in pages.',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'UK business banking integration.',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'Email marketing and newsletters.',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'Class and schedule sync.',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'Notification Settings',
        'js_required' => 'This page needs JavaScript. Turn it on and reload to manage staff notifications.',
        'back' => 'Back to settings',
    ],
    'localization_page' => [
        'title' => 'Localization Settings',
        'js_required' => 'This page needs JavaScript. Turn it on and reload to manage language and format settings.',
        'back' => 'Back to settings',
    ],
];
