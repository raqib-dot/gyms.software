<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => 'การตั้งค่า',
    'gym' => [
        'title' => 'การตั้งค่ายิม',
        'subtitle' => 'จัดการข้อมูลพื้นฐานและการตั้งค่าของยิมของคุณ',
        'default_language' => 'ภาษาเริ่มต้น',
    ],
    'profile' => [
        'title' => 'โปรไฟล์ของฉัน',
        'subtitle' => 'จัดการข้อมูลส่วนตัวและการตั้งค่าของคุณ',
        'preferred_language' => 'ภาษาที่ต้องการ',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'ยังไม่ได้เชื่อมต่อ',
            'setup_required' => 'ต้องตั้งค่า',
            'reconnect_required' => 'ต้องเชื่อมต่อใหม่',
            'setup_pending' => 'รอการตั้งค่า',
            'connected' => 'เชื่อมต่อแล้ว',
            'verification_in_review' => 'อยู่ระหว่างการตรวจสอบ',
            'needs_credentials' => 'ต้องการข้อมูลรับรอง',
            'credentials_set' => 'ตั้งค่าข้อมูลรับรองแล้ว (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'หักบัญชีอัตโนมัติสำหรับการชำระเงินหน้าเว็บ การเรียกเก็บเงินสมาชิก และการส่งต่อทางโทรศัพท์จากคีออสก์',
                'experience' => 'หักบัญชีธนาคารทางไกล',
                'mode' => 'ทางไกล + ส่งต่อ',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'รับชำระด้วยบัตรต่อหน้าลูกค้าสำหรับการลงทะเบียนที่คีออสก์และจุดชำระเงินที่พนักงานดูแล',
                'experience' => 'บัตรต่อหน้าลูกค้า',
                'mode' => 'ต่อหน้าลูกค้า',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'ชำระเงินทางไกลเท่านั้นสำหรับเว็บไซต์สาธารณะและหน้าบริการตนเองของสมาชิก',
                'experience' => 'ชำระเงินผ่านกระเป๋าเงินทางไกล',
                'mode' => 'ทางไกลเท่านั้น',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'เว็บไซต์สาธารณะ',
            'member_portal' => 'พอร์ทัลสมาชิก',
            'kiosk_handoff' => 'การส่งต่อจากคีออสก์',
            'customer_present' => 'ต่อหน้าลูกค้า',
            'remote_only' => 'ทางไกลเท่านั้น',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe รองรับการชำระเงินแบบไม่ต้องต่อหน้าลูกค้าบนช่องทางทางไกล และการรับชำระด้วยบัตรที่เครื่องปลายทาง',
            'paypal_remote_only' => 'PayPal ถูกยกเว้นโดยเจตนาจากเครื่องลงทะเบียนที่คีออสก์',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'ระบบจัดเก็บการเชื่อมต่อการเรียกเก็บเงินยังไม่พร้อมใช้งานบนโหนดนี้',
            'platform_gocardless_oauth_incomplete' => 'OAuth ของพาร์ทเนอร์ระดับแพลตฟอร์มยังต้องได้รับการตั้งค่าจากผู้ดูแลระบบ',
            'platform_stripe_oauth_incomplete' => 'OAuth ของพาร์ทเนอร์ Stripe ระดับแพลตฟอร์มยังต้องได้รับการตั้งค่าจากผู้ดูแลระบบ',
            'gym_gocardless_not_connected' => 'ยิมนี้ยังไม่ได้เชื่อมต่อบัญชี GoCardless ของตนเอง',
            'gym_stripe_not_connected' => 'ยิมนี้ยังไม่ได้เชื่อมต่อบัญชี Stripe ของตนเอง',
            'gocardless_missing_access_token' => 'บัญชีที่เชื่อมต่ออยู่ขาดโทเคนการเข้าถึง',
            'gocardless_missing_creditor_id' => 'บัญชีที่เชื่อมต่ออยู่ขาดหมายเลขเจ้าหนี้',
            'stripe_missing_account_id' => 'บัญชี Stripe ที่เชื่อมต่ออยู่ขาดหมายเลขบัญชี',
            'stripe_missing_access_token' => 'บัญชี Stripe ที่เชื่อมต่ออยู่ขาดโทเคนการเข้าถึง',
            'paypal_disabled' => 'PayPal ถูกปิดใช้งานทั้งหมดสำหรับยิมนี้',
            'paypal_missing_credentials' => 'ต้องระบุทั้งรหัสไคลเอนต์และรหัสลับของ PayPal',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'ข้อมูลการเชื่อมต่อ GoCardless ขาดโทเคนการเข้าถึง กรุณาเชื่อมต่อบัญชียิมนี้ใหม่',
            'gocardless_missing_creditor_id' => 'ข้อมูลการเชื่อมต่อ GoCardless ขาดหมายเลขเจ้าหนี้ กรุณาเชื่อมต่อบัญชียิมนี้ใหม่',
            'gocardless_pending' => 'การตั้งค่าบัญชี GoCardless ยังอยู่ระหว่างดำเนินการ กรุณาทำการเริ่มต้นใช้งานใน GoCardless ให้เสร็จก่อนเริ่มรับชำระเงิน',
            'gocardless_additional_onboarding' => 'เชื่อมต่อ GoCardless แล้ว แต่ยังต้องดำเนินขั้นตอนการเริ่มต้นใช้งานเพิ่มเติมก่อนจึงจะเริ่มรับชำระเงินได้',
            'gocardless_no_active_scheme_identifiers' => 'เชื่อมต่อ GoCardless แล้ว แต่บัญชีนี้ยังไม่มีรหัสโครงการหักบัญชีอัตโนมัติที่ใช้งานอยู่',
            'gocardless_in_review' => 'GoCardless ยังอยู่ระหว่างการตรวจสอบยืนยันบัญชีนี้ การชำระเงินจะเปิดใช้งานหลังได้รับการอนุมัติ',
            'gocardless_more_details_required' => 'บัญชี GoCardless นี้ยังต้องการรายละเอียดการเริ่มต้นใช้งานเพิ่มเติมก่อนจึงจะเริ่มรับชำระเงินได้',
            'stripe_incomplete_record' => 'ข้อมูลการเชื่อมต่อ Stripe ไม่สมบูรณ์ กรุณาเชื่อมต่อ Stripe สำหรับยิมนี้ใหม่',
            'stripe_access_revoked' => 'Stripe ปฏิเสธการเข้าถึงที่จัดเก็บไว้สำหรับการเชื่อมต่อนี้ เนื่องจากเป็นของชุดกุญแจแพลตฟอร์มเดิม กรุณาเชื่อมต่อ Stripe สำหรับยิมนี้ใหม่',
            'stripe_incomplete_setup' => 'การตั้งค่าบัญชี Stripe ยังไม่สมบูรณ์ กรุณาทำการเริ่มต้นใช้งานใน Stripe ให้เสร็จก่อนเริ่มรับชำระเงิน',
            'stripe_reported_reason' => 'Stripe รายงานว่า: :reason',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'เครื่องมือตรวจสอบชีวมิติ',
                'description' => 'การจับคู่ลายนิ้วมือและตรวจจับข้อมูลซ้ำผ่านปลายทางเครื่องมือของแต่ละยิม',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'ใช้โดเมนของคุณเองสำหรับ URL สาธารณะของยิมและหน้าเข้าสู่ระบบของสมาชิก',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'การเชื่อมต่อระบบธนาคารธุรกิจของสหราชอาณาจักร',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'การตลาดผ่านอีเมลและจดหมายข่าว',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'การซิงค์คลาสและตารางเวลา',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'การตั้งค่าการแจ้งเตือน',
        'js_required' => 'หน้านี้ต้องใช้ JavaScript กรุณาเปิดใช้งานและโหลดหน้าใหม่เพื่อจัดการการแจ้งเตือนของพนักงาน',
        'back' => 'กลับไปที่การตั้งค่า',
    ],
    'localization_page' => [
        'title' => 'การตั้งค่าการแปลภาษา',
        'js_required' => 'หน้านี้ต้องใช้ JavaScript กรุณาเปิดใช้งานและโหลดหน้าใหม่เพื่อจัดการการตั้งค่าภาษาและรูปแบบ',
        'back' => 'กลับไปที่การตั้งค่า',
    ],
]);
