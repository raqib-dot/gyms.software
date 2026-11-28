<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => '设置',
    'gym' => [
        'title' => '健身房设置',
        'subtitle' => '管理健身房的基本信息和设置',
        'default_language' => '默认语言',
    ],
    'profile' => [
        'title' => '我的资料',
        'subtitle' => '管理您的个人信息和设置',
        'preferred_language' => '首选语言',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => '未连接',
            'setup_required' => '需要设置',
            'reconnect_required' => '需要重新连接',
            'setup_pending' => '设置待完成',
            'connected' => '已连接',
            'verification_in_review' => '验证审核中',
            'needs_credentials' => '需要凭据',
            'credentials_set' => '凭据已设置（:environment）',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => '用于公共结账、会员账单和自助终端电话交接的直接借记服务。',
                'experience' => '远程银行代扣',
                'mode' => '远程 + 电话交接',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => '用于自助终端注册和员工操作收款点的面对面刷卡收款。',
                'experience' => '面对面刷卡',
                'mode' => '面对面收款',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => '仅用于公共网站和会员自助服务页面的远程结账。',
                'experience' => '远程钱包结账',
                'mode' => '仅限远程',
            ],
        ],
        'surface_labels' => [
            'public_website' => '公共网站',
            'member_portal' => '会员门户',
            'kiosk_handoff' => '自助终端交接',
            'customer_present' => '面对面收款',
            'remote_only' => '仅限远程',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe支持远程非面对面结账，也支持终端设备刷卡收款。',
            'paypal_remote_only' => 'PayPal被特意排除在自助终端注册设备之外。',
        ],
        'issues' => [
            'billing_storage_unavailable' => '此节点暂不支持账单连接存储。',
            'platform_gocardless_oauth_incomplete' => '平台合作方OAuth仍需管理员完成设置。',
            'platform_stripe_oauth_incomplete' => '平台Stripe合作方OAuth仍需管理员完成设置。',
            'gym_gocardless_not_connected' => '此健身房尚未连接自己的GoCardless账户。',
            'gym_stripe_not_connected' => '此健身房尚未连接自己的Stripe账户。',
            'gocardless_missing_access_token' => '已连接账户缺少访问令牌。',
            'gocardless_missing_creditor_id' => '已连接账户缺少债权人标识符。',
            'stripe_missing_account_id' => '已连接的Stripe账户缺少账户ID。',
            'stripe_missing_access_token' => '已连接的Stripe账户缺少访问令牌。',
            'paypal_disabled' => '此健身房已全局禁用PayPal。',
            'paypal_missing_credentials' => 'PayPal的客户端ID和密钥均为必填项。',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardless连接记录缺少访问令牌，请重新连接此健身房账户。',
            'gocardless_missing_creditor_id' => 'GoCardless连接记录缺少债权人ID，请重新连接此健身房账户。',
            'gocardless_pending' => 'GoCardless账户设置仍在处理中，请先在GoCardless完成入驻流程，再开始收款。',
            'gocardless_additional_onboarding' => 'GoCardless已连接，但在开始收款前仍需完成额外的入驻步骤。',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless已连接，但此账户仍没有有效的直接借记方案标识符。',
            'gocardless_in_review' => 'GoCardless仍在审核此账户验证，审核通过后才能启用收款。',
            'gocardless_more_details_required' => '此GoCardless账户在开始收款前仍需补充额外的入驻信息。',
            'stripe_incomplete_record' => 'Stripe连接记录不完整，请为此健身房重新连接Stripe。',
            'stripe_access_revoked' => 'Stripe拒绝了此连接存储的访问凭据——它属于一组旧的平台密钥。请为此健身房重新连接Stripe。',
            'stripe_incomplete_setup' => 'Stripe账户设置尚未完成，请先在Stripe完成入驻流程，再开始收款。',
            'stripe_reported_reason' => 'Stripe返回的原因：:reason。',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => '生物识别引擎',
                'description' => '通过您的专属健身房引擎接口进行指纹比对和重复检测。',
            ],
            'byod' => [
                'name' => '自带域名',
                'description' => '为您的公共健身房网址和会员登录页面使用自己的域名。',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => '英国企业银行账户集成。',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => '邮件营销与新闻通讯。',
            ],
            'google_calendar' => [
                'name' => 'Google 日历',
                'description' => '课程与日程同步。',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => '通知设置',
        'js_required' => '此页面需要启用JavaScript。请开启后刷新页面以管理员工通知。',
        'back' => '返回设置',
    ],
    'localization_page' => [
        'title' => '本地化设置',
        'js_required' => '此页面需要启用JavaScript。请开启后刷新页面以管理语言和格式设置。',
        'back' => '返回设置',
    ],
]);
