# Gyms Software — Design System

> A from-scratch design language for the **all-in-one (AIO) gym platform**. This is the canonical reference. The aspirational Cal Sans / monochrome direction in the source repo's own `DESIGN.md` is **not** what we follow — this document supersedes it.

The system is built on what actually ships in production (`welcome.blade.php`, `marketing/partials/page-styles.blade.php`, the dashboard sidebar/layout, the kiosk shells) and refined into a coherent, opinionated language for new screens, decks, and brand work.

---

## 1. Design principles

Five rules that shape every decision below.

1. **One platform, one accent.** The product replaces a stack of tools — the design enforces that by refusing a secondary brand color. A single blue (`#006bff`) carries every CTA, link, active state, and brand glow. Semantic green/amber/red do everything else. If a screen needs a second hue to feel complete, the layout is wrong.
2. **Two surfaces, hard boundary.** Marketing lives in a **dark, blue-lit atmosphere** (radial auras, glass cards, gradient text). The signed-in app lives in **clean white density** (1px neutral borders, flat panels, stroke icons). The transition between them is intentional — a prospect sees the dream, an owner sees the cockpit. Never blend the two on a single screen.
3. **Operator over ornament.** Copy is owner-to-owner. Visuals lean on real product UI (screenshots in tilted laptop frames) and real photography (trainers, gym interiors). No illustration, no abstract geometry, no decorative gradients that don't carry the brand's blue.
4. **Numbers are the heroes.** Members, MRR, check-ins, failure rates — the platform is a number machine. Big, confident numerals (`font-weight: 800–900`, `letter-spacing: -0.02em`) anchor every panel. Surrounding chrome shrinks to give them room.
5. **Generous on the outside, dense on the inside.** Sections breathe at 96px vertical rhythm. Components inside them are tight (10–14px gaps, 12–22px card padding). Wide gutters between concepts, tight stacks within a concept.

---

## 2. Brand voice

**Tone in three words:** confident, operational, blue-glow.

- Second person — "your members, your staff, your revenue." Never "our users."
- Imperative CTAs — *Start 14-day trial · See it live · Open the dashboard*. Never *Learn more*.
- Outcome-first headlines that imply the product — *"Run the entire gym from one screen"* not *"Our software lets you run your gym."*
- **Sentence case** for UI and headlines. **Title case** only for product names (Gyms Software, POS Terminal, Reach). **ALL CAPS** only for eyebrow labels (`.gs-eyebrow`) and sidebar section dividers.
- **Lowercase domain** — always written `gyms.software`, never `Gyms Software`.
- **No emoji. No exclamation marks** unless quoting a customer. **No "we"** except in support-and-promise contexts.
- Numbers carry weight: *"800+ gyms"*, *"14-day trial"*, *"three-second check-in"*. Vague adjectives ("powerful", "robust", "best-in-class") are banned.

---

## 3. Color

### 3.1 The brand blue
A single hue at four working values, plus a gradient stop for buttons.

| Token | Hex | Use |
|---|---|---|
| `--gs-accent` | `#006bff` | Primary — CTAs, links, active nav, the glowing dot in eyebrows |
| `--gs-accent-3` | `#1684ff` | Gradient stop paired with `--gs-accent` on primary buttons |
| `--gs-accent-2` | `#65a9ff` | Hover text on dark, eyebrow pill text |
| `--gs-accent-4` | `#60a5fa` | Iconography accent (lighter to layer on tinted backgrounds) |

There is **no secondary brand color**. Purple, teal, orange — banned. If you need contrast, use semantic colors.

### 3.2 Light & dark mode — the full variable table

The marketing site ships with a **dark default** and a **light toggle** (top-right of the nav, persisted in `localStorage` as `gs-theme`). Both modes are first-class — neither is a "fallback". The variables below are lifted directly from the original `welcome.blade.php` and `marketing/partials/page-styles.blade.php` and now live in `colors_and_type.css` under `:root` (dark) and `body.gs-light` (light).

