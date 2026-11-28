<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => 'Cài đặt',
    'gym' => [
        'title' => 'Cài đặt phòng gym',
        'subtitle' => 'Quản lý thông tin cơ bản và cài đặt của phòng gym',
        'default_language' => 'Ngôn ngữ mặc định',
    ],
    'profile' => [
        'title' => 'Hồ sơ của tôi',
        'subtitle' => 'Quản lý thông tin cá nhân và cài đặt của bạn',
        'preferred_language' => 'Ngôn ngữ ưa thích',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'Chưa kết nối',
            'setup_required' => 'Cần thiết lập',
            'reconnect_required' => 'Cần kết nối lại',
            'setup_pending' => 'Đang chờ thiết lập',
            'connected' => 'Đã kết nối',
            'verification_in_review' => 'Đang xem xét xác minh',
            'needs_credentials' => 'Cần thông tin xác thực',
            'credentials_set' => 'Đã thiết lập thông tin xác thực (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'Ghi nợ trực tiếp cho thanh toán công khai, thanh toán hội viên và chuyển giao qua điện thoại tại ki-ốt.',
                'experience' => 'Ghi nợ ngân hàng từ xa',
                'mode' => 'Từ xa + chuyển giao',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'Thu thẻ khi khách hàng có mặt cho đăng ký tại ki-ốt và các điểm thanh toán do nhân viên vận hành.',
                'experience' => 'Thẻ khi khách hàng có mặt',
                'mode' => 'Khách hàng có mặt',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'Chỉ dùng cho thanh toán từ xa trên trang web công khai và các tính năng tự phục vụ của hội viên.',
                'experience' => 'Thanh toán ví từ xa',
                'mode' => 'Chỉ từ xa',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'Trang web công khai',
            'member_portal' => 'Cổng hội viên',
            'kiosk_handoff' => 'Chuyển giao qua ki-ốt',
            'customer_present' => 'Khách hàng có mặt',
            'remote_only' => 'Chỉ từ xa',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe hỗ trợ thanh toán không cần khách hàng có mặt trên các tính năng từ xa và thu thẻ tại các thiết bị đầu cuối.',
            'paypal_remote_only' => 'PayPal chủ ý không được hỗ trợ tại các thiết bị đăng ký ở ki-ốt.',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'Bộ lưu trữ kết nối thanh toán chưa khả dụng trên nút này.',
            'platform_gocardless_oauth_incomplete' => 'OAuth đối tác nền tảng vẫn cần quản trị viên thiết lập.',
            'platform_stripe_oauth_incomplete' => 'OAuth đối tác Stripe nền tảng vẫn cần quản trị viên thiết lập.',
            'gym_gocardless_not_connected' => 'Phòng gym này chưa kết nối tài khoản GoCardless của riêng mình.',
            'gym_stripe_not_connected' => 'Phòng gym này chưa kết nối tài khoản Stripe của riêng mình.',
            'gocardless_missing_access_token' => 'Tài khoản đã kết nối thiếu access token.',
            'gocardless_missing_creditor_id' => 'Tài khoản đã kết nối thiếu mã định danh chủ nợ.',
            'stripe_missing_account_id' => 'Tài khoản Stripe đã kết nối thiếu mã tài khoản.',
            'stripe_missing_access_token' => 'Tài khoản Stripe đã kết nối thiếu access token.',
            'paypal_disabled' => 'PayPal đang bị tắt trên toàn bộ hệ thống cho phòng gym này.',
            'paypal_missing_credentials' => 'Cần có cả Client ID và Secret của PayPal.',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'Bản ghi kết nối GoCardless thiếu access token. Hãy kết nối lại tài khoản phòng gym này.',
            'gocardless_missing_creditor_id' => 'Bản ghi kết nối GoCardless thiếu mã chủ nợ. Hãy kết nối lại tài khoản phòng gym này.',
            'gocardless_pending' => 'Việc thiết lập tài khoản GoCardless vẫn đang chờ xử lý. Hãy hoàn tất khởi tạo trong GoCardless trước khi thu thanh toán.',
            'gocardless_additional_onboarding' => 'Đã kết nối GoCardless, nhưng vẫn cần thêm các bước khởi tạo trước khi có thể bắt đầu thanh toán.',
            'gocardless_no_active_scheme_identifiers' => 'Đã kết nối GoCardless, nhưng tài khoản này vẫn chưa có mã định danh sơ đồ ghi nợ trực tiếp nào đang hoạt động.',
            'gocardless_in_review' => 'GoCardless vẫn đang xem xét xác minh tài khoản này. Thanh toán sẽ được mở khóa sau khi được phê duyệt.',
            'gocardless_more_details_required' => 'Tài khoản GoCardless này vẫn cần thêm thông tin khởi tạo trước khi có thể bắt đầu thanh toán.',
            'stripe_incomplete_record' => 'Bản ghi kết nối Stripe chưa đầy đủ. Hãy kết nối lại Stripe cho phòng gym này.',
            'stripe_access_revoked' => 'Stripe đã từ chối quyền truy cập đã lưu cho kết nối này — nó thuộc về một bộ khóa nền tảng cũ. Hãy kết nối lại Stripe cho phòng gym này.',
            'stripe_incomplete_setup' => 'Việc thiết lập tài khoản Stripe chưa hoàn tất. Hãy hoàn tất khởi tạo trong Stripe trước khi thu thanh toán.',
            'stripe_reported_reason' => 'Stripe báo cáo: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'Bộ máy sinh trắc học',
                'description' => 'Đối chiếu vân tay và phát hiện trùng lặp qua điểm cuối bộ máy riêng của từng phòng gym.',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'Dùng tên miền riêng của bạn cho URL công khai của phòng gym và các trang đăng nhập dành cho hội viên.',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'Tích hợp ngân hàng doanh nghiệp tại Anh.',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'Tiếp thị qua email và bản tin.',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'Đồng bộ lớp học và lịch trình.',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'Cài đặt thông báo',
        'js_required' => 'Trang này cần JavaScript. Hãy bật JavaScript và tải lại trang để quản lý thông báo nhân viên.',
        'back' => 'Quay lại cài đặt',
    ],
    'localization_page' => [
        'title' => 'Cài đặt bản địa hóa',
        'js_required' => 'Trang này cần JavaScript. Hãy bật JavaScript và tải lại trang để quản lý cài đặt ngôn ngữ và định dạng.',
        'back' => 'Quay lại cài đặt',
    ],
]);
