<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => 'सेटिंग्स',
    'gym' => [
        'title' => 'जिम सेटिंग्स',
        'subtitle' => 'अपने जिम की मूल जानकारी और सेटिंग्स प्रबंधित करें',
        'default_language' => 'डिफ़ॉल्ट भाषा',
    ],
    'profile' => [
        'title' => 'मेरी प्रोफ़ाइल',
        'subtitle' => 'अपनी व्यक्तिगत जानकारी और सेटिंग्स प्रबंधित करें',
        'preferred_language' => 'पसंदीदा भाषा',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'कनेक्टेड नहीं',
            'setup_required' => 'सेटअप आवश्यक',
            'reconnect_required' => 'पुनः कनेक्ट आवश्यक',
            'setup_pending' => 'सेटअप लंबित',
            'connected' => 'कनेक्टेड',
            'verification_in_review' => 'सत्यापन समीक्षाधीन',
            'needs_credentials' => 'क्रेडेंशियल आवश्यक',
            'credentials_set' => 'क्रेडेंशियल सेट किए गए (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'सार्वजनिक चेकआउट, सदस्य बिलिंग और कियोस्क फोन हैंडऑफ़ के लिए डायरेक्ट डेबिट।',
                'experience' => 'रिमोट बैंक डेबिट',
                'mode' => 'रिमोट + हैंडऑफ़',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'कियोस्क रजिस्ट्रेशन और स्टाफ़ द्वारा संचालित भुगतान पॉइंट के लिए कस्टमर-प्रेजेंट कार्ड कलेक्शन।',
                'experience' => 'कस्टमर-प्रेजेंट कार्ड',
                'mode' => 'कस्टमर-प्रेजेंट',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'केवल सार्वजनिक वेबसाइट और सदस्य सेल्फ़-सर्विस सतहों के लिए रिमोट चेकआउट।',
                'experience' => 'रिमोट वॉलेट चेकआउट',
                'mode' => 'केवल रिमोट',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'सार्वजनिक वेबसाइट',
            'member_portal' => 'मेंबर पोर्टल',
            'kiosk_handoff' => 'कियोस्क हैंडऑफ़',
            'customer_present' => 'कस्टमर-प्रेजेंट',
            'remote_only' => 'केवल रिमोट',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe रिमोट सतहों पर कस्टमर-नॉट-प्रेजेंट चेकआउट और टर्मिनल पर कार्ड कलेक्शन दोनों को सपोर्ट करता है।',
            'paypal_remote_only' => 'PayPal को जानबूझकर कियोस्क रजिस्ट्रेशन टर्मिनल से बाहर रखा गया है।',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'बिलिंग कनेक्शन स्टोरेज अभी इस नोड पर उपलब्ध नहीं है।',
            'platform_gocardless_oauth_incomplete' => 'प्लेटफ़ॉर्म पार्टनर OAuth को अभी भी एडमिन सेटअप की आवश्यकता है।',
            'platform_stripe_oauth_incomplete' => 'प्लेटफ़ॉर्म Stripe पार्टनर OAuth को अभी भी एडमिन सेटअप की आवश्यकता है।',
            'gym_gocardless_not_connected' => 'इस जिम ने अभी तक अपना GoCardless खाता कनेक्ट नहीं किया है।',
            'gym_stripe_not_connected' => 'इस जिम ने अभी तक अपना Stripe खाता कनेक्ट नहीं किया है।',
            'gocardless_missing_access_token' => 'कनेक्टेड खाते में एक्सेस टोकन गायब है।',
            'gocardless_missing_creditor_id' => 'कनेक्टेड खाते में क्रेडिटर पहचानकर्ता गायब है।',
            'stripe_missing_account_id' => 'कनेक्टेड Stripe खाते में खाता ID गायब है।',
            'stripe_missing_access_token' => 'कनेक्टेड Stripe खाते में एक्सेस टोकन गायब है।',
            'paypal_disabled' => 'इस जिम के लिए PayPal समग्र रूप से अक्षम है।',
            'paypal_missing_credentials' => 'PayPal क्लाइंट ID और सीक्रेट दोनों आवश्यक हैं।',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardless कनेक्शन रिकॉर्ड में एक्सेस टोकन गायब है। इस जिम के खाते को फिर से कनेक्ट करें।',
            'gocardless_missing_creditor_id' => 'GoCardless कनेक्शन रिकॉर्ड में क्रेडिटर ID गायब है। इस जिम के खाते को फिर से कनेक्ट करें।',
            'gocardless_pending' => 'GoCardless खाता सेटअप अभी भी लंबित है। भुगतान लेने से पहले GoCardless में ऑनबोर्डिंग पूरी करें।',
            'gocardless_additional_onboarding' => 'GoCardless कनेक्ट हो गया है, लेकिन भुगतान शुरू होने से पहले अतिरिक्त ऑनबोर्डिंग चरण अभी भी आवश्यक हैं।',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless कनेक्ट हो गया है, लेकिन इस खाते में अभी तक कोई सक्रिय डायरेक्ट डेबिट स्कीम पहचानकर्ता नहीं है।',
            'gocardless_in_review' => 'GoCardless अभी भी इस खाते के सत्यापन की समीक्षा कर रहा है। स्वीकृति के बाद भुगतान अनलॉक हो जाएंगे।',
            'gocardless_more_details_required' => 'भुगतान शुरू होने से पहले इस GoCardless खाते को अभी भी अतिरिक्त ऑनबोर्डिंग विवरण चाहिए।',
            'stripe_incomplete_record' => 'Stripe कनेक्शन रिकॉर्ड अधूरा है। इस जिम के लिए Stripe को फिर से कनेक्ट करें।',
            'stripe_access_revoked' => 'Stripe ने इस कनेक्शन के लिए संग्रहीत एक्सेस को अस्वीकार कर दिया — यह पुरानी प्लेटफ़ॉर्म कुंजियों के सेट से संबंधित है। इस जिम के लिए Stripe को फिर से कनेक्ट करें।',
            'stripe_incomplete_setup' => 'Stripe खाता सेटअप अधूरा है। भुगतान लेने से पहले Stripe में ऑनबोर्डिंग पूरी करें।',
            'stripe_reported_reason' => 'Stripe ने बताया: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'बायोमेट्रिक इंजन',
                'description' => 'आपके प्रति-जिम इंजन एंडपॉइंट के माध्यम से फिंगरप्रिंट मिलान और डुप्लिकेट पहचान।',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'अपने सार्वजनिक जिम URL और सदस्य-सामना वाले साइन-इन पेजों के लिए अपना खुद का डोमेन लाएं।',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'UK बिजनेस बैंकिंग इंटीग्रेशन।',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'ईमेल मार्केटिंग और न्यूज़लेटर।',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'क्लास और शेड्यूल सिंक।',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'सूचना सेटिंग्स',
        'js_required' => 'इस पेज के लिए JavaScript आवश्यक है। स्टाफ़ सूचनाएं प्रबंधित करने के लिए इसे चालू करें और फिर से लोड करें।',
        'back' => 'सेटिंग्स पर वापस जाएं',
    ],
    'localization_page' => [
        'title' => 'स्थानीयकरण सेटिंग्स',
        'js_required' => 'इस पेज के लिए JavaScript आवश्यक है। भाषा और फ़ॉर्मेट सेटिंग्स प्रबंधित करने के लिए इसे चालू करें और फिर से लोड करें।',
        'back' => 'सेटिंग्स पर वापस जाएं',
    ],
]);