| CSS variable | Dark (default `:root`) | Light (`.gs-light`) | What it paints |
|---|---|---|---|
| `--gs-bg` | `#030712` | `#f8fafc` | Page canvas |
| `--gs-bg-soft` | `#07111f` | `#eef5ff` | Secondary section background |
| `--gs-surface` (glass) | `rgba(10, 18, 32, 0.76)` | `rgba(255, 255, 255, 0.82)` | Cards, panels, eyebrow pill |
| `--gs-surface-strong` | `#0b1220` | `#ffffff` | Solid card / nav / modal background |
| `--gs-text` | `#f8fafc` | `#050816` | Primary text — headlines, numbers |
| `--gs-muted` | `#a7b0c0` | `#475569` | Body copy, descriptions |
| `--gs-faint` | `#64748b` | `#64748b` | Captions, tiny labels (same in both modes) |
| `--gs-border` | `rgba(255, 255, 255, 0.10)` | `rgba(15, 23, 42, 0.11)` | Hairline borders, dividers |
| `--gs-accent` | `#006bff` | `#006bff` | Brand blue — same in both modes |
| `--gs-accent-2` | `#65a9ff` | `#65a9ff` | Hover / accent text — same in both modes |
| `--gs-accent-3` | `#1684ff` | `#1684ff` | Gradient stop — same in both modes |
| `--gs-accent-4` | `#60a5fa` | `#60a5fa` | Icon accent — same in both modes |
| `--gs-good` | `#22c55e` | `#22c55e` | Success — same |
| `--gs-warn` | `#f59e0b` | `#f59e0b` | Warning — same |
| `--gs-risk` | `#fb7185` | `#fb7185` | High risk — same |
| `--gs-shadow` | `0 30px 90px rgba(0, 21, 56, 0.5)` | `0 28px 70px rgba(15, 23, 42, 0.13)` | Hero / photo shadow |
| `--gs-shadow-blue` | `0 18px 42px rgba(0,107,255,0.32)` | (unchanged — blue keeps glowing) | Primary CTA glow |
| `--gs-bg-aura` | dark blue radial stack | light blue radial stack with diagonal line texture | The `body::before` atmospheric layer |

**Key principle:** the brand blue and all semantic colors **stay the same across modes**. Only the surface, text, and border tokens flip. That's what gives a member's check-in pill or a "+12.4%" trend indicator the same emotional weight whether the owner is viewing dark at midnight or light at midday.

#### Dark mode aura (`body::before` painted under everything)
```css
background:
  radial-gradient(circle at 78% 9%,  rgba(0, 107, 255, 0.28), transparent 31rem),
  radial-gradient(circle at 16% 17%, rgba(101, 169, 255, 0.13), transparent 29rem),
  linear-gradient(180deg, var(--gs-bg), var(--gs-bg-soft) 47%, var(--gs-bg));
```

#### Light mode aura (`body.gs-light::before` + `::after` texture)
```css
/* ::before — layered radial blue washes */
background:
  linear-gradient(115deg, rgba(255,255,255,0.88) 0%, rgba(232,243,255,0.60) 36%, rgba(255,255,255,0.88) 76%),
  radial-gradient(ellipse 92rem 46rem at 92% 8%,  rgba(0, 107, 255, 0.32), transparent 68%),
  radial-gradient(ellipse 70rem 36rem at -6% 24%, rgba(101, 169, 255, 0.24), transparent 66%),
  radial-gradient(ellipse 72rem 34rem at 64% 112%, rgba(116, 71, 255, 0.13), transparent 70%),
  linear-gradient(180deg, #f8fbff 0%, #eaf4ff 42%, #f8fbff 100%);

/* ::after — diagonal line texture */
background:
  repeating-linear-gradient(115deg, rgba(0, 107, 255, 0.06) 0 1px, transparent 1px 26px),
  linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.72), transparent);
opacity: 0.42;
mask-image: linear-gradient(180deg, rgba(0,0,0,0.85), rgba(0,0,0,0.28) 55%, rgba(0,0,0,0.7));
```

