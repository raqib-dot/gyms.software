/* global React */
const { useState, useEffect } = React;

function TopNav({ theme, onToggleTheme }) {
  const [scrolled, setScrolled] = useState(false);
  const [locale, setLocaleState] = useState(() => (window.MkI18n ? window.MkI18n.locale : "en"));

  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 40);
    window.addEventListener("scroll", onScroll);
    const onLoc = (e) => setLocaleState(e.detail.locale);
    window.addEventListener("mk:locale-changed", onLoc);
    return () => {
      window.removeEventListener("scroll", onScroll);
      window.removeEventListener("mk:locale-changed", onLoc);
    };
  }, []);

  const t = (k) => (window.MkI18n ? window.MkI18n.t(k) : k);
  const change = (next) => {
    if (window.MkI18n) window.MkI18n.setLocale(next);
  };

  const links = [
    { id: "solutions", href: "solutions.html" },
    { id: "features",  href: "features.html"  },
    { id: "pricing",   href: "pricing.html"   },
    { id: "customers", href: "customers.html" },
    { id: "resources", href: "resources.html" },
  ];

  // append ?lang=<locale> to internal nav links so navigating to a sub-page keeps locale
  const lang = locale && locale !== "en" ? `?lang=${locale}` : "";

  return (
    <nav className={"mk-nav" + (scrolled ? " is-scrolled" : "")}>
      <div className="mk-container">
        <div className="mk-nav-row">
          <a className="mk-nav-logo" href={"index.html" + lang}>
            <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software" />
          </a>
          <div className="mk-nav-links">
            {links.map(l => (
              <a key={l.id} href={l.href + lang} className="mk-nav-link">{t(l.id)}</a>
            ))}
          </div>
          <div className="mk-nav-actions">
            <div className="mk-theme-toggle" role="group" aria-label="theme">
              <button onClick={() => onToggleTheme("dark")} className={theme === "dark" ? "is-active" : ""}>Dark</button>
              <button onClick={() => onToggleTheme("light")} className={theme === "light" ? "is-active" : ""}>Light</button>
            </div>
            <label className="mk-lang" aria-label="Language">
              <span className="mk-lang-icon" aria-hidden="true">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                  <circle cx="12" cy="12" r="10" />
                  <line x1="2" y1="12" x2="22" y2="12" />
                  <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z" />
                </svg>
              </span>
              <select autoComplete="off" value={locale} onChange={(e) => change(e.target.value)}>
                <option value="en">EN</option>
                <option value="es">ES</option>
                <option value="pt-BR">PT-BR</option>
                <option value="fr">FR</option>
                <option value="de">DE</option>
                <option value="it">IT</option>
                <option value="nl">NL</option>
              </select>
            </label>
            <a href="#login" className="mk-btn mk-btn-secondary" style={{ minHeight: 38, padding: "0 14px", fontSize: 13 }}>{t("login")}</a>
            <a href="#trial" className="mk-btn mk-btn-primary"   style={{ minHeight: 38, padding: "0 14px", fontSize: 13 }}>{t("trial")}</a>
          </div>
        </div>
      </div>
    </nav>
  );
}

window.TopNav = TopNav;
