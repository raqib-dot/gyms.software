/* Shared marketing chrome — nav + footer + theme toggle + scroll-detect.
 * Each page sets <body data-active="solutions"> to highlight the right link.
 * Page content goes inside <main class="mk-page">…</main>.
 */
(function () {
  const active = document.body.dataset.active || "";
  const links = [
    { id: "solutions", label: "Solutions", href: "solutions.html" },
    { id: "features",  label: "Features",  href: "features.html"  },
    { id: "pricing",   label: "Pricing",   href: "pricing.html"   },
    { id: "customers", label: "Customers", href: "customers.html" },
    { id: "resources", label: "Resources", href: "resources.html" },
  ];

  // ── I18N (provided by mk-i18n.js loaded before this script) ────
  const { t, setLocale, SUPPORTED, stampLinks } = window.MkI18n;
  let locale = window.MkI18n.locale;

  function applyI18n() {
    document.querySelectorAll("[data-i18n]").forEach(el => {
      const key = el.getAttribute("data-i18n");
      const val = t(key);
      if (val) el.textContent = val;
    });
  }
  window.addEventListener("mk:locale-changed", (e) => {
    locale = e.detail.locale;
    applyI18n();
    // sync the dropdown if open
    const s = document.getElementById("mk-lang-select");
    if (s) s.value = locale;
  });

  document.documentElement.lang = locale;

  // ── NAV ────────────────────────────────────────────────────────
  const nav = document.createElement("nav");
  nav.className = "mk-nav";
  nav.innerHTML = `
    <div class="mk-container">
      <div class="mk-nav-row">
        <a class="mk-nav-logo" href="index.html" aria-label="Home">
          <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software"/>
        </a>
        <div class="mk-nav-links">
          ${links.map(l => `<a class="mk-nav-link ${active === l.id ? 'is-active' : ''}" href="${l.href}" data-i18n="${l.id}">${t(l.id)}</a>`).join("")}
        </div>
        <div class="mk-nav-actions">
          <div class="mk-theme-toggle" role="group" aria-label="theme">
            <button data-theme="dark"  class="is-active">Dark</button>
            <button data-theme="light">Light</button>
          </div>
          <label class="mk-lang" aria-label="Language">
            <span class="mk-lang-icon" aria-hidden="true">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"/>
                <line x1="2" y1="12" x2="22" y2="12"/>
                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
              </svg>
            </span>
            <select id="mk-lang-select" autocomplete="off">
              <option value="en"    ${locale === "en"    ? "selected" : ""}>EN</option>
              <option value="es"    ${locale === "es"    ? "selected" : ""}>ES</option>
              <option value="pt-BR" ${locale === "pt-BR" ? "selected" : ""}>PT-BR</option>
              <option value="fr"    ${locale === "fr"    ? "selected" : ""}>FR</option>
              <option value="de"    ${locale === "de"    ? "selected" : ""}>DE</option>
              <option value="it"    ${locale === "it"    ? "selected" : ""}>IT</option>
              <option value="nl"    ${locale === "nl"    ? "selected" : ""}>NL</option>
            </select>
          </label>
          <a href="#login" class="mk-btn mk-btn-secondary mk-btn-sm" data-i18n="login">${t("login")}</a>
          <a href="#trial" class="mk-btn mk-btn-primary  mk-btn-sm" data-i18n="trial">${t("trial")}</a>
        </div>
      </div>
    </div>`;
  document.body.insertBefore(nav, document.body.firstChild);

  // wire up language select
  const sel = document.getElementById("mk-lang-select");
  sel.value = locale;
  sel.addEventListener("change", () => setLocale(sel.value));

  // sticky scroll detect
  window.addEventListener("scroll", () => {
    nav.classList.toggle("is-scrolled", window.scrollY > 40);
  });

  // theme toggle
  const buttons = nav.querySelectorAll("[data-theme]");
  const apply = (t) => {
    document.body.classList.toggle("gs-light", t === "light");
    buttons.forEach(b => b.classList.toggle("is-active", b.dataset.theme === t));
    try { localStorage.setItem("gs-theme", t); } catch {}
  };
  buttons.forEach(b => b.addEventListener("click", () => apply(b.dataset.theme)));
  try {
    const saved = localStorage.getItem("gs-theme");
    if (saved) apply(saved);
  } catch {}

  // ── FOOTER ─────────────────────────────────────────────────────
  const cols = [
    { key: "product",      items: ["Member CRM","Class booking","Kiosk","POS","Reporting"] },
    { key: "solutionsCol", items: ["Independent gyms","Boutique studios","Multi-location","Strength & conditioning"] },
    { key: "resourcesCol", items: ["Help centre","Customer stories","Pricing","Status"] },
    { key: "company",      items: ["About","Careers","Contact","Legal"] },
  ];
  const footer = document.createElement("footer");
  footer.className = "mk-footer";
  footer.innerHTML = `
    <div class="mk-container">
      <div class="mk-footer-grid">
        <div>
          <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software" style="height:36px"/>
          <p data-i18n="tagline" style="margin-top:14px;color:var(--gs-muted);font-size:14px;line-height:1.55;max-width:320px">
            ${t("tagline")}
          </p>
        </div>
        ${cols.map(c => `
          <div class="mk-footer-col">
            <h4 data-i18n="${c.key}">${t(c.key)}</h4>
            <ul>${c.items.map(i => `<li><a href="#${i.toLowerCase().replace(/\s+/g,'-')}">${i}</a></li>`).join("")}</ul>
          </div>`).join("")}
      </div>
      <div class="mk-footer-bottom">
        <span>© ${new Date().getFullYear()} gyms.software</span>
        <span data-i18n="copyright">${t("copyright")}</span>
      </div>
    </div>`;
  document.body.appendChild(footer);

  // Stamp every relative internal link with the current ?lang= so navigation
  // between pages preserves locale.
  document.querySelectorAll("a[href]").forEach(a => {
    const href = a.getAttribute("href");
    if (!href || /^(#|mailto:|tel:|https?:|\/\/)/.test(href)) return;
    try {
      const u = new URL(href, location.href);
      u.searchParams.set("lang", locale);
      a.setAttribute("href", u.pathname + u.search + u.hash);
    } catch {}
  });

  applyI18n();
})();