The dark aura is moody and singular — two radials in a blue palette. The light aura adds a third purple-tinted radial **plus** a diagonal hairline texture for tactile depth. They're intentionally different shapes — the dark mode reads as "midnight ops" and the light mode reads as "morning open".

### 3.3 Text scale
A three-stop scale per surface — primary / muted / faint. **Body text always uses muted**, never primary.

| | Dark | Light |
|---|---|---|
| Primary (headings, numbers) | `#f8fafc` | `#050816` |
| Muted (body, descriptions) | `#a7b0c0` | `#475569` |
| Faint (labels, captions) | `#64748b` | `#64748b` |

### 3.4 Semantic
| Token | Hex | When |
|---|---|---|
| `--gs-good` | `#22c55e` | Success state, "Synced", "Active" |
| `--gs-good-2` | `#4ade80` | Trend-up text on dark |
| `--gs-good-3` | `#6ee7a7` | Badge text on green tint |
| `--gs-warn` | `#f59e0b` | "At risk" medium severity |
| `--gs-risk` | `#fb7185` | High-risk pill (rose — softer than red) |
| `--gs-risk-2` | `#ef4444` | Negative numbers, errors, destructive |

### 3.5 Atmospheric gradients
The body has a `::before` aura that's **part of the brand identity** — it's not decoration, it's the surface itself. Always paint it on marketing pages.

```css
/* dark */
background:
  radial-gradient(circle at 78% 9%, rgba(0,107,255,.28), transparent 31rem),
  radial-gradient(circle at 16% 17%, rgba(101,169,255,.13), transparent 29rem),
  linear-gradient(180deg, var(--gs-bg), var(--gs-bg-soft) 47%, var(--gs-bg));
```

The light-mode aura adds a diagonal line texture and a third purple-tinted radial for depth.

---

## 4. Type

