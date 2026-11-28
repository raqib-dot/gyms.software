@php
    $emailBrand = $emailBrand ?? app(\App\Services\EmailBranding::class)->forView(get_defined_vars());
    $brandName = $emailBrand['name'];
    $brandHomeUrl = $emailBrand['homeUrl'];
    $brandLogoUrl = isset($message) && $emailBrand['logoPath']
        ? $message->embed($emailBrand['logoPath'])
        : $emailBrand['logoUrl'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="format-detection" content="telephone=no,date=no,address=no,email=no">
    <title>@yield('title', $brandName)</title>
    <style>
        @media only screen and (max-width: 600px) {
            .email-shell { padding: 20px 12px !important; }
            .email-content { padding: 28px 22px !important; }
            .email-footer { padding: 24px 22px !important; }
            .email-heading { font-size: 25px !important; line-height: 1.3 !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;width:100%;background-color:#f1f4f8;font-family:Arial,Helvetica,sans-serif;color:#172b4d;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
    <div style="display:none;font-size:1px;line-height:1px;color:#f1f4f8;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">@yield('preheader')</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f1f4f8" style="width:100%;border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt;">
        <tr>
            <td class="email-shell" align="center" style="padding:40px 20px;">
                <!--[if mso]>
                <table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0"><tr><td>
                <![endif]-->
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:640px;table-layout:fixed;border:1px solid #e0e6ef;border-spacing:0;border-radius:16px;mso-table-lspace:0pt;mso-table-rspace:0pt;">
                    <tr>
                        <td align="center" bgcolor="#10233f" style="padding:24px 32px;background-color:#10233f;border-radius:15px 15px 0 0;border-bottom:4px solid #1672ec;">
                            <a href="{{ $brandHomeUrl }}" style="display:inline-block;max-width:100%;text-decoration:none;color:#ffffff;{{ $brandLogoUrl && $emailBrand['logoOnWhite'] ? 'padding:12px 18px;background-color:#ffffff;border-radius:10px;' : '' }}">
                                @if($brandLogoUrl)
                                    <img src="{{ $brandLogoUrl }}" width="148" @if($emailBrand['platform']) height="69" @endif alt="{{ $brandName }}" style="display:block;width:148px;height:auto;max-width:100%;max-height:120px;object-fit:contain;border:0;color:{{ $emailBrand['logoOnWhite'] ? '#10233f' : '#ffffff' }};font-size:18px;">
                                @else
                                    <span style="color:#ffffff;font-size:24px;line-height:1.4;font-weight:700;">{{ $brandName }}</span>
                                @endif
                            </a>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-content" style="padding:34px 36px 32px;overflow-wrap:break-word;word-wrap:break-word;">
                            @hasSection('eyebrow')
                                <p style="margin:0 0 12px;color:#1664cb;font-size:11px;line-height:1.5;letter-spacing:1.6px;text-transform:uppercase;font-weight:700;">@yield('eyebrow')</p>
                            @endif
                            @hasSection('heading')
                                <h1 class="email-heading" style="margin:0;color:#10233f;font-size:28px;line-height:1.3;letter-spacing:-0.5px;font-weight:700;">@yield('heading')</h1>
                            @endif
                            @hasSection('intro')
                                <p style="margin:14px 0 26px;color:#526176;font-size:15px;line-height:1.75;">@yield('intro')</p>
                            @endif
                            @yield('content')
                            @hasSection('salutation')
                                @yield('salutation')
                            @else
                            <p style="margin:26px 0 0;color:#526176;font-size:14px;line-height:1.75;">
                                Kind regards,<br>
                                <strong style="color:#172b4d;font-weight:600;">The {{ $brandName }} team</strong>
                            </p>
                            @endif
                            @yield('subcopy')
                        </td>
                    </tr>
                    <tr>
                        <td class="email-footer" bgcolor="#f8fafc" style="padding:26px 36px;background-color:#f8fafc;border-top:1px solid #e3e9f1;border-radius:0 0 15px 15px;">
                            <p style="margin:0;color:#172b4d;font-size:14px;line-height:1.5;font-weight:700;">{{ $brandName }}</p>
                            @if($emailBrand['platform'])
                                <p style="margin:4px 0 14px;color:#65748a;font-size:12px;line-height:1.6;">All-in-one gym management software.</p>
                            @endif
                            <p style="margin:0;font-size:12px;line-height:2;">
                                <a href="{{ $brandHomeUrl }}" style="color:#285d9b;text-decoration:underline;">Website</a>
                                @if($emailBrand['platform'])
                                <span style="color:#b0bdcd;">&nbsp;&nbsp;&middot;&nbsp;&nbsp;</span>
                                <a href="{{ $brandHomeUrl }}/contact" style="color:#285d9b;text-decoration:underline;">Contact us</a>
                                <span style="color:#b0bdcd;">&nbsp;&nbsp;&middot;&nbsp;&nbsp;</span>
                                <a href="{{ $brandHomeUrl }}/privacy" style="color:#285d9b;text-decoration:underline;">Privacy policy</a>
                                @endif
                            </p>
                            <p style="margin:14px 0 0;color:#65748a;font-size:11px;line-height:1.7;">&copy; {{ now()->year }} {{ $brandName }}. All rights reserved.</p>
                        </td>
                    </tr>
                </table>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;table-layout:fixed;border-collapse:collapse;">
                    <tr>
                        <td align="center" style="padding:20px 24px 0;color:#65748a;font-size:11px;line-height:1.8;">@yield('reason')</td>
                    </tr>
                </table>
                <!--[if mso]>
                </td></tr></table>
                <![endif]-->
            </td>
        </tr>
    </table>
</body>
</html>
