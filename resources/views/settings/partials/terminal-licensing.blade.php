@php
    $showTerminalSettingsBackLink = $showTerminalSettingsBackLink ?? true;
    $terminalSettingsEyebrow = $terminalSettingsEyebrow ?? 'Kiosk Settings';
    // Callers that render this partial for one section of it — and the tests
    // that render it directly — pass neither of these. No readers and no Stripe
    // is the honest default: the section then only offers the connect link.
    $cardReaders = $cardReaders ?? [];
    $cardReaderStripeReady = $cardReaderStripeReady ?? false;
    $cardReaderScreens = $cardReaderScreens ?? [];
    // The models the "Add a card reader" dropdown offers, and whether each one
    // registers with a pairing code or pairs over Bluetooth.
    $cardReaderModels = $cardReaderModels ?? \App\Models\StripeTerminalReader::connectableModels();

    $meta = [
        'check_in' => ['title' => 'Sign-in & Registration Terminal', 'description' => 'Authenticate members and open registration from the same terminal.'],
        'check_out' => ['title' => 'Sign-out Terminal', 'description' => 'Member sign-out terminal.'],
        'registration' => ['title' => 'Registration Terminal', 'description' => 'Standalone member and guest registration terminal.'],
        'classes' => ['title' => 'Classes Terminal', 'description' => 'Member-facing class booking terminal.'],
        'pos' => ['title' => 'POS Terminal', 'description' => 'Staff checkout terminal.'],
    ];

    $methodLabels = [
        'pin' => 'PIN',
        'qr_code' => 'QR Code',
        'fingerprint' => 'Fingerprint',
        'rfid' => 'RFID',
    ];
@endphp

