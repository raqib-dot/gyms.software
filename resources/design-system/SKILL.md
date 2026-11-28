---
name: gym-software-design
description: Use this skill to generate well-branded interfaces and assets for gyms.software (the all-in-one gym platform), either for production or throwaway prototypes/mocks/etc. Contains essential design guidelines, colors, type, fonts, assets, and UI kit components for prototyping.
user-invocable: true
---

Read the README.md file within this skill, and explore the other available files.

If creating visual artifacts (slides, mocks, throwaway prototypes, etc), copy assets out and create static HTML files for the user to view. If working on production code, you can copy assets and read the rules here to become an expert in designing with this brand.

If the user invokes this skill without any other guidance, ask them what they want to build or design, ask some questions, and act as an expert designer who outputs HTML artifacts _or_ production code, depending on the need.

## Quick orientation

- **`DESIGN.md`** is the canonical design language — read it first. The source repo has its own `DESIGN.md` describing a different (Cal Sans / monochrome) direction; ignore that one.
- **`colors_and_type.css`** ships every token as CSS custom properties. Link it from any new HTML you write — never re-derive the palette.
- **`README.md`** tells you what the company makes, the voice and tone rules, and indexes the rest of the folder.
- **`ui_kits/`** has three working surfaces (marketing, dashboard, kiosk). Open the `index.html` in each to see a full screen — components live alongside as JSX files you can paste into new work.
- **`assets/`** has the real logo, screenshots, and a curated set of brand imagery (trainers + gym interiors + a HIIT class). Use these, don't generate new SVG illustrations.

## Quick rules

1. One brand blue — `#006bff`. No second accent.
2. Plus Jakarta Sans for everything; JetBrains Mono for code.
3. Two surfaces: marketing (dark + radial aura + glass cards) vs app (white + 1px borders + ring shadows). Don't blend them.
4. Stroke icons only — Lucide 24×24 at 2px stroke. No emoji, no illustrations.
5. Owner-to-owner voice — sentence case, second person, no fluff. Brand domain is always lowercase `gyms.software`.
6. Use the spacing scale (4 / 8 / 12 / 16 / 22 / 28 / 40 / 56 / 72 / 96) and the radius scale (8 / 10 / 12 / 14 / 18 / 22 / 28 / 999). Don't invent values.
