<?php

return [
    'title' => 'Kiểm soát ra vào trên đám mây cho phòng gym | gyms.software',
    'description' => 'Bảo vệ lối vào phòng gym bằng PIN, QR, vân tay và RFID. Quản lý quy tắc ra vào, xem ảnh lúc vào và biết ai đang có mặt tại cơ sở từ một bảng điều khiển trên đám mây.',
    'featuresLabel' => 'Tính năng kiểm soát ra vào',
    'hero' => [
        'eyebrow' => 'Tính năng',
        'title' => 'Kiểm soát ra vào trên đám mây',
        'highlight' => '',
        'subtitle' => 'Ra vào an toàn.',
        'accent' => 'Kiểm soát thông minh hơn.',
        'body' => 'Điểm danh bằng PIN, QR, vân tay hoặc RFID tại cổng xoay. Mỗi lượt vào đều được chụp ảnh để đối chiếu với ảnh đăng ký của hội viên, giúp phát hiện việc dùng chung thẻ hội viên sớm hơn.',
        'cta' => 'Bắt đầu dùng thử 14 ngày',
        'notes' => [
            0 => 'Không có phí thiết lập',
            1 => 'Sẵn sàng kết nối cổng xoay',
            2 => 'Theo dõi hoạt động trực tiếp',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Ra vào bằng PIN',
            'body' => 'Ra vào an toàn với mã PIN cá nhân',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Ra vào bằng QR',
            'body' => 'Quét mã QR của hội viên từ ứng dụng',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Vân tay',
            'body' => 'Ra vào bằng sinh trắc học vân tay',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Chạm thẻ hoặc móc khóa RFID để ra vào',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Tích hợp cổng xoay',
            'body' => 'Kết nối cổng xoay và thiết bị kiểm soát ra vào tương thích',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Ảnh lúc vào',
            'body' => 'Chụp ảnh mỗi lượt vào',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Người đang có mặt',
            'body' => 'Biết ai đang có mặt tại cơ sở theo thời gian thực',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Quy tắc ra vào',
            'body' => 'Thiết lập quy tắc, giới hạn và quyền truy cập',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Kiểm soát dễ dàng, nắm rõ toàn bộ',
            'title' => 'Kiểm soát mọi lượt vào',
            'highlight' => 'từ một bảng điều khiển.',
            'body' => 'Quản lý điểm ra vào, lượt vào trực tiếp, điểm danh và an ninh tại một nơi. Xem ai đang đến và rời đi, theo dõi các lượt bị từ chối và nắm rõ toàn cảnh cơ sở theo thời gian thực.',
            'bullets' => [
                0 => 'Luồng lượt vào trực tiếp và theo dõi hoạt động',
                1 => 'Quản lý nhiều điểm ra vào và chi nhánh',
                2 => 'Xem ảnh hội viên và phương thức ra vào',
                3 => 'Theo dõi các lượt bị từ chối và cảnh báo an ninh',
                4 => 'Truy cập từ mọi nơi, trên mọi thiết bị',
            ],
            'link' => 'Xem cách hoạt động',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Nhiều phương thức ra vào',
            'title' => 'Hỗ trợ mọi phương thức ra vào.',
            'body' => 'Cung cấp cho hội viên các cách ra vào linh hoạt và an toàn, tất cả được quản lý trong một hệ thống.',
            'bullets' => [
                0 => 'Mã PIN cho hội viên và nhân viên',
                1 => 'Mã QR từ ứng dụng hội viên hoặc thẻ in',
                2 => 'Ra vào bằng vân tay nhanh chóng và an toàn',
                3 => 'Thẻ, móc khóa hoặc vòng tay RFID',
            ],
            'link' => 'Khám phá kiểm soát ra vào',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Ra vào bằng PIN',
                    'body' => 'Mã PIN riêng cho hội viên và nhân viên',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Ra vào bằng mã QR',
                    'body' => 'Quét từ ứng dụng hội viên hoặc thẻ in',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Ra vào bằng vân tay',
                    'body' => 'Ra vào bằng sinh trắc học nhanh chóng và an toàn',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Ra vào bằng RFID',
                    'body' => 'Chạm thẻ, móc khóa hoặc vòng tay',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Quy tắc thông minh',
            'title' => 'Quy tắc ra vào hoạt động tự động.',
            'body' => 'Thiết lập quy tắc và quyền để kiểm soát ai được vào, vào lúc nào và ở đâu. Hệ thống kiểm tra trạng thái hội viên, giới hạn lượt đến và nhiều điều kiện khác.',
            'bullets' => [
                0 => 'Kiểm tra hiệu lực gói hội viên',
                1 => 'Thiết lập ngày và giờ được phép',
                2 => 'Kiểm soát giới hạn lượt đến',
                3 => 'Quản lý quyền ra vào theo gói hội viên',
            ],
            'link' => 'Khám phá quy tắc ra vào',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Hiệu lực gói hội viên',
                    'body' => 'Chỉ hội viên có gói còn hiệu lực được vào',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Giờ được phép',
                    'body' => 'Thiết lập giờ và ngày ra vào',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Giới hạn lượt đến',
                    'body' => 'Kiểm soát tần suất hội viên được vào',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Cấp độ truy cập',
                    'body' => 'Quy tắc riêng cho từng gói hội viên',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Ngăn việc dùng chung thẻ hội viên',
            'title' => 'Chụp ảnh mỗi lượt vào.',
            'body' => 'Mỗi lần điểm danh đều chụp ảnh trực tiếp để nhân viên đối chiếu với ảnh đăng ký của hội viên. Phát hiện việc dùng chung thẻ và ra vào trái phép, giữ cho cơ sở an toàn và công bằng.',
            'bullets' => [
                0 => 'Tự động chụp ảnh khi vào',
                1 => 'Xem đối chiếu với ảnh đăng ký',
                2 => 'Phát hiện việc dùng chung thẻ hội viên',
                3 => 'Xem ảnh lúc vào trên bảng điều khiển',
            ],
            'link' => 'Tìm hiểu thêm',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Tình hình cơ sở trực tiếp',
            'title' => 'Bảng điều khiển người đang có mặt theo thời gian thực.',
            'body' => 'Biết chính xác ai đang có mặt tại cơ sở, gồm giờ điểm danh, phương thức ra vào và vị trí. Giúp đội ngũ nắm rõ tình hình và bảo vệ hội viên.',
            'bullets' => [
                0 => 'Điểm danh hội viên trực tiếp',
                1 => 'Giờ vào và phương thức ra vào',
                2 => 'Sức chứa và trạng thái điểm ra vào',
            ],
            'link' => 'Xem bản demo trực tiếp',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Linh hoạt với mọi cách bố trí',
            'title' => 'Kiểm soát ra vào cho mọi cơ sở kinh doanh.',
            'body' => 'Dù bạn vận hành một phòng gym, nhiều chi nhánh hay cần ra vào 24/7, gyms.software đều đáp ứng.',
            'bullets' => [
                0 => 'Cơ sở một địa điểm',
                1 => 'Phòng gym nhiều chi nhánh kết nối',
                2 => 'Ra vào linh hoạt 24/7 cho hội viên',
            ],
            'link' => 'Xem mọi giải pháp',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Một chi nhánh',
            'body' => 'Phù hợp với phòng gym và studio độc lập.',
            'bullets' => [
                0 => '1 chi nhánh',
                1 => 'Mọi phương thức ra vào',
                2 => 'Một bảng điều khiển kết nối',
            ],
        ],
        1 => [
            'title' => 'Nhiều chi nhánh',
            'body' => 'Quản lý nhiều chi nhánh từ một nền tảng.',
            'bullets' => [
                0 => 'Các chi nhánh kết nối',
                1 => 'Quản lý tập trung',
                2 => 'Quy tắc riêng theo chi nhánh',
            ],
        ],
        2 => [
            'title' => 'Ra vào 24/7',
            'body' => 'Lý tưởng cho phòng gym không có nhân viên trực và nhu cầu ra vào linh hoạt.',
            'bullets' => [
                0 => 'Hội viên tự ra vào',
                1 => 'Quy tắc ra vào tự động',
                2 => 'Giám sát theo thời gian thực',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Được thiết kế để ra vào cơ sở thể hình an toàn',
        'title' => 'Cơ sở an toàn, thông minh và hiệu quả hơn.',
        'body' => 'Để việc ra vào an toàn trở thành một phần tự nhiên của mỗi lần đến.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'An ninh tốt hơn',
                'body' => 'Phát hiện ra vào trái phép và dùng chung thẻ hội viên',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Điểm danh nhanh hơn',
                'body' => 'Hội viên vào nhanh chóng, dễ dàng',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Giảm công việc hành chính',
                'body' => 'Tự động hóa kiểm soát ra vào và tiết kiệm thời gian',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Trách nhiệm của hội viên',
                'body' => 'Duy trì cộng đồng công bằng và có trách nhiệm',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Dành cho chủ phòng gym',
        'title' => 'Chào đón nồng nhiệt. Kiểm soát cửa chặt chẽ.',
        'body' => 'Cho hội viên tự do tập luyện theo cách của mình, với quy tắc ra vào rõ ràng và thông tin cần thiết cho đội ngũ. Hội viên đến thuận tiện hơn. Bạn yên tâm hơn.',
        'signature' => 'Cơ sở của bạn. Quy tắc của bạn.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 cách',
                'label' => 'điểm danh',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Mỗi lượt vào',
                'label' => 'đều có ảnh lưu lại',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'ra vào linh hoạt',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Một nơi',
                'label' => 'nắm rõ toàn bộ',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Một trải nghiệm kết nối',
        'title' => 'Từ cửa vào đến bảng điều khiển.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Nhận diện',
                'body' => 'Hội viên dùng PIN, mã QR, vân tay hoặc thẻ RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Kiểm tra',
                'body' => 'Kiểm tra quy tắc về gói hội viên, giờ ra vào và giới hạn lượt đến.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Chụp ảnh',
                'body' => 'Ảnh lúc vào được lưu để đội ngũ xem lại.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Chào đón',
                'body' => 'Lượt vào được duyệt sẽ mở cổng xoay và cập nhật điểm danh.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Bắt đầu với kiểm soát ra vào trên đám mây',
        'highlight' => '',
        'body' => 'Khám phá nền tảng với bản dùng thử 14 ngày. Tìm cách thông minh hơn để chào đón hội viên.',
    ],
];