### 4.1 Family
- **Display + UI**: **Plus Jakarta Sans** (Bunny/Google Fonts, weights 400/500/600/700/800). Used everywhere — headlines, body, buttons, labels, numbers.
- **Body fallback**: Inter (only as fallback in the font stack).
- **Mono**: **JetBrains Mono** (substitute for the repo's Roboto Mono — see README caveats). Used for node IDs, code snippets, and the rare technical detail.

No second display face. The brand commits to one family because the platform commits to being one product.

### 4.2 Scale

| Role | Family | Size | Weight | Line | Letter |
|---|---|---|---|---|---|
| Hero H1 | Plus Jakarta Sans | `clamp(46px, 6vw, 88px)` | 800 | 0.98 | 0 |
| Section H2 | Plus Jakarta Sans | `clamp(34px, 4vw, 58px)` | 800 | 0.98 | 0 |
| Feature H3 | Plus Jakarta Sans | 22px | 800 | 1.15 | 0 |
| Card title | Plus Jakarta Sans | 17px | 800 | 1.2 | 0 |
| Lede | Plus Jakarta Sans | `clamp(17px, 1.7vw, 21px)` | 400 | 1.65 | 0 |
| Body | Plus Jakarta Sans | 17px | 400 | 1.65 | 0 |
| Body small | Plus Jakarta Sans | 15px | 400 | 1.55 | 0 |
| UI label | Plus Jakarta Sans | 13px | 700 | 1.0 | 0 |
| Caption | Plus Jakarta Sans | 12px | 500 | 1.4 | 0 |
| Eyebrow | Plus Jakarta Sans | 11px | 900 | 1.0 | +0.08em (ALL CAPS) |
| Metric value | Plus Jakarta Sans | 22–34px | 900 | 1.0 | -0.02em |
| Mono | JetBrains Mono | 0.92em of context | 500 | inherit | 0 |

### 4.3 Principles
- **Weight 800 is the brand weight.** Headlines, eyebrows, metric labels — they all land here. Reach for 900 only on the largest numbers.
- **Letter-spacing is zero by default.** Plus Jakarta Sans is already compact. Only `-0.02em` on big metric numerals, only `+0.08em` on eyebrow ALL CAPS.
- **Body text never sits at primary color.** Muted is the default. Use primary only for headlines and bolded inline phrases.
- **The gradient text effect** (`linear-gradient(110deg, #ffffff, #60a5fa 42%, #006bff)`) is reserved for one or two key words in a hero headline — never a full sentence.

---

## 5. Spacing & layout

### 5.1 Scale (4-px base)
```
4 · 8 · 12 · 16 · 22 · 28 · 40 · 56 · 72 · 96 · 160
```

The notable jump is **28px → 96px**. There's no 64px section padding — the brand goes either tight (≤28) or generous (≥96), nothing in between. That gap is intentional rhythm.

### 5.2 Vertical rhythm
- **Section**: 96px top + 96px bottom on desktop, 64px on mobile.
- **Hero**: 160px top (clears the fixed nav), 58px bottom into the next section.
- **Card padding**: 18–22px on marketing, 16–24px on app cards.
- **Stack gap inside a component**: 6–14px.
- **Gap between concepts in a grid**: 16–22px.

### 5.3 Container
```css
.gs-container { width: min(1400px, calc(100% - 40px)); margin: 0 auto; }
```
Single max-width across every page (marketing, app, kiosk). On mobile, the gutter narrows to 28px.

### 5.4 Grid patterns
| Pattern | Marketing | App |
|---|---|---|
| Metric strip | `grid-template-columns: repeat(4, 1fr); gap: 12px` | Same |
| Feature grid | `repeat(3, 1fr); gap: 22px` | `repeat(3, 1fr); gap: 16px` |
| Hero (image + copy) | `minmax(0, 0.88fr) minmax(460px, 1.12fr); gap: 54px` | n/a |
| Sidebar layout | n/a | `320px 1fr` |

---

## 6. Corners

A coarse, opinionated radius scale. Don't invent new values.

| Token | Use |
|---|---|
| `8px` | Inputs, small chips, tags |
| `10px` | Buttons (`.gs-btn`), small toggles |
| `12px` | Sidebar nav-link, small dashboard cards, icon tiles |
| `14px` | Metric cards, image thumbnails |
| `16–18px` | Feature cards, dashboard panels, integration strip |
| `22px` | Platform feature tiles (the big dark marketing cards) |
| `28px` | Photo cards, image-led containers |
| `30px` | Final CTA card |
| `999px` (pill) | Eyebrows, status badges, theme toggles, avatars |

---

## 7. Elevation

Four named shadows, additive. Every elevated surface stacks **2–3** of them.

| Token | Definition | Use |
|---|---|---|
| `--gs-shadow` | `0 30px 90px rgba(0,21,56,0.5)` | Hero containers, photo cards |
| `--gs-shadow-card` | `0 26px 80px rgba(0,0,0,0.26)` | Dark platform tiles |
| `--gs-shadow-blue` | `0 18px 42px rgba(0,107,255,0.32)` | Primary buttons, active toggle |
| `--gs-shadow-blue-soft` | `0 20px 52px rgba(0,107,255,0.15)` | `:hover` lift |

### App ring shadow
The white-on-white app surface uses a **three-layer ring shadow** (no other shadow type):
```css
box-shadow:
  rgba(19,19,22,0.7) 0 1px 5px -4px,    /* contact */
  rgba(34,42,53,0.08) 0 0 0 1px,        /* ring */
  rgba(34,42,53,0.05) 0 4px 8px 0;      /* diffuse */
```

Reserve it for cards that need to lift off the white surface without a hard border (sidebar logo badge, key dashboard cards).

---

## 8. Cards — three species

The brand has **three** distinct card types. Don't blend them.

### 8.1 Glass card (marketing default)
```css
border: 1px solid var(--gs-border);
border-radius: 18px;
padding: 22px;
background: var(--gs-surface);    /* rgba(10,18,32,0.76) on dark */
backdrop-filter: blur(20px);
```
No shadow at rest. On hover: `transform: translateY(-4px); border-color: rgba(0,107,255,0.36); box-shadow: var(--gs-shadow-blue-soft);`.

### 8.2 Platform tile (marketing — sells modules)
```css
border: 1px solid color-mix(in srgb, var(--gs-border) 78%, #60a5fa 22%);
border-radius: 22px;
padding: 28px;
background:
  linear-gradient(145deg, rgba(15,23,42,0.86), rgba(5,12,24,0.9)),
  var(--gs-surface);
box-shadow: var(--gs-shadow-card);
```
Plus a `::before` painting `radial-gradient(circle at 18% 0%, rgba(0,107,255,0.15), transparent 34%)` for the signature corner glow.

### 8.3 App card (signed-in)
```css
background: #ffffff;
border: 1px solid #e5e7eb;
border-radius: 12px;
padding: 16–24px;
```
No shadow by default. Add the ring shadow only when the card needs to lift off a white parent (sidebar brand badge, dashboard hero metrics).

---

## 9. Buttons

Three sizes × three variants. Heights: 34 / 46 / 56 px.

| Variant | Background | Text | Border | Shadow |
|---|---|---|---|---|
| **Primary** | `linear-gradient(135deg, #006bff, #1684ff)` | `#ffffff` | none | `--gs-shadow-blue` |
| **Secondary** | `var(--gs-surface)` | `var(--gs-text)` | `var(--gs-border)` | none |
| **Tinted** | `rgba(0,107,255,0.12)` | `#60a5fa` | `rgba(0,107,255,0.34)` | none |
| **App primary** | `#006bff` | `#ffffff` | none | none (flat) |
| **App secondary** | `#ffffff` | `#111827` | `#e5e7eb` | none |
| **App destructive** | `#ffffff` | `#b91c1c` | `#fecaca` | none |

Shared: `border-radius: 10px` · `font-weight: 800` · `gap: 9px` (icon + label) · `transition: transform/border/bg/shadow 180ms ease`. Hover: `transform: translateY(-1px)` — no color change on primary (the glow already speaks).

Press / active: **no shrink, no color flip**. The button stays put. Toggle segments are the exception: active gets the primary-blue background + the blue glow.

---

## 10. Form controls

App surface only (marketing has no forms beyond the trial CTA).

- **Text input** — `padding: 10px 14px`, `border: 1px solid #e5e7eb`, `border-radius: 8px`, `font: 500 14px Plus Jakarta Sans`, `outline: 0`. Focus: `border-color: #3b82f6`, `box-shadow: 0 0 0 3px rgba(59,130,246,0.25)`.
- **Select** — Same chrome as input; rely on native dropdown.
- **Checkbox + radio** — Native, with `accent-color: #006bff`.
- **Toggle (switch)** — 36×20px pill, blue when on, gray when off, 180ms transition.
- **Field label** — `.lbl` style (11px, 800, faint, +0.06em). Sits above the input with 5px gap.

---

## 11. Iconography

**Lucide / Heroicons outline at 24×24, 2px stroke**, inherited `currentColor`. No icon font, no emoji, no unicode glyphs as ornament.

- The CDN script `https://unpkg.com/lucide@latest` is the recommended loader.
- Default size: `width: 18–22px` (use 18 for nav links, 20 for buttons, 22 for tile icons).
- **Accent-tile treatment** — wrap a 24px icon in a 44–54px square: `border-radius: 12px; background: rgba(0,107,255,0.12); border: 1px solid rgba(0,107,255,0.18); color: var(--gs-accent-2)`. This is the brand's "touchpoint icon" — used on feature lists, platform cards, and the dashboard top-bar.

---

## 12. Imagery

Real photography, two families. **No illustration, no abstract shapes.**

1. **Lifestyle / coaching** — trainer-with-client shots. Treatment: `filter: saturate(0.92) contrast(1.05)`, slight desaturation pulls them toward the cool palette. `object-position` biased to keep faces 30% from top.
2. **Equipment & interior** — luxe gym shots. Cool blue cast. Used as full-bleed backgrounds with an opacity overlay, or inside `.gs-photo-card` with a bottom protection gradient.

Photo card chrome:
```css
border-radius: 28px;
overflow: hidden;
box-shadow: var(--gs-shadow);
/* + ::after */
background: linear-gradient(0deg, rgba(3,7,18,0.68), transparent 52%);
```

Stat chips that float on photos sit at `bottom: 22px; left: 22px` with `backdrop-filter: blur(18px); background: rgba(3,7,18,0.72)`.

**Product screenshots are first-class visual content** — they appear inside `.gs-laptop` frames with a `perspective(1100px) rotateY(-7deg) rotateX(3deg)` transform and a blue radial glow behind. The real product UI sells itself; never substitute a mockup or wireframe.

---

## 13. Motion

Restrained and functional. **Five named transitions:**

| Name | Duration | Easing | Use |
|---|---|---|---|
| `lift` | 180ms | `ease` | hover translateY(-1px / -4px) |
| `theme` | 240ms | `ease` | dark ↔ light body bg + color |
| `card-hover` | 180ms | `ease` | combined transform / border / shadow |
| `sidebar` | 300ms | `ease-in-out` | mobile sidebar translateX |
| `nav-blur` | (alpine-driven) | — | scroll-detection sticky-nav class flip |

**No bounce, no spring, no scroll-jacking, no Lottie, no parallax.** The brand reads serious — animation supports that, never decorates it.

---

## 14. States

| State | Visual |
|---|---|
| **Hover** (button) | `translateY(-1px)`, no color change |
| **Hover** (card) | `translateY(-4px)`, border → `rgba(0,107,255,0.36)`, blue-soft shadow appears |
| **Hover** (link/icon) | color → `var(--gs-accent-2)`, opacity → 1 |
| **Active** (nav-link, app) | `bg: #eff6ff` + `color: #1d4ed8` + `inset 2px 0 0 #2563eb` left accent |
| **Focus** | 2px outline ring `rgba(59,130,246,0.4)` plus border swap to `#3b82f6` |
| **Press** | No shrink. Shadow stays. |
| **Disabled** | `opacity: 0.5; cursor: not-allowed`. No grayscale filter. |
| **Loading** | Inline spinner using Lucide `loader-2` with `animation: spin 0.8s linear infinite`. |

---

## 15. Transparency, blur, capsules

- **Backdrop blur 20px** — sticky nav, glass cards, theme toggle, language selector.
- **Backdrop blur 18px** — photo-card stat chips.
- **Capsules over glow** — when content sits on a busy aura, wrap it in a pill or rounded surface, not a "protection gradient". The brand prefers a defined surface boundary.
- **Protection gradient** — used **only** on photo cards (bottom 52%, dark fade).

---

## 16. Do's and don'ts

### ✅ Do
- Use the single brand blue. One accent, never two.
- Pair Plus Jakarta Sans 800 headlines with weight-400 muted body.
- Stack 2–3 shadows on elevated marketing surfaces. Use ring shadow on the app side.
- Reach for stroke icons at 2px, 24×24. Lucide is the source of truth.
- Let real product screenshots and real photography be the visual content.
- Keep section spacing at 96px and component gaps at 12–22px — the rhythm is the brand.

### 🚫 Don't
- Don't add a second brand color. No purple, no teal, no orange.
- Don't mix marketing chrome (glass + aura) into the app shell.
- Don't use emoji, abstract illustration, or 3D blobs.
- Don't use any radius outside the 8 / 10 / 12 / 14 / 18 / 22 / 28 / 30 / 999 scale.
- Don't put primary text color on body copy — that's muted's job.
- Don't animate with bounce or spring easings — the brand reads serious.
- **Don't ship a card grid where any one card breaks the rhythm.** See §17.

---

## 17. Uniformity — the non-negotiable

**Every card, tile, or row in a repeating group must be visually uniform with its siblings.** This is the rule we break most often without meaning to — three plan cards where one has 5 bullets and another has 3, four staff cards where two have a bio and two don't, six metric tiles where the last value spills to a second line. The eye reads the inconsistency before it reads the content. Fix it.

### What "uniform" means in practice

| Element | Uniform means |
|---|---|
| **Card grid** (plans, staff, classes, case studies) | Same height across rows (`grid-auto-rows: 1fr`), same number of bullets/stats per card, same description length (target ±20%), same CTA layout |
| **Metric tile strip** | Same value-string width budget (use shorter labels), same delta-line style, same icon tile size, same number of supporting rows |
| **Table row** | Same column types per row, no row taller than its neighbours, avatar + 2-line cell or 1-line cell — pick one and apply globally |
| **Pill / badge / chip row** | All chips the same height, same padding, same letter-spacing, same case (sentence OR ALL CAPS, not mixed) |
| **Section header** | Same eyebrow → H2 → optional lede stack on every section of the same level |
| **Form field group** | Same input height, same label position, same helper-text style, same required-marker treatment |
| **Image / photo card** | Same aspect ratio across the grid, same protection-gradient treatment, same chip position |

### Enforcement checklist
Before shipping any repeating group, confirm:

1. **Count parity** — every card in the group has the same number of: bullets, stats, action buttons, links.
2. **Length parity** — descriptions / lede text within ±20% character count. Trim or pad with substance, not filler.
3. **Height parity** — apply `grid-auto-rows: 1fr` on the container and `min-height` on the variable-content block (bullet list, description) so short content doesn't collapse the card.
4. **Type parity** — same font-size, weight, color, line-height in equivalent slots across siblings. No "this one was the title so I bumped it 1px."
5. **State parity** — every card has the same set of states (default, hover, focus, active). A featured/popular variant gets ONE differentiator (a badge, a tinted bg) — never several at once.
6. **Order parity** — same internal order in every card: badge → name → description → price → stats → bullets → actions. Don't reshuffle the featured one.

### Worked example — the Plans page

| Aspect | Rule |
|---|---|
| Description | One sentence, 8–14 words, "X — for Y" pattern |
| Bullets | **Exactly 5 features per plan**, each 4–8 words |
| Stats | Exactly 3 stats (Members · MRR · Retention) — empty values show "—", not absence |
| Actions | Edit · Members · ⋯ — same three on every card |
| Featured variant | Inherits all of the above. Differentiator is the soft blue radial background; nothing else changes. |

If you can't say something useful in five bullets, the plan needs rethinking — not four bullets.

---

## 17. Tokens — quick reference

All available as CSS custom properties in `colors_and_type.css`:

```
--gs-bg / --gs-bg-soft / --gs-surface / --gs-surface-strong
--gs-text / --gs-muted / --gs-faint / --gs-border
--gs-accent / --gs-accent-2 / --gs-accent-3 / --gs-accent-4
--gs-good / --gs-good-2 / --gs-good-3
--gs-warn / --gs-risk / --gs-risk-2
--gs-shadow / --gs-shadow-card / --gs-shadow-blue / --gs-shadow-blue-soft
--gs-radius-sm/md/lg/xl/2xl/3xl/pill
--gs-space-1 … --gs-space-11
--gs-font-display / --gs-font-body / --gs-font-mono
--app-bg / --app-bg-soft / --app-bg-muted / --app-border / --app-border-2
--app-text / --app-text-2 / --app-text-3 / --app-text-4
--app-accent / --app-accent-soft
```

Flip themes by adding `class="gs-light"` to `<body>` for the light marketing theme. The app surface uses `--app-*` tokens directly on a white background — no theme toggle.
