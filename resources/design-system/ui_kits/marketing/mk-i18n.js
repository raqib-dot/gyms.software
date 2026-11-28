/* Tiny shared i18n module for marketing pages.
 * Exposes window.MkI18n = { locale, t, setLocale, SUPPORTED, I18N }.
 * Detects locale from ?lang= → localStorage → <html lang> → "en".
 * Used by:
 *   - mk-chrome.js (vanilla sub-pages)
 *   - TopNav.jsx   (React home page)
 */
(function () {
  const SUPPORTED = ["en", "es", "pt-BR", "fr", "de", "it", "nl"];
  const I18N = {
    en: {
      solutions:"Solutions", features:"Features", pricing:"Pricing",
      customers:"Customers", resources:"Resources",
      login:"Log in", trial:"Start 14-day trial", trialShort:"Start trial",
      product:"Product", solutionsCol:"Solutions", resourcesCol:"Resources", company:"Company",
      tagline:"The all-in-one gym platform — built for owners who'd rather run the gym than the software.",
      copyright:"Made for serious gym operators · UK · EU · US",
    },
    es: {
      solutions:"Soluciones", features:"Funciones", pricing:"Precios",
      customers:"Clientes", resources:"Recursos",
      login:"Iniciar sesión", trial:"Probar 14 días gratis", trialShort:"Empezar prueba",
      product:"Producto", solutionsCol:"Soluciones", resourcesCol:"Recursos", company:"Empresa",
      tagline:"La plataforma todo-en-uno para gimnasios — hecha para dueños que prefieren operar el gimnasio antes que el software.",
      copyright:"Hecho para operadores serios de gimnasios · UK · EU · US",
    },
    "pt-BR": {
      solutions:"Soluções", features:"Recursos", pricing:"Preços",
      customers:"Clientes", resources:"Recursos",
      login:"Entrar", trial:"Teste grátis de 14 dias", trialShort:"Iniciar teste",
      product:"Produto", solutionsCol:"Soluções", resourcesCol:"Recursos", company:"Empresa",
      tagline:"A plataforma tudo-em-um para academias — feita para donos que preferem operar a academia, não o software.",
      copyright:"Feito para operadores sérios de academias · UK · EU · US",
    },
    fr: {
      solutions:"Solutions", features:"Fonctionnalités", pricing:"Tarifs",
      customers:"Clients", resources:"Ressources",
      login:"Connexion", trial:"Essai gratuit 14 jours", trialShort:"Démarrer l'essai",
      product:"Produit", solutionsCol:"Solutions", resourcesCol:"Ressources", company:"Entreprise",
      tagline:"La plateforme tout-en-un pour salles de sport — pensée pour les gérants qui préfèrent gérer leur salle, pas leur logiciel.",
      copyright:"Conçu pour les opérateurs de salles sérieux · UK · EU · US",
    },
    de: {
      solutions:"Lösungen", features:"Funktionen", pricing:"Preise",
      customers:"Kunden", resources:"Ressourcen",
      login:"Anmelden", trial:"14 Tage kostenlos testen", trialShort:"Testen",
      product:"Produkt", solutionsCol:"Lösungen", resourcesCol:"Ressourcen", company:"Unternehmen",
      tagline:"Die All-in-One-Plattform fürs Fitnessstudio — gebaut für Betreiber, die lieber das Studio führen als die Software.",
      copyright:"Für ernsthafte Studiobetreiber · UK · EU · US",
    },
    it: {
      solutions:"Soluzioni", features:"Funzionalità", pricing:"Prezzi",
      customers:"Clienti", resources:"Risorse",
      login:"Accedi", trial:"Prova gratis 14 giorni", trialShort:"Inizia la prova",
      product:"Prodotto", solutionsCol:"Soluzioni", resourcesCol:"Risorse", company:"Azienda",
      tagline:"La piattaforma all-in-one per la palestra — pensata per chi vuole gestire la palestra, non il software.",
      copyright:"Pensato per gestori di palestre seri · UK · EU · US",
    },
    nl: {
      solutions:"Oplossingen", features:"Functies", pricing:"Prijzen",
      customers:"Klanten", resources:"Bronnen",
      login:"Inloggen", trial:"Probeer 14 dagen gratis", trialShort:"Start proef",
      product:"Product", solutionsCol:"Oplossingen", resourcesCol:"Bronnen", company:"Bedrijf",
      tagline:"Het alles-in-één gym-platform — gemaakt voor eigenaren die liever de sportschool runnen dan de software.",
      copyright:"Gemaakt voor serieuze sportschoolexploitanten · UK · EU · US",
    },
  };

  function detect() {
    try {
      const u = new URLSearchParams(location.search).get("lang");
      if (u && SUPPORTED.includes(u)) return u;
      const s = localStorage.getItem("gs-lang");
      if (s && SUPPORTED.includes(s)) return s;
    } catch {}
    const h = document.documentElement.lang;
    return SUPPORTED.includes(h) ? h : "en";
  }

  const state = { locale: detect() };
  document.documentElement.lang = state.locale;

  function t(key) {
    return (I18N[state.locale] && I18N[state.locale][key]) || I18N.en[key] || key;
  }

  function setLocale(next) {
    if (!SUPPORTED.includes(next)) return;
    state.locale = next;
    document.documentElement.lang = next;
    try { localStorage.setItem("gs-lang", next); } catch {}
    try {
      const u = new URL(location.href);
      u.searchParams.set("lang", next);
      history.replaceState({}, "", u.toString());
    } catch {}
    // Re-stamp internal links with new lang so cross-page navigation preserves it
    document.querySelectorAll("a[href]").forEach(a => {
      const href = a.getAttribute("href");
      if (!href || /^(#|mailto:|tel:|https?:|\/\/)/.test(href)) return;
      try {
        const u = new URL(href, location.href);
        u.searchParams.set("lang", next);
        a.setAttribute("href", u.pathname + u.search + u.hash);
      } catch {}
    });
    window.dispatchEvent(new CustomEvent("mk:locale-changed", { detail: { locale: next } }));
  }

  function stampLinks() {
    document.querySelectorAll("a[href]").forEach(a => {
      const href = a.getAttribute("href");
      if (!href || /^(#|mailto:|tel:|https?:|\/\/)/.test(href)) return;
      try {
        const u = new URL(href, location.href);
        u.searchParams.set("lang", state.locale);
        a.setAttribute("href", u.pathname + u.search + u.hash);
      } catch {}
    });
  }

  window.MkI18n = {
    SUPPORTED, I18N, t, setLocale, stampLinks,
    get locale() { return state.locale; },
    /**
     * Merge additional translations into the dictionary. Pass:
     *   { es: { "sol.hero.h1": "..." }, fr: { ... } }
     * Keys are flat namespaces (page-prefixed by convention).
     */
    register(extra) {
      for (const lang of Object.keys(extra || {})) {
        if (!I18N[lang]) I18N[lang] = {};
        Object.assign(I18N[lang], extra[lang]);
      }
    },
  };
})();
