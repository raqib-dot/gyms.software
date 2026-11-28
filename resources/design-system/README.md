# Gyms Software Design System

A design system distilled from the production [gyms.software](https://gyms.software) codebase — the **all-in-one (AIO) gym platform**, built on Laravel 12 + Tailwind 4 + React 19. This kit captures the brand's two distinct surfaces (a dark/blue marketing world and a clean white owner app) and the tokens, components, and screen patterns that hold them together.

**Source repository** — [github.com/gymdotsoftware/gym-software](https://github.com/gymdotsoftware/gym-software) (private). Designers/developers with access can explore the original Blade templates, `resources/css/app.css`, and the `Gym Website Templates/` folder for additional vertical-specific copy direction.

---

## What the company makes

Gyms Software (gyms.software) is the **all-in-one (AIO) gym platform** — every system an independent gym, studio, or multi-location operator needs to run the business, in one product. Member CRM, kiosk check-in, class booking, EPOS, direct-debit billing, owner reporting, and member communications all live in the same shell. The pitch isn't "another tool to bolt on" — it's the single operating system that replaces the stack.

The platform spans four operator-facing products and one self-service customer surface, all in a single Laravel monolith:

| Product | Audience | What it is |
|---|---|---|
| **Marketing site** | Prospects (gym owners) | Public pages: home, solutions, features, pricing, customers, resources. Dark/blue themed with a light toggle. |
| **Owner Dashboard** | Gym owners + staff | The signed-in SaaS app. Members, memberships, classes, payments, reports, settings. Clean white Tailwind UI with stroke icons. |
| **Admin Console** | Software admins (gyms.software staff) | Cluster-aware ops surface: gym tenants, packages, billing, infrastructure, error reports, mail history. Same shell as Owner Dashboard. |
| **Check-In Kiosk** | Members at the gym | Touch-friendly device UI on a wall-mounted tablet — PIN, QR, and fingerprint sign-in; guest registration; post-checkout feedback. Large hit targets, dark or themed backgrounds. |
| **POS Terminal** | Front-desk staff | Embedded inside the kiosk shell — product grid, cart, payment, receipt printing. |

There are also member-facing pieces (member portal, mobile push) but the design weight in the codebase sits with the four surfaces above. The main brand mark is a black wordmark — "gyms.software" with a stylised lowercase "g". Blue and white versions support the existing themed surfaces.

---

## Index — what's in this folder

```
README.md                    ← you are here
DESIGN.md                    ← canonical design language (principles, voice, do's/don'ts)
SKILL.md                     ← Agent SKILL definition (cross-compatible with Claude Code)
colors_and_type.css          ← all color + typography + spacing tokens
preview/                     ← cards rendered in the Design System tab
assets/
  logo/                      ← gymsoftware-logo.png, favicon-180, favicon-512
  screenshots/               ← real product screenshots (dashboard, kiosk, POS, reports)
  imagery/                   ← brand-approved stock (trainers, gym interiors, classes)
ui_kits/
  marketing/                 ← dark/blue public-site components (hero, eyebrow, modules, nav)
    index.html
    Hero.jsx, OutcomesBar.jsx, PlatformCards.jsx, IntegrationStrip.jsx, …
  dashboard/                 ← clean white in-app components (sidebar, header, metrics, tables)
    index.html
    Sidebar.jsx, Topbar.jsx, MetricCards.jsx, MemberTable.jsx, …
  kiosk/                     ← touch-first member-facing components
    index.html
    KioskHeader.jsx, SignInGrid.jsx, PinPad.jsx, FeedbackPrompt.jsx, …
```

There is **no `slides/` folder** — the source repo ships no slide template, so none is provided.

---

## Content fundamentals

The marketing copy across the codebase is in a clear, owner-to-owner voice. Headlines and lede paragraphs are extracted directly from `welcome.blade.php` and the `marketing/*.blade.php` views.

### Voice — "operator, not vendor"
The brand talks like another gym owner who happens to also build software. Lines like *"Built for serious gym operators"*, *"Made for fitness business operators who care about retention, revenue, and the front desk experience"*, *"Stop bolting on tools. Start running the business."* No marketing fluff — every headline points at a concrete operator outcome.

- **Second-person, addressed to "you"**: copy speaks to the gym owner directly. "Your members," "your staff," "your revenue." Rarely "we" except for support promises.
- **Imperative verbs in CTAs**: *Start 14-day trial · See it live · Talk to sales · Open the dashboard*. Action-led, never *"Learn more"*.
- **Outcome-first headlines**: *"Run the entire gym from one screen"*, *"Recover failed payments automatically"*, *"Members check in in three seconds"*. The product is implied; the benefit leads.

### Tone
Confident, technical-but-plain, no hype. The product is described in concrete operational terms (GoCardless direct debit, fingerprint sign-in, waitlist management) rather than aspirational adjectives. When the brand does get warm, it's about people — trainers, members, owners — never the software.

### Casing
- **Sentence case** for all UI labels, buttons, and section headlines: *"Member sign-in"*, *"Class schedule"*, *"Add new member"*. Never Title Case for UI.
- **Title case for product names**: *Gyms Software, Member Portal, POS Terminal, Reach (the marketing module)*.
- **ALL-CAPS** only for tiny eyebrow labels above section heads (`.gs-eyebrow` — 11px, +0.08em tracking) and sidebar section dividers (`MAIN`, `MEMBERS`, `BILLING`).
- **lowercase domain**: the brand is always written `gyms.software` (lowercase) in body copy, never "Gyms Software" or "GymSoftware".

### Emoji
None. The codebase contains zero emoji in marketing copy, UI labels, or in-product surfaces. All visual cues are stroke icons (24×24 Heroicons-style outline) or filled svg badges.

### Specific copy examples (lifted from the source)

| Where | Copy |
|---|---|
| Hero eyebrow | `THE ALL-IN-ONE GYM PLATFORM` |
| Hero H1 | *"Run the entire gym from one screen."* |
| Hero lede | *"Fingerprint check-in, direct debit billing, self-service kiosk registration, class scheduling, and live owner reporting — one platform, built for serious gym operators."* |
| Primary CTA | `Start 14-day trial` (with `Start Trial` shortened on mobile) |
| Secondary CTA | `See it live` |
| Pricing eyebrow | `PRICING` → headline: *"One platform. Pay for what you run."* |
| Trust strip | *"Trusted by 800+ gyms across the UK, EU, and US"* |
| Empty state (dashboard) | *"No members yet. Add your first to see check-ins, plans, and revenue start to fill in here."* |

### Vibe — three words
**Confident, operational, blue-glow.** Like a Linear-tier ops tool dressed for the fitness industry. Premium without being precious.

---

## Visual foundations

### Two surfaces, one brand

| | Marketing | App (Dashboard / Admin) | Kiosk |
|---|---|---|---|
| **Default background** | `#030712` near-black with blue radial auras | `#ffffff` pure white | `#ffffff` or themed accent |
| **Primary text** | `#f8fafc` (light on dark) | `#111827` neutral-900 | Large, high-contrast |
| **Accent** | `#006bff` blue (gradient `#006bff → #1684ff`) | Same blue — used sparingly for nav-active + primary buttons | Same blue |
| **Type** | Plus Jakarta Sans 800 + 700 | Plus Jakarta Sans 600/700 + Inter | Plus Jakarta Sans 700+ at huge sizes |
| **Cards** | Glassy, blue-tinged, `border-radius` 18–22px, multi-layer shadow | Clean white, `border 1px #e5e7eb`, subtle `rgba(19,19,22,0.7) 0px 1px 5px -4px, rgba(34,42,53,0.08) 0px 0px 0px 1px, rgba(34,42,53,0.05) 0px 4px 8px` ring shadow | Big tiles, 16–24px radius |
| **Atmosphere** | Heavy — radial gradients, blur halos, glassmorphism | None — flat, density-driven | Calm, photo-led |

### Colors
The brand color is **a single blue**, used differently per surface. There is no secondary brand color — the system is monochrome-blue and lets semantic green/red/amber do the rest.

- **Primary blue** `#006bff` — buttons, links, active states, ring glow
- **Blue 2** `#65a9ff` — hover text, eyebrow text on dark, accent fills
- **Blue 3** `#1684ff` — primary-button gradient end-stop
- **Blue 4** `#60a5fa` — secondary icon accents (lighter for layering)
- **Dark surface** `#030712 → #07111f → #0b1220` — three stops, mixed via `color-mix()`
- **Light surface** `#f8fafc → #eef5ff → #ffffff` — same idea, inverted
- **Neutral text scale** (dark): `#f8fafc → #a7b0c0 → #64748b` (primary/muted/faint)
- **Neutral text scale** (light): `#050816 → #475569 → #64748b`
- **Semantic** `--gs-good #22c55e` · `--gs-warn #f59e0b` · `--gs-risk #fb7185` (rose) · `--gs-risk-2 #ef4444` (red, negative numbers)

See `colors_and_type.css` for the full token block, including `--gs-shadow-blue`, `--gs-bg-aura`, and the app-surface `--app-*` mirror.

### Type
**Plus Jakarta Sans** is the brand display + UI face — loaded from Bunny Fonts at weights 400/500/600/700/800. Inter is listed in the stack but only appears as a fallback. Headings sit on weight 800 with `line-height: 0.98` and `letter-spacing: 0` (no negative tracking — the font is already compact).

Hero H1 is `clamp(46px, 6vw, 88px)` weight 800. Section H2 is `clamp(34px, 4vw, 58px)`. Body sits at 17–21px (`.gs-lede` at the top of sections) and 15–16px for inline copy. **All body in `var(--gs-muted)`, never the primary text color** — that's reserved for headlines and key numbers.

> **Font caveat:** the source repo references `Roboto Mono` for code. We substituted **JetBrains Mono** (closest open-source match, same neutral monoline feel) — see "Caveats" below.

### Backgrounds
Marketing pages live on top of a **layered radial aura**. The body has a `::before` pseudo-element painting two soft blue radials (78% 9% and 16% 17%) over a vertical gradient between `--gs-bg` and `--gs-bg-soft`. This is the brand's signature atmosphere — it's never a solid color. Light mode does the same with a softer blue-purple wash and a diagonal line texture.

Heroes get an *additional* localised glow: `radial-gradient(78%, rgba(0,107,255,0.22), transparent)` behind the H1. Imagery is rarely full-bleed — it sits inside cards with `border-radius: 28px` and a `0deg → rgba(3,7,18,0.68)` bottom-gradient protection layer so floating stat chips stay legible.

In-app pages have **no atmospheric layer** — they're flat white with thin `#e5e7eb` borders. The contrast between marketing-glow and app-clean is the brand's most distinctive visual move.

### Animation
Restrained and functional. Core easings:

- Hover lift: `transform: translateY(-1px)` over `180ms ease`
- Theme toggle: `background-color 240ms ease, color 240ms ease`
- Hover card: combined `transform / border-color / box-shadow` at 180ms
- Sidebar transform: `300ms ease-in-out`
- No bounce, no spring, no scroll-jacking, no Lottie. Alpine.js (`x-data="{ scrolled: false }"`) drives the few state changes that exist (sticky nav scroll detection, mobile menu).

### Hover states
- **Buttons**: lift `-1px`, no color change for `.gs-btn-primary` (the glow already says enough); `.gs-btn-secondary` brightens its border.
- **Cards**: lift `-4px`, border shifts from `var(--gs-border)` to `rgba(0,107,255,0.36)`, and a `0 20px 52px rgba(0,107,255,0.15)` blue-soft shadow appears.
- **Links** (in-text): color → `var(--gs-accent-2)`, opacity → 1.
- **Logo strip items**: hover applies a saturated blue `filter` to the logo + reveals a radial blue halo behind it (`::before` pseudo).
- **Sidebar nav** (app): `bg-app-bg-muted` (`#f1f5f9`) on hover; active gets `bg-blue-50` + `text-blue-700` + a `border-l-2 border-blue-600` accent.

### Press / active states
- Buttons: no shrink. The shadow stays put — the brand reads as solid, not bouncy.
- Form inputs: focus uses a 2-pixel `rgba(59,130,246,0.4)` ring (Tailwind's `ring-blue-300`) plus a border swap to `#3b82f6`.
- Toggles & tabs: the active segment gets the primary blue background + white text + a `0 10px 24px rgba(0,107,255,0.34)` glow.

### Borders & dividers
The site **rarely uses hard borders** on dark. Instead, surfaces get a `1px solid rgba(255,255,255,0.10)` (`--gs-border`) — almost invisible until you hover. In light mode this flips to `rgba(15,23,42,0.11)`. The app surface DOES use real borders (`#e5e7eb` and `#f3f4f6` everywhere) because the white-on-white layout needs the structure.

### Shadow / elevation system
Four tiers, additive — every elevated surface stacks 2–3 shadows:

1. **Section glow** — `0 30px 90px rgba(0,21,56,0.5)` (the `--gs-shadow` token). Major hero containers.
2. **Card ambient** — `0 26px 80px rgba(0,0,0,0.26)` for the dark "platform cards" sitting on the dark body.
3. **Blue CTA glow** — `0 18px 42px rgba(0,107,255,0.32)`. Primary buttons + active toggle segments.
4. **Hover blue-soft** — `0 20px 52px rgba(0,107,255,0.15)`. Only appears on `:hover`.

The app side uses a **single** ring-style shadow: `rgba(19,19,22,0.7) 0px 1px 5px -4px, rgba(34,42,53,0.08) 0px 0px 0px 1px, rgba(34,42,53,0.05) 0px 4px 8px 0px` — three-layer ring + contact + diffuse. This is reserved for the sidebar logo badge and any card that needs to lift off the white surface without using a hard border.

### Transparency & blur
- **Backdrop blur** (`backdrop-filter: blur(20px)`) on the sticky nav and on glass cards (`.gs-surface`).
- **Photo protection gradient** — every photo card has `linear-gradient(0deg, rgba(3,7,18,0.68), transparent 52%)` painted over the bottom so the floating stat chip (`background: rgba(3,7,18,0.72)` + 18px blur) reads cleanly.
- **Glass capsules** — eyebrow pills, theme toggle, language selector all sit on `rgba(255,255,255,0.82)` (light) or `rgba(10,18,32,0.76)` (dark) with backdrop-blur.

### Corner radii
A coarse, intentional scale — not infinite values:

- `8px` — inputs, small chips
- `10px` — buttons (`.gs-btn`)
- `12px` — sidebar nav-link active row, small dashboard cards
- `14px` — metric cards
- `16–18px` — feature cards, dashboard panels
- `22px` — platform feature cards (the big dark tiles)
- `28px` — photo cards
- `30px` — final CTA card
- `999px` (pill) — eyebrows, toggles, status badges, avatars

### Cards
There are **three** distinct card species. Don't mix them:

1. **Glass card** (marketing default) — `border-radius: 18px`, `background: var(--gs-surface)`, `border: 1px solid var(--gs-border)`, no shadow until hover. Used for previews and feature blocks.
2. **Dark platform tile** (marketing "module" cards) — `border-radius: 22px`, `background: linear-gradient(145deg, rgba(15,23,42,0.86), rgba(5,12,24,0.9))` over `--gs-surface`, with a `radial-gradient at 18% 0% rgba(0,107,255,0.15)` in a `::before`, plus the heavy `--gs-shadow-card`. These sell the product modules.
3. **App card** (dashboard) — pure `background: #ffffff`, `border: 1px solid #e5e7eb`, `border-radius: 12px`, ring-style shadow only when prominence is needed. Inner padding 16–24px.

### Layout rules
- **Fixed elements**: only the marketing nav (`position: fixed`, top: 0, full width, `mk-glass` backdrop-blur) and the dashboard sidebar (`position: fixed`, `inset-y-0 left-0`, `width: 320px`, `lg:translate-x-0`).
- **Container** is `min(1400px, calc(100% - 40px))` centered, on every page.
- **Section vertical rhythm**: 96px top/bottom on desktop, 64px on mobile.
- **Hero top spacing**: 160px (accounts for the fixed nav).
- **Grid**: marketing uses 3-column on desktop (`grid-template-columns: repeat(3, 1fr)` with 16–22px gaps); 2-column on tablet; 1-column on mobile under 640px.

### Imagery
Real photography, no illustration. Two style families:

1. **Lifestyle / coaching** — warm trainer-with-client shots, slight desaturation (`filter: saturate(0.92) contrast(1.05)`), object-position biased to keep faces in frame.
2. **Equipment & interior** — luxe gym shots, cool blue cast, often used as hero side-panels behind the dark page-bg with a 0.34 opacity overlay so they recede.

No b&w, no grain, no abstract shapes. Marketing screenshots of the actual product UI are first-class visual content — they appear inside `gs-laptop` frames with a `perspective(1100px) rotateY(-7deg) rotateX(3deg)` transform and a blue glow behind.

---

## Iconography

**Stroke-style, 24×24, 2px stroke, sentence-case-named** — the codebase ships inline SVG icons written directly into the Blade templates, in the same visual family as Heroicons / Lucide. The shipped JS dependency confirms this: `lucide-react: ^0.575.0` in `package.json`.

- All icons are `<svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">` with `stroke-linecap: round, stroke-linejoin: round, stroke-width: 2`.
- They inherit `currentColor` so they pick up the surrounding text color (muted by default, blue when in an active nav-link or accent pill).
- The accent variant uses a soft tinted background tile: `width: 44–54px`, `border-radius: 12–999px`, `background: rgba(0,107,255,0.12–0.18)`, `border: 1px solid rgba(0,107,255,0.18)`, with the icon inside at `color: var(--gs-accent-2)`. This is the brand's "touchpoint icon" treatment, used on the hero feature list, platform cards, and the dashboard top-bar.

**No icon font is loaded.** The repo wires up `lucide-react` for new React components (none of which were authored at the time of this snapshot) but the actually-rendered marketing + app code ships inline SVG. **No emoji.** **No unicode glyphs as icons** (no `→`, `✓`, `×` used decoratively — checks appear as inline SVG, the arrow on the Platform Cards is the rare exception at `font-size: 32px`).

### How to use icons in this kit

The UI kits in `ui_kits/*/` use [Lucide](https://lucide.dev) via the CDN script tag — matching the codebase's React stack and giving you the exact same icons (Heroicons outline and Lucide are visually interchangeable at 2px stroke).

```html
<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.js"></script>
<script>lucide.createIcons();</script>
<!-- usage -->
<i data-lucide="users" class="w-5 h-5"></i>
```

If you need an icon that doesn't exist in Lucide, write your own inline SVG following the same template (`fill="none"`, `stroke="currentColor"`, `stroke-width="2"`, round joins). Never reach for emoji or Font Awesome.

---

## Caveats — read before using

1. **Roboto Mono → JetBrains Mono substitution.** The source repo references Roboto Mono for code. We use JetBrains Mono in this kit (closest open-source match for the monoline feel, available on Bunny/Google Fonts at the same weights). Drop in Roboto Mono if you want exact parity.
2. **The source repo's own `DESIGN.md` is intentionally ignored.** That file describes an aspirational Cal Sans / monochrome direction that doesn't match what's actually built. This kit's `DESIGN.md` is the canonical design language going forward — a custom system grounded in what production ships (Plus Jakarta Sans + single blue + dark/light surfaces).
3. **No slide template was provided** — the source repo ships no deck. No `slides/` folder is included here. Ask the user for a deck if you need one.
4. **Member-facing mobile app** is referenced in the sidebar (push notifications, member portal) but no UI for it lives in the codebase at this snapshot. UI kits cover marketing, owner dashboard, and kiosk only.
5. **Brand secondary color** doesn't exist. The system is monochrome-blue. Resist the urge to add a purple, teal, or orange accent — every screen in the real product uses the same `#006bff` and lets semantic green/red carry the rest.
6. The repo is private; some image asset paths reference `personal-trainer-coaching-*.jpg` etc that we cherry-picked into `assets/imagery/`. The full image library is much larger — explore the source repo if you need more.

---

## How to use this design system

1. Link `colors_and_type.css` from your HTML.
2. Pick a surface — marketing (`<body>` default = dark, add `class="gs-light"` to flip), app (use `--app-*` tokens on a white background), or kiosk (oversized, photo-led).
3. Reach for the components in `ui_kits/<surface>/` — they're pre-styled JSX scaffolds you can copy/paste.
4. For iconography, load Lucide from CDN and use `<i data-lucide="…">`.
5. For copy, follow the voice notes in **Content fundamentals** — owner-to-owner, second-person, no fluff.

Open `preview/*.html` in any browser to see the tokens, components, and screen frames rendered in isolation.
