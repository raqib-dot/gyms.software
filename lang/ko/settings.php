<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => '설정',
    'gym' => [
        'title' => '체육관 설정',
        'subtitle' => '체육관의 기본 정보와 설정을 관리하세요',
        'default_language' => '기본 언어',
    ],
    'profile' => [
        'title' => '내 프로필',
        'subtitle' => '개인 정보 및 설정을 관리하세요',
        'preferred_language' => '선호 언어',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => '연결되지 않음',
            'setup_required' => '설정 필요',
            'reconnect_required' => '재연결 필요',
            'setup_pending' => '설정 대기 중',
            'connected' => '연결됨',
            'verification_in_review' => '심사 중',
            'needs_credentials' => '인증 정보 필요',
            'credentials_set' => '인증 정보 설정됨 (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => '공개 결제, 회원 청구, 키오스크 전화 인계를 위한 계좌 자동이체입니다.',
                'experience' => '원격 계좌 이체',
                'mode' => '원격 + 인계',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => '키오스크 등록 및 직원 운영 결제 지점을 위한 대면 카드 결제입니다.',
                'experience' => '대면 카드 결제',
                'mode' => '대면',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => '공개 웹사이트 및 회원 셀프서비스 화면 전용 원격 결제입니다.',
                'experience' => '원격 지갑 결제',
                'mode' => '원격 전용',
            ],
        ],
        'surface_labels' => [
            'public_website' => '공개 웹사이트',
            'member_portal' => '회원 포털',
            'kiosk_handoff' => '키오스크 인계',
            'customer_present' => '대면',
            'remote_only' => '원격 전용',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe는 원격 화면의 비대면 결제와 단말기의 카드 결제를 모두 지원합니다.',
            'paypal_remote_only' => 'PayPal은 키오스크 등록 단말기에서는 의도적으로 제외됩니다.',
        ],
        'issues' => [
            'billing_storage_unavailable' => '이 노드에서는 아직 결제 연결 저장소를 사용할 수 없습니다.',
            'platform_gocardless_oauth_incomplete' => '플랫폼 파트너 OAuth 설정이 아직 관리자에 의해 완료되지 않았습니다.',
            'platform_stripe_oauth_incomplete' => '플랫폼 Stripe 파트너 OAuth 설정이 아직 관리자에 의해 완료되지 않았습니다.',
            'gym_gocardless_not_connected' => '이 체육관은 아직 자체 GoCardless 계정을 연결하지 않았습니다.',
            'gym_stripe_not_connected' => '이 체육관은 아직 자체 Stripe 계정을 연결하지 않았습니다.',
            'gocardless_missing_access_token' => '연결된 계정에 액세스 토큰이 없습니다.',
            'gocardless_missing_creditor_id' => '연결된 계정에 채권자 식별자가 없습니다.',
            'stripe_missing_account_id' => '연결된 Stripe 계정에 계정 ID가 없습니다.',
            'stripe_missing_access_token' => '연결된 Stripe 계정에 액세스 토큰이 없습니다.',
            'paypal_disabled' => '이 체육관에서는 PayPal이 전체적으로 비활성화되어 있습니다.',
            'paypal_missing_credentials' => 'PayPal 클라이언트 ID와 시크릿이 모두 필요합니다.',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardless 연결 기록에 액세스 토큰이 없습니다. 이 체육관 계정을 다시 연결해 주세요.',
            'gocardless_missing_creditor_id' => 'GoCardless 연결 기록에 채권자 ID가 없습니다. 이 체육관 계정을 다시 연결해 주세요.',
            'gocardless_pending' => 'GoCardless 계정 설정이 아직 진행 중입니다. 결제를 받기 전에 GoCardless에서 온보딩을 완료해 주세요.',
            'gocardless_additional_onboarding' => 'GoCardless가 연결되었지만, 결제를 시작하기 전에 추가 온보딩 단계가 필요합니다.',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless가 연결되었지만, 이 계정에는 아직 활성화된 계좌자동이체 스킴 식별자가 없습니다.',
            'gocardless_in_review' => 'GoCardless가 아직 이 계정의 인증을 심사 중입니다. 승인 후 결제가 활성화됩니다.',
            'gocardless_more_details_required' => '이 GoCardless 계정은 결제를 시작하기 전에 추가 온보딩 정보가 필요합니다.',
            'stripe_incomplete_record' => 'Stripe 연결 기록이 불완전합니다. 이 체육관의 Stripe를 다시 연결해 주세요.',
            'stripe_access_revoked' => 'Stripe가 이 연결의 저장된 액세스를 거부했습니다 — 이전 플랫폼 키 세트에 속한 것입니다. 이 체육관의 Stripe를 다시 연결해 주세요.',
            'stripe_incomplete_setup' => 'Stripe 계정 설정이 불완전합니다. 결제를 받기 전에 Stripe에서 온보딩을 완료해 주세요.',
            'stripe_reported_reason' => 'Stripe가 보고한 사유: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => '생체 인식 엔진',
                'description' => '체육관별 엔진 엔드포인트를 통한 지문 매칭 및 중복 검사입니다.',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => '공개 체육관 URL 및 회원용 로그인 페이지에 직접 소유한 도메인을 사용합니다.',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => '영국 비즈니스 뱅킹 연동입니다.',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => '이메일 마케팅 및 뉴스레터입니다.',
            ],
            'google_calendar' => [
                'name' => 'Google 캘린더',
                'description' => '클래스 및 일정 동기화입니다.',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => '알림 설정',
        'js_required' => '이 페이지는 JavaScript가 필요합니다. JavaScript를 켜고 새로고침하여 직원 알림을 관리하세요.',
        'back' => '설정으로 돌아가기',
    ],
    'localization_page' => [
        'title' => '지역화 설정',
        'js_required' => '이 페이지는 JavaScript가 필요합니다. JavaScript를 켜고 새로고침하여 언어 및 형식 설정을 관리하세요.',
        'back' => '설정으로 돌아가기',
    ],
]);
