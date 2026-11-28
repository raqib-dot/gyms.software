<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Email confirmed</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-[#020713] text-white antialiased">
    <main class="grid min-h-screen place-items-center px-6 py-10" style="background-image: radial-gradient(ellipse at 8% -5%, rgba(20,184,166,0.22) 0%, transparent 35%), radial-gradient(ellipse at 92% 20%, rgba(37,99,235,0.18) 0%, transparent 38%);">
        <section class="w-full max-w-2xl rounded-3xl border border-white/10 bg-white/[0.06] p-8 text-center shadow-2xl shadow-black/30 backdrop-blur-xl">
            <div class="mx-auto grid h-20 w-20 place-items-center rounded-full bg-emerald-300/15 text-emerald-300 ring-8 ring-emerald-300/8">
                <svg viewBox="0 0 24 24" class="h-10 w-10" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M20 6 9 17l-5-5" />
                </svg>
            </div>
            <p class="mt-6 text-xs font-black uppercase tracking-[0.32em] text-cyan-200">{{ $gym->name }}</p>
            <h1 class="mt-3 text-4xl font-black tracking-tight">Email confirmed</h1>
            @if($pinEmailSent)
                <p class="mx-auto mt-4 max-w-xl text-lg font-semibold text-white/70">Your PIN has been sent to your email address.</p>
            @else
                <p class="mx-auto mt-4 max-w-xl text-lg font-semibold text-white/70">Your email is confirmed, but we could not send the PIN email. Please speak to reception.</p>
            @endif
            <p class="mt-6 text-sm font-medium text-white/40">You can close this page.</p>
        </section>
    </main>
</body>
</html>
