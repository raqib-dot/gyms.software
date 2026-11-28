<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => '이메일',

    'scheduled_report' => [
        'subject' => '체육관 리포트: :name',
        'csv_note' => '{1}첨부된 CSV에는 이 리포트에 포함된 체육관 1곳의 데이터가 있습니다.|[2,*]첨부된 CSV에는 이 리포트에 포함된 :count개 체육관의 데이터가 각각 한 행씩 있습니다.',
        'filters' => '필터: :summary',
        'open_report' => '실시간 리포트 열기',
        'footer' => '이 메일은 회원님의 주소가 ":name" 예약 발송 목록에 등록되어 있어 발송되었습니다. 소프트웨어 관리자는 리포트 → 체육관 리포트 → 리포트 예약에서 이를 변경하거나 중지할 수 있습니다.',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => ':till에서 잘못된 관리자 PIN이 너무 많이 입력되었습니다',
        'title' => '잘못된 관리자 PIN이 너무 많이 입력되었습니다',
        'greeting' => ':name님, 안녕하세요.',
        'staff_one_till' => ':name님이 오늘 잘못된 관리자 PIN을 :count번 입력했습니다. :duration 동안 :till에서 관리자 승인을 받을 수 없습니다.',
        'staff_every_till' => ':name님이 오늘 잘못된 관리자 PIN을 :count번 입력했습니다(마지막은 :till). :duration 동안 어느 계산대에서도 관리자 승인을 받을 수 없습니다.',
        'tablet' => '오늘 :till의 태블릿에서 잘못된 관리자 PIN이 :count번 입력되었습니다. :duration 동안 이 태블릿은 관리자 PIN을 받지 않습니다.',
        'tablet_device' => '오늘 :till의 태블릿(기기 ID :device)에서 잘못된 관리자 PIN이 :count번 입력되었습니다. :duration 동안 이 태블릿은 관리자 PIN을 받지 않습니다.',
        'sales_still_work' => '계산대에서 판매는 계속할 수 있습니다.',
        'next_step' => '누군가 관리자의 PIN을 추측하고 있다고 생각되면 계산대에 누가 있었는지 확인하세요. 해당 관리자는 프로필 페이지에서 새 계산대 PIN을 설정할 수 있습니다.',
        'minutes' => ':count분',
        'hours' => ':count시간',
    ],
]);
