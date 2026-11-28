<?php

return [
    'title' => 'Phần mềm quản lý studio chăm sóc sức khỏe',
    'description' => 'Quản lý studio chăm sóc sức khỏe với lịch buổi, đặt trực tuyến, gói hội viên, thanh toán và liên lạc khách hàng được kết nối. Giảm việc hành chính. Thêm thời gian cho cộng đồng.',
    'featuresLabel' => 'Tính năng quản lý studio chăm sóc sức khỏe',
    'hero' => [
        'eyebrow' => 'Dành cho studio chăm sóc sức khỏe',
        'title' => 'Phần mềm studio chăm sóc sức khỏe giúp bạn',
        'highlight' => 'vận hành mọi buổi dễ dàng.',
        'body' => 'Tập hợp thời khóa biểu, lịch đặt, gói hội viên và thanh toán. Giữ studio có tổ chức và chào đón khách từ lần đặt đầu tiên đến lượt đến tiếp theo.',
        'cta' => 'Bắt đầu dùng thử 14 ngày',
        'notes' => [
            0 => 'Gói hội viên linh hoạt',
            1 => 'Dành cho studio chăm sóc sức khỏe của bạn',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'calendar',
            'title' => 'Xếp lịch buổi',
            'body' => 'Lên kế hoạch lớp và sắp xếp thời khóa biểu hằng ngày.',
            'target' => 'operations',
        ],
        1 => [
            'icon' => 'screen',
            'title' => 'Đặt trực tuyến',
            'body' => 'Cho khách giữ chỗ từ mọi nơi.',
            'target' => 'bookings',
        ],
        2 => [
            'icon' => 'card',
            'title' => 'Các gói và hội viên',
            'body' => 'Lựa chọn linh hoạt cho các thói quen khác nhau.',
            'target' => 'payments',
        ],
        3 => [
            'icon' => 'diamond',
            'title' => 'Tính phí định kỳ',
            'body' => 'Liên kết thanh toán với gói hội viên.',
            'target' => 'payments',
        ],
        4 => [
            'icon' => 'users',
            'title' => 'CRM khách hàng',
            'body' => 'Hiểu khách hàng và giữ liên lạc giữa các lượt đến.',
            'target' => 'engagement',
        ],
        5 => [
            'icon' => 'bars',
            'title' => 'Báo cáo studio',
            'body' => 'Xem rõ lịch đặt, điểm danh và doanh thu.',
            'target' => 'operations',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'operations',
            'eyebrow' => 'Vận hành studio đơn giản',
            'title' => 'Vận hành studio chăm sóc sức khỏe từ một bảng điều khiển.',
            'body' => 'Xem buổi, huấn luyện viên, lịch đặt và doanh thu tại một nơi. Giữ đội ngũ có tổ chức và dành thêm thời gian tạo không gian chào đón khách.',
            'bullets' => [
                0 => 'Xem số chỗ đã đặt và sức chứa buổi',
                1 => 'Sắp xếp huấn luyện viên, chi nhánh và ghi chú buổi',
                2 => 'Theo dõi gói hội viên và số lượt học',
                3 => 'Truy cập studio từ mọi thiết bị',
            ],
            'link' => 'Khám phá nền tảng',
            'anchor' => 'feat-classes',
        ],
        1 => [
            'id' => 'bookings',
            'eyebrow' => 'Đặt buổi tập',
            'title' => 'Đặt buổi tập không còn mất công.',
            'body' => 'Từ yoga buổi sáng đến thiền buổi tối, giúp khách tìm buổi phù hợp với ngày của họ. Tập hợp lịch đặt và danh sách chờ mà không phải tự xử lý từng lượt đặt.',
            'bullets' => [
                0 => 'Đặt trực tuyến qua cổng hội viên',
                1 => 'Danh sách chờ và kiểm soát sức chứa lớp',
                2 => 'Xác nhận đặt chỗ và nhắc nhở',
                3 => 'Khách hàng tự đặt chỗ',
            ],
            'link' => 'Khám phá đặt buổi tập',
            'anchor' => 'feat-classes',
        ],
        2 => [
            'id' => 'engagement',
            'eyebrow' => 'Trải nghiệm khách hàng',
            'title' => 'Duy trì sự tham gia của khách hàng.',
            'body' => 'Để mỗi lần chào đón đều mang sự quan tâm riêng. Tập hợp thông tin khách hàng, điểm danh và liên lạc để đội ngũ giữ kết nối giữa các buổi.',
            'bullets' => [
                0 => 'Nhắc buổi tập và thông báo studio',
                1 => 'Email và chăm sóc theo nhóm khách hàng mục tiêu',
                2 => 'Thông tin gói hội viên và lịch sử điểm danh',
                3 => 'Cổng hội viên để tự phục vụ hằng ngày',
            ],
            'link' => 'Khám phá công cụ khách hàng',
            'anchor' => 'feat-members',
        ],
        3 => [
            'id' => 'payments',
            'eyebrow' => 'Thanh toán và gói hội viên',
            'title' => 'Gói hội viên và lựa chọn buổi phù hợp với studio.',
            'body' => 'Cung cấp thói quen đều đặn hoặc linh hoạt ghé buổi lẻ. Liên kết thanh toán với từng khách để biết gói nào còn hiệu lực và điều gì cần chú ý.',
            'bullets' => [
                0 => 'Gói hội viên định kỳ và số lượt học',
                1 => 'Thanh toán buổi lẻ',
                2 => 'Thanh toán thẻ và trích nợ tự động',
                3 => 'Theo dõi thanh toán và báo cáo doanh thu',
            ],
            'link' => 'Khám phá thanh toán',
            'anchor' => 'feat-billing',
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Thiết kế xoay quanh cộng đồng',
        'title' => 'Dành cho studio chăm sóc sức khỏe hiện đại.',
        'body' => 'Công cụ đơn giản, kết nối cho buổi, gói hội viên và hoạt động studio hằng ngày.',
        'items' => [
            0 => [
                'icon' => 'calendar',
                'title' => 'Xếp lịch trôi chảy hơn',
                'body' => 'Sắp xếp buổi và huấn luyện viên có tổ chức khi thời khóa biểu thay đổi.',
            ],
            1 => [
                'icon' => 'card',
                'title' => 'Giá linh hoạt',
                'body' => 'Tự đặt giá gói hội viên, lớp đi kèm và buổi lẻ.',
            ],
            2 => [
                'icon' => 'users',
                'title' => 'Kết nối gần gũi hơn',
                'body' => 'Giữ liên lạc với khách và để mỗi lượt đến đều được quan tâm riêng.',
            ],
            3 => [
                'icon' => 'bolt',
                'title' => 'Giảm việc hành chính hằng ngày',
                'body' => 'Tập hợp việc thường ngày để bạn tập trung vào studio.',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Không gian cho điều quan trọng',
        'title' => 'Cách vận hành studio thư thái hơn.',
        'items' => [
            0 => [
                'time' => 'Trước buổi tập đầu tiên',
                'title' => 'Bắt đầu với kế hoạch rõ ràng.',
                'body' => 'Kiểm tra thời khóa biểu và lịch đặt để đội ngũ biết ai sắp đến và cần có mặt ở đâu.',
                'icon' => 'calendar',
            ],
            1 => [
                'time' => 'Trong ngày',
                'title' => 'Tập trung đồng hành cùng khách hàng.',
                'body' => 'Để khách quản lý lịch đặt tiếp theo trong khi đội ngũ tập trung vào buổi trước mắt.',
                'icon' => 'users',
            ],
            2 => [
                'time' => 'Sau lớp cuối cùng',
                'title' => 'Giữ studio tiếp tục vận hành.',
                'body' => 'Xem điểm danh, liên hệ chăm sóc khách và kiểm tra khoản thanh toán cần chú ý.',
                'icon' => 'chart',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Dù phong cách chăm sóc sức khỏe của bạn là gì,',
        'highlight' => 'hãy vận hành chuyên nghiệp.',
        'body' => 'từ không gian chăm sóc sức khỏe boutique đến cộng đồng studio đang phát triển, hãy quản lý có tổ chức và dành thêm thời gian cho khách hàng.',
        'signature' => 'Các buổi của bạn. Cộng đồng của bạn. Studio của bạn.',
    ],
];
