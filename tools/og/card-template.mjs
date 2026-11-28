const escape = value => String(value).replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character]));

export function cardHtml(page, artwork, logo) {
    return `<!doctype html><html lang="en"><head><meta charset="utf-8">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:500,600,700,800" rel="stylesheet">
    <style>
        * { box-sizing: border-box; } html, body { margin: 0; width: 1200px; height: 630px; overflow: hidden; }
        body { font-family: 'Plus Jakarta Sans', Arial, sans-serif; color: #0a1934; background: #edf7ff; }
        .card { position: relative; width: 1200px; height: 630px; overflow: hidden; background: radial-gradient(ellipse at 80% 28%, #cfe9ff 0, transparent 56%), linear-gradient(125deg, #f7fcff, #ebf6ff); }
        .waves { position: absolute; inset: 0; width: 100%; height: 100%; }
        .brand { position: absolute; top: 42px; left: 58px; width: 143px; height: 70px; object-fit: contain; object-position: left; }
        .category { position: absolute; top: 69px; right: 58px; color: #477398; font-size: 15px; font-weight: 600; letter-spacing: .12em; text-transform: uppercase; }
        .copy { position: absolute; top: 180px; left: 58px; width: 563px; }
        .label { display: inline-block; margin-bottom: 21px; padding: 7px 13px; border: 1px solid #bcdfff; border-radius: 20px; color: #0064d9; background: #dcefff; font-size: 13px; line-height: 1.3; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
        h1 { margin: 0; font-size: 51px; line-height: 1.14; font-weight: 800; letter-spacing: -.055em; }
        h1 span { display: block; color: #0875ff; }
        .description { margin: 22px 0 0; max-width: 505px; color: #506984; font-size: 21px; line-height: 1.55; font-weight: 500; letter-spacing: -.02em; }
        .visual { position: absolute; left: 650px; top: 158px; width: 516px; height: 366px; display: flex; align-items: center; justify-content: center; }
        .visual::before { content: ''; position: absolute; width: 480px; height: 300px; border-radius: 50%; background: #71b8ff3b; filter: blur(38px); }
        .artwork { position: relative; max-width: 100%; max-height: 100%; width: auto; height: auto; object-fit: contain; filter: drop-shadow(0 14px 17px #0f589326); }
        footer { position: absolute; left: 58px; right: 58px; bottom: 29px; display: flex; justify-content: space-between; align-items: center; padding-top: 17px; border-top: 1px solid #a3cce966; color: #51799a; font-size: 13px; font-weight: 500; }
        footer strong { color: #0875ff; font-size: 18px; font-weight: 800; letter-spacing: -.04em; }
    </style></head><body><main class="card">
    <svg class="waves" viewBox="0 0 1200 630" fill="none" aria-hidden="true"><path d="M-170 100C145-114 341 272 599 96S978-8 1300-144" stroke="#fff" stroke-opacity=".7" stroke-width="55"/><path d="M-140 518C207 306 335 718 661 484S965 520 1280 290V730H-140Z" fill="#cfe9ff" fill-opacity=".55"/><path d="M-120 608C159 335 442 796 732 568S1008 545 1320 381" stroke="#fff" stroke-opacity=".8" stroke-width="45"/><path d="M-120 586C159 313 442 774 732 546S1008 523 1320 359" stroke="#96c9f4" stroke-opacity=".45"/><circle cx="1135" cy="120" r="245" stroke="#fff" stroke-opacity=".45"/><circle cx="1135" cy="120" r="260" stroke="#fff" stroke-opacity=".35"/></svg>
    <img class="brand" src="${logo}" alt="gyms.software"><span class="category">${escape(page.category ?? (page.slug.startsWith('solutions') ? 'Solutions' : 'Platform & features'))}</span>
    <div class="copy"><div class="label">${escape(page.label)}</div><h1>${escape(page.title)}<span>${escape(page.accent)}</span></h1><p class="description">${escape(page.description)}</p></div>
    <div class="visual"><img class="artwork" src="${artwork}" alt="${escape(page.label)} preview"></div>
    <footer><strong>gyms.software</strong><span>Connected tools for your fitness business.</span></footer>
    </main></body></html>`;
}
