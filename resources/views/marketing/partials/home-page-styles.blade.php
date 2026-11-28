{{-- Homepage-only marketing styles extracted from welcome.blade.php. Shared primitives come from marketing.partials.page-styles. --}}
<style>
        :root {
            color-scheme: dark;
            --gs-bg: #030712;
            --gs-bg-soft: #07111f;
            --gs-surface: rgba(10, 18, 32, 0.76);
            --gs-surface-strong: #0b1220;
            --gs-text: #f8fafc;
            --gs-muted: #a7b0c0;
            --gs-faint: #64748b;
            --gs-border: rgba(255, 255, 255, 0.1);
            --gs-accent: #006bff;
            --gs-accent-2: #65a9ff;
            --gs-good: #22c55e;
            --gs-risk: #fb7185;
            --gs-shadow: 0 30px 90px rgba(0, 21, 56, 0.5);
        }

        body.gs-light {
            color-scheme: light;
            --gs-bg: #f8fafc;
            --gs-bg-soft: #eef5ff;
            --gs-surface: rgba(255, 255, 255, 0.82);
            --gs-surface-strong: #ffffff;
            --gs-text: #050816;
            --gs-muted: #475569;
            --gs-faint: #64748b;
            --gs-border: rgba(15, 23, 42, 0.11);
            --gs-shadow: 0 28px 70px rgba(15, 23, 42, 0.13);
        }

        body.gs-light nav:not(.is-scrolled) .mk-nav-link {
            color: rgba(15, 23, 42, 0.78);
        }

        body.gs-light nav:not(.is-scrolled) .mk-nav-link:hover {
            color: #0f172a;
        }

        body.gs-light nav:not(.is-scrolled) .mk-nav-login {
            border-color: rgba(0, 107, 255, 0.28);
            color: #005fdd;
            background: rgba(255, 255, 255, 0.72);
        }

        body {
            margin: 0;
            background: var(--gs-bg);
            color: var(--gs-text);
            font-family: "Plus Jakarta Sans", Inter, sans-serif;
            transition: background-color 240ms ease, color 240ms ease;
        }

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: -2;
            background:
                radial-gradient(circle at 78% 9%, rgba(0, 107, 255, 0.28), transparent 31rem),
                radial-gradient(circle at 16% 17%, rgba(101, 169, 255, 0.13), transparent 29rem),
                linear-gradient(180deg, var(--gs-bg), var(--gs-bg-soft) 47%, var(--gs-bg));
        }

        .gs-page * {
            box-sizing: border-box;
        }

        .gs-page {
            font-family: "Plus Jakarta Sans", Inter, sans-serif;
            line-height: 1.6;
            overflow-wrap: break-word;
        }

        /* Allow nested grid content to wrap within its card. */
        :is(.gs-hero-grid, .gs-transform, .gs-deep, .gs-platform-grid,
            .gs-outcome-bar, .gs-proof-grid, .gs-resources, .gs-home-pricing-grid,
            .gs-dashboard-inner, .gs-dash-grid, .gs-module-head, .gs-module-row,
            .gs-module-stats, .gs-billing-stats, .gs-marketing-stats) > * {
            min-width: 0;
        }

        .gs-container {
            width: min(1400px, calc(100% - 40px));
            margin: 0 auto;
        }

        .gs-nav {
            position: sticky;
            top: 0;
            z-index: 50;
            border-bottom: 1px solid var(--gs-border);
            background: color-mix(in srgb, var(--gs-bg) 78%, transparent);
            backdrop-filter: blur(20px);
        }

        .gs-nav-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 78px;
            gap: 24px;
        }

        .gs-logo {
            width: 155px;
            height: auto;
            display: block;
        }

        .gs-links,
        .gs-actions {
            display: flex;
            align-items: center;
            gap: 22px;
        }

        .gs-link {
            color: var(--gs-text);
            font-size: 13px;
            font-weight: 700;
            opacity: 0.82;
            text-decoration: none;
            white-space: nowrap;
        }

        .gs-link:hover {
            color: var(--gs-accent-2);
            opacity: 1;
        }

        .gs-theme-toggle {
            display: inline-grid;
            grid-template-columns: 1fr 1fr;
            gap: 3px;
            padding: 3px;
            border: 1px solid var(--gs-border);
            border-radius: 999px;
            background: var(--gs-surface);
        }

        .gs-theme-toggle button {
            border: 0;
            border-radius: 999px;
            padding: 7px 10px;
            color: var(--gs-muted);
            background: transparent;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
        }

        body:not(.gs-light) [data-theme-choice="dark"],
        body.gs-light [data-theme-choice="light"] {
            background: var(--gs-accent);
            color: #ffffff;
            box-shadow: 0 10px 24px rgba(0, 107, 255, 0.34);
        }

        .gs-language select {
            min-height: 38px;
            border-radius: 999px;
            border: 1px solid var(--gs-border);
            background: var(--gs-surface);
            color: var(--gs-text);
            padding: 0 32px 0 12px;
            font-size: 12px;
            font-weight: 800;
        }

        .gs-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            min-height: 46px;
            border-radius: 10px;
            border: 1px solid transparent;
            padding: 0 18px;
            font-size: 14px;
            font-weight: 800;
            text-decoration: none;
            transition: transform 180ms ease, border-color 180ms ease, background 180ms ease, box-shadow 180ms ease;
            white-space: nowrap;
        }

        .gs-btn:hover {
            transform: translateY(-1px);
        }

        .gs-btn-primary {
            color: #ffffff;
            background: linear-gradient(135deg, var(--gs-accent), #1684ff);
            box-shadow: 0 18px 42px rgba(0, 107, 255, 0.32);
        }

        .gs-btn-secondary {
            color: var(--gs-text);
            border-color: var(--gs-border);
            background: var(--gs-surface);
        }

        .gs-section {
            padding: 96px 0;
        }

        .gs-hero {
            padding: 160px 0 58px;
            overflow: hidden;
        }

        .gs-hero-grid {
            display: grid;
            grid-template-columns: minmax(0, 0.88fr) minmax(460px, 1.12fr);
            align-items: center;
            gap: 54px;
        }

        .gs-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            width: fit-content;
            border: 1px solid rgba(0, 107, 255, 0.4);
            border-radius: 999px;
            padding: 7px 11px;
            color: var(--gs-accent-2);
            background: rgba(0, 107, 255, 0.09);
            font-size: 11px;
            font-weight: 900;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .gs-eyebrow::before {
            content: "";
            width: 7px;
            height: 7px;
            border-radius: 999px;
            background: var(--gs-accent);
            box-shadow: 0 0 22px var(--gs-accent);
        }

        .gs-h1,
        .gs-h2,
        .gs-h3 {
            margin: 0;
            color: var(--gs-text);
            font-family: "Plus Jakarta Sans", Inter, sans-serif;
            letter-spacing: 0;
            line-height: 1.1;
            text-wrap: balance;
        }

        .gs-h1 {
            margin-top: 24px;
            font-size: clamp(42px, 4.7vw, 68px);
            font-weight: 800;
            letter-spacing: -0.035em;
        }

        .gs-h1 .gs-gradient-text {
            display: block;
        }

        .gs-h2 {
            font-size: clamp(32px, 3.8vw, 56px);
            font-weight: 800;
            letter-spacing: -0.025em;
        }

        .gs-h3 {
            font-size: 22px;
            font-weight: 800;
            line-height: 1.25;
        }

        .gs-gradient-text {
            color: transparent;
            background: linear-gradient(110deg, #ffffff, #60a5fa 42%, #006bff);
            -webkit-background-clip: text;
            background-clip: text;
        }

        body.gs-light .gs-gradient-text {
            background: linear-gradient(110deg, #050816, #006bff 46%, #7447ff);
            -webkit-background-clip: text;
            background-clip: text;
        }

        .gs-lede {
            max-width: 60ch;
            margin: 24px 0 0;
            color: var(--gs-muted);
            font-size: clamp(16px, 1.35vw, 19px);
            line-height: 1.75;
        }

        .gs-lede-stack {
            display: grid;
            gap: 16px;
        }

        .gs-lede-stack p {
            margin: 0;
        }

        .gs-lede-stack strong {
            color: var(--gs-text);
            font-weight: 800;
        }

        .gs-hero-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 14px;
            margin-top: 32px;
        }

        .gs-trust {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-top: 28px;
            color: var(--gs-muted);
            font-size: 13px;
            font-weight: 700;
        }

        .gs-avatars {
            display: flex;
        }

        .gs-avatar {
            width: 34px;
            height: 34px;
            border-radius: 999px;
            border: 2px solid var(--gs-bg);
            margin-left: -8px;
            background: linear-gradient(135deg, #e0f2fe, #fef3c7);
            display: grid;
            place-items: center;
            color: #172033;
            font-size: 11px;
            font-weight: 900;
        }

        .gs-avatar:first-child {
            margin-left: 0;
        }

        .gs-device-wrap {
            position: relative;
            min-width: 0;
            width: 100%;
        }

        @media (min-width: 1061px) {
            .gs-hero .gs-device-wrap {
                padding-right: 24px;
            }
        }

        .gs-device-wrap::before {
            content: "";
            position: absolute;
            inset: -44px 0 auto auto;
            width: 78%;
            height: 58%;
            border-radius: 999px;
            background: rgba(0, 107, 255, 0.26);
            filter: blur(60px);
            z-index: -1;
        }

        .gs-laptop {
            position: relative;
            border: 1px solid var(--gs-border);
            border-radius: 26px;
            padding: 15px;
            background: linear-gradient(145deg, color-mix(in srgb, var(--gs-surface-strong) 88%, #006bff 12%), var(--gs-surface-strong));
            box-shadow: var(--gs-shadow);
            transform: perspective(1100px) rotateY(-7deg) rotateX(3deg);
        }

        .gs-laptop-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 4px 12px;
            color: var(--gs-muted);
            font-size: 12px;
            font-weight: 800;
        }

        .gs-dots {
            display: flex;
            gap: 6px;
        }

        .gs-dots span {
            width: 9px;
            height: 9px;
            border-radius: 999px;
            background: var(--gs-border);
        }

        .gs-dashboard {
            border: 1px solid var(--gs-border);
            border-radius: 18px;
            background: color-mix(in srgb, var(--gs-surface-strong) 94%, #006bff 6%);
            overflow: hidden;
        }

        .gs-dashboard-screenshot {
            margin: 0;
            background: #f8fafc;
            aspect-ratio: 1409 / 1117;
        }

        .gs-dashboard-screenshot img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .gs-dashboard .gs-dashboard-inner-fallback {
            display: none;
        }

        .gs-dashboard-inner {
            display: grid;
            grid-template-columns: 64px minmax(0, 1fr);
            min-height: 430px;
        }

        .gs-sidebar {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 16px;
            padding: 22px 0;
            border-right: 1px solid var(--gs-border);
        }

        .gs-rail-icon {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            display: grid;
            place-items: center;
            color: var(--gs-accent-2);
        }

        .gs-rail-icon.is-active {
            background: rgba(0, 107, 255, 0.16);
            color: var(--gs-accent);
        }

        .gs-dash-main {
            padding: 20px;
        }

        .gs-dash-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 18px;
            margin-bottom: 18px;
        }

        .gs-dash-title {
            margin: 0;
            color: var(--gs-text);
            font-size: 19px;
            font-weight: 900;
        }

        .gs-dash-subtitle {
            margin: 5px 0 0;
            color: var(--gs-faint);
            font-size: 12px;
            font-weight: 700;
        }

        .gs-metric-row {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
        }

        .gs-metric,
        .gs-panel,
        .gs-mini-card,
        .gs-proof-card {
            border: 1px solid var(--gs-border);
            border-radius: 14px;
            background: var(--gs-surface);
        }

        .gs-metric {
            padding: 13px;
        }

        .gs-label {
            margin: 0;
            color: var(--gs-faint);
            font-size: 11px;
            font-weight: 800;
        }

        .gs-value {
            margin: 7px 0 0;
            color: var(--gs-text);
            font-size: 22px;
            font-weight: 900;
            letter-spacing: -0.02em;
        }

        .gs-change {
            margin: 4px 0 0;
            color: var(--gs-accent-2);
            font-size: 11px;
            font-weight: 900;
        }

        .gs-dash-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.45fr) minmax(0, 0.9fr);
            gap: 14px;
            margin-top: 14px;
        }

        .gs-panel {
            padding: 16px;
        }

        .gs-chart {
            display: block;
            width: 100%;
            max-width: 100%;
            height: 148px;
            margin-top: 16px;
        }

        .gs-action-list {
            display: grid;
            gap: 10px;
            margin-top: 14px;
        }

        .gs-action {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            border: 1px solid var(--gs-border);
            border-radius: 12px;
            padding: 10px;
            color: var(--gs-muted);
            font-size: 12px;
            font-weight: 800;
            background: color-mix(in srgb, var(--gs-surface) 80%, transparent);
        }

        .gs-status {
            border-radius: 999px;
            padding: 4px 8px;
            color: #ffffff;
            background: var(--gs-accent);
            font-size: 10px;
            font-weight: 900;
        }

        .gs-phone {
            position: absolute;
            right: 0;
            bottom: -40px;
            width: 156px;
            border: 1px solid var(--gs-border);
            border-radius: 30px;
            padding: 10px;
            background: var(--gs-surface-strong);
            box-shadow: var(--gs-shadow);
        }

        .gs-phone-screen {
            min-height: 292px;
            border: 1px solid var(--gs-border);
            border-radius: 22px;
            padding: 16px 12px;
            background: var(--gs-bg);
        }

        .gs-phone-line {
            height: 7px;
            border-radius: 999px;
            background: var(--gs-border);
            margin-bottom: 12px;
        }

        .gs-outcomes {
            padding-top: 48px;
        }

        .gs-outcome-bar {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 24px;
        }

        .gs-outcome {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            padding: 32px 28px;
            border: 1px solid var(--gs-border);
            border-radius: 22px;
            background: linear-gradient(145deg, rgba(0, 107, 255, 0.045), transparent 60%), var(--gs-surface);
            box-shadow: 0 12px 36px rgba(0, 21, 56, 0.06);
        }

        .gs-outcome .gs-icon {
            width: 48px;
            height: 48px;
            margin-bottom: 26px;
            flex-shrink: 0;
            border-radius: 14px;
        }

        .gs-outcome .gs-h3 {
            font-size: 20px;
            font-weight: 700;
            line-height: 1.4;
            letter-spacing: 0;
            min-height: 2.8em;
            text-wrap: pretty;
        }

        .gs-outcome-copy {
            margin: 14px 0 0;
            max-width: 42ch;
            color: var(--gs-muted);
            font-size: 16px;
            font-weight: 400;
            line-height: 1.8;
            letter-spacing: 0.01em;
            text-wrap: pretty;
        }

        .gs-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            color: var(--gs-accent-2);
            background: rgba(0, 107, 255, 0.12);
            border: 1px solid rgba(0, 107, 255, 0.18);
        }

        .gs-section-head {
            display: grid;
            gap: 16px;
            max-width: 760px;
            margin: 0 auto 46px;
            text-align: center;
            justify-items: center;
        }

        .gs-section-head p,
        .gs-transform p,
        .gs-deep-copy p,
        .gs-final p {
            margin: 0;
            color: var(--gs-muted);
            font-size: 17px;
            line-height: 1.65;
        }

        .gs-preview-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
        }

        .gs-preview-card {
            position: relative;
            overflow: hidden;
            min-height: 286px;
            border: 1px solid var(--gs-border);
            border-radius: 18px;
            padding: 22px;
            background: var(--gs-surface);
            transition: transform 180ms ease, box-shadow 180ms ease, border-color 180ms ease;
        }

        .gs-preview-card:hover {
            transform: translateY(-4px);
            border-color: rgba(0, 107, 255, 0.36);
            box-shadow: 0 20px 52px rgba(0, 107, 255, 0.15);
        }

        .gs-card-top {
            display: flex;
            gap: 14px;
            align-items: flex-start;
        }

        .gs-card-copy p {
            margin: 7px 0 0;
            color: var(--gs-muted);
            font-size: 13px;
            line-height: 1.55;
        }

        .gs-platform-section {
            position: relative;
            overflow: hidden;
        }

        .gs-platform-section::before {
            content: "";
            position: absolute;
            inset: 24px auto auto 50%;
            width: min(960px, 90vw);
            height: 360px;
            transform: translateX(-50%);
            pointer-events: none;
            background: radial-gradient(circle, rgba(0, 107, 255, 0.18), transparent 68%);
            filter: blur(24px);
            opacity: 0.84;
        }

        .gs-platform-section .gs-container {
            position: relative;
        }

        .gs-platform-section .gs-section-head {
            max-width: 920px;
            margin-bottom: 54px;
        }

        .gs-platform-section .gs-h2 {
            max-width: 900px;
            font-size: clamp(32px, 3.8vw, 56px);
            line-height: 1.12;
            letter-spacing: -0.025em;
            text-wrap: balance;
        }

        .gs-platform-section .gs-section-head p {
            max-width: 690px;
            font-size: clamp(16px, 1.45vw, 19px);
            line-height: 1.7;
        }

        .gs-title-break {
            display: block;
        }

        .gs-platform-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 22px;
        }

        .gs-platform-card {
            position: relative;
            overflow: hidden;
            display: flex;
            min-height: 360px;
            flex-direction: column;
            border: 1px solid color-mix(in srgb, var(--gs-border) 78%, #60a5fa 22%);
            border-radius: 22px;
            padding: 28px;
            background:
                linear-gradient(145deg, rgba(15, 23, 42, 0.86), rgba(5, 12, 24, 0.9)),
                var(--gs-surface);
            box-shadow: 0 26px 80px rgba(0, 0, 0, 0.26);
            transition: transform 180ms ease, border-color 180ms ease, box-shadow 180ms ease;
        }

        .gs-platform-card::before {
            content: "";
            position: absolute;
            inset: 0;
            pointer-events: none;
            background: radial-gradient(circle at 18% 0%, rgba(0, 107, 255, 0.15), transparent 34%);
        }

        .gs-platform-card:hover {
            transform: translateY(-4px);
            border-color: rgba(96, 165, 250, 0.42);
            box-shadow: 0 32px 90px rgba(0, 107, 255, 0.18);
        }

        .gs-module-head,
        .gs-module-panel,
        .gs-module-footer,
        .gs-module-stats {
            position: relative;
        }

        .gs-module-head {
            display: grid;
            grid-template-columns: 52px minmax(0, 1fr) auto;
            gap: 18px;
            align-items: flex-start;
        }

        .gs-module-icon {
            width: 52px;
            height: 52px;
            border-radius: 13px;
            color: #3b82f6;
            background: rgba(0, 107, 255, 0.18);
        }

        .gs-module-copy {
            min-width: 0;
        }

        .gs-module-copy .gs-h3 {
            font-size: clamp(21px, 1.7vw, 26px);
            line-height: 1.25;
            letter-spacing: -0.01em;
        }

        .gs-module-copy p {
            max-width: 410px;
            margin: 12px 0 0;
            color: color-mix(in srgb, var(--gs-muted) 88%, #ffffff 12%);
            font-size: 15px;
            line-height: 1.55;
        }

        .gs-module-arrow {
            color: var(--gs-text);
            font-size: 32px;
            line-height: 1;
            opacity: 0.9;
        }

        .gs-module-panel {
            margin-top: 28px;
            border: 1px solid var(--gs-border);
            border-radius: 16px;
            padding: 20px;
            background: color-mix(in srgb, var(--gs-surface-strong) 84%, #0f172a 16%);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.03);
        }

        .gs-module-eyebrow {
            margin: 0;
            color: #b6c2d6;
            font-size: 13px;
            font-weight: 700;
            line-height: 1.3;
        }

        .gs-module-value {
            margin: 14px 0 0;
            color: var(--gs-text);
            font-size: clamp(28px, 2.4vw, 34px);
            font-weight: 800;
            letter-spacing: -0.02em;
        }

        .gs-module-success {
            margin: 8px 0 0;
            color: #4ade80;
            font-size: 14px;
            font-weight: 800;
        }

        .gs-revenue-panel {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
            align-items: end;
        }

        .gs-module-chart {
            width: 100%;
            min-height: 86px;
            align-self: end;
        }

        .gs-module-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 8px;
            margin-top: 10px;
        }

        .gs-module-stat {
            border: 1px solid var(--gs-border);
            border-radius: 11px;
            padding: 12px 11px;
            background: color-mix(in srgb, var(--gs-surface) 78%, transparent);
        }

        .gs-module-stat span {
            display: block;
            color: var(--gs-muted);
            font-size: 11px;
            font-weight: 700;
            line-height: 1.25;
        }

        .gs-module-stat strong {
            display: block;
            margin-top: 10px;
            color: var(--gs-text);
            font-size: 20px;
            font-weight: 800;
        }

        .gs-module-stat em {
            display: block;
            margin-top: 7px;
            color: #4ade80;
            font-size: 12px;
            font-style: normal;
            font-weight: 800;
        }

        .gs-module-list {
            display: grid;
            gap: 0;
        }

        .gs-module-row {
            display: grid;
            grid-template-columns: 36px minmax(0, 1fr) auto auto;
            gap: 14px;
            align-items: center;
            min-height: 58px;
            border-bottom: 1px solid var(--gs-border);
        }

        .gs-module-row:last-child {
            border-bottom: 0;
        }

        .gs-module-row > .gs-module-button:last-child,
        .gs-module-row > .gs-module-badge:last-child {
            grid-column: 4;
        }

        .gs-class-row {
            grid-template-columns: auto minmax(0, 1fr) auto auto;
        }

        .gs-module-row-icon {
            display: grid;
            width: 36px;
            height: 36px;
            place-items: center;
            border-radius: 10px;
            color: #65a9ff;
            background: rgba(96, 165, 250, 0.12);
        }

        .gs-module-row-icon svg {
            width: 18px;
            height: 18px;
        }

        .gs-module-row-title {
            color: var(--gs-text);
            font-size: 15px;
            font-weight: 700;
        }

        .gs-module-number {
            min-width: 42px;
            text-align: right;
            color: var(--gs-text);
            font-size: 22px;
            font-weight: 800;
        }

        .gs-module-button,
        .gs-module-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 34px;
            border-radius: 10px;
            padding: 0 14px;
            font-size: 13px;
            font-weight: 800;
        }

        .gs-module-button {
            border: 1px solid rgba(0, 107, 255, 0.34);
            color: #60a5fa;
            background: rgba(0, 107, 255, 0.12);
        }

        .gs-module-badge {
            color: #6ee7a7;
            background: rgba(34, 197, 94, 0.15);
        }

        .gs-module-footer {
            display: grid;
            grid-template-columns: 1fr 1px 1fr;
            gap: 22px;
            align-items: center;
            margin-top: auto;
            padding: 24px 8px 0;
            color: #60a5fa;
            font-size: 15px;
            font-weight: 700;
        }

        .gs-module-divider {
            width: 1px;
            height: 28px;
            background: var(--gs-border);
        }

        .gs-module-ok {
            color: #4ade80;
        }

        .gs-billing-panel {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 148px;
            gap: 22px;
            align-items: center;
        }

        .gs-gauge {
            display: grid;
            width: 128px;
            height: 128px;
            place-items: center;
            border-radius: 50%;
            background: conic-gradient(#2f6cff 0 92%, rgba(47, 108, 255, 0.18) 92% 100%);
        }

        .gs-gauge-inner {
            display: grid;
            width: 94px;
            height: 94px;
            align-content: center;
            place-items: center;
            border-radius: 50%;
            color: var(--gs-text);
            background: color-mix(in srgb, var(--gs-surface-strong) 92%, #0f172a 8%);
            text-align: center;
        }

        .gs-gauge-inner strong {
            font-size: 22px;
            font-weight: 900;
            line-height: 1;
        }

        .gs-gauge-inner span {
            margin-top: 4px;
            color: var(--gs-muted);
            font-size: 11px;
            font-weight: 700;
        }

        .gs-billing-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-top: auto;
            padding: 26px 10px 0;
        }

        .gs-billing-stats div {
            border-right: 1px solid var(--gs-border);
        }

        .gs-billing-stats div:last-child {
            border-right: 0;
        }

        .gs-billing-stats span,
        .gs-marketing-stats span {
            display: block;
            color: var(--gs-muted);
            font-size: 13px;
            font-weight: 700;
        }

        .gs-billing-stats strong,
        .gs-marketing-stats strong {
            display: block;
            margin-top: 10px;
            color: var(--gs-text);
            font-size: 20px;
            font-weight: 800;
        }

        .gs-billing-negative {
            color: #ef4444 !important;
        }

        .gs-class-panel-header {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            color: var(--gs-muted);
            font-size: 13px;
            font-weight: 700;
        }

        .gs-class-panel-header a {
            color: #3b82f6;
            text-decoration: none;
        }

        .gs-class-time {
            display: inline-flex;
            align-items: center;
            min-height: 30px;
            border-radius: 9px;
            padding: 0 10px;
            color: #dbeafe;
            background: rgba(96, 165, 250, 0.15);
            font-weight: 800;
        }

        .gs-class-count {
            color: var(--gs-text);
            text-align: right;
            font-weight: 800;
            line-height: 1.2;
        }

        .gs-class-count span {
            display: block;
            color: var(--gs-muted);
            font-size: 11px;
        }

        .gs-marketing-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-top: auto;
            padding: 24px 10px 0;
        }

        .gs-marketing-stats div {
            border-right: 1px solid var(--gs-border);
        }

        .gs-marketing-stats div:last-child {
            border-right: 0;
        }

        body.gs-light .gs-platform-section::before {
            background: radial-gradient(circle, rgba(0, 107, 255, 0.14), transparent 68%);
        }

        body.gs-light .gs-platform-card {
            background:
                linear-gradient(145deg, rgba(255, 255, 255, 0.92), rgba(241, 245, 249, 0.88)),
                var(--gs-surface);
            box-shadow: 0 26px 70px rgba(15, 23, 42, 0.1);
        }

        body.gs-light .gs-module-panel,
        body.gs-light .gs-gauge-inner {
            background: rgba(255, 255, 255, 0.76);
        }

        body.gs-light .gs-module-eyebrow {
            color: #64748b;
        }

        body.gs-light .gs-class-time {
            color: #1d4ed8;
            background: rgba(37, 99, 235, 0.1);
        }

        .gs-mini-ui {
            margin-top: 22px;
            border: 1px solid var(--gs-border);
            border-radius: 14px;
            padding: 14px;
            background: color-mix(in srgb, var(--gs-surface-strong) 88%, transparent);
        }

        .gs-pipeline {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }

        .gs-pipe-col {
            min-height: 104px;
            border: 1px solid var(--gs-border);
            border-radius: 12px;
            padding: 10px;
        }

        .gs-person {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 10px;
            color: var(--gs-muted);
            font-size: 11px;
            font-weight: 800;
        }

        .gs-person::before {
            content: "";
            width: 20px;
            height: 20px;
            border-radius: 999px;
            background: linear-gradient(135deg, #93c5fd, #fed7aa);
        }

        .gs-risk-row,
        .gs-staff-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 9px 0;
            border-bottom: 1px solid var(--gs-border);
            color: var(--gs-muted);
            font-size: 12px;
            font-weight: 800;
        }

        .gs-risk-row:last-child,
        .gs-staff-row:last-child {
            border-bottom: 0;
        }

        .gs-tag {
            border-radius: 999px;
            padding: 4px 8px;
            color: #ffffff;
            background: var(--gs-risk);
            font-size: 10px;
            font-weight: 900;
        }

        .gs-tag-medium {
            background: #f59e0b;
        }

        .gs-tag-sent {
            background: var(--gs-good);
        }

        .gs-integrations {
            padding: 22px 0 0;
        }

        .gs-integration-strip {
            display: grid;
            grid-template-columns: minmax(0, 1.4fr) repeat(6, minmax(0, 1fr));
            align-items: center;
            gap: 20px;
            border: 1px solid var(--gs-border);
            border-radius: 16px;
            padding: 20px 28px;
            background: var(--gs-surface);
        }

        .gs-integration-strip p {
            margin: 0;
            color: var(--gs-muted);
            font-size: 13px;
            font-weight: 800;
        }

        .gs-logo-word {
            position: relative;
            min-width: 0;
            isolation: isolate;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--gs-text);
            opacity: 0.86;
            transition: color 180ms ease, opacity 180ms ease, transform 180ms ease;
        }

        .gs-logo-word svg {
            display: block;
            width: auto;
            max-width: min(100%, 132px);
            height: 30px;
        }

        .gs-logo-word img {
            display: block;
            width: auto;
            max-width: min(100%, 140px);
            height: 30px;
            object-fit: contain;
            transition: filter 180ms ease;
        }

        .gs-logo-word::before {
            content: "";
            position: absolute;
            inset: -12px 0;
            z-index: -1;
            border-radius: 999px;
            background: radial-gradient(circle, rgba(0, 107, 255, 0.34), transparent 68%);
            filter: blur(10px);
            opacity: 0;
            transform: scale(0.82);
            transition: opacity 180ms ease, transform 180ms ease;
        }

        .gs-logo-word:hover {
            color: var(--gs-accent);
            opacity: 1;
            transform: translateY(-1px);
        }

        .gs-logo-word:hover img {
            filter: brightness(0) saturate(100%) invert(28%) sepia(96%) saturate(4214%) hue-rotate(208deg) brightness(103%) contrast(106%);
        }

        .gs-logo-word:hover::before {
            opacity: 1;
            transform: scale(1);
        }

        body:not(.gs-light) .gs-integration-strip {
            background: rgba(255, 255, 255, 0.94);
            border-color: rgba(255, 255, 255, 0.16);
        }

        body:not(.gs-light) .gs-integration-strip p {
            color: #334155;
        }

        .gs-transform {
            display: grid;
            grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
            gap: 48px;
            align-items: center;
        }

        .gs-touchpoints-section {
            position: relative;
            overflow: hidden;
        }

        .gs-touchpoints-section::before {
            content: "";
            position: absolute;
            inset: 8% auto auto 50%;
            width: min(980px, 86vw);
            height: 520px;
            transform: translateX(-50%);
            pointer-events: none;
            background: radial-gradient(circle, rgba(0, 107, 255, 0.18), transparent 70%);
            filter: blur(36px);
            opacity: 0.72;
        }

        .gs-touchpoints {
            position: relative;
            align-items: start;
        }

        .gs-photo-card {
            position: relative;
            min-height: 540px;
            border: 1px solid var(--gs-border);
            border-radius: 28px;
            overflow: hidden;
            background: var(--gs-surface);
            box-shadow: var(--gs-shadow);
        }

        .gs-touchpoints-photo {
            min-height: 590px;
            border-radius: 28px;
        }

        .gs-photo-card img {
            width: 100%;
            height: 100%;
            min-height: 540px;
            object-fit: cover;
            filter: saturate(0.92) contrast(1.05);
        }

        .gs-touchpoints-photo img {
            min-height: 590px;
            object-position: 58% center;
        }

        .gs-photo-card::after {
            content: "";
            position: absolute;
            inset: 0;
            background: linear-gradient(0deg, rgba(3, 7, 18, 0.68), transparent 52%);
        }

        .gs-photo-stat {
            position: absolute;
            left: 22px;
            bottom: 22px;
            z-index: 2;
            width: min(220px, calc(100% - 44px));
            border: 1px solid rgba(255, 255, 255, 0.22);
            border-radius: 16px;
            padding: 16px;
            color: #ffffff;
            background: rgba(3, 7, 18, 0.72);
            backdrop-filter: blur(18px);
        }

        .gs-touchpoints-photo .gs-photo-stat {
            left: 38px;
            bottom: 38px;
            width: min(260px, calc(100% - 76px));
            border-radius: 18px;
            padding: 22px 24px;
            background: rgba(5, 14, 30, 0.84);
        }

        .gs-photo-stat-head {
            display: grid;
            grid-template-columns: 44px minmax(0, 1fr);
            gap: 14px;
            align-items: center;
        }

        .gs-photo-stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 999px;
            display: grid;
            place-items: center;
            color: #65a9ff;
            background: rgba(0, 107, 255, 0.18);
            border: 1px solid rgba(96, 165, 250, 0.22);
        }

        .gs-photo-stat-icon svg {
            width: 22px;
            height: 22px;
        }

        .gs-touchpoints-copy {
            padding-top: 2px;
        }

        .gs-touchpoints-copy .gs-eyebrow {
            margin-bottom: 30px;
        }

        .gs-touchpoints-copy .gs-h2 {
            max-width: 700px;
            font-size: clamp(32px, 3.8vw, 56px);
            line-height: 1.12;
            letter-spacing: -0.01em;
            text-wrap: balance;
        }

        .gs-touchpoints-copy > p {
            max-width: 760px;
            margin-top: 26px;
            font-size: clamp(17px, 1.4vw, 20px);
            line-height: 1.65;
        }

        .gs-touchpoint-list {
            display: grid;
            gap: 24px;
            margin-top: 34px;
        }

        .gs-touchpoint-item {
            display: grid;
            grid-template-columns: 54px minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }

        .gs-touchpoint-icon {
            width: 54px;
            height: 54px;
            border-radius: 999px;
            display: grid;
            place-items: center;
            color: #3b82f6;
            background: rgba(0, 107, 255, 0.18);
            border: 1px solid rgba(96, 165, 250, 0.18);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
        }

        .gs-touchpoint-icon svg {
            width: 24px;
            height: 24px;
        }

        .gs-touchpoint-item h3 {
            margin: 0;
            color: var(--gs-text);
            font-size: 21px;
            font-weight: 900;
            letter-spacing: -0.01em;
        }

        .gs-touchpoint-item p {
            margin: 7px 0 0;
            color: var(--gs-muted);
            font-size: 16px;
            line-height: 1.55;
        }

        .gs-touchpoint-strip {
            grid-column: 1 / -1;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0;
            margin-top: 56px;
            border-top: 1px solid var(--gs-border);
            padding-top: 30px;
        }

        .gs-touchpoint-strip-item {
            display: grid;
            grid-template-columns: 44px minmax(0, 1fr);
            gap: 16px;
            padding: 0 34px;
            border-right: 1px solid var(--gs-border);
        }

        .gs-touchpoint-strip-item:first-child {
            padding-left: 0;
        }

        .gs-touchpoint-strip-item:last-child {
            padding-right: 0;
            border-right: 0;
        }

        .gs-touchpoint-strip-item .gs-touchpoint-icon {
            width: 38px;
            height: 38px;
            background: transparent;
        }

        .gs-touchpoint-strip-item h3 {
            margin: 0;
            color: var(--gs-text);
            font-size: 15px;
            font-weight: 900;
        }

        .gs-touchpoint-strip-item p {
            margin: 6px 0 0;
            color: var(--gs-muted);
            font-size: 14px;
            line-height: 1.5;
        }

        body.gs-light .gs-touchpoints-section::before {
            background: radial-gradient(circle, rgba(0, 107, 255, 0.13), transparent 70%);
        }

        body.gs-light .gs-touchpoints-photo .gs-photo-stat {
            color: #ffffff;
            background: rgba(5, 14, 30, 0.82);
        }

        body.gs-light .gs-touchpoint-icon {
            color: #1d4ed8;
            background: rgba(37, 99, 235, 0.1);
            border-color: rgba(37, 99, 235, 0.18);
        }

        body.gs-light .gs-touchpoint-strip-item .gs-touchpoint-icon {
            background: transparent;
        }

        body.gs-light .gs-resource-card {
            background:
                linear-gradient(145deg, rgba(255, 255, 255, 0.92), rgba(241, 245, 249, 0.88)),
                var(--gs-surface);
        }

        body.gs-light .gs-resource-card:hover {
            box-shadow: 0 8px 28px rgba(0, 107, 255, 0.1);
        }

        body.gs-light .gs-resource-icon {
            color: #1d4ed8;
            background: rgba(37, 99, 235, 0.1);
        }

        .gs-benefits {
            display: grid;
            gap: 12px;
            margin-top: 30px;
        }

        .gs-benefit {
            display: grid;
            grid-template-columns: 24px 1fr;
            gap: 12px;
            color: var(--gs-muted);
            font-size: 15px;
            font-weight: 700;
        }

        .gs-check {
            width: 22px;
            height: 22px;
            border-radius: 999px;
            display: grid;
            place-items: center;
            color: #ffffff;
            background: var(--gs-accent);
            font-size: 13px;
            font-weight: 900;
        }

        .gs-deep {
            display: grid;
            grid-template-columns: minmax(0, 1.08fr) minmax(0, 0.92fr);
            gap: 40px;
            align-items: center;
        }

        .gs-deep-copy {
            display: grid;
            gap: 18px;
        }

        .gs-deep-panel {
            border: 1px solid var(--gs-border);
            border-radius: 18px;
            padding: 22px;
            background: var(--gs-surface);
        }

        .gs-deep-panel p {
            margin-top: 8px;
            font-size: 14px;
        }

        .gs-proof-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
        }

        .gs-proof-card {
            padding: 32px 28px;
            text-align: center;
        }

        .gs-proof-icon {
            display: inline-grid;
            place-items: center;
            width: 56px;
            height: 56px;
            border-radius: 14px;
            color: #3b82f6;
            background: rgba(0, 107, 255, 0.14);
            margin-bottom: 20px;
        }

        .gs-proof-icon svg {
            width: 26px;
            height: 26px;
        }

        .gs-proof-card .gs-h3 {
            margin: 0 0 10px;
            font-size: 19px;
            font-weight: 800;
            letter-spacing: -0.01em;
        }

        .gs-proof-card p {
            margin: 0;
            color: var(--gs-muted);
            font-size: 15px;
            line-height: 1.6;
        }

        body.gs-light .gs-proof-card {
            background:
                linear-gradient(145deg, rgba(255, 255, 255, 0.92), rgba(241, 245, 249, 0.88)),
                var(--gs-surface);
        }

        body.gs-light .gs-proof-icon {
            color: #1d4ed8;
            background: rgba(37, 99, 235, 0.1);
        }

        .gs-final {
            text-align: center;
        }

        .gs-final-card {
            position: relative;
            overflow: hidden;
            border: 1px solid rgba(0, 107, 255, 0.24);
            border-radius: 30px;
            padding: 72px 32px;
            background:
                radial-gradient(circle at 50% 0%, rgba(0, 107, 255, 0.24), transparent 34rem),
                var(--gs-surface);
            box-shadow: var(--gs-shadow);
        }

        .gs-final-card p {
            max-width: 680px;
            margin: 22px auto 0;
        }

        .gs-final-card .gs-btn {
            margin-top: 32px;
        }

        .gs-resources {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
        }

        .gs-resource-card {
            display: grid;
            grid-template-columns: 48px minmax(0, 1fr) auto;
            gap: 18px;
            align-items: start;
            border: 1px solid var(--gs-border);
            border-radius: 16px;
            padding: 28px 24px;
            background: var(--gs-surface);
            text-decoration: none;
            color: var(--gs-text);
            transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
        }

        .gs-resource-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 28px rgba(0, 107, 255, 0.12);
            border-color: rgba(0, 107, 255, 0.32);
        }

        .gs-resource-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            color: #3b82f6;
            background: rgba(0, 107, 255, 0.14);
            flex-shrink: 0;
        }

        .gs-resource-icon svg {
            width: 22px;
            height: 22px;
        }

        .gs-resource-body {
            min-width: 0;
        }

        .gs-resource-body .gs-h3 {
            margin: 0;
            font-size: 17px;
            font-weight: 700;
            letter-spacing: -0.01em;
        }

        .gs-resource-body p {
            margin: 6px 0 0;
            color: var(--gs-muted);
            font-size: 14px;
            line-height: 1.55;
        }

        .gs-resource-arrow {
            font-size: 20px;
            color: var(--gs-muted);
            opacity: 0.5;
            transition: opacity 0.18s ease, transform 0.18s ease, color 0.18s ease;
            margin-top: 2px;
        }

        .gs-resource-card:hover .gs-resource-arrow {
            opacity: 1;
            transform: translateX(3px);
            color: #006bff;
        }

        .gs-home-pricing {
            padding-top: 24px;
        }

        .gs-inline-link {
            color: var(--gs-accent-2);
            text-decoration: underline;
            text-underline-offset: 4px;
        }

        body.gs-light .gs-inline-link {
            color: #005fdd;
        }

        .gs-home-pricing-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
        }

        .gs-home-pricing-card,
        .gs-home-pricing-empty {
            border: 1px solid var(--gs-border);
            border-radius: 22px;
            background: var(--gs-surface);
            box-shadow: var(--gs-shadow);
        }

        .gs-home-pricing-card {
            display: flex;
            min-height: 100%;
            flex-direction: column;
            gap: 22px;
            padding: 26px;
        }

        .gs-home-pricing-card p {
            margin: 10px 0 0;
            color: var(--gs-muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .gs-home-price {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            gap: 4px;
            color: var(--gs-text);
            font-size: clamp(38px, 4vw, 54px);
            font-weight: 900;
            line-height: 1;
        }

        .gs-home-price span {
            font-size: 0.46em;
        }

        .gs-home-price small {
            color: var(--gs-muted);
            font-size: 14px;
            font-weight: 800;
        }

        .gs-home-pricing-card .gs-btn {
            width: 100%;
            white-space: normal;
            text-align: center;
            padding-block: 12px;
        }

        .gs-home-feature-breakdown {
            margin-top: auto;
            display: grid;
            gap: 10px;
        }

        .gs-home-feature-breakdown h4 {
            margin: 0 0 4px;
            color: var(--gs-text);
            font-size: 13px;
            font-weight: 900;
            letter-spacing: 0;
        }

        .gs-home-feature-breakdown div {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr);
            align-items: start;
            gap: 12px;
            border-top: 1px solid var(--gs-border);
            padding-top: 10px;
            color: var(--gs-muted);
            font-size: 13px;
            font-weight: 700;
        }

        .gs-home-feature-breakdown strong {
            color: var(--gs-text);
            font-weight: 900;
            text-align: right;
        }

        .gs-home-pricing-empty {
            display: grid;
            justify-items: center;
            gap: 18px;
            padding: 42px;
            text-align: center;
        }

        .gs-home-pricing-empty p {
            max-width: 620px;
            margin: 0;
            color: var(--gs-muted);
            line-height: 1.65;
        }

        .gs-footer {
            border-top: 1px solid var(--gs-border);
            padding: 32px 0;
            color: var(--gs-muted);
            font-size: 13px;
        }

        .gs-footer-inner {
            display: flex;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
        }

        [data-animate] {
            animation: gs-rise 700ms ease both;
        }

        [data-animate="2"] {
            animation-delay: 110ms;
        }

        [data-animate="3"] {
            animation-delay: 220ms;
        }

        @keyframes gs-rise {
            from {
                opacity: 0;
                transform: translateY(18px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 1ms !important;
                scroll-behavior: auto !important;
                transition-duration: 1ms !important;
            }
        }

        @media (max-width: 1380px) {
            .gs-platform-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 1279px) {
            .gs-outcome-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .gs-outcome .gs-h3 { min-height: 0; }
        }

        @media (max-width: 1060px) {
            .gs-links {
                display: none;
            }

            .gs-hero-grid,
            .gs-transform,
            .gs-deep {
                grid-template-columns: 1fr;
            }

            .gs-device-wrap {
                max-width: 760px;
                margin: 0 auto;
            }

            .gs-laptop {
                transform: none;
            }

            .gs-outcome-bar,
            .gs-proof-grid,
            .gs-resources,
            .gs-home-pricing-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .gs-touchpoints {
                gap: 40px;
            }

            .gs-touchpoints-copy {
                padding-top: 0;
            }

            .gs-touchpoint-strip {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 24px;
            }

            .gs-touchpoint-strip-item {
                padding: 0;
                border-right: 0;
            }
        }

        @media (max-width: 840px) {
            .gs-container {
                width: min(100% - 28px, 1400px);
            }

            .gs-actions {
                gap: 10px;
            }

            .gs-theme-toggle,
            .gs-language {
                display: none;
            }

            .gs-logo {
                width: 128px;
            }

            .gs-hero {
                padding-top: 126px;
            }

            .gs-laptop {
                transform: none;
            }

            .gs-dashboard-inner {
                grid-template-columns: 1fr;
            }

            .gs-sidebar {
                display: none;
            }

            .gs-metric-row,
            .gs-preview-grid {
                grid-template-columns: 1fr;
            }

            .gs-integration-strip {
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 24px;
                padding: 24px;
            }

            .gs-integration-strip > p {
                grid-column: 1 / -1;
                text-align: center;
            }

            .gs-platform-card {
                min-height: auto;
            }

            .gs-dash-grid {
                grid-template-columns: 1fr;
            }

            .gs-phone {
                display: none;
            }

            .gs-section {
                padding: 68px 0;
            }

            .gs-photo-card,
            .gs-photo-card img {
                min-height: 390px;
            }

            .gs-touchpoints-photo,
            .gs-touchpoints-photo img {
                min-height: 440px;
            }

            .gs-touchpoints-photo .gs-photo-stat {
                left: 22px;
                bottom: 22px;
                width: min(250px, calc(100% - 44px));
            }
        }

        @media (max-width: 940px) {
            .gs-platform-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        @media (max-width: 600px) {
            .gs-outcomes { padding-top: 32px; }
            .gs-outcome-bar { gap: 18px; }
            .gs-outcome { padding: 28px 24px; }
            .gs-outcome .gs-icon { margin-bottom: 22px; }

            .gs-outcome-bar,
            .gs-proof-grid,
            .gs-resources,
            .gs-home-pricing-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        @media (max-width: 520px) {
            .gs-container {
                width: min(100% - 24px, 1400px);
            }

            .gs-hero {
                padding-top: 112px;
                padding-bottom: 42px;
            }

            .gs-h1 {
                font-size: clamp(42px, 14vw, 54px);
                line-height: 1.02;
            }

            .gs-h2 {
                font-size: clamp(32px, 10vw, 42px);
                line-height: 1.06;
            }

            .gs-lede {
                font-size: 16px;
                line-height: 1.6;
            }

            .gs-hero-grid,
            .gs-device-wrap,
            .gs-laptop,
            .gs-dashboard,
            .gs-dash-main {
                min-width: 0;
            }

            .gs-hero-grid {
                gap: 28px;
            }

            .gs-hero-grid > * {
                min-width: 0;
            }

            .gs-device-wrap {
                width: 100%;
                max-width: 100%;
            }

            .gs-device-wrap::before {
                inset: -20px 0 auto auto;
                width: 70%;
                height: 44%;
                filter: blur(42px);
            }

            .gs-laptop {
                width: 100%;
                max-width: 100%;
                border-radius: 18px;
                padding: 10px;
            }

            .gs-laptop-bar {
                padding-bottom: 8px;
                font-size: 10px;
            }

            .gs-dashboard {
                border-radius: 14px;
            }

            .gs-dashboard-inner {
                min-height: 0;
            }

            .gs-dash-main {
                padding: 14px;
            }

            .gs-metric-row {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
            }

            .gs-metric {
                padding: 10px;
            }

            .gs-dash-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .gs-platform-section .gs-section-head {
                margin-bottom: 34px;
            }

            .gs-platform-card {
                padding: 20px;
            }

            .gs-resource-card {
                grid-template-columns: 42px minmax(0, 1fr) auto;
                gap: 14px;
                padding: 20px 18px;
            }

            .gs-resource-icon {
                width: 42px;
                height: 42px;
                border-radius: 10px;
            }

            .gs-resource-icon svg {
                width: 20px;
                height: 20px;
            }

            .gs-resource-body .gs-h3 {
                font-size: 15px;
            }

            .gs-resource-body p {
                font-size: 13px;
            }

            .gs-module-head {
                grid-template-columns: 44px minmax(0, 1fr);
                gap: 14px;
            }

            .gs-module-icon {
                width: 44px;
                height: 44px;
            }

            .gs-module-arrow {
                display: none;
            }

            .gs-revenue-panel,
            .gs-billing-panel,
            .gs-billing-stats,
            .gs-marketing-stats {
                grid-template-columns: 1fr;
            }

            .gs-module-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .gs-billing-stats div,
            .gs-marketing-stats div {
                border-right: 0;
                border-bottom: 1px solid var(--gs-border);
                padding-bottom: 12px;
            }

            .gs-billing-stats div:last-child,
            .gs-marketing-stats div:last-child {
                border-bottom: 0;
                padding-bottom: 0;
            }

            .gs-module-row {
                grid-template-columns: 32px minmax(0, 1fr) auto;
                column-gap: 10px;
                row-gap: 8px;
                padding-block: 12px;
            }

            .gs-class-row {
                grid-template-columns: auto minmax(0, 1fr) auto;
            }

            .gs-class-time {
                padding-inline: 6px;
                font-size: 12px;
            }

            .gs-module-row .gs-module-button,
            .gs-module-row .gs-module-badge {
                grid-column: 2 / -1;
                justify-self: start;
            }

            .gs-module-row > .gs-module-button:last-child,
            .gs-module-row > .gs-module-badge:last-child {
                grid-column: 2 / -1;
            }

            .gs-module-row > .gs-module-eyebrow {
                display: none;
            }

            .gs-panel {
                padding: 12px;
            }

            .gs-chart {
                height: 96px;
            }

            .gs-value {
                font-size: 18px;
            }

            .gs-hero-actions {
                flex-direction: column;
                align-items: stretch;
                gap: 12px;
            }

            .gs-hero-actions .gs-btn {
                width: 100%;
                min-height: 50px;
                white-space: normal;
                text-align: center;
            }

            .gs-trust {
                align-items: flex-start;
                gap: 12px;
            }

            .gs-avatars {
                flex-shrink: 0;
            }

            .gs-photo-card,
            .gs-photo-card img {
                min-height: 320px;
            }

            .gs-touchpoints-photo,
            .gs-touchpoints-photo img {
                min-height: 360px;
            }

            .gs-touchpoints-photo .gs-photo-stat {
                padding: 18px;
            }

            .gs-touchpoints-copy .gs-eyebrow {
                margin-bottom: 20px;
            }

            .gs-touchpoints-copy .gs-h2 {
                font-size: clamp(34px, 11vw, 46px);
            }

            .gs-touchpoints-copy > p {
                margin-top: 20px;
                font-size: 16px;
            }

            .gs-touchpoint-list {
                gap: 18px;
                margin-top: 26px;
            }

            .gs-touchpoint-item {
                grid-template-columns: 44px minmax(0, 1fr);
                gap: 14px;
            }

            .gs-touchpoint-icon {
                width: 44px;
                height: 44px;
            }

            .gs-touchpoint-icon svg {
                width: 20px;
                height: 20px;
            }

            .gs-touchpoint-item h3 {
                font-size: 18px;
            }

            .gs-touchpoint-item p {
                font-size: 15px;
            }

            .gs-touchpoint-strip {
                grid-template-columns: 1fr;
                gap: 0;
                margin-top: 36px;
                padding-top: 18px;
            }

            .gs-touchpoint-strip-item {
                grid-template-columns: 38px minmax(0, 1fr);
                padding: 18px 0;
                border-bottom: 1px solid var(--gs-border);
            }

            .gs-touchpoint-strip-item:last-child {
                border-bottom: 0;
            }

            .gs-home-pricing-card,
            .gs-home-pricing-empty {
                padding: 20px;
            }

            .gs-home-feature-breakdown div {
                gap: 12px;
            }

            .gs-integration-strip {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .gs-final-card {
                padding: 28px 20px;
            }
        }
    </style>
