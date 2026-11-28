@extends('layouts.app')

@section('title', 'Send SMS')

@section('content')
<div class="space-y-6 w-full max-w-3xl">

    {{-- Page header --}}
    <div>
        <h1 class="text-2xl font-bold font-display text-neutral-900 dark:text-white">Send SMS</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            Send a direct SMS to one or more platform users. Only people who agreed to texts and have not opted out can be picked. People at gyms that run on another server are not listed.
        </p>
    </div>

    @if ($messagingServiceSid)
        {{-- Messaging Service mode: Twilio handles alpha sender + country fallback routing --}}
        <div class="rounded-xl border border-neutral-200 bg-neutral-50 px-4 py-3 dark:border-neutral-700 dark:bg-neutral-900/60">
            <div class="flex items-start gap-3">
                <div class="flex-1">
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        Using Twilio Messaging Service
                        <span class="ml-1 font-mono font-semibold text-neutral-700 dark:text-neutral-200">{{ $messagingServiceSid }}</span>
                    </p>
                    <p class="mt-0.5 text-xs text-neutral-400 dark:text-neutral-500">
                        Twilio will use your registered alpha sender where supported and fall back to a phone number for countries that require it.
                        @if ($sender)
                            Direct sender <span class="font-mono font-medium">{{ $sender }}</span> is set but not used while a Messaging Service SID is configured.
                        @endif
                    </p>
                </div>
                <span class="inline-flex items-center rounded-full bg-secondary-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-secondary-700 dark:bg-secondary-500/15 dark:text-secondary-300">Messaging Service</span>
            </div>
        </div>
    @elseif ($sender)
        {{-- Direct sender mode --}}
        <div class="rounded-xl border border-neutral-200 bg-neutral-50 px-4 py-2.5 dark:border-neutral-700 dark:bg-neutral-900/60">
            <div class="flex items-center gap-2">
                <p class="flex-1 text-xs text-neutral-500 dark:text-neutral-400">
                    Sending as <span class="font-semibold text-neutral-700 dark:text-neutral-200">{{ $sender }}</span>
                </p>
                @if (! str_starts_with($sender, '+'))
                    <span class="inline-flex items-center rounded-full bg-neutral-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">Alphanumeric</span>
                    <span class="text-xs text-neutral-400 dark:text-neutral-500">· one-way, no replies</span>
                @endif
            </div>
        </div>
    @else
        {{-- Not configured --}}
        <div class="rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 dark:border-warning-500/20 dark:bg-warning-500/10">
            <p class="text-sm font-medium text-warning-800 dark:text-warning-300">No SMS sender configured</p>
            <div class="mt-1.5 space-y-1.5 text-xs text-warning-700 dark:text-warning-400">
                <p>
                    <span class="font-semibold">Recommended:</span> set
                    <code class="rounded bg-warning-100 px-1 dark:bg-warning-500/20">TWILIO_PLATFORM_MESSAGING_SERVICE_SID</code>
                    to a Twilio Messaging Service SID. Add your alphanumeric sender and fallback numbers inside the Messaging Service in Twilio Console — Twilio will then handle per-country routing automatically (including countries that require pre-registration).
                </p>
                <p>
                    <span class="font-semibold">Simple alternative:</span> set
                    <code class="rounded bg-warning-100 px-1 dark:bg-warning-500/20">TWILIO_PLATFORM_SENDER</code>
                    to an alphanumeric ID (max 11 chars, e.g. <code class="rounded bg-warning-100 px-1 dark:bg-warning-500/20">GymSoftware</code>)
                    or a Twilio phone number in E.164 format. Note: alphanumeric senders are one-way and unsupported in some countries (e.g. US, Canada).
                </p>
            </div>
        </div>
    @endif

    @if (session('success'))
        <div class="rounded-xl border border-secondary-200 bg-secondary-50 px-4 py-3 text-sm font-medium text-secondary-800 dark:border-secondary-500/20 dark:bg-secondary-500/10 dark:text-secondary-300">
            {{ session('success') }}
        </div>
    @endif

    @if ($errors->has('recipient_ids') || $errors->has('from'))
        <div class="rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm font-medium text-error-700 dark:border-error-500/20 dark:bg-error-500/10 dark:text-error-300">
            {{ $errors->first('recipient_ids') ?: $errors->first('from') }}
        </div>
    @endif

    <div class="card">
        <div class="card-header">
            <h2 class="text-base font-semibold font-display text-neutral-900 dark:text-white">Compose</h2>
        </div>
        <div class="card-body">
            <form
                id="send-sms-form"
                action="{{ route('admin.reach.sms.send') }}"
                method="POST"
                class="space-y-5"
            >
                @csrf

                {{-- Recipients --}}
                <div>
                    <label class="form-label" for="recipient-search">To</label>

                    <div
                        id="recipients-box"
                        class="min-h-[44px] cursor-text flex flex-wrap items-center gap-2 rounded-xl border border-neutral-200 bg-white px-3 py-2 transition focus-within:border-primary-400 focus-within:ring-2 focus-within:ring-primary-200 dark:border-neutral-700 dark:bg-neutral-950 dark:focus-within:border-primary-500/50 dark:focus-within:ring-primary-500/10"
                        data-focus="recipient-search"
                    >
                        <div id="chips-container" class="contents"></div>
                        <input
                            id="recipient-search"
                            type="text"
                            autocomplete="off"
                            placeholder="Search by name, email or phone…"
                            class="min-w-[200px] flex-1 border-none bg-transparent text-sm text-neutral-700 outline-none placeholder:text-neutral-400 dark:text-neutral-200"
                        />
                    </div>

                    <div class="relative z-30">
                        <ul
                            id="search-results"
                            class="absolute left-0 right-0 mt-1 hidden max-h-64 overflow-y-auto rounded-xl border border-neutral-200 bg-white py-1 shadow-lg dark:border-neutral-700 dark:bg-neutral-900"
                        ></ul>
                    </div>

                    <div id="recipient-inputs"></div>

                    @error('recipient_ids')
                        <p class="mt-1 text-xs text-error-600">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Body --}}
                <div>
                    <div class="flex items-baseline justify-between gap-3">
                        <label class="form-label" for="body">Message</label>
                        <span id="char-counter" class="text-xs text-neutral-400 dark:text-neutral-500">0 / 160</span>
                    </div>
                    <textarea
                        id="body"
                        name="body"
                        rows="5"
                        maxlength="1600"
                        placeholder="Write your SMS message here…"
                        required
                        class="form-input resize-y leading-6"
                    >{{ old('body') }}</textarea>
                    <p id="segment-hint" class="mt-1 hidden text-xs text-neutral-400 dark:text-neutral-500"></p>
                    @error('body')
                        <p class="mt-1 text-xs text-error-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex items-center justify-between gap-3">
                    <p id="recipient-count-label" class="text-sm text-neutral-400 dark:text-neutral-500">
                        No recipients selected
                    </p>
                    <button
                        type="submit"
                        id="send-btn"
                        {{ ($messagingServiceSid || $sender) ? '' : 'disabled' }}
                        class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-400/60 disabled:cursor-not-allowed disabled:bg-neutral-300 dark:bg-primary-500 dark:hover:bg-primary-400 dark:disabled:bg-neutral-700"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
                        </svg>
                        Send SMS
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script @cspNonce>
(function () {
    const searchInput = document.getElementById('recipient-search');
    const resultsList = document.getElementById('search-results');
    const chipsContainer = document.getElementById('chips-container');
    const recipientInputs = document.getElementById('recipient-inputs');
    const countLabel = document.getElementById('recipient-count-label');
    const sendBtn = document.getElementById('send-btn');
    const bodyTextarea = document.getElementById('body');
    const charCounter = document.getElementById('char-counter');
    const segmentHint = document.getElementById('segment-hint');
    const senderConfigured = {{ ($messagingServiceSid || $sender) ? 'true' : 'false' }};

    let selected = {};
    let searchTimeout = null;

    function updateSendState() {
        const count = Object.keys(selected).length;
        countLabel.textContent = count === 0
            ? 'No recipients selected'
            : `${count} recipient${count === 1 ? '' : 's'} selected`;
        sendBtn.disabled = !senderConfigured || count === 0;
    }

    function updateCharCounter() {
        const len = bodyTextarea.value.length;
        const segments = len <= 160 ? 1 : Math.ceil(len / 153);
        charCounter.textContent = `${len} / ${segments === 1 ? '160' : segments * 153}`;
        if (segments > 1) {
            segmentHint.textContent = `${segments} segments (${segments} SMS credits per recipient)`;
            segmentHint.classList.remove('hidden');
        } else {
            segmentHint.classList.add('hidden');
        }
    }

    bodyTextarea.addEventListener('input', updateCharCounter);
    updateCharCounter();

    function addRecipient(user) {
        if (selected[user.id]) return;
        selected[user.id] = user;

        const chip = document.createElement('span');
        chip.dataset.userId = user.id;
        chip.className = 'inline-flex items-center gap-1.5 rounded-lg border border-neutral-200 bg-neutral-100 pl-2.5 pr-1.5 py-1 text-xs font-medium text-neutral-700 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200';
        chip.innerHTML = `
            <span class="max-w-[9rem] truncate">${escHtml(user.name)}</span>
            <span class="text-neutral-400 dark:text-neutral-500">${escHtml(user.phone)}</span>
            <button type="button" class="rounded p-0.5 text-neutral-400 transition hover:bg-neutral-200 hover:text-neutral-700 dark:hover:bg-neutral-700 dark:hover:text-white" aria-label="Remove">
                <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        `;
        chip.querySelector('button').addEventListener('click', () => removeRecipient(user.id));
        chipsContainer.appendChild(chip);

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'recipient_ids[]';
        input.value = user.id;
        input.id = `rid-${user.id}`;
        recipientInputs.appendChild(input);

        updateSendState();
    }

    function removeRecipient(id) {
        delete selected[id];
        chipsContainer.querySelector(`[data-user-id="${id}"]`)?.remove();
        document.getElementById(`rid-${id}`)?.remove();
        updateSendState();
    }

    function escHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function roleBadge(role) {
        const map = {
            software_admin: 'bg-neutral-100 text-neutral-700 dark:bg-neutral-500/15 dark:text-neutral-300',
            gym_owner: 'bg-primary-100 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300',
            gym_admin: 'bg-secondary-100 text-secondary-700 dark:bg-secondary-500/15 dark:text-secondary-300',
            member: 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300',
        };
        const cls = map[role] ?? 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300';
        return `<span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ${cls}">${escHtml(role.replace('_', ' '))}</span>`;
    }

    function showDropdown(users) {
        resultsList.innerHTML = '';
        if (users.length === 0) {
            resultsList.innerHTML = '<li class="px-4 py-3 text-sm text-neutral-400 dark:text-neutral-500">No one found who agreed to texts</li>';
        } else {
            users.forEach(user => {
                const li = document.createElement('li');
                li.className = 'flex cursor-pointer items-center justify-between gap-3 px-4 py-2.5 text-sm transition hover:bg-neutral-50 dark:hover:bg-neutral-800 ' +
                    (selected[user.id] ? 'opacity-40 pointer-events-none' : '');
                li.innerHTML = `
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-medium text-neutral-900 dark:text-white">${escHtml(user.name)}</p>
                        <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">${escHtml(user.phone)}${user.email ? ' · ' + escHtml(user.email) : ''}</p>
                    </div>
                    ${user.role ? roleBadge(user.role) : ''}
                `;
                if (!selected[user.id]) {
                    li.addEventListener('click', () => {
                        addRecipient(user);
                        searchInput.value = '';
                        hideDropdown();
                        searchInput.focus();
                    });
                }
                resultsList.appendChild(li);
            });
        }
        resultsList.classList.remove('hidden');
    }

    function hideDropdown() {
        resultsList.classList.add('hidden');
        resultsList.innerHTML = '';
    }

    searchInput.addEventListener('input', () => {
        clearTimeout(searchTimeout);
        const q = searchInput.value.trim();
        if (q.length < 2) { hideDropdown(); return; }
        searchTimeout = setTimeout(() => {
            fetch(`{{ route('admin.reach.sms.search') }}?q=${encodeURIComponent(q)}`, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
            .then(r => r.json())
            .then(users => showDropdown(users))
            .catch(() => hideDropdown());
        }, 220);
    });

    searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hideDropdown();
        if (e.key === 'Backspace' && searchInput.value === '') {
            const ids = Object.keys(selected);
            if (ids.length > 0) removeRecipient(ids[ids.length - 1]);
        }
    });

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#recipients-box') && !e.target.closest('#search-results')) {
            hideDropdown();
        }
    });

    updateSendState();
})();
</script>
@endsection
