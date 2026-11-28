<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => '認証情報が登録内容と一致しません。',
    'password' => '入力されたパスワードが正しくありません。',
    'throttle' => 'ログイン試行回数が上限に達しました。:seconds秒後にもう一度お試しください。',
    'sign_in' => 'サインイン',
    'sign_out' => 'サインアウト',
    'email' => 'メールアドレス',
    'password' => 'パスワード',
    'forgot_password' => 'パスワードをお忘れですか?',
    'remember_me' => 'ログイン状態を保持する',
    'code' => 'コード',
    'verify' => '確認',
    'back_to_login' => 'ログインに戻る',
    'two_factor' => [
        'prompt' => '認証アプリに表示されている認証コードを入力して、アカウントへのアクセスを確認してください。',
        'recovery_hint' => '認証アプリを利用できない場合は、リカバリーコードのいずれかを入力してください。',
        'recovery_code' => 'リカバリーコード',
    ],
]);