<div class="kiosk-links-page rounded-2xl border border-slate-200 bg-slate-50/95 p-3 shadow-sm sm:p-4 lg:p-5 space-y-4">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-neutral-500">{{ $terminalSettingsEyebrow }}</p>
            <h1 class="mt-1.5 text-xl font-bold text-slate-900">Terminal Licensing & Configuration</h1>
            <p class="mt-1 text-xs text-slate-500">Issue licenses, rotate secrets, and manage sign-in, authentication, and registration behavior from one workspace.</p>
        </div>
        @if($showTerminalSettingsBackLink)
            <a href="{{ route('settings.index') }}" class="btn-secondary">All Settings</a>
        @endif
    </div>

    <section class="kiosk-reader-card bg-white border border-slate-200 rounded-xl shadow-sm">
        <div class="kiosk-reader-head">
            <div>
                <h2 class="kiosk-reader-title">Card readers</h2>
                <p class="kiosk-reader-subtitle">Take joining and renewal payments on a Stripe reader standing next to a terminal.</p>
            </div>
            @if($cardReaderStripeReady)
                <form method="POST" action="{{ route('settings.kiosk.card-readers.sync') }}">
                    @csrf
                    <button type="submit" class="btn-secondary">Refresh from Stripe</button>
                </form>
            @endif
        </div>

        @if(! $cardReaderStripeReady)
            <p class="kiosk-reader-blocked">
                A reader belongs to the gym's own Stripe account, so connect Stripe in
                <a href="{{ route('settings.integrations') }}">integration settings</a> before registering one.
            </p>
        @else
            @if(empty($cardReaders))
                <p class="kiosk-reader-empty">No readers registered yet.</p>
            @else
                {{-- The URL travels as a data attribute, not inline in the script
                     below: this page's CSP allows only a nonce'd script, and the
                     script is read and run as plain JavaScript by
                     tests/js/terminal-connection-controls.test.mjs, where a Blade
                     directive would be a syntax error. --}}
                <ul class="kiosk-reader-list" data-card-reader-states-url="{{ route('settings.kiosk.card-readers.states') }}">
                    @foreach($cardReaders as $readerRow)
                        <li class="kiosk-reader-row">
                            <div class="kiosk-reader-row-main">
                                <span class="kiosk-reader-name">{{ $readerRow['name'] }}</span>
                                @php
                                    // Built in one go rather than with inline conditionals.
                                    // Blade does not compile two directives butted together
                                    // with no space between them, which leaves the second one
                                    // as literal text and a stray endif — and that took the
                                    // whole Terminals page down with a parse error.
                                    //
                                    // "last seen" is left off a handheld: Stripe only hears
                                    // from a reader it talks to directly, so for one of those
                                    // the timestamp is whenever it was registered and means
                                    // nothing afterwards.
                                    $readerMetaParts = array_values(array_filter([
                                        $readerRow['device_name'] ?? ($readerRow['device_type'] ?: 'Card reader'),
                                        $readerRow['serial_number'] ?: null,
                                        (! empty($readerRow['last_seen_at']) && empty($readerRow['is_mobile']))
                                            ? 'last seen '.$readerRow['last_seen_at']
                                            : null,
                                    ]));
                                @endphp
                                <span class="kiosk-reader-meta">{{ implode(' · ', $readerMetaParts) }}</span>
                            </div>
                            <div class="kiosk-reader-pills">
                                @if(!empty($readerRow['is_mobile']))
                                    {{-- Stripe calls every handheld offline, because it has no
                                         connection of its own. Only the tablet it is paired with
                                         knows whether it is switched on and in range. --}}
                                    <span class="kiosk-package-pill kiosk-package-pill-enabled">Bluetooth</span>
                                    @php
                                        // What the tablet holding this reader says it is doing. Stripe
                                        // cannot answer it — it calls every handheld offline — so this is
                                        // the tablet's word, and it goes quiet once the tablet does.
                                        $readerPairingState = (string) ($readerRow['pairing_state'] ?? '');
                                    @endphp
                                    @if($readerPairingState === 'updating')
                                        {{-- A first pairing installs firmware on the reader and it is not
                                             quick: twenty minutes is normal. Saying "not paired" through
                                             all of it is what gets a reader switched off half way. --}}
                                        <span class="kiosk-package-pill kiosk-package-pill-warning" data-reader-live="{{ $readerRow['id'] }}">
                                            Updating {{ (int) ($readerRow['update_progress'] ?? 0) }}%
                                        </span>
                                    @elseif($readerPairingState === 'pairing')
                                        <span class="kiosk-package-pill kiosk-package-pill-warning" data-reader-live="{{ $readerRow['id'] }}">Pairing…</span>
                                    @elseif($readerPairingState === 'connected')
                                        <span class="kiosk-package-pill kiosk-package-pill-enabled" data-reader-live="{{ $readerRow['id'] }}">Paired</span>
                                    @elseif(!empty($readerRow['awaiting_pairing']))
                                        {{-- Added here by serial number, and no tablet has found it yet. --}}
                                        <span class="kiosk-package-pill kiosk-package-pill-warning" data-reader-live="{{ $readerRow['id'] }}">Not paired yet</span>
                                    @else
                                        <span class="kiosk-package-pill kiosk-package-pill-enabled" data-reader-live="{{ $readerRow['id'] }}" hidden></span>
                                    @endif
                                @else
                                    {{-- Kept current by the poll below, which re-reads Stripe. A stored
                                         "online" too old to trust shows as Checking… until it does. --}}
                                    <span class="kiosk-package-pill {{ $readerRow['online'] ? 'kiosk-package-pill-enabled' : 'kiosk-package-pill-warning' }}" data-reader-live="{{ $readerRow['id'] }}" data-reader-countertop>
                                        {{ $readerRow['online'] ? 'Online' : (!empty($readerRow['status_checking']) ? 'Checking…' : 'Offline') }}
                                    </span>
                                @endif
                                @if(!empty($readerRow['test_mode']))
                                    <span class="kiosk-package-pill kiosk-package-pill-disabled">
                                        {{ !empty($readerRow['simulated']) ? 'Simulated' : 'Test mode' }}
                                    </span>
                                @endif
                            </div>
                            <div class="kiosk-reader-actions">
                                {{-- A name can go wrong, and until this was here the only way
                                     to put one right was to remove the reader and add it
                                     back, which drops the terminal it was assigned to. --}}
                                <form method="POST" action="{{ route('settings.kiosk.card-readers.rename', ['cardReader' => $readerRow['id']]) }}" class="kiosk-reader-rename">
                                    @csrf
                                    <input type="text" name="label" value="{{ $readerRow['name'] }}" maxlength="80" class="kiosk-reader-rename-input" aria-label="Name for {{ $readerRow['name'] }}">
                                    <button type="submit" class="kiosk-reader-action">Rename</button>
                                </form>
                                <form method="POST" action="{{ route('settings.kiosk.card-readers.reset', ['cardReader' => $readerRow['id']]) }}">
                                    @csrf
                                    <button type="submit" class="kiosk-reader-action">Clear</button>
                                </form>
                                <form method="POST" action="{{ route('settings.kiosk.card-readers.destroy', ['cardReader' => $readerRow['id']]) }}" data-confirm="Remove {{ $readerRow['name'] }}? Terminals using it will stop taking card payments.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="kiosk-reader-action kiosk-reader-action-danger">Remove</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
                <p class="kiosk-reader-hint">A reader stuck on an old payment takes no new ones. Clear frees it.</p>
            @endif

            {{-- Stripe keeps this picture per reader model, not per reader, so
                 there is one row for each model the gym owns. A model that
                 cannot show a picture gets no row. --}}
            @if(!empty($cardReaderScreens))
                <div class="kiosk-reader-screens">
                    <span class="kiosk-credential-label kiosk-credential-label-inline">Idle screen picture</span>
                    <p class="text-xs text-slate-500">The picture a reader shows while it waits for a payment. It goes on every reader of that model at your gym. Your gym logo goes on by itself when a reader is added: the light logo on a dark screen if you have added one, otherwise your main logo on a white screen. To show your own picture instead, upload it below. Each model needs a different picture, and each row lists what that model takes.</p>
                    <ul class="kiosk-reader-list">
                        @foreach($cardReaderScreens as $screenRow)
                            @php
                                $screenUploadedAt = $screenRow['uploaded_at'] !== ''
                                    ? \Illuminate\Support\Carbon::parse($screenRow['uploaded_at'])->format('j M Y')
                                    : '';
                                $screenMeta = $screenRow['width'].' x '.$screenRow['height'].' pixels';
                                $screenCurrent = match (true) {
                                    $screenRow['source'] === 'logo' => 'Your gym logo',
                                    $screenRow['filename'] !== '' => $screenRow['filename'].($screenUploadedAt !== '' ? ', uploaded '.$screenUploadedAt : ''),
                                    default => 'Standard Stripe screen',
                                };
                            @endphp
                            <li class="kiosk-reader-row">
                                <div class="kiosk-reader-row-main">
                                    <span class="kiosk-reader-name">{{ $screenRow['name'] }}</span>
                                    <span class="kiosk-reader-meta">{{ $screenMeta }} · {{ $screenCurrent }}</span>
                                </div>
                                {{-- The data attributes let the page check a picture as soon
                                     as it is chosen, against the same rules the server applies. --}}
                                <form method="POST" action="{{ route('settings.kiosk.card-readers.screen.store') }}" enctype="multipart/form-data" class="kiosk-reader-actions"
                                      data-screen-upload
                                      data-screen-name="{{ $screenRow['name'] }}"
                                      data-screen-width="{{ $screenRow['width'] }}"
                                      data-screen-height="{{ $screenRow['height'] }}"
                                      data-screen-formats="{{ implode(',', $screenRow['formats']) }}">
                                    @csrf
                                    <input type="hidden" name="screen_model" value="{{ $screenRow['device_type'] }}">
                                    <input type="file" name="screen_image" accept="{{ $screenRow['accept'] }}" required class="kiosk-reader-screen-file" aria-label="Your own picture for {{ $screenRow['name'] }}" aria-describedby="screen-spec-{{ $screenRow['device_type'] }}" data-screen-file>
                                    <button type="submit" class="kiosk-reader-action" data-screen-submit>Upload your own</button>
                                </form>
                                @if($screenRow['logo_available'] && $screenRow['source'] !== 'logo')
                                    <form method="POST" action="{{ route('settings.kiosk.card-readers.screen.logo') }}">
                                        @csrf
                                        <input type="hidden" name="screen_model" value="{{ $screenRow['device_type'] }}">
                                        <button type="submit" class="kiosk-reader-action">Use gym logo</button>
                                    </form>
                                @endif
                                @if(in_array($screenRow['source'], ['logo', 'upload'], true))
                                    <form method="POST" action="{{ route('settings.kiosk.card-readers.screen.destroy') }}" data-confirm="Remove the picture from every {{ $screenRow['name'] }}?">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="screen_model" value="{{ $screenRow['device_type'] }}">
                                        <button type="submit" class="kiosk-reader-action kiosk-reader-action-danger">Remove</button>
                                    </form>
                                @endif
                                {{-- The rule sits under the row it belongs to, because a gym
                                     with two models has two different rules on this page. --}}
                                <dl class="kiosk-reader-screen-spec" id="screen-spec-{{ $screenRow['device_type'] }}">
                                    <div><dt>File type</dt><dd>{{ $screenRow['spec']['formats'] }}</dd></div>
                                    <div><dt>Size</dt><dd>{{ $screenRow['spec']['size'] }}</dd></div>
                                    <div><dt>Shape</dt><dd>{{ $screenRow['spec']['orientation'] }}</dd></div>
                                    <div><dt>File size</dt><dd>{{ $screenRow['spec']['file_size'] }}</dd></div>
                                    <div><dt>Colour</dt><dd>{{ $screenRow['spec']['colour'] }}</dd></div>
                                </dl>
                                <p class="kiosk-reader-screen-rule">{{ $screenRow['rule'] }} {{ $screenRow['reaches'] }}</p>
                                <p class="kiosk-reader-screen-error text-xs text-red-600" data-screen-check hidden></p>
                                @if(old('screen_model') === $screenRow['device_type'])
                                    @error('screen_image')
                                        <p class="kiosk-reader-screen-error text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Every model's rules, not only the ones the gym owns, so a picture
                 can be made ready before a new reader arrives. --}}
            @if(!empty($cardReaderScreenSpecs))
                <details class="kiosk-reader-screen-guide">
                    <summary>Idle screen picture sizes for every reader model</summary>
                    <div class="kiosk-reader-screen-guide-scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Reader</th>
                                    <th scope="col">File type</th>
                                    <th scope="col">Size</th>
                                    <th scope="col">Shape</th>
                                    <th scope="col">File size</th>
                                    <th scope="col">Colour</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($cardReaderScreenSpecs as $specRow)
                                    <tr>
                                        <th scope="row">{{ $specRow['name'] }}</th>
                                        <td>{{ $specRow['spec']['formats'] }}</td>
                                        <td>{{ $specRow['spec']['size'] }}</td>
                                        <td>{{ $specRow['spec']['orientation'] }}</td>
                                        <td>{{ $specRow['spec']['file_size'] }}</td>
                                        <td>{{ $specRow['spec']['colour'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif

            {{-- The model comes first because it decides what is asked next: a
                 countertop reader shows a pairing code, a handheld has only the
                 serial number printed on it. Without JavaScript both sets of
                 fields stay visible and the server reads the one that matches
                 the model. --}}
            <form method="POST" action="{{ route('settings.kiosk.card-readers.store') }}" class="kiosk-pair-form" data-reader-add-form>
                @csrf
                <div class="kiosk-pair-head">
                    <span class="kiosk-credential-label kiosk-credential-label-inline">Add a card reader</span>
                </div>
                <label class="kiosk-reader-model">
                    <span class="kiosk-reader-model-label">Reader model</span>
                    <select name="device_model" class="kiosk-pair-input kiosk-reader-model-select" required data-reader-model>
                        <option value="">Choose a model</option>
                        @foreach($cardReaderModels as $readerModelGroup => $readerModels)
                            <optgroup label="{{ $readerModelGroup }}">
                                @foreach($readerModels as $readerDeviceType => $readerModel)
                                    <option value="{{ $readerDeviceType }}" data-connection="{{ $readerModel['connection'] }}" {{ old('device_model') === $readerDeviceType ? 'selected' : '' }}>{{ $readerModel['name'] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                @error('device_model')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror

                <div class="kiosk-reader-panel" data-reader-panel="pairing_code">
                    <p class="text-xs text-slate-500">On the reader, swipe right from the left edge of the screen and tap Settings. Enter the passcode 07139, then tap Generate pairing code. Type that code here. Codes expire, so generate a fresh one if this is refused.</p>
                    <input type="text" name="registration_code" value="{{ old('registration_code') }}" class="kiosk-pair-input kiosk-reader-panel-input" placeholder="puppies-plug-could" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Pairing code">
                    @error('registration_code')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="kiosk-reader-panel" data-reader-panel="bluetooth">
                    <p class="text-xs text-slate-500">A handheld reader has no pairing code. Type the serial number printed on the reader, then assign the reader to the terminal or till it will sit beside. Switch it on next to that tablet, and the tablet pairs with it over Bluetooth.</p>
                    <p class="text-xs text-slate-500" data-reader-model-note="bbpos_wisepad3">The first time a WisePad 3 pairs, the reader and the tablet both show a 6-digit code. Check the two match, confirm on the reader, then tap Pair on the tablet.</p>
                    <p class="text-xs text-slate-500">Do not pair the reader in the tablet's own Bluetooth settings. The kiosk app cannot find a reader paired that way. A till open in a web browser cannot use a Bluetooth reader either; it needs the kiosk app.</p>
                    <input type="text" name="serial_number" value="{{ old('serial_number') }}" class="kiosk-pair-input kiosk-reader-panel-input" placeholder="Serial number" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-label="Serial number">
                    @error('serial_number')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="kiosk-pair-row kiosk-reader-pair-row">
                    <input type="text" name="label" value="{{ old('label') }}" class="kiosk-pair-input kiosk-reader-label-input" placeholder="Front desk" autocomplete="off" aria-label="Name this reader">
                    <button type="submit" class="kiosk-pair-btn">Add reader</button>
                </div>
            </form>
        @endif
    </section>

    @if(empty($kioskLinkRows))
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-10 text-center">
            <p class="text-lg text-gray-600 dark:text-gray-300">No terminals are available for this gym package.</p>
        </div>
    @else
        <div class="space-y-3">
            @foreach($kioskLinkRows as $row)
                @php
                    $type = (string) ($row['type'] ?? '');
                    $title = $meta[$type]['title'] ?? ucfirst(str_replace('_', ' ', $type));
                    $description = $meta[$type]['description'] ?? 'Terminal';
                    $enabled = (bool) ($row['enabled'] ?? false);
                    $licenseLimit = $row['license_limit'] ?? null;
                    $licenseDisplayLimit = array_key_exists('license_display_limit', $row) ? $row['license_display_limit'] : $licenseLimit;
                    $licenseDisplayUsed = array_key_exists('license_display_used', $row) ? (int) $row['license_display_used'] : (int) ($row['active_links_count'] ?? 0);
                    $activeLinksCount = (int) ($row['active_links_count'] ?? 0);
                    $totalLicenceCount = is_null($licenseDisplayLimit) ? null : max(0, (int) $licenseDisplayLimit);
                    $usedLicenceCount = max(0, $licenseDisplayUsed);
                    $unusedLicenceCount = is_null($totalLicenceCount)
                        ? null
                        : max(0, $totalLicenceCount - $usedLicenceCount);
                    $usagePercent = is_null($totalLicenceCount)
                        ? null
                        : ($totalLicenceCount > 0 ? (int) round(($usedLicenceCount / $totalLicenceCount) * 100) : 0);
                    $usageFillPercent = is_null($totalLicenceCount)
                        ? ($usedLicenceCount > 0 ? 52 : 18)
                        : min(100, max(0, (int) ($usagePercent ?? 0)));
                    $totalLicences = is_null($licenseDisplayLimit) ? 'Unlimited' : (string) ((int) $licenseDisplayLimit);
                    $usedLicences = (string) $usedLicenceCount;
                    $unusedLicences = is_null($totalLicenceCount)
                        ? 'Unlimited'
                        : (string) $unusedLicenceCount;
                    $links = is_array($row['links'] ?? null) ? $row['links'] : [];
                    $defaultCanIssue = $enabled && ($licenseLimit === null || $activeLinksCount < (int) $licenseLimit);
                    $canIssue = array_key_exists('can_issue', $row) ? (bool) $row['can_issue'] : $defaultCanIssue;
                    $canRevokeAny = $activeLinksCount > 0;
                    $defaultRevokeLinkId = $canRevokeAny ? (int) (($links[0]['id'] ?? 0)) : 0;
                    $openForError = (string) old('__terminal_type', '') === $type;
                @endphp

                <details class="kiosk-terminal-card bg-white border border-slate-200 rounded-xl shadow-sm overflow-hidden" {{ $openForError ? 'open' : '' }}>
                    <summary class="kiosk-terminal-hero">
                        <div class="kiosk-terminal-hero-grid">
                            <div class="kiosk-terminal-hero-main">
                                <div class="kiosk-terminal-title-row">
                                    <h2 class="kiosk-terminal-title">{{ $title }}</h2>
                                    @php
                                        $packageStatusLabel = $enabled
                                            ? 'Enabled in package'
                                            : ($activeLinksCount > 0 ? 'Disabled (has existing licences)' : 'Not enabled in package');
                                        $packageStatusClass = $enabled
                                            ? 'kiosk-package-pill-enabled'
                                            : ($activeLinksCount > 0 ? 'kiosk-package-pill-warning' : 'kiosk-package-pill-disabled');
                                    @endphp
                                    <span class="kiosk-package-pill {{ $packageStatusClass }}">
                                        {{ $packageStatusLabel }}
                                    </span>
                                </div>
                                <p class="kiosk-terminal-subtitle">{{ $description }}</p>
                            </div>

                            <div class="kiosk-license-card">
                                <div class="kiosk-license-head">
                                    <span class="kiosk-license-label">License Status</span>
                                    <span class="kiosk-license-value">{{ is_null($usagePercent) ? 'Unlimited' : ($usagePercent . '%') }}</span>
                                </div>
                                <p class="kiosk-license-usage">
                                    @if(is_null($totalLicenceCount))
                                        {{ $usedLicenceCount }} active licenses in use
                                    @else
                                        {{ $usedLicenceCount }} of {{ $totalLicenceCount }} licenses used
                                    @endif
                                </p>
                                <div class="kiosk-license-progress-track" aria-hidden="true">
                                    <span class="kiosk-license-progress-fill {{ (!$canIssue && !is_null($totalLicenceCount)) ? 'kiosk-license-progress-fill-full' : '' }}" style="width: {{ $usageFillPercent }}%;"></span>
                                </div>
                                <div class="kiosk-license-metrics">
                                    <span>Total {{ $totalLicences }}</span>
                                    <span>Used {{ $usedLicences }}</span>
                                    <span>Unused {{ $unusedLicences }}</span>
                                </div>
                                <form method="POST" action="{{ route('settings.kiosk.links.rotate', ['type' => $type]) }}">
                                    @csrf
                                    <button type="submit" class="kiosk-issue-btn {{ $canIssue ? 'kiosk-issue-btn-enabled' : 'kiosk-issue-btn-disabled' }}" {{ $canIssue ? '' : 'disabled' }}>
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 5v14m7-7H5"></path>
                                        </svg>
                                        <span>Issue License</span>
                                    </button>
                                </form>
                                @if($canRevokeAny)
                                    <form method="POST" action="{{ route('settings.kiosk.links.revoke', ['type' => $type]) }}" class="kiosk-hero-revoke-form" data-confirm="Revoke this terminal license?">
                                        @csrf
                                        @if(count($links) > 1)
                                            <select name="link_id" class="kiosk-revoke-select" aria-label="Select license to revoke">
                                                @foreach($links as $revokeIndex => $revokeLicense)
                                                    @php
                                                        $revokeLicenseId = (int) ($revokeLicense['id'] ?? 0);
                                                        $revokeIsPlus = (bool) ($revokeLicense['is_plus'] ?? false);
                                                    @endphp
                                                    <option value="{{ $revokeLicenseId }}" {{ $revokeLicenseId === $defaultRevokeLinkId ? 'selected' : '' }}>
                                                        License {{ $revokeIndex + 1 }} ({{ $revokeIsPlus ? 'PLUS' : 'STANDARD' }})
                                                    </option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input type="hidden" name="link_id" value="{{ $defaultRevokeLinkId }}">
                                        @endif
                                        <button type="submit" class="kiosk-ghost-danger-btn">Revoke License</button>
                                    </form>
                                @else
                                    <div class="kiosk-hero-revoke-form">
                                        <button type="button" class="kiosk-ghost-danger-btn" disabled>Revoke License</button>
                                    </div>
                                @endif
                                @if($enabled && !$canIssue && !is_null($totalLicenceCount))
                                    <p class="kiosk-license-note">No licenses available.</p>
                                @elseif(!$enabled)
                                    <p class="kiosk-license-note">Terminal type must be enabled in the package before issuing licenses.</p>
                                @endif
                            </div>
                        </div>
                    </summary>

                    <div class="px-4 pb-4 border-t border-slate-200">
                        <div class="pt-3 space-y-3">
                            @if(!$enabled)
                                <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-700">
                                    @if($activeLinksCount > 0)
                                        This terminal type is disabled on the current package, but {{ $activeLinksCount }} active licence(s) still exist.
                                    @else
                                        This terminal type is not available on the current package.
                                    @endif
                                </div>
                                @continue
                            @endif

                            @if(empty($links))
                                {{-- The three-word form belongs to a licence, so there is
                                     nothing to type into until one exists. Saying only "no
                                     licenses yet" leaves somebody holding a tablet full of
                                     words with nowhere to put them. --}}
                                <div class="rounded-xl border border-dashed border-slate-300 bg-slate-50 p-4 text-sm text-slate-500">
                                    No active licenses yet. Press Issue License above to make one, then type in the three words the app on the terminal is showing.
                                </div>
                            @else
                                <div class="space-y-3">
                                    @foreach($links as $index => $license)
                                        @php
                                            $link = $license['link'] ?? null;
                                        @endphp
                                        @if(!$link)
                                            @continue
                                        @endif
                                        @php
                                            $licenseId = (int) ($license['id'] ?? $link->id);
                                            $isPlus = (bool) ($license['is_plus'] ?? false);
                                            $settings = is_array($license['settings'] ?? null) ? $license['settings'] : [];
                                            $allowedMethods = is_array($license['allowed_methods'] ?? null) ? $license['allowed_methods'] : [];
                                            $selectedMethods = is_array($settings['check_in_methods'] ?? null) ? $settings['check_in_methods'] : [];
                                            $urls = is_array($license['urls'] ?? null) ? $license['urls'] : [];

                                            $showGuestControls = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true);
                                            $showFeedbackControl = $type === \App\Models\KioskLink::TYPE_CHECK_OUT;
                                            // The licence may permit fingerprint while this terminal has it
                                            // switched off. The controls stay on the page — that is where you
                                            // turn them back on — but a fingerprint this terminal will not
                                            // accept at sign-in is not one worth taking at registration, so
                                            // they read as unavailable until fingerprint is ticked above.
                                            $fingerprintIsACheckInMethod = in_array('fingerprint', $selectedMethods, true);
                                            $showRegistrationFingerprintPrecheckControl = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true)
                                                && in_array('fingerprint', $allowedMethods, true);
                                            $showRegistrationOtpControl = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true);
                                            $showRegistrationFingerprintCollectionControl = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true)
                                                && in_array('fingerprint', $allowedMethods, true);
                                            $showRegistrationPhotoCollectionControl = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true);
                                            $showRegistrationPaymentControls = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_REGISTRATION], true);
                                            $showAuthenticationControls = in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_CHECK_OUT, \App\Models\KioskLink::TYPE_REGISTRATION, \App\Models\KioskLink::TYPE_CLASSES], true);
                                            $showMascotControl = $type === \App\Models\KioskLink::TYPE_CHECK_IN;
                                            $supportsPlusToggle = ($row['plus_available'] ?? false) && in_array($type, [\App\Models\KioskLink::TYPE_CHECK_IN, \App\Models\KioskLink::TYPE_CHECK_OUT, \App\Models\KioskLink::TYPE_REGISTRATION], true);
                                            $showMascotEnabled = array_key_exists('show_mascot', $settings)
                                                ? (bool) ($settings['show_mascot'] ?? true)
                                                : true;
                                            $registrationFingerprintPrecheckEnabled = array_key_exists('registration_fingerprint_precheck', $settings)
                                                ? (bool) ($settings['registration_fingerprint_precheck'] ?? true)
                                                : true;
                                            $registrationRequireEmailOtpEnabled = array_key_exists('registration_require_email_otp', $settings)
                                                ? (bool) ($settings['registration_require_email_otp'] ?? false)
                                                : false;
                                            $registrationCollectFingerprintEnabled = array_key_exists('registration_collect_fingerprint', $settings)
                                                ? (bool) ($settings['registration_collect_fingerprint'] ?? true)
                                                : true;
                                            $registrationCollectPhotoEnabled = array_key_exists('registration_collect_photo', $settings)
                                                ? (bool) ($settings['registration_collect_photo'] ?? true)
                                                : true;
                                            $registrationPayAtReceptionEnabled = array_key_exists('registration_pay_at_reception', $settings)
                                                ? (bool) ($settings['registration_pay_at_reception'] ?? true)
                                                : true;
                                            $registrationPaymentMethods = is_array($settings['registration_payment_methods'] ?? null)
                                                ? array_values(array_intersect($settings['registration_payment_methods'], ['card_present', 'gocardless_handoff']))
                                                : [];

                                            /** @var \App\Support\Payments\PaymentMethodAvailabilityService $paymentAvailability */
                                            $paymentAvailability = app(\App\Support\Payments\PaymentMethodAvailabilityService::class);
                                            $cardPresentGlobalEnabled = $paymentAvailability->methodIsAvailable($gym, \App\Support\Payments\PaymentSurface::KIOSK_REGISTRATION, 'card_present');
                                            $cardPresentReason = $paymentAvailability->reasonUnavailable($gym, \App\Support\Payments\PaymentSurface::KIOSK_REGISTRATION, 'card_present');
                                            $gocardlessHandoffAvailable = $paymentAvailability->methodIsAvailable($gym, \App\Support\Payments\PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless');
                                            $gocardlessHandoffReason = $paymentAvailability->reasonUnavailable($gym, \App\Support\Payments\PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless');
                                            $terminalEnabled = array_key_exists('enabled', $settings)
                                                ? (bool) ($settings['enabled'] ?? false)
                                                : true;

                                            $secretInputId = 'kiosk-secret-' . $type . '-' . $licenseId;
                                            $secretValue = (string) ($license['secret'] ?? ($link->secret() ?: ''));
                                            $secretQrSvg = (string) ($license['secret_qr_svg'] ?? '');
                                            $configurableMethods = array_values(array_unique(array_merge(['pin', 'qr_code', 'fingerprint', 'rfid'], $allowedMethods)));
                                        @endphp

                                        <article class="kiosk-terminal-scope rounded-xl border border-slate-200 overflow-hidden bg-white shadow-sm">
                                            <div class="px-3 py-2 border-b border-slate-200 bg-slate-50/70 flex flex-wrap items-center justify-between gap-1.5">
                                                <div>
                                                    <div class="text-xs font-semibold uppercase tracking-[0.16em] text-neutral-500">Active License & Setup</div>
                                                    <div class="kiosk-active-license-label">
                                                        <svg class="kiosk-active-license-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                            <rect x="8" y="2.5" width="8" height="2.8" rx="1.4" stroke-width="1.6"></rect>
                                                            <rect x="5.2" y="5.8" width="13.6" height="16" rx="2.5" stroke-width="1.6"></rect>
                                                            <circle cx="12" cy="18.2" r="0.85" fill="currentColor" stroke="none"></circle>
                                                        </svg>
                                                        <span>License {{ $index + 1 }} ({{ $isPlus ? 'PLUS' : 'STANDARD' }})</span>
                                                    </div>
                                                </div>
                                                <div class="text-xs font-medium text-slate-500">Secure terminal credentials</div>
                                            </div>

                                            @php
                                                $appActive = $link->isAppActive();
                                            @endphp
                                            {{-- Kept current by the app-activity poll at the bottom of the page. --}}
                                            <div class="kiosk-app-activity {{ $appActive ? 'kiosk-app-activity-yes' : 'kiosk-app-activity-no' }}" data-kiosk-app-activity="{{ (int) $link->id }}">
                                                <span class="kiosk-app-activity-label">App is Open &amp; Active displaying options to users:</span>
                                                <span class="kiosk-app-activity-value" data-kiosk-app-activity-value>{{ $appActive ? 'YES' : 'NO' }}</span>
                                            </div>

                                            <div class="p-3 lg:p-3.5 flex flex-col gap-2.5">
                                                <section class="kiosk-connection-panel kiosk-panel kiosk-panel-connection space-y-2">
                                                @php
                                                    $primaryTerminalUrl = $urls[0] ?? null;
                                                    $extraTerminalUrls = count($urls) > 1 ? array_slice($urls, 1) : [];
                                                    $primaryUrlInputId = $primaryTerminalUrl ? ('kiosk-url-primary-' . $type . '-' . $licenseId) : null;
                                                    $primaryUrlLabel = $primaryTerminalUrl
                                                        ? ($type === \App\Models\KioskLink::TYPE_CHECK_IN ? 'Sign-in URL' : (($primaryTerminalUrl['label'] ?? 'Terminal') . ' URL'))
                                                        : 'Sign-in URL';
                                                    $primaryUrlValue = (string) ($primaryTerminalUrl['url'] ?? '');
                                                    $settingsFormId = 'kiosk-settings-' . $type . '-' . $licenseId;
                                                @endphp
                                                <div class="kiosk-connection-head">
                                                    <div class="kiosk-panel-title kiosk-accent-indigo">Connection Details</div>
                                                </div>
                                                @if($type === \App\Models\KioskLink::TYPE_POS)
                                                    <p class="text-xs text-slate-500">The till is not in the menu. Open this link on the till computer, or link the POS app with it. The link carries this licence's secret, so give it only to till staff.</p>
                                                @else
                                                    <p class="text-xs text-slate-500">For Android setup: scan the link QR first, then scan the secret QR.</p>
                                                @endif
                                                <div class="kiosk-connection-grid">
                                                    <div class="kiosk-connection-group kiosk-connection-group-url kiosk-connection-group-left">
                                                        <div class="kiosk-url-block kiosk-credential-inline kiosk-credential-url">
                                                            @if($primaryTerminalUrl && $primaryUrlInputId)
                                                                <span class="kiosk-credential-label kiosk-credential-label-inline">{{ $primaryUrlLabel }}</span>
                                                                <input id="{{ $primaryUrlInputId }}" type="text" readonly value="{{ $primaryUrlValue }}" class="sr-only">
                                                                <div class="kiosk-url-actions kiosk-url-actions-inline">
                                                                    <a href="{{ $primaryUrlValue }}" target="_blank" rel="noopener noreferrer" class="kiosk-url-truncate kiosk-url-pill" title="{{ $primaryUrlValue }}">{{ $primaryUrlValue }}</a>
                                                                    <button type="button" data-kiosk-copy="{{ $primaryUrlInputId }}" class="kiosk-copy-url-btn" aria-label="Copy Link: {{ $primaryUrlLabel }}">
                                                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                                            <rect x="9" y="9" width="11" height="11" rx="2" ry="2" stroke-width="1.8"></rect>
                                                                            <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"></path>
                                                                        </svg>
                                                                        <span>Copy Link</span>
                                                                    </button>
                                                                </div>
                                                            @else
                                                                <span class="text-sm text-slate-500">No terminal URL available.</span>
                                                            @endif
                                                        </div>

                                                        <div class="kiosk-qr-block">
                                                            @if(!empty($primaryTerminalUrl['qr_svg']))
                                                                <button type="button" class="kiosk-qr-mini kiosk-qr-trigger" data-qr-preview aria-label="Expand QR code">
                                                                    {!! $primaryTerminalUrl['qr_svg'] !!}
                                                                </button>
                                                                <div class="kiosk-qr-source sr-only">{!! $primaryTerminalUrl['qr_svg'] !!}</div>
                                                            @else
                                                                <div class="kiosk-qr-mini"><span class="text-xs uppercase tracking-[0.16em] text-slate-400">QR</span></div>
                                                            @endif
                                                        </div>
                                                    </div>

                                                    <div class="kiosk-connection-group kiosk-connection-group-secret kiosk-connection-group-right">
                                                        <div class="kiosk-credential kiosk-credential-inline kiosk-credential-secret">
                                                            <span class="kiosk-credential-label kiosk-credential-label-inline">Kiosk Secret</span>
                                                            <div class="kiosk-code-row kiosk-code-row-inline kiosk-code-row-secret">
                                                                <input id="{{ $secretInputId }}" type="text" readonly value="{{ $secretValue }}" class="kiosk-code-input kiosk-code-input-secret font-mono">
                                                                <button type="button" data-kiosk-copy="{{ $secretInputId }}" class="kiosk-copy-btn" aria-label="Copy kiosk secret">
                                                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                                        <rect x="9" y="9" width="11" height="11" rx="2" ry="2" stroke-width="1.8"></rect>
                                                                        <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"></path>
                                                                    </svg>
                                                                </button>
                                                                <div class="kiosk-qr-block">
                                                                    @if($secretQrSvg !== '')
                                                                        <button type="button" class="kiosk-qr-mini kiosk-qr-trigger" data-qr-preview aria-label="Expand secret QR code">
                                                                            {!! $secretQrSvg !!}
                                                                        </button>
                                                                        <div class="kiosk-qr-source sr-only">{!! $secretQrSvg !!}</div>
                                                                    @else
                                                                        <div class="kiosk-qr-mini"><span class="text-xs uppercase tracking-[0.16em] text-slate-400">QR</span></div>
                                                                    @endif
                                                                </div>
                                                                <form method="POST" action="{{ route('settings.kiosk.links.rotate', ['type' => $type]) }}" class="kiosk-inline-action" data-confirm="Rotate kiosk secret for this license?">
                                                                    @csrf
                                                                    <input type="hidden" name="link_id" value="{{ $licenseId }}">
                                                                    <button type="submit" class="kiosk-inline-mini-btn">Rotate Secret</button>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                @php
                                                    $pairFormId = 'kiosk-pair-' . $type . '-' . $licenseId;
                                                    $pairInputId = $pairFormId . '-key';
                                                    $pairHasOldInput = old('link_id') !== null && (int) old('link_id') === $licenseId;
                                                @endphp
                                                <form id="{{ $pairFormId }}" method="POST" action="{{ route('settings.kiosk.links.pair', ['type' => $type]) }}" class="kiosk-pair-form" data-kiosk-pair-form="1">
                                                    @csrf
                                                    <input type="hidden" name="link_id" value="{{ $licenseId }}">
                                                    <div class="kiosk-pair-head">
                                                        <span class="kiosk-credential-label kiosk-credential-label-inline">Link a kiosk</span>
                                                        <p class="text-xs text-slate-500">Open the kiosk app on the device. It shows three words. Type them here and the kiosk connects itself with this licence's link, secret and turnstile relay.</p>
                                                    </div>
                                                    <div class="kiosk-pair-row">
                                                        <label for="{{ $pairInputId }}" class="sr-only">Kiosk key</label>
                                                        <input id="{{ $pairInputId }}" type="text" name="kiosk_key" value="{{ $pairHasOldInput ? old('kiosk_key') : '' }}" class="kiosk-pair-input" placeholder="amber tiger kiosk" autocomplete="off" autocapitalize="off" spellcheck="false" required>
                                                        <button type="submit" class="kiosk-pair-btn">Link kiosk</button>
                                                    </div>
                                                </form>

                                                @if(!empty($extraTerminalUrls))
                                                    <div class="kiosk-extra-url-inline">
                                                        @foreach($extraTerminalUrls as $extraIndex => $terminalUrl)
                                                            @php
                                                                $urlInputId = 'kiosk-url-extra-' . $type . '-' . $licenseId . '-' . $extraIndex;
                                                                $extraUrlLabel = ($terminalUrl['label'] ?? 'Terminal') . ' URL';
                                                            @endphp
                                                            <input id="{{ $urlInputId }}" type="text" readonly value="{{ $terminalUrl['url'] ?? '' }}" class="sr-only">
                                                            <button type="button" data-kiosk-copy="{{ $urlInputId }}" class="kiosk-extra-url-pill" aria-label="Copy {{ $extraUrlLabel }}">
                                                                Copy {{ $extraUrlLabel }}
                                                            </button>
                                                        @endforeach
                                                    </div>
                                                @endif

                                                </section>

                                                <form id="{{ $settingsFormId }}" method="POST" action="{{ route('settings.kiosk.links.settings.update', ['type' => $type]) }}" class="kiosk-settings-form kiosk-settings-panel rounded-lg border border-slate-200 bg-white p-4 sm:p-5 lg:p-6" data-terminal-form="1">
                                                    @csrf
                                                    @method('PUT')
                                                    <input type="hidden" name="__terminal_type" value="{{ $type }}">
                                                    <input type="hidden" name="link_id" value="{{ $licenseId }}">

                                                    <div class="kiosk-dense-grid kiosk-main-panel kiosk-panel kiosk-panel-general grid grid-cols-1 md:grid-cols-2 gap-3">
                                                        <div class="md:col-span-2">
                                                            <div class="kiosk-panel-title kiosk-accent-indigo">General Terminal Options</div>
                                                        </div>

                                                        <div class="md:col-span-2">
                                                            <label class="kiosk-switch-cell kiosk-master-switch-row">
                                                                <span>Enable terminal</span>
                                                                <span><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" data-terminal-master="1" {{ $terminalEnabled ? 'checked' : '' }}></span>
                                                            </label>
                                                        </div>

                                                        @if($showMascotControl)
                                                            <div class="md:col-span-2">
                                                                <label class="kiosk-switch-cell">
                                                                    <span>Show mascot</span>
                                                                    <span><input type="hidden" name="show_mascot" value="0"><input type="checkbox" name="show_mascot" value="1" {{ $showMascotEnabled ? 'checked' : '' }}></span>
                                                                </label>
                                                            </div>
                                                        @else
                                                            <input type="hidden" name="show_mascot" value="{{ $showMascotEnabled ? '1' : '0' }}">
                                                        @endif

                                                        <div class="md:col-span-2 kiosk-general-input-row">
                                                            <label class="kiosk-input-block kiosk-idle-inline">
                                                                <span>Idle Timeout (s)</span>
                                                                <input type="number" name="idle_timeout" min="30" max="300" value="{{ (int) ($settings['idle_timeout'] ?? 60) }}">
                                                            </label>
                                                            <label class="kiosk-input-block">
                                                                <span>Theme</span>
                                                                <select name="theme">
                                                                    <option value="light" {{ (string) ($settings['theme'] ?? 'dark') === 'light' ? 'selected' : '' }}>Light</option>
                                                                    <option value="dark" {{ (string) ($settings['theme'] ?? 'dark') === 'dark' ? 'selected' : '' }}>Dark</option>
                                                                </select>
                                                            </label>
                                                            <label class="kiosk-input-block">
                                                                <span>Camera rotation</span>
                                                                @php $cameraRotation = (int) ($settings['camera_rotation'] ?? 0); @endphp
                                                                <select name="camera_rotation">
                                                                    <option value="0" {{ $cameraRotation === 0 ? 'selected' : '' }}>Upright (0°)</option>
                                                                    <option value="90" {{ $cameraRotation === 90 ? 'selected' : '' }}>90° clockwise</option>
                                                                    <option value="180" {{ $cameraRotation === 180 ? 'selected' : '' }}>Upside down (180°)</option>
                                                                    <option value="270" {{ $cameraRotation === 270 ? 'selected' : '' }}>90° anticlockwise</option>
                                                                </select>
                                                            </label>
                                                        </div>
                                                    </div>

                                                    @if($showAuthenticationControls)
                                                        <div class="kiosk-auth-panel kiosk-panel kiosk-panel-auth">
                                                            <div class="kiosk-panel-title kiosk-accent-violet">Sign-in Access & Authentication</div>

                                                            <div class="kiosk-cluster-title">Access Control</div>
                                                            <div class="kiosk-cluster-grid kiosk-cluster-grid-3 kiosk-cluster-surface mt-1">
                                                                @if($supportsPlusToggle)
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>PLUS biometric mode</span>
                                                                        <span><input type="hidden" name="plus_enabled" value="0"><input type="checkbox" name="plus_enabled" value="1" {{ $isPlus ? 'checked' : '' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="plus_enabled" value="{{ $isPlus ? '1' : '0' }}">
                                                                @endif

                                                                @if($showGuestControls)
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Allow guest check-in</span>
                                                                        <span><input type="hidden" name="allow_guest_checkin" value="0"><input type="checkbox" name="allow_guest_checkin" value="1" {{ !empty($settings['allow_guest_checkin']) ? 'checked' : '' }}></span>
                                                                    </label>
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Require waiver</span>
                                                                        <span><input type="hidden" name="require_waiver" value="0"><input type="checkbox" name="require_waiver" value="1" {{ !empty($settings['require_waiver']) ? 'checked' : '' }}></span>
                                                                    </label>
                                                                {{-- No hidden round-trip for the other terminal types: a card that
                                                                     cannot show these switches must not post a value for them. The
                                                                     controller drops the keys for those types so the gym's own
                                                                     setting governs. --}}
                                                                @endif

                                                                @if($showFeedbackControl)
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Show feedback prompt</span>
                                                                        <span><input type="hidden" name="show_feedback_prompt" value="0"><input type="checkbox" name="show_feedback_prompt" value="1" {{ !empty($settings['show_feedback_prompt']) ? 'checked' : '' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="show_feedback_prompt" value="{{ !empty($settings['show_feedback_prompt']) ? '1' : '0' }}">
                                                                @endif
                                                            </div>

                                                                <div class="mt-2">
                                                                    <div class="kiosk-cluster-title">Authentication Methods</div>
                                                                @if(!empty($configurableMethods))
                                                                    <div class="kiosk-cluster-grid kiosk-cluster-grid-3 kiosk-cluster-surface mt-1">
                                                                        @foreach($configurableMethods as $method)
                                                                            @php
                                                                                $methodAllowed = in_array($method, $allowedMethods, true);
                                                                                $methodSelected = $methodAllowed && in_array($method, $selectedMethods, true);
                                                                                $lockedLabel = $method === 'pin' ? 'Kiosk access required' : 'Plan/add-on required';
                                                                            @endphp
                                                                            <label class="kiosk-switch-cell {{ $methodAllowed ? '' : 'kiosk-switch-cell-disabled' }}" data-auth-method="{{ $method }}" data-method-available="{{ $methodAllowed ? '1' : '0' }}">
                                                                                <span>
                                                                                    {{ $methodLabels[$method] ?? ucfirst(str_replace('_', ' ', $method)) }}
                                                                                    @unless($methodAllowed)
                                                                                        <small class="kiosk-method-lock">{{ $lockedLabel }}</small>
                                                                                    @endunless
                                                                                </span>
                                                                                <input type="checkbox" name="check_in_methods[]" value="{{ $method }}" {{ $methodSelected ? 'checked' : '' }} {{ $methodAllowed ? '' : 'disabled' }}>
                                                                            </label>
                                                                        @endforeach
                                                                    </div>
                                                                    @if($supportsPlusToggle && $gym->hasFeature('fingerprint') && !in_array('fingerprint', $allowedMethods, true) && !$isPlus)
                                                                        <p class="mt-1 text-xs text-amber-700">Fingerprint works only when PLUS biometric mode is enabled on this terminal license.</p>
                                                                    @endif
                                                                @else
                                                                    <p class="mt-1 text-xs text-amber-700">No sign-in methods are available on this package.</p>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @else
                                                        <input type="hidden" name="allow_guest_checkin" value="{{ !empty($settings['allow_guest_checkin']) ? '1' : '0' }}">
                                                        <input type="hidden" name="require_waiver" value="{{ !empty($settings['require_waiver']) ? '1' : '0' }}">
                                                        <input type="hidden" name="show_feedback_prompt" value="{{ !empty($settings['show_feedback_prompt']) ? '1' : '0' }}">
                                                    @endif

                                                    @if($showRegistrationFingerprintPrecheckControl || $showRegistrationOtpControl || $showRegistrationFingerprintCollectionControl || $showRegistrationPhotoCollectionControl || $showRegistrationPaymentControls)
                                                        <div class="kiosk-registration-panel kiosk-panel">
                                                            <div class="kiosk-panel-title kiosk-accent-emerald">Registration & Payments</div>
                                                            <div class="kiosk-cluster-title">Registration Rules</div>
                                                            <div class="kiosk-cluster-grid kiosk-cluster-grid-3 kiosk-cluster-surface mt-1">
                                                                @if($showRegistrationFingerprintPrecheckControl)
                                                                    <label class="kiosk-switch-cell {{ $fingerprintIsACheckInMethod ? '' : 'kiosk-switch-cell-disabled' }}">
                                                                        <span>
                                                                            Fingerprint duplicate check
                                                                            @unless($fingerprintIsACheckInMethod)
                                                                                <small class="kiosk-method-lock">Turn fingerprint on above</small>
                                                                            @endunless
                                                                        </span>
                                                                        <span><input type="hidden" name="registration_fingerprint_precheck" value="{{ $fingerprintIsACheckInMethod ? '0' : ($registrationFingerprintPrecheckEnabled ? '1' : '0') }}"><input type="checkbox" name="registration_fingerprint_precheck" value="1" {{ $registrationFingerprintPrecheckEnabled ? 'checked' : '' }} {{ $fingerprintIsACheckInMethod ? '' : 'disabled' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="registration_fingerprint_precheck" value="{{ $registrationFingerprintPrecheckEnabled ? '1' : '0' }}">
                                                                @endif

                                                                @if($showRegistrationFingerprintCollectionControl)
                                                                    <label class="kiosk-switch-cell {{ $fingerprintIsACheckInMethod ? '' : 'kiosk-switch-cell-disabled' }}">
                                                                        <span>
                                                                            Fingerprint collection
                                                                            @unless($fingerprintIsACheckInMethod)
                                                                                <small class="kiosk-method-lock">Turn fingerprint on above</small>
                                                                            @endunless
                                                                        </span>
                                                                        <span><input type="hidden" name="registration_collect_fingerprint" value="{{ $fingerprintIsACheckInMethod ? '0' : ($registrationCollectFingerprintEnabled ? '1' : '0') }}"><input type="checkbox" name="registration_collect_fingerprint" value="1" {{ $registrationCollectFingerprintEnabled ? 'checked' : '' }} {{ $fingerprintIsACheckInMethod ? '' : 'disabled' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="registration_collect_fingerprint" value="{{ $registrationCollectFingerprintEnabled ? '1' : '0' }}">
                                                                @endif

                                                                @if($showRegistrationPhotoCollectionControl)
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Enable image capture during registration</span>
                                                                        <span><input type="hidden" name="registration_collect_photo" value="0"><input type="checkbox" name="registration_collect_photo" value="1" {{ $registrationCollectPhotoEnabled ? 'checked' : '' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="registration_collect_photo" value="{{ $registrationCollectPhotoEnabled ? '1' : '0' }}">
                                                                @endif

                                                                @if($showRegistrationOtpControl)
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Verify the email address at sign-up</span>
                                                                        <span><input type="hidden" name="registration_require_email_otp" value="0"><input type="checkbox" name="registration_require_email_otp" value="1" {{ $registrationRequireEmailOtpEnabled ? 'checked' : '' }}></span>
                                                                    </label>
                                                                @else
                                                                    <input type="hidden" name="registration_require_email_otp" value="{{ $registrationRequireEmailOtpEnabled ? '1' : '0' }}">
                                                                @endif
                                                            </div>

                                                            @if($showRegistrationPaymentControls)
                                                                <div class="kiosk-cluster-title">Payment Methods</div>
                                                                <input type="hidden" name="registration_payment_methods_present" value="1">
                                                                <div class="kiosk-cluster-grid kiosk-cluster-grid-3 kiosk-cluster-surface mt-1">
                                                                    <label class="kiosk-switch-cell {{ $cardPresentGlobalEnabled ? '' : 'opacity-60 cursor-not-allowed' }}">
                                                                        <span>Card payment</span>
                                                                        <input type="checkbox" name="registration_payment_methods[]" value="card_present" {{ ($cardPresentGlobalEnabled && in_array('card_present', $registrationPaymentMethods, true)) ? 'checked' : '' }} {{ $cardPresentGlobalEnabled ? '' : 'disabled' }}>
                                                                    </label>
                                                                    <label class="kiosk-switch-cell {{ $gocardlessHandoffAvailable ? '' : 'opacity-60 cursor-not-allowed' }}">
                                                                        <span>Send GoCardless payment setup to member phone</span>
                                                                        <input type="checkbox" name="registration_payment_methods[]" value="gocardless_handoff" {{ ($gocardlessHandoffAvailable && in_array('gocardless_handoff', $registrationPaymentMethods, true)) ? 'checked' : '' }} {{ $gocardlessHandoffAvailable ? '' : 'disabled' }}>
                                                                    </label>
                                                                    <label class="kiosk-switch-cell">
                                                                        <span>Pay at reception</span>
                                                                        <span><input type="hidden" name="registration_pay_at_reception" value="0"><input type="checkbox" name="registration_pay_at_reception" value="1" {{ $registrationPayAtReceptionEnabled ? 'checked' : '' }}></span>
                                                                    </label>
                                                                </div>
                                                                @if(!$cardPresentGlobalEnabled || !$gocardlessHandoffAvailable)
                                                                    <p class="mt-1 text-xs text-amber-700">
                                                                        Some terminal payment options are unavailable until they are enabled and connected in
                                                                        <a href="{{ route('settings.integrations') }}" class="font-semibold text-amber-800 underline decoration-amber-400 underline-offset-2 hover:text-amber-900">integration settings</a>.
                                                                    </p>
                                                                @endif
                                                                @if(!$cardPresentGlobalEnabled && filled($cardPresentReason))
                                                                    <p class="mt-1 text-xs text-amber-700">{{ $cardPresentReason }}</p>
                                                                @endif
                                                                @if(!$gocardlessHandoffAvailable && filled($gocardlessHandoffReason))
                                                                    <p class="mt-1 text-xs text-amber-700">{{ $gocardlessHandoffReason }}</p>
                                                                @endif
                                                                @error('registration_payment_methods')
                                                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                                                @enderror

                                                                @php
                                                                    $assignedCardReaderId = (int) ($settings['card_reader_id'] ?? 0);
                                                                @endphp
                                                                <div class="kiosk-cluster-title">Card Reader</div>
                                                                <div class="kiosk-reader-pick">
                                                                    <label class="kiosk-input-block">
                                                                        <span>Reader at this terminal</span>
                                                                        <select name="card_reader_id">
                                                                            <option value="0">No reader</option>
                                                                            @foreach($cardReaders as $terminalCardReader)
                                                                                <option value="{{ $terminalCardReader['id'] }}" {{ $assignedCardReaderId === (int) $terminalCardReader['id'] ? 'selected' : '' }}>
                                                                                    {{ $terminalCardReader['name'] }}{{ !empty($terminalCardReader['test_mode']) ? ' (test mode)' : '' }}
                                                                                </option>
                                                                            @endforeach
                                                                        </select>
                                                                    </label>
                                                                    <p class="kiosk-reader-pick-note">
                                                                        @if(empty($cardReaders))
                                                                            Register a reader at the top of this page, then pick it here.
                                                                        @else
                                                                            Members pay on this reader when they join or renew at this terminal.
                                                                        @endif
                                                                    </p>
                                                                </div>
                                                            @else
                                                                <input type="hidden" name="registration_payment_methods_present" value="0">
                                                                @foreach($registrationPaymentMethods as $registrationPaymentMethod)
                                                                    <input type="hidden" name="registration_payment_methods[]" value="{{ $registrationPaymentMethod }}">
                                                                @endforeach
                                                                <input type="hidden" name="registration_pay_at_reception" value="{{ $registrationPayAtReceptionEnabled ? '1' : '0' }}">
                                                            @endif
                                                        </div>
                                                    @endif

                                                    <div class="kiosk-settings-footer">
                                                        <p class="text-sm text-slate-500">Last used: {{ $link->last_used_at?->format('Y-m-d H:i') ?? 'Never' }}</p>
                                                        <button type="submit" data-terminal-allow-when-disabled="1" class="kiosk-primary-btn">Save Settings</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </article>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </details>
            @endforeach
        </div>
    @endif

    @php
        $siteVisitorsOn = ! isset($gym) || \App\Support\Settings\SiteVisitors::enabledFor($gym);
    @endphp
    <details class="kiosk-type-row kiosk-relay-card rounded-xl border border-slate-200 bg-white shadow-sm" data-site-visitors-card>
        <summary class="kiosk-relay-summary">
            <div>
                <div class="kiosk-relay-title">Site visitors</div>
                <p class="text-xs text-slate-500">Contractors, delivery drivers, emergency services and other visitors sign themselves in and out on your kiosks. One switch covers every sign-in, registration and sign-out terminal.</p>
            </div>
            <span class="kiosk-relay-status {{ $siteVisitorsOn ? 'kiosk-relay-status-on' : '' }}">{{ $siteVisitorsOn ? 'On' : 'Off' }}</span>
        </summary>
        <form method="POST" action="{{ route('settings.kiosk.site-visitors.update') }}" class="kiosk-relay-form">
            @csrf
            @method('PUT')
            <input type="hidden" name="enabled" value="{{ $siteVisitorsOn ? '0' : '1' }}">
            <div class="kiosk-relay-actions">
                @if($siteVisitorsOn)
                    <p class="text-xs text-slate-500">Switching off removes the Site visitor tile from sign-in and registration terminals, and the Visitor tile from sign-out terminals. Visitors and guests who are already signed in will not be able to sign themselves out on a kiosk.</p>
                    <button type="submit" class="btn-secondary">Switch off site visitors</button>
                @else
                    <p class="text-xs text-slate-500">Site visitors cannot sign in or out on any kiosk. Guest check-in still works, but guests cannot sign themselves out on a kiosk while this is off.</p>
                    <button type="submit" class="kiosk-pair-btn">Switch on site visitors</button>
                @endif
            </div>
        </form>
    </details>

    @php
        $kioskAdminPinSet = isset($gym) && trim((string) ($gym->kiosk_admin_pin_hash ?? '')) !== '';
        $kioskAdminPinErrors = $errors->get('kiosk_admin_pin');
    @endphp
    <details class="kiosk-type-row kiosk-relay-card rounded-xl border border-slate-200 bg-white shadow-sm" {{ $kioskAdminPinErrors ? 'open' : '' }}>
        <summary class="kiosk-relay-summary">
            <div>
                <div class="kiosk-relay-title">Kiosk admin PIN</div>
                <p class="text-xs text-slate-500">Tap the bottom-right corner of any kiosk tablet eight times, then enter this PIN to open its admin menu. From there you can sign the tablet out and send it back to the three-word pairing screen.</p>
            </div>
            <span class="kiosk-relay-status {{ $kioskAdminPinSet ? 'kiosk-relay-status-on' : '' }}">{{ $kioskAdminPinSet ? 'Set' : 'Not set' }}</span>
        </summary>
        <form method="POST" action="{{ route('settings.kiosk.admin-pin.update') }}" class="kiosk-relay-form">
            @csrf
            @method('PUT')
            <div class="kiosk-relay-grid">
                <label class="kiosk-input-block">
                    <span>{{ $kioskAdminPinSet ? 'New PIN' : 'PIN' }}</span>
                    <input type="password" name="kiosk_admin_pin" inputmode="numeric" pattern="[0-9]{4,8}" minlength="4" maxlength="8" autocomplete="new-password" required>
                </label>
                <label class="kiosk-input-block">
                    <span>Type it again</span>
                    <input type="password" name="kiosk_admin_pin_confirmation" inputmode="numeric" pattern="[0-9]{4,8}" minlength="4" maxlength="8" autocomplete="new-password" required>
                </label>
            </div>
            @foreach($kioskAdminPinErrors as $message)
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @endforeach
            <div class="kiosk-relay-actions">
                <p class="text-xs text-slate-500">4 to 8 digits. One PIN covers every tablet in this gym. Tablets need kiosk app 1.0.7 or later.</p>
                <button type="submit" class="kiosk-pair-btn">{{ $kioskAdminPinSet ? 'Change PIN' : 'Save PIN' }}</button>
            </div>
        </form>
        @if($kioskAdminPinSet)
            <form method="POST" action="{{ route('settings.kiosk.admin-pin.update') }}" class="kiosk-relay-form" data-confirm="Remove the kiosk admin PIN? Nobody will be able to open a tablet's admin menu until a new one is set.">
                @csrf
                @method('PUT')
                <input type="hidden" name="remove" value="1">
                <div class="kiosk-relay-actions">
                    <p class="text-xs text-slate-500">Set {{ $gym->kiosk_admin_pin_set_at?->diffForHumans() ?? 'earlier' }}.</p>
                    <button type="submit" class="btn-secondary">Remove PIN</button>
                </div>
            </form>
        @endif
    </details>

    @php
        $relaySettings = is_array($turnstileRelaySettings ?? null) ? $turnstileRelaySettings : [];
        $relayTerminalIdsText = (string) ($turnstileRelayKioskTerminalIds ?? '');
        $relayTerminal = $turnstileRelayTerminal ?? null;
        $relayConfigured = trim((string) ($relaySettings['relay_gateway_url'] ?? '')) !== '' && $relayTerminal !== null;
    @endphp
    <details class="kiosk-type-row kiosk-relay-card rounded-xl border border-slate-200 bg-white shadow-sm" {{ session()->has('error') && old('relay_driver') !== null ? 'open' : '' }}>
        <summary class="kiosk-relay-summary">
            <div>
                <div class="kiosk-relay-title">Turnstile relay</div>
                <p class="text-xs text-slate-500">Door or turnstile the kiosks unlock after a successful sign-in. Set it once here; every kiosk you link picks it up automatically.</p>
            </div>
            <span class="kiosk-relay-status {{ $relayConfigured ? 'kiosk-relay-status-on' : '' }}">{{ $relayConfigured ? 'Configured' : 'Not set' }}</span>
        </summary>
        <form method="POST" action="{{ route('settings.kiosk.links.turnstile-relay.update') }}" class="kiosk-relay-form">
            @csrf
            @method('PUT')
            @if($relayTerminal)
                <input type="hidden" name="turnstile_terminal_id" value="{{ (int) $relayTerminal->id }}">
            @endif
            <div class="kiosk-relay-grid">
                <label class="kiosk-input-block">
                    <span>Name</span>
                    <input type="text" name="name" value="{{ old('name', $relayTerminal?->name ?? 'Front turnstile') }}" maxlength="120">
                </label>
                <label class="kiosk-input-block">
                    <span>Location</span>
                    <input type="text" name="location" value="{{ old('location', $relayTerminal?->location ?? '') }}" maxlength="120" placeholder="Main entrance">
                </label>
                <label class="kiosk-input-block">
                    <span>Driver</span>
                    <select name="relay_driver">
                        <option value="mqtt_gateway" {{ old('relay_driver', $relaySettings['relay_driver'] ?? 'mqtt_gateway') === 'mqtt_gateway' ? 'selected' : '' }}>MQTT gateway</option>
                        <option value="http" {{ old('relay_driver', $relaySettings['relay_driver'] ?? '') === 'http' ? 'selected' : '' }}>HTTP</option>
                    </select>
                </label>
                <label class="kiosk-input-block kiosk-relay-span-2">
                    <span>Relay gateway URL</span>
                    <input type="url" name="relay_gateway_url" value="{{ old('relay_gateway_url', $relaySettings['relay_gateway_url'] ?? '') }}" placeholder="http://192.168.1.50:8787" maxlength="255">
                </label>
                <label class="kiosk-input-block">
                    <span>Gateway token</span>
                    <input type="text" name="relay_gateway_token" value="{{ old('relay_gateway_token', $relaySettings['relay_gateway_token'] ?? '') }}" maxlength="500" autocomplete="off">
                </label>
                <label class="kiosk-input-block">
                    <span>MQTT topic prefix</span>
                    <input type="text" name="mqtt_topic_prefix" value="{{ old('mqtt_topic_prefix', $relaySettings['mqtt_topic_prefix'] ?? '/dingtian/relay100') }}" maxlength="255">
                </label>
                <label class="kiosk-input-block">
                    <span>Relay channel</span>
                    <input type="number" name="relay_channel" min="1" max="32" value="{{ old('relay_channel', (int) ($relaySettings['relay_channel'] ?? 1)) }}">
                </label>
                <label class="kiosk-input-block">
                    <span>Pulse (ms)</span>
                    <input type="number" name="relay_pulse_ms" min="100" max="10000" step="50" value="{{ old('relay_pulse_ms', (int) ($relaySettings['relay_pulse_ms'] ?? 1000)) }}">
                </label>
                <label class="kiosk-input-block">
                    <span>Contact mode</span>
                    <select name="relay_contact_mode">
                        <option value="normally_open" {{ old('relay_contact_mode', $relaySettings['relay_contact_mode'] ?? 'normally_open') === 'normally_open' ? 'selected' : '' }}>Normally open</option>
                        <option value="normally_closed" {{ old('relay_contact_mode', $relaySettings['relay_contact_mode'] ?? '') === 'normally_closed' ? 'selected' : '' }}>Normally closed</option>
                    </select>
                </label>
                <label class="kiosk-input-block kiosk-relay-span-2">
                    <span>Kiosk device IDs</span>
                    <input type="text" name="kiosk_terminal_ids" value="{{ old('kiosk_terminal_ids', str_replace("\n", ', ', $relayTerminalIdsText)) }}" placeholder="front-kiosk-1, side-kiosk-1" maxlength="2000">
                </label>
            </div>
            <div class="kiosk-relay-actions">
                <p class="text-xs text-slate-500">The gateway runs on your LAN beside the MQTT broker. The first device ID is handed to newly linked kiosks.</p>
                <button type="submit" class="kiosk-pair-btn">Save relay</button>
            </div>
        </form>
    </details>
</div>

<div id="kioskQrOverlay" class="kiosk-qr-overlay" aria-hidden="true">
    <div class="kiosk-qr-dialog" role="dialog" aria-modal="true" aria-label="QR code preview">
        <div id="kioskQrContent" class="kiosk-qr-dialog-content"></div>
        <div class="mt-2 flex justify-end">
            <button type="button" data-qr-close class="inline-flex items-center rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100">Close</button>
        </div>
    </div>
</div>
<div id="kioskToastRegion" class="kiosk-toast-region" aria-live="polite" aria-atomic="true"></div>

@push('head')
<style>
    .kiosk-links-page {
        --kiosk-toggle-col: 2.35rem;
        --kiosk-toggle-label: 15rem;
    }

    .kiosk-links-page .kiosk-terminal-hero {
        list-style: none;
        cursor: pointer;
        padding: 1rem 1.1rem;
        background: linear-gradient(120deg, #ffffff 0%, #f8fafc 55%, #eef6ff 100%);
    }

    .kiosk-links-page .kiosk-terminal-hero::marker,
    .kiosk-links-page .kiosk-terminal-hero::-webkit-details-marker {
        display: none;
        content: '';
    }

    .kiosk-links-page .kiosk-terminal-hero:hover {
        background: linear-gradient(120deg, #ffffff 0%, #f4f8ff 58%, #eaf3ff 100%);
    }

    .kiosk-links-page .kiosk-terminal-hero-grid {
        display: grid;
        gap: 0.95rem;
    }

    @media (min-width: 1024px) {
        .kiosk-links-page .kiosk-terminal-hero-grid {
            grid-template-columns: minmax(0, 1fr) minmax(19rem, 23rem);
            align-items: start;
            column-gap: 1rem;
        }
    }

    .kiosk-links-page .kiosk-terminal-title-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.4rem 0.65rem;
    }

    .kiosk-links-page .kiosk-terminal-title {
        font-size: 1.26rem;
        line-height: 1.25;
        letter-spacing: -0.01em;
        font-weight: 800;
        color: #0f172a;
    }

    .kiosk-links-page .kiosk-terminal-subtitle {
        margin-top: 0.45rem;
        max-width: 46rem;
        font-size: 0.95rem;
        line-height: 1.55;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-package-pill {
        display: inline-flex;
        align-items: center;
        border-radius: 999px;
        padding: 0.28rem 0.62rem;
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        border: 1px solid transparent;
    }

    .kiosk-links-page .kiosk-package-pill-enabled {
        border-color: #bbf7d0;
        background: #dcfce7;
        color: #166534;
    }

    .kiosk-links-page .kiosk-package-pill-disabled {
        border-color: #fde68a;
        background: #fffbeb;
        color: #92400e;
    }

    .kiosk-links-page .kiosk-package-pill-warning {
        border-color: #fdba74;
        background: #fff7ed;
        color: #9a3412;
    }

    .kiosk-links-page .kiosk-app-activity {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem;
        margin: 0.75rem 0.75rem 0;
        border: 1px solid transparent;
        border-radius: 0.75rem;
        padding: 0.7rem 0.9rem;
        color: #ffffff;
        font-weight: 700;
    }

    .kiosk-links-page .kiosk-app-activity-yes {
        border-color: #15803d;
        background: #16a34a;
    }

    .kiosk-links-page .kiosk-app-activity-no {
        border-color: #b91c1c;
        background: #dc2626;
    }

    .kiosk-links-page .kiosk-app-activity-label {
        font-size: 0.9rem;
    }

    .kiosk-links-page .kiosk-app-activity-value {
        font-size: 1.1rem;
        letter-spacing: 0.08em;
    }

    .kiosk-links-page .kiosk-license-card {
        border: 1px solid #dbeafe;
        border-radius: 0.8rem;
        background: #ffffff;
        padding: 0.8rem 0.85rem;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);
    }

    .kiosk-links-page .kiosk-license-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.6rem;
    }

    .kiosk-links-page .kiosk-license-label {
        font-size: 0.74rem;
        font-weight: 800;
        letter-spacing: 0.09em;
        text-transform: uppercase;
        color: #475569;
    }

    .kiosk-links-page .kiosk-license-value {
        font-size: 0.76rem;
        font-weight: 700;
        color: #334155;
    }

    .kiosk-links-page .kiosk-license-usage {
        margin-top: 0.22rem;
        font-size: 0.92rem;
        line-height: 1.45;
        color: #1e293b;
    }

    .kiosk-links-page .kiosk-license-progress-track {
        margin-top: 0.42rem;
        height: 0.38rem;
        border-radius: 999px;
        background: #e2e8f0;
        overflow: hidden;
    }

    .kiosk-links-page .kiosk-license-progress-fill {
        display: block;
        height: 100%;
        border-radius: inherit;
        background: linear-gradient(90deg, #4f46e5 0%, #3b82f6 100%);
    }

    .kiosk-links-page .kiosk-license-progress-fill-full {
        background: linear-gradient(90deg, #ea580c 0%, #ef4444 100%);
    }

    .kiosk-links-page .kiosk-license-metrics {
        margin-top: 0.5rem;
        display: flex;
        flex-wrap: wrap;
        gap: 0.28rem;
    }

    .kiosk-links-page .kiosk-license-metrics > span {
        border: 1px solid #e2e8f0;
        border-radius: 999px;
        padding: 0.15rem 0.48rem;
        font-size: 0.73rem;
        font-weight: 600;
        color: #475569;
        background: #f8fafc;
    }

    .kiosk-links-page .kiosk-issue-btn {
        margin-top: 0.55rem;
        width: 100%;
        border-radius: 0.58rem;
        border: 1px solid transparent;
        padding: 0.5rem 0.72rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        font-size: 0.82rem;
        font-weight: 700;
        transition: all 0.16s ease;
    }

    .kiosk-links-page .kiosk-issue-btn-enabled {
        background: #4f46e5;
        border-color: #4f46e5;
        color: #ffffff;
    }

    .kiosk-links-page .kiosk-issue-btn-enabled:hover {
        background: #4338ca;
        border-color: #4338ca;
    }

    .kiosk-links-page .kiosk-issue-btn-disabled {
        background: #e2e8f0;
        border-color: #cbd5e1;
        color: #64748b;
        cursor: not-allowed;
    }

    .kiosk-links-page .kiosk-license-note {
        margin-top: 0.3rem;
        font-size: 0.76rem;
        color: #64748b;
        line-height: 1.4;
    }

    .kiosk-links-page .kiosk-hero-revoke-form {
        margin-top: 0.45rem;
        display: grid;
        gap: 0.35rem;
        justify-items: start;
    }

    .kiosk-links-page .kiosk-revoke-select {
        width: 100%;
        border: 1px solid #fecaca;
        border-radius: 0.5rem;
        background: #ffffff;
        color: #7f1d1d;
        font-size: 0.78rem;
        min-height: 2.1rem;
        padding: 0.42rem 0.55rem;
    }

    .kiosk-links-page .kiosk-ghost-danger-btn {
        width: auto;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid transparent;
        border-radius: 0.375rem;
        background: transparent;
        color: #dc2626;
        font-size: 0.875rem;
        font-weight: 600;
        line-height: 1.25rem;
        min-height: 2.25rem;
        padding: 0.5rem 1rem;
        transition: background-color 0.16s ease, color 0.16s ease, border-color 0.16s ease;
    }

    .kiosk-links-page .kiosk-ghost-danger-btn:hover {
        background: #fef2f2;
        border-color: #fecaca;
        color: #b91c1c;
    }

    .kiosk-links-page .kiosk-ghost-danger-btn:disabled {
        opacity: 0.55;
        cursor: not-allowed;
        background: transparent;
        border-color: transparent;
    }

    .kiosk-links-page .kiosk-settings-form {
        display: grid;
        gap: 1rem;
    }

    .kiosk-links-page .kiosk-settings-panel {
        order: 1;
    }

    .kiosk-links-page .kiosk-connection-panel {
        order: 2;
    }

    @media (min-width: 1024px) {
        .kiosk-links-page .kiosk-settings-form {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            grid-template-rows: auto minmax(0, 1fr);
            align-items: stretch;
            column-gap: 1rem;
            row-gap: 0.82rem;
        }

        .kiosk-links-page .kiosk-main-panel {
            grid-column: 1;
            grid-row: 1;
        }

        .kiosk-links-page .kiosk-auth-panel {
            grid-column: 2;
            grid-row: 1 / span 2;
            align-self: stretch;
            height: 100%;
        }

        .kiosk-links-page .kiosk-registration-panel {
            grid-column: 1;
            grid-row: 2;
        }
    }

    .kiosk-links-page .kiosk-panel {
        border: 1px solid #dbeafe;
        border-radius: 0.7rem;
        background: #f8fbff;
        padding: 1.25rem;
    }

    .kiosk-links-page .kiosk-panel-auth {
        border-color: #ddd6fe;
        background: #faf8ff;
        display: flex;
        flex-direction: column;
        height: 100%;
    }

    .kiosk-links-page .kiosk-registration-panel {
        border-color: #bae6fd;
        background: #f5fbff;
        height: 100%;
    }

    .kiosk-links-page .kiosk-panel-connection {
        border-color: #bfdbfe;
        background: #f8fbff;
        padding: 1rem 1.25rem;
        width: 100%;
    }

    .kiosk-links-page .kiosk-terminal-scope.kiosk-terminal-disabled .kiosk-panel,
    .kiosk-links-page .kiosk-terminal-scope.kiosk-terminal-disabled .kiosk-connection-panel {
        opacity: 0.72;
    }

    .kiosk-links-page .kiosk-terminal-scope.kiosk-terminal-disabled .kiosk-master-switch-row {
        opacity: 1;
    }

    .kiosk-links-page .kiosk-panel-title {
        font-size: 0.86rem;
        letter-spacing: 0.11em;
        text-transform: uppercase;
        font-weight: 800;
        color: #334155;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        padding: 0.2rem 0;
    }

    .kiosk-links-page .kiosk-panel-title::before {
        content: '';
        width: 4px;
        height: 1.15rem;
        border-radius: 0.5rem;
        background: #6366f1;
    }

    .kiosk-links-page .kiosk-active-license-label {
        margin-top: 0.32rem;
        display: inline-flex;
        align-items: center;
        gap: 0.38rem;
        font-size: 1.125rem;
        font-weight: 700;
        color: #1e293b;
        letter-spacing: 0.01em;
        line-height: 1.2;
    }

    .kiosk-links-page .kiosk-active-license-icon {
        width: 1.05rem;
        height: 1.05rem;
        color: #475569;
        flex: 0 0 auto;
        align-self: center;
    }

    .kiosk-links-page .kiosk-accent-cyan::before {
        background: #06b6d4;
    }

    .kiosk-links-page .kiosk-accent-emerald::before {
        background: #10b981;
    }

    .kiosk-links-page .kiosk-accent-violet::before {
        background: #8b5cf6;
    }

    .kiosk-links-page .kiosk-cluster-block {
        margin-top: 0.15rem;
    }

    .kiosk-links-page .kiosk-general-head {
        margin-bottom: 0.5rem;
    }

    .kiosk-links-page .kiosk-general-input-row {
        display: grid;
        gap: 0.85rem;
        align-items: start;
    }

    @media (min-width: 900px) {
        .kiosk-links-page .kiosk-general-input-row {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }

    .kiosk-links-page .kiosk-idle-inline {
        align-self: start;
    }

    .kiosk-links-page .kiosk-cluster-title {
        margin-top: 0.75rem;
        font-size: 0.8rem;
        font-weight: 700;
        color: #475569;
    }

    .kiosk-links-page .kiosk-cluster-grid {
        margin-top: 0.4rem;
        display: grid;
        gap: 0;
    }

    .kiosk-links-page .kiosk-cluster-grid-3 {
        grid-template-columns: 1fr;
    }

    .kiosk-links-page .kiosk-cluster-surface {
        border: 0;
        border-radius: 0;
        background: transparent;
        gap: 0;
        overflow: visible;
    }

    .kiosk-links-page .kiosk-switch-cell {
        display: grid;
        grid-template-columns: minmax(0, 1fr) var(--kiosk-toggle-col);
        align-items: center;
        gap: 0.9rem;
        min-height: 2.72rem;
        padding: 0.62rem 0;
        font-size: 0.9rem;
        color: #1e293b;
        border-bottom: 1px solid #e2e8f0;
        text-align: left;
        transition: background-color 0.15s ease;
    }

    .kiosk-links-page .kiosk-switch-cell:hover {
        background: rgba(248, 250, 252, 0.78);
    }

    .kiosk-links-page .kiosk-switch-cell-disabled {
        color: #94a3b8;
        cursor: not-allowed;
        opacity: 0.72;
    }

    .kiosk-links-page .kiosk-switch-cell-disabled:hover {
        background: transparent;
    }

    .kiosk-links-page .kiosk-cluster-surface .kiosk-switch-cell:last-of-type {
        border-bottom: 0;
    }

    .kiosk-links-page .kiosk-switch-cell > span:first-child {
        flex: 1 1 auto;
        min-width: var(--kiosk-toggle-label);
        line-height: 1.3;
    }

    .kiosk-links-page .kiosk-switch-cell > span:last-child {
        grid-column: 2;
        display: flex;
        align-items: center;
        justify-content: flex-end;
        width: var(--kiosk-toggle-col);
        min-width: var(--kiosk-toggle-col);
    }

    .kiosk-links-page .kiosk-switch-cell > input[type='checkbox'] {
        grid-column: 2;
        width: var(--kiosk-toggle-col);
        min-width: var(--kiosk-toggle-col);
        justify-self: end;
        margin-left: 0;
    }

    .kiosk-links-page .kiosk-method-lock {
        display: block;
        margin-top: 0.16rem;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        line-height: 1.2;
        text-transform: uppercase;
        color: #64748b;
    }

    @media (max-width: 767px) {
        .kiosk-links-page .kiosk-switch-cell > span:first-child {
            min-width: 0;
        }
    }

    /* Link a kiosk (three-word pairing key) */
    .kiosk-links-page .kiosk-pair-form {
        margin-top: 0.6rem;
        border: 1px dashed #c7d2fe;
        border-radius: 0.7rem;
        background: #eef2ff;
        padding: 0.7rem 0.8rem;
    }

    .kiosk-links-page .kiosk-pair-head p {
        margin-top: 0.2rem;
    }

    .kiosk-links-page .kiosk-pair-row {
        margin-top: 0.5rem;
        display: flex;
        gap: 0.5rem;
        align-items: stretch;
    }

    .kiosk-links-page .kiosk-pair-input {
        flex: 1 1 auto;
        min-width: 0;
        border: 1px solid #a5b4fc;
        border-radius: 0.55rem;
        background: #ffffff;
        padding: 0.55rem 0.75rem;
        font-size: 1rem;
        font-weight: 600;
        letter-spacing: 0.02em;
        color: #1e1b4b;
    }

    .kiosk-links-page .kiosk-pair-input::placeholder {
        font-weight: 400;
        color: #94a3b8;
    }

    .kiosk-links-page .kiosk-pair-btn {
        flex: 0 0 auto;
        border-radius: 0.55rem;
        border: 1px solid #4f46e5;
        background: #4f46e5;
        color: #ffffff;
        padding: 0.55rem 0.95rem;
        font-size: 0.82rem;
        font-weight: 700;
        white-space: nowrap;
        transition: background 0.16s ease;
    }

    .kiosk-links-page .kiosk-pair-btn:hover {
        background: #4338ca;
    }

    /* Card readers */
    .kiosk-links-page .kiosk-reader-card {
        padding: 0.9rem 1rem 1rem;
    }

    .kiosk-links-page .kiosk-reader-head {
        display: flex;
        flex-wrap: wrap;
        gap: 0.75rem;
        align-items: flex-start;
        justify-content: space-between;
    }

    .kiosk-links-page .kiosk-reader-title {
        font-size: 0.98rem;
        font-weight: 700;
        color: #0f172a;
    }

    .kiosk-links-page .kiosk-reader-subtitle {
        margin-top: 0.15rem;
        font-size: 0.78rem;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-reader-blocked,
    .kiosk-links-page .kiosk-reader-empty {
        margin-top: 0.7rem;
        font-size: 0.8rem;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-reader-blocked a {
        font-weight: 600;
        color: #006bff;
        text-decoration: underline;
        text-underline-offset: 2px;
    }

    .kiosk-links-page .kiosk-reader-list {
        margin-top: 0.7rem;
        display: flex;
        flex-direction: column;
        gap: 0.4rem;
    }

    .kiosk-links-page .kiosk-reader-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.6rem;
        border: 1px solid #e2e8f0;
        border-radius: 0.6rem;
        background: #f8fafc;
        padding: 0.55rem 0.7rem;
    }

    .kiosk-links-page .kiosk-reader-row-main {
        flex: 1 1 12rem;
        min-width: 0;
        display: flex;
        flex-direction: column;
    }

    .kiosk-links-page .kiosk-reader-name {
        font-size: 0.85rem;
        font-weight: 700;
        color: #0f172a;
    }

    .kiosk-links-page .kiosk-reader-meta {
        font-size: 0.72rem;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-reader-pills,
    .kiosk-links-page .kiosk-reader-actions {
        display: flex;
        align-items: center;
        gap: 0.35rem;
        flex-wrap: wrap;
    }

    .kiosk-links-page .kiosk-reader-rename {
        display: flex;
        align-items: center;
        gap: 0.35rem;
    }

    .kiosk-links-page .kiosk-reader-rename-input {
        width: 9.5rem;
        border: 1px solid #cbd5e1;
        border-radius: 0.45rem;
        background: #ffffff;
        padding: 0.3rem 0.5rem;
        font-size: 0.72rem;
    }

    .kiosk-links-page .kiosk-reader-action {
        border: 1px solid #cbd5e1;
        border-radius: 0.45rem;
        background: #ffffff;
        padding: 0.3rem 0.6rem;
        font-size: 0.72rem;
        font-weight: 700;
        color: #334155;
    }

    .kiosk-links-page .kiosk-reader-action:hover {
        background: #f1f5f9;
    }

    .kiosk-links-page .kiosk-reader-action-danger {
        border-color: #fecaca;
        color: #b91c1c;
    }

    .kiosk-links-page .kiosk-reader-action-danger:hover {
        background: #fef2f2;
    }

    .kiosk-links-page .kiosk-reader-hint {
        margin-top: 0.45rem;
        font-size: 0.72rem;
        color: #94a3b8;
    }

    .kiosk-links-page .kiosk-reader-screens {
        margin-top: 0.9rem;
    }

    .kiosk-links-page .kiosk-reader-screen-file {
        max-width: 14rem;
        font-size: 0.72rem;
        color: #334155;
    }

    .kiosk-links-page .kiosk-reader-screen-rule,
    .kiosk-links-page .kiosk-reader-screen-error {
        flex-basis: 100%;
    }

    .kiosk-links-page .kiosk-reader-screen-rule {
        font-size: 0.72rem;
        color: #94a3b8;
    }

    .kiosk-links-page .kiosk-reader-screen-spec {
        flex-basis: 100%;
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
        gap: 0.3rem 0.8rem;
        margin: 0;
        font-size: 0.72rem;
    }

    .kiosk-links-page .kiosk-reader-screen-spec dt {
        font-weight: 700;
        color: #475569;
    }

    .kiosk-links-page .kiosk-reader-screen-spec dd {
        margin: 0;
        color: #334155;
    }

    .kiosk-links-page .kiosk-reader-screen-guide {
        margin-top: 0.7rem;
        font-size: 0.72rem;
        color: #334155;
    }

    .kiosk-links-page .kiosk-reader-screen-guide summary {
        cursor: pointer;
        font-weight: 700;
        color: #475569;
    }

    .kiosk-links-page .kiosk-reader-screen-guide-scroll {
        margin-top: 0.4rem;
        overflow-x: auto;
    }

    .kiosk-links-page .kiosk-reader-screen-guide table {
        width: 100%;
        border-collapse: collapse;
    }

    .kiosk-links-page .kiosk-reader-screen-guide th,
    .kiosk-links-page .kiosk-reader-screen-guide td {
        border-top: 1px solid #e2e8f0;
        padding: 0.35rem 0.5rem 0.35rem 0;
        text-align: left;
        vertical-align: top;
    }

    .kiosk-links-page .kiosk-reader-screen-guide thead th {
        border-top: 0;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-reader-pair-row {
        flex-wrap: wrap;
    }

    .kiosk-links-page .kiosk-reader-label-input {
        flex: 1 1 10rem;
    }

    .kiosk-links-page .kiosk-reader-model {
        margin-top: 0.5rem;
        display: flex;
        flex-direction: column;
        gap: 0.3rem;
    }

    .kiosk-links-page .kiosk-reader-model-label {
        font-size: 0.72rem;
        font-weight: 700;
        color: #3730a3;
    }

    .kiosk-links-page .kiosk-reader-model-select {
        width: 100%;
        max-width: 22rem;
        font-size: 0.9rem;
    }

    /* The browser draws the option list itself and takes its highlight
       colours from the scheme. The root scheme is dark, so the hovered row
       got white text on these white lists. */
    .kiosk-links-page select {
        color-scheme: light;
    }

    .kiosk-links-page .kiosk-reader-model-select option,
    .kiosk-links-page .kiosk-reader-model-select optgroup {
        background-color: #ffffff;
        color: #1e1b4b;
    }

    .kiosk-links-page .kiosk-reader-panel {
        margin-top: 0.6rem;
        display: flex;
        flex-direction: column;
        gap: 0.35rem;
    }

    .kiosk-links-page .kiosk-reader-panel[hidden],
    .kiosk-links-page .kiosk-reader-panel [hidden] {
        display: none;
    }

    .kiosk-links-page .kiosk-reader-panel-input {
        width: 100%;
        max-width: 22rem;
    }

    .kiosk-links-page .kiosk-reader-pick {
        margin-top: 0.35rem;
    }

    .kiosk-links-page .kiosk-reader-pick-note {
        margin-top: 0.3rem;
        font-size: 0.72rem;
        color: #64748b;
    }

    /* Turnstile relay card */
    .kiosk-links-page .kiosk-relay-card {
        overflow: hidden;
    }

    .kiosk-links-page .kiosk-relay-summary {
        list-style: none;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        padding: 0.9rem 1rem;
    }

    .kiosk-links-page .kiosk-relay-summary::-webkit-details-marker {
        display: none;
    }

    .kiosk-links-page .kiosk-relay-title {
        font-size: 0.95rem;
        font-weight: 700;
        color: #0f172a;
    }

    .kiosk-links-page .kiosk-relay-status {
        flex: 0 0 auto;
        border-radius: 999px;
        padding: 0.2rem 0.7rem;
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        background: #f1f5f9;
        color: #64748b;
    }

    .kiosk-links-page .kiosk-relay-status-on {
        background: #dcfce7;
        color: #166534;
    }

    .kiosk-links-page .kiosk-relay-form {
        border-top: 1px solid #e2e8f0;
        padding: 1rem;
    }

    .kiosk-links-page .kiosk-relay-grid {
        display: grid;
        gap: 0.75rem;
        grid-template-columns: 1fr;
    }

    @media (min-width: 720px) {
        .kiosk-links-page .kiosk-relay-grid {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }

        .kiosk-links-page .kiosk-relay-span-2 {
            grid-column: span 2;
        }
    }

    .kiosk-links-page .kiosk-relay-actions {
        margin-top: 0.9rem;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        flex-wrap: wrap;
    }

    .kiosk-links-page .kiosk-input-block > span {
        display: block;
        font-size: 0.76rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #64748b;
        margin-bottom: 0.4rem;
    }

    .kiosk-links-page .kiosk-input-block :is(input, select) {
        width: 100%;
        border: 1px solid #cbd5e1;
        border-radius: 0.55rem;
        background: #ffffff;
        padding: 0.58rem 0.72rem;
        font-size: 0.93rem;
        min-height: 2.5rem;
    }

    .kiosk-links-page .kiosk-input-inline-grid {
        margin-top: 0.45rem;
        display: grid;
        gap: 0.5rem;
        grid-template-columns: 1fr;
    }

    @media (min-width: 700px) {
        .kiosk-links-page .kiosk-input-inline-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    .kiosk-links-page .kiosk-connection-head {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        margin-bottom: 0.85rem;
    }

    .kiosk-links-page .kiosk-settings-footer {
        grid-column: 1 / -1;
        margin-top: 0.65rem;
        padding-top: 0.9rem;
        border-top: 1px solid #e2e8f0;
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 0.75rem;
    }

    .kiosk-links-page .kiosk-connection-grid {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        gap: 0.75rem 1rem;
        align-items: center;
    }

    .kiosk-links-page .kiosk-connection-group {
        display: flex;
        align-items: center;
        min-width: 0;
        flex-wrap: nowrap;
    }

    .kiosk-links-page .kiosk-connection-group-secret {
        order: 2;
        flex: 0 0 auto;
        margin-left: auto;
        gap: 0.5rem;
        justify-content: flex-end;
    }

    .kiosk-links-page .kiosk-connection-group-url {
        order: 1;
        flex: 1 1 34rem;
        gap: 0.75rem;
        justify-content: flex-start;
    }

    .kiosk-links-page .kiosk-credential-inline {
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        min-width: 0;
    }

    .kiosk-links-page .kiosk-credential-label {
        display: inline-block;
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #64748b;
        margin-bottom: 0;
    }

    .kiosk-links-page .kiosk-credential-label-inline {
        min-width: max-content;
    }

    .kiosk-links-page .kiosk-url-block {
        flex: 1 1 auto;
        max-width: 36rem;
        min-width: 0;
    }

    .kiosk-links-page .kiosk-credential-secret {
        flex: 0 1 auto;
        min-width: min(100%, 32rem);
    }

    .kiosk-links-page .kiosk-credential-url {
        flex: 1 1 auto;
        min-width: min(100%, 18rem);
    }

    .kiosk-links-page .kiosk-code-row {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        max-width: 100%;
        flex-wrap: nowrap;
    }

    .kiosk-links-page .kiosk-code-row-inline {
        gap: 0.45rem;
    }

    .kiosk-links-page .kiosk-code-row-secret {
        align-items: center;
    }

    .kiosk-links-page .kiosk-code-input {
        border: 1px solid #cbd5e1;
        border-radius: 0.5rem;
        background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
        color: #0f172a;
        padding: 0.5rem 0.65rem;
        font-size: 0.9rem;
        min-height: 2.45rem;
    }

    .kiosk-links-page .kiosk-code-input-secret {
        width: 24ch;
        max-width: min(100%, 24ch);
    }

    .kiosk-links-page .kiosk-secret-actions {
        margin-top: 0;
        display: inline-flex;
        align-items: center;
        flex-wrap: nowrap;
        gap: 0.4rem;
    }

    .kiosk-links-page .kiosk-secret-actions-inline {
        flex: 0 0 auto;
        justify-self: start;
        align-self: center;
    }

    .kiosk-links-page .kiosk-secret-actions form,
    .kiosk-links-page .kiosk-inline-action {
        margin: 0;
    }

    .kiosk-links-page .kiosk-inline-mini-btn {
        border: 1px solid #c7d2fe;
        border-radius: 0.45rem;
        background: #eef2ff;
        color: #3730a3;
        font-size: 0.75rem;
        font-weight: 700;
        padding: 0.48rem 0.62rem;
        white-space: nowrap;
    }

    .kiosk-links-page .kiosk-copy-btn {
        width: 2.45rem;
        height: 2.45rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #c7d2fe;
        border-radius: 0.5rem;
        background: #eef2ff;
        color: #3730a3;
        transition: all 0.15s ease;
        flex: 0 0 auto;
    }

    .kiosk-links-page .kiosk-copy-btn:hover {
        background: #e0e7ff;
        border-color: #a5b4fc;
        color: #312e81;
    }

    .kiosk-links-page .kiosk-copy-btn[data-copied='1'] {
        background: #d1fae5;
        border-color: #6ee7b7;
        color: #047857;
    }

    .kiosk-links-page .kiosk-url-actions {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        min-width: 0;
    }

    .kiosk-links-page .kiosk-url-actions-inline {
        width: auto;
        justify-content: flex-start;
    }

    .kiosk-links-page .kiosk-url-truncate {
        display: inline-block;
        max-width: 24rem;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        color: #3730a3;
        font-size: 0.86rem;
    }

    .kiosk-links-page a.kiosk-url-pill:hover {
        text-decoration: underline;
    }

    .kiosk-links-page .kiosk-url-pill {
        border: 1px solid #cbd5e1;
        border-radius: 0.5rem;
        background: #ffffff;
        min-height: 2.45rem;
        padding: 0.56rem 0.7rem;
    }

    .kiosk-links-page .kiosk-copy-url-btn {
        border: 1px solid #c7d2fe;
        border-radius: 0.5rem;
        background: #eef2ff;
        color: #3730a3;
        font-size: 0.86rem;
        font-weight: 600;
        padding: 0.5rem 0.68rem;
        white-space: nowrap;
        display: inline-flex;
        align-items: center;
        gap: 0.33rem;
        flex: 0 0 auto;
    }

    .kiosk-links-page .kiosk-copy-url-btn:hover {
        background: #e0e7ff;
        border-color: #a5b4fc;
        color: #312e81;
    }

    .kiosk-links-page .kiosk-qr-block {
        margin-left: 0;
        flex: 0 0 auto;
        align-self: center;
    }

    .kiosk-links-page .kiosk-qr-mini {
        width: 2.2rem;
        height: 2.2rem;
        border: 1px solid #bfdbfe;
        border-radius: 0.5rem;
        background: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
    }

    .kiosk-links-page .kiosk-qr-mini svg {
        width: 30px;
        height: 30px;
    }

    @media (max-width: 1279px) {
        .kiosk-links-page .kiosk-connection-grid {
            align-items: stretch;
        }

        .kiosk-links-page .kiosk-connection-group {
            width: 100%;
            flex-wrap: wrap;
        }

        .kiosk-links-page .kiosk-connection-group-secret,
        .kiosk-links-page .kiosk-connection-group-url {
            flex: 1 1 100%;
            justify-content: flex-start;
            align-items: center;
            flex-wrap: wrap;
        }

        .kiosk-links-page .kiosk-connection-group-secret {
            margin-left: 0;
            gap: 0.45rem;
        }

        .kiosk-links-page .kiosk-url-block {
            max-width: 100%;
        }

        .kiosk-links-page .kiosk-credential-secret,
        .kiosk-links-page .kiosk-credential-url {
            flex: 1 1 auto;
            min-width: 0;
        }

        .kiosk-links-page .kiosk-credential-secret,
        .kiosk-links-page .kiosk-credential-url {
            flex-direction: column;
            align-items: flex-start;
            gap: 0.4rem;
        }

        .kiosk-links-page .kiosk-code-row,
        .kiosk-links-page .kiosk-url-actions-inline {
            width: 100%;
            flex-wrap: wrap;
        }

        .kiosk-links-page .kiosk-url-truncate {
            max-width: 100%;
        }

        .kiosk-links-page .kiosk-qr-block {
            margin-left: 0;
            align-self: center;
        }
    }

    .kiosk-links-page .kiosk-qr-trigger {
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }

    .kiosk-links-page .kiosk-qr-trigger:hover {
        transform: translateY(-1px);
        box-shadow: 0 3px 10px rgba(37, 99, 235, 0.15);
    }

    .kiosk-links-page .kiosk-extra-url-inline {
        margin-top: 0.35rem;
        display: flex;
        flex-wrap: wrap;
        gap: 0.35rem;
    }

    .kiosk-links-page .kiosk-extra-url-pill {
        border: 1px solid #cbd5e1;
        border-radius: 999px;
        background: #ffffff;
        color: #334155;
        font-size: 0.8rem;
        font-weight: 600;
        padding: 0.2rem 0.55rem;
    }

    .kiosk-links-page .kiosk-primary-btn {
        border: 1px solid #4f46e5;
        border-radius: 0.58rem;
        background: #4f46e5;
        color: #ffffff;
        font-size: 0.88rem;
        font-weight: 700;
        min-height: 2.45rem;
        padding: 0.5rem 0.85rem;
        transition: all 0.16s ease;
    }

    .kiosk-links-page .kiosk-primary-btn:hover {
        background: #4338ca;
        border-color: #4338ca;
    }

    .kiosk-links-page .kiosk-primary-btn:disabled {
        opacity: 0.6;
        cursor: not-allowed;
    }

    .kiosk-toast-region {
        position: fixed;
        right: 1rem;
        bottom: 1rem;
        z-index: 120;
        display: flex;
        flex-direction: column;
        gap: 0.55rem;
        width: min(22rem, calc(100vw - 2rem));
        pointer-events: none;
    }

    .kiosk-toast {
        pointer-events: auto;
        display: flex;
        align-items: center;
        gap: 0.55rem;
        border-radius: 0.65rem;
        border: 1px solid #86efac;
        background: #f0fdf4;
        color: #166534;
        padding: 0.58rem 0.7rem;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.14);
        transform: translateX(18px);
        opacity: 0;
        transition: transform 0.2s ease, opacity 0.2s ease;
        font-size: 0.86rem;
        font-weight: 600;
        line-height: 1.35;
    }

    .kiosk-toast.is-visible {
        transform: translateX(0);
        opacity: 1;
    }

    .kiosk-toast-icon {
        width: 1rem;
        height: 1rem;
        flex: 0 0 auto;
    }

    .kiosk-qr-overlay {
        position: fixed;
        inset: 0;
        z-index: 90;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 1rem;
        background: rgba(15, 23, 42, 0.45);
    }

    .kiosk-qr-overlay.is-open {
        display: flex;
    }

    .kiosk-qr-dialog {
        width: min(18rem, 100%);
        border-radius: 0.75rem;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        padding: 0.75rem;
        box-shadow: 0 16px 32px rgba(15, 23, 42, 0.25);
    }

    .kiosk-qr-dialog-content {
        min-height: 13rem;
        border: 1px solid #e2e8f0;
        border-radius: 0.6rem;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #ffffff;
    }

    .kiosk-qr-dialog-content svg {
        width: 188px;
        height: 188px;
    }

    .kiosk-links-page input[type='checkbox'] {
        -webkit-appearance: none;
        appearance: none;
        width: 2.35rem !important;
        height: 1.3rem !important;
        border-radius: 999px !important;
        border: 1px solid #cbd5e1 !important;
        background: #cbd5e1 !important;
        position: relative;
        cursor: pointer;
        transition: background 0.16s ease;
        vertical-align: middle;
    }

    .kiosk-links-page input[type='checkbox']::after {
        content: '';
        position: absolute;
        left: 0.12rem;
        top: 0.11rem;
        width: 0.86rem;
        height: 0.86rem;
        border-radius: 999px;
        background: #ffffff;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.25);
        transition: transform 0.16s ease;
    }

    .kiosk-links-page input[type='checkbox']:checked {
        background: #4f46e5 !important;
        border-color: #4f46e5 !important;
    }

    .kiosk-links-page input[type='checkbox']:checked::after {
        transform: translateX(1.01rem);
    }

    .kiosk-links-page input[type='checkbox']:focus-visible {
        outline: none;
        box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.18);
    }

    .kiosk-links-page input[type='checkbox']:disabled {
        opacity: 0.55;
        cursor: not-allowed;
    }
</style>
@endpush

@push('scripts')
<script @cspNonce>
    // Idle screen upload: check the chosen picture against what that reader
    // model takes before it is sent, and say exactly what is wrong. The
    // server checks the same rules, so without JavaScript nothing is lost.
    document.querySelectorAll('[data-screen-upload]').forEach(function (form) {
        const input = form.querySelector('[data-screen-file]');
        const submit = form.querySelector('[data-screen-submit]');
        const message = form.closest('li')?.querySelector('[data-screen-check]');
        if (!input || !submit || !message) return;

        const name = form.dataset.screenName;
        const width = Number(form.dataset.screenWidth);
        const height = Number(form.dataset.screenHeight);
        const formats = (form.dataset.screenFormats || '').split(',');
        const types = { jpg: 'image/jpeg', png: 'image/png', gif: 'image/gif' };
        const MB = 1024 * 1024;

        const show = function (text) {
            message.textContent = text || '';
            message.hidden = !text;
            submit.disabled = Boolean(text);
        };

        const formatNames = function () {
            const names = formats.map(function (f) { return f.toUpperCase(); });
            return names.length === 1 ? 'a ' + names[0] : 'a ' + names.slice(0, -1).join(', ') + ' or ' + names[names.length - 1];
        };

        input.addEventListener('change', function () {
            show('');
            const file = input.files && input.files[0];
            if (!file) return;

            const format = Object.keys(types).find(function (f) { return types[f] === file.type; });
            if (!format || !formats.includes(format)) {
                show('A ' + name + ' takes ' + formatNames() + '. This file is not one.');
                return;
            }

            if (format === 'gif') {
                if (file.size >= 4 * MB) show('A GIF has to be smaller than 4 MB.');
                return;
            }

            if (file.size >= 2 * MB) {
                show('A JPG or PNG has to be smaller than 2 MB.');
                return;
            }

            const url = URL.createObjectURL(file);
            const image = new Image();
            image.onload = function () {
                URL.revokeObjectURL(url);
                if (image.naturalWidth !== width || image.naturalHeight !== height) {
                    show('A ' + name + ' screen is ' + width + ' x ' + height + ' pixels and this picture is '
                        + image.naturalWidth + ' x ' + image.naturalHeight + '. Resize it to ' + width + ' x ' + height + ' and choose it again.');
                }
            };
            image.onerror = function () {
                URL.revokeObjectURL(url);
                show('That picture could not be opened. Save it again and choose it.');
            };
            image.src = url;
        });
    });

    // "Add a card reader": the model decides what is asked next. A countertop
    // reader gets the pairing code field, a handheld gets the serial number
    // field, and nothing is asked until a model is chosen.
    document.querySelectorAll('[data-reader-add-form]').forEach(function (form) {
        const select = form.querySelector('[data-reader-model]');
        if (!select) return;

        const showFieldsForModel = function () {
            const option = select.options[select.selectedIndex];
            const connection = option ? (option.getAttribute('data-connection') || '') : '';

            form.querySelectorAll('[data-reader-panel]').forEach(function (panel) {
                const active = panel.getAttribute('data-reader-panel') === connection;
                panel.hidden = !active;

                // A hidden field must not block the submit, and must not post
                // a value left over from the other kind of reader.
                panel.querySelectorAll('input').forEach(function (input) {
                    input.required = active;
                    input.disabled = !active;
                });
            });

            form.querySelectorAll('[data-reader-model-note]').forEach(function (note) {
                note.hidden = note.getAttribute('data-reader-model-note') !== select.value;
            });
        };

        select.addEventListener('change', showFieldsForModel);
        showFieldsForModel();
    });

    // The nonce authorizes this listener; inline onclick attributes are
    // blocked by the page's Content Security Policy.
    document.addEventListener('click', async function (event) {
        const button = event.target.closest('[data-kiosk-copy]');
        if (!button || button.disabled) return;

        await copyKioskLink(button.dataset.kioskCopy, button);
    });

    async function copyKioskLink(inputId, button) {
        const el = document.getElementById(inputId);
        if (!el || !button || button.disabled) return;

        const value = String(el.value || '').trim();
        if (!value) return;

        let copied = false;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(value);
                copied = true;
            } catch (_) {
                // Some browsers deny clipboard access even over HTTPS.
            }
        }

        if (!copied) copied = legacyCopy(el);

        if (copied) {
            showCopyFeedback(button);
            showKioskToast('Copied to clipboard!');
        } else {
            showKioskToast('Unable to copy. Please select and copy the value manually.', true);
        }
    }

    function legacyCopy(el) {
        try {
            el.focus();
            el.select();
            return document.execCommand('copy');
        } catch (_) {
            return false;
        }
    }

    function showCopyFeedback(button) {
        button.dataset.copied = '1';
        const original = button._copyOriginalHtml ?? button.innerHTML;
        button._copyOriginalHtml = original;
        button.innerHTML = '<svg class=\"h-4 w-4\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"m5 13 4 4L19 7\"></path></svg>';

        if (button._copyTimer) {
            clearTimeout(button._copyTimer);
        }

        button._copyTimer = setTimeout(() => {
            delete button.dataset.copied;
            button.innerHTML = original;
            delete button._copyOriginalHtml;
        }, 1400);
    }

    function showKioskToast(message, isError = false) {
        const region = document.getElementById('kioskToastRegion');
        if (!region || !message) return;

        const toast = document.createElement('div');
        toast.className = 'kiosk-toast';
        const iconPath = isError ? 'M12 8v5m0 3h.01' : 'm5 13 4 4L19 7';
        toast.innerHTML = '<svg class=\"kiosk-toast-icon\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"' + iconPath + '\"></path></svg><span>' + escapeHtml(message) + '</span>';
        region.appendChild(toast);

        requestAnimationFrame(() => {
            toast.classList.add('is-visible');
        });

        setTimeout(() => {
            toast.classList.remove('is-visible');
            setTimeout(() => {
                toast.remove();
            }, 220);
        }, 2100);
    }

    function normalizeServerSuccessToast(message) {
        const text = String(message || '').trim();
        const lower = text.toLowerCase();
        if (lower.includes('settings updated')) return 'Settings updated successfully.';
        if (lower.includes('rotated')) return 'Secret rotated successfully';
        if (lower.includes('revoked')) return 'License revoked';
        if (lower.includes('issued')) return 'License issued successfully.';
        return text;
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/\"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function openQrPreview(button) {
        const source = button?.closest('.kiosk-qr-block')?.querySelector('.kiosk-qr-source');
        const overlay = document.getElementById('kioskQrOverlay');
        const content = document.getElementById('kioskQrContent');
        if (!source || !overlay || !content) return;

        content.innerHTML = source.innerHTML;
        overlay.classList.add('is-open');
        overlay.setAttribute('aria-hidden', 'false');
    }

    function closeQrPreview(event) {
        if (event && event.target && event.currentTarget && event.target !== event.currentTarget) return;

        const overlay = document.getElementById('kioskQrOverlay');
        const content = document.getElementById('kioskQrContent');
        if (!overlay || !content) return;

        overlay.classList.remove('is-open');
        overlay.setAttribute('aria-hidden', 'true');
        content.innerHTML = '';
    }

    // Bound here, not inline: the CSP drops inline onclick handlers.
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-qr-preview]');
        if (trigger) return openQrPreview(trigger);
        if (event.target.closest('[data-qr-close]')) return closeQrPreview();
    });
    document.getElementById('kioskQrOverlay')?.addEventListener('click', closeQrPreview);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeQrPreview();
        }
    });

    function syncTerminalControls(container, master) {
        const shouldDisable = !master.checked;
        container.classList.toggle('kiosk-terminal-disabled', shouldDisable);

        const controls = container.querySelectorAll('input, select, textarea, button');
        controls.forEach((control) => {
            if (control === master) return;
            if (control.matches('input[type=\"hidden\"]')) return;
            if (control.hasAttribute('data-terminal-allow-when-disabled')) return;

            if (shouldDisable) {
                if (!control.disabled) {
                    control.disabled = true;
                    control.dataset.disabledByTerminal = '1';
                }
                return;
            }

            if (control.dataset.disabledByTerminal === '1') {
                control.disabled = false;
                delete control.dataset.disabledByTerminal;
            }
        });
    }

    function initTerminalControlGuards() {
        const containers = document.querySelectorAll('.kiosk-terminal-scope');
        containers.forEach((container) => {
            const form = container.querySelector('form[data-terminal-form]');
            const master = form?.querySelector('input[data-terminal-master]');
            if (!form || !master) return;

            const apply = () => syncTerminalControls(container, master);
            master.addEventListener('change', apply);
            apply();

            form.addEventListener('submit', () => {
                const disabledForTerminal = form.querySelectorAll('[data-disabled-by-terminal=\"1\"]');
                disabledForTerminal.forEach((control) => {
                    if (control.name) {
                        control.disabled = false;
                    }
                });
            });
        });
    }

    initTerminalControlGuards();

    const serverSuccessMessage = @json(session('success'));
    if (serverSuccessMessage) {
        const normalizedMessage = normalizeServerSuccessToast(serverSuccessMessage);
        if (normalizedMessage) {
            showKioskToast(normalizedMessage);
        }
    }

    // Watch a handheld pair.
    //
    // A first pairing installs firmware on the reader and takes twenty minutes
    // or more. Without this the only way to see how far it has got is to keep
    // reloading the page, and a reader that looks stuck on "Not paired yet"
    // gets switched off half way through, which is the one thing that must not
    // happen. The tablet holding the reader reports as it goes; this reads it
    // back. Stripe cannot answer any of it — it calls every handheld offline.
    //
    // The same poll keeps a countertop reader's Online/Offline current: the
    // endpoint re-reads Stripe every half minute, so a reader that loses its
    // network turns Offline here without anybody pressing sync.
    (function watchCardReaders() {
        const pills = document.querySelectorAll('[data-reader-live]');
        if (!pills.length) return;

        let url = '';
        document.querySelectorAll('[data-card-reader-states-url]').forEach(function (list) {
            url = list.getAttribute('data-card-reader-states-url') || url;
        });
        if (!url || typeof window.fetch !== 'function') return;

        let misses = 0;

        const paint = (reader) => {
            document.querySelectorAll('[data-reader-live="' + reader.id + '"]').forEach(function (pill) {
                let text = '';
                let tone = 'kiosk-package-pill-enabled';

                if (reader.is_mobile === false) {
                    text = reader.online ? 'Online' : 'Offline';
                    tone = reader.online ? 'kiosk-package-pill-enabled' : 'kiosk-package-pill-warning';
                } else if (reader.pairing_state === 'updating') {
                    text = 'Updating ' + reader.update_progress + '%';
                    tone = 'kiosk-package-pill-warning';
                } else if (reader.pairing_state === 'pairing') {
                    text = 'Pairing…';
                    tone = 'kiosk-package-pill-warning';
                } else if (reader.pairing_state === 'connected') {
                    text = 'Paired';
                } else if (reader.awaiting_pairing) {
                    text = 'Not paired yet';
                    tone = 'kiosk-package-pill-warning';
                }

                pill.hidden = text === '';
                if (text === '') return;

                pill.textContent = text;
                pill.classList.remove('kiosk-package-pill-enabled', 'kiosk-package-pill-warning');
                pill.classList.add(tone);
            });
        };

        const tick = function () {
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (res) { return res.ok ? res.json() : null; })
                .then(function (data) {
                    if (!data || !Array.isArray(data.readers)) return;
                    misses = 0;
                    data.readers.forEach(paint);
                })
                .catch(function () {
                    // Give up quietly after a run of failures rather than
                    // hammering a site that is having a bad time. What is
                    // already on the page stays, and a reload starts again.
                    misses += 1;
                    if (misses >= 5) window.clearInterval(timer);
                });
        };

        const timer = window.setInterval(tick, 5000);
        tick();
    })();

    // YES/NO for each terminal's app, refreshed while this page is open so a
    // tablet that is switched on, closed or put to sleep shows up without a
    // reload.
    (function () {
        const url = @json(route('settings.kiosk.links.app-activity'));
        if (!document.querySelector('[data-kiosk-app-activity]') || typeof window.fetch !== 'function') return;

        let misses = 0;

        const paint = (link) => {
            document.querySelectorAll('[data-kiosk-app-activity="' + link.id + '"]').forEach(function (card) {
                card.classList.toggle('kiosk-app-activity-yes', link.active);
                card.classList.toggle('kiosk-app-activity-no', !link.active);
                const value = card.querySelector('[data-kiosk-app-activity-value]');
                if (value) value.textContent = link.active ? 'YES' : 'NO';
            });
        };

        const tick = function () {
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (res) { return res.ok ? res.json() : null; })
                .then(function (data) {
                    if (!data || !Array.isArray(data.links)) return;
                    misses = 0;
                    data.links.forEach(paint);
                })
                .catch(function () {
                    misses += 1;
                    if (misses >= 5) window.clearInterval(timer);
                });
        };

        const timer = window.setInterval(tick, 15000);
    })();
</script>
@endpush
