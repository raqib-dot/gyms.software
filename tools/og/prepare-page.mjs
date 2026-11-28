// Capture-only presentation for pages whose main visual is a full-width grid.
// These overrides never ship to the application or alter prices/availability.
export async function preparePage(page, spec) {
    if (spec.slug === 'home') {
        await page.addStyleTag({ content: '.hp-dashboard-zoom-label { display: none !important; }' });
    }
    if (spec.slug === 'pricing') {
        await page.addStyleTag({ content: `
            .pr-tier-grid { width: 760px !important; grid-template-columns: repeat(3, minmax(0, 1fr)) !important; gap: 18px !important; }
            .pr-tier { min-height: 175px !important; padding: 26px 22px !important; transform: none !important; border-radius: 17px !important; }
            .pr-tier-name { color: #086ff0 !important; font-size: 29px !important; line-height: 1.2 !important; }
            .pr-tier-tagline { min-height: 0 !important; margin-top: 14px !important; font-size: 15px !important; line-height: 1.5 !important; }
            .pr-tier-price, .pr-tier-cta, .pr-tier ul, .pr-tier-footer, .pr-popular-badge { display: none !important; }
        ` });
    }
    if (spec.slug === 'resources') {
        await page.addStyleTag({ content: `
            .re-cat-grid { width: 690px !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 18px !important; }
            .re-cat { min-height: 205px !important; padding: 24px !important; }
            .re-cat h3 { font-size: 23px !important; line-height: 1.3 !important; }
            .re-cat-count { margin-top: 16px !important; font-size: 14px !important; }
            .re-cat > p, .re-cat > .mk-eyebrow, .re-cat:nth-child(n+5) { display: none !important; }
        ` });
    }
}
