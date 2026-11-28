{{-- Opened on the member's phone from the verification email.

     Two states in one view. Before the tap it is a button and nothing has
     happened yet: mail scanners and link previewers fetch the URL before the
     person ever sees it, so a page that verified on sight would be verifying
     for a robot. After the POST it says so, and the kiosk they are standing at
     has already moved on by itself. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $confirmed ? 'Email verified' : 'Verify your email' }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-[#020713] text-white antialiased">
    <main class="grid min-h-screen place-items-center px-6 py-10" style="background-image: radial-gradient(ellipse at 8% -5%, rgba(20,184,166,0.22) 0%, transparent 35%), radial-gradient(ellipse at 92% 20%, rgba(37,99,235,0.18) 0%, transparent 38%);">
        <section class="w-full max-w-2xl rounded-3xl border border-white/10 bg-white/[0.06] p-8 text-center shadow-2xl shadow-black/30 backdrop-blur-xl">
            @if($confirmed)
                <div class="mx-auto grid h-20 w-20 place-items-center rounded-full bg-emerald-300/15 text-emerald-300 ring-8 ring-emerald-300/8">
                    <svg viewBox="0 0 24 24" class="h-10 w-10" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M20 6 9 17l-5-5" />
                    </svg>
                </div>
                <p class="mt-6 text-xs font-black uppercase tracking-[0.32em] text-cyan-200">{{ $gym->name }}</p>
                <h1 class="mt-3 text-4xl font-black tracking-tight">Email verified</h1>
                <p class="mx-auto mt-4 max-w-xl text-lg font-semibold text-white/70">Go back to the screen at the gym — it has carried on already.</p>
                <p class="mt-6 text-sm font-medium text-white/40">You can close this page.</p>
            @else
                <p class="text-xs font-black uppercase tracking-[0.32em] text-cyan-200">{{ $gym->name }}</p>
                <h1 class="mt-3 text-4xl font-black tracking-tight">Verify your email</h1>
                <p class="mx-auto mt-4 max-w-xl text-lg font-semibold text-white/70">{{ $email }}</p>
                <form method="POST" action="{{ $confirmUrl }}" class="mt-8">
                    @csrf
                    <button type="submit" class="inline-flex min-h-14 w-full max-w-sm items-center justify-center rounded-2xl bg-emerald-400 px-8 text-base font-black text-slate-950 shadow-lg shadow-emerald-500/20 transition hover:bg-emerald-300">
                        This is my email
                    </button>
                </form>
                <p class="mx-auto mt-6 max-w-xl text-sm font-medium text-white/40">Then go back to the screen at the gym. If you are not signing up right now, close this page — nothing has been created.</p>
            @endif
        </section>
    </main>
</body>
</html>
