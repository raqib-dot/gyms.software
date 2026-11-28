/* global React, DashIcon */
const { useState: useStateHw } = React;

function HardwarePage() {
  const [cat, setCat] = useStateHw("all");
  const [cart, setCart] = useStateHw({
    "kiosk-pro": { qty: 1, product: null },
    "fp-secugen": { qty: 2, product: null },
  });

  const products = [
    { id: "kiosk-pro", cat: "Kiosks",        name: "Kiosk Pro tablet bundle",
      desc: "10.5\" Android tablet · wall mount · pre-imaged with the Gyms Software kiosk OS",
      price: 489, ship: "Ships in 3 days", stock: "in" },
    { id: "kiosk-mini", cat: "Kiosks",       name: "Kiosk Mini bundle",
      desc: "8\" Android tablet · counter stand · lockdown mode pre-enabled",
      price: 299, ship: "Ships in 3 days", stock: "in" },
    { id: "fp-secugen", cat: "Readers",      name: "SecuGen Hamster Pro 20",
      desc: "USB fingerprint reader · 500 dpi · Linux & Android certified",
      price: 79,  ship: "Ships in 1 day", stock: "in" },
    { id: "fp-otg",    cat: "Readers",       name: "OTG fingerprint reader",
      desc: "Plug-and-play USB-C reader · works on any kiosk tablet",
      price: 49,  ship: "Ships in 1 day", stock: "low" },
    { id: "qr-stand",  cat: "Readers",       name: "QR code scanner stand",
      desc: "Hands-free QR pedestal · scans from member phone in <1 sec",
      price: 119, ship: "Ships in 3 days", stock: "in" },
    { id: "printer-epson", cat: "Printers",  name: "Epson TM-T20III receipt printer",
      desc: "USB + Ethernet · 80mm thermal · auto-cutter · ships with paper",
      price: 189, ship: "Ships in 5 days", stock: "in" },
    { id: "printer-star", cat: "Printers",   name: "Star TSP100IIIBI Bluetooth",
      desc: "Wireless thermal · pairs to the POS terminal in 30 sec",
      price: 219, ship: "Ships in 5 days", stock: "low" },
    { id: "card-reader", cat: "Payments",    name: "Stripe Terminal — BBPOS WisePOS E",
      desc: "Contactless + chip + swipe · Stripe-managed · 24-hr battery",
      price: 299, ship: "Ships in 3 days", stock: "in" },
    { id: "kiosk-frame", cat: "Accessories", name: "Kiosk wall enclosure",
      desc: "VESA-mount steel enclosure · cable channel · fits Kiosk Pro & Mini",
      price: 89,  ship: "Ships in 3 days", stock: "in" },
    { id: "cash-drawer", cat: "Accessories", name: "POS cash drawer",
      desc: "Heavy-duty 5-bill / 8-coin tray · connects via receipt printer",
      price: 69,  ship: "Ships in 3 days", stock: "in" },
    { id: "barcode-scanner", cat: "Accessories", name: "Honeywell Voyager barcode scanner",
      desc: "USB · 1D + 2D · for POS retail with SKU support",
      price: 109, ship: "Ships in 3 days", stock: "out" },
    { id: "spare-tablet", cat: "Kiosks",     name: "Replacement tablet (Kiosk Pro)",
      desc: "Bare 10.5\" tablet only — no mount · same pre-imaged OS",
      price: 329, ship: "Ships in 3 days", stock: "in" },
  ];

  const cats = [
    { id: "all",         l: "All hardware",   c: products.length },
    { id: "Kiosks",      l: "Kiosks",         c: products.filter(p => p.cat === "Kiosks").length },
    { id: "Readers",     l: "Readers",        c: products.filter(p => p.cat === "Readers").length },
    { id: "Printers",    l: "Printers",       c: products.filter(p => p.cat === "Printers").length },
    { id: "Payments",    l: "Card payments",  c: products.filter(p => p.cat === "Payments").length },
    { id: "Accessories", l: "Accessories",    c: products.filter(p => p.cat === "Accessories").length },
  ];
  const filtered = cat === "all" ? products : products.filter(p => p.cat === cat);

  // Map cat → icon name
  const catIcon = {
    Kiosks: "qr-code", Readers: "fingerprint", Printers: "receipt",
    Payments: "credit-card", Accessories: "settings",
  };

  // Cart helpers
  const cartItems = Object.entries(cart)
    .filter(([, v]) => v.qty > 0)
    .map(([id, v]) => ({ ...products.find(p => p.id === id), qty: v.qty }));
  const addToCart = (id) => {
    setCart(c => ({ ...c, [id]: { qty: (c[id]?.qty || 0) + 1 } }));
  };
  const setQty = (id, qty) => {
    setCart(c => {
      const next = { ...c };
      if (qty <= 0) delete next[id]; else next[id] = { qty };
      return next;
    });
  };

  const subtotal = cartItems.reduce((a, it) => a + it.price * it.qty, 0);
  const shipping = cartItems.length ? 19 : 0;
  const vat = +(subtotal * 0.2).toFixed(2);
  const total = +(subtotal + shipping + vat).toFixed(2);

  const stockLabel = (s) => s === "in" ? "In stock" : s === "low" ? "Low stock" : "Out of stock";

  return (
    <>
      <div className="app-shop-hero">
        <div>
          <span className="app-shop-hero-eyebrow">Gyms Software hardware shop</span>
          <h2 className="app-shop-hero-title">Kit your front desk in one order.</h2>
          <p className="app-shop-hero-sub">
            Pre-imaged kiosks, fingerprint readers, printers, and Stripe terminals — all certified
            to work with your gym from the second you plug them in. Free EU + UK shipping over £500.
          </p>
        </div>
        <div className="app-shop-hero-actions">
          <button className="app-btn app-btn-secondary"><DashIcon name="receipt" size={14}/>Quote for a fit-out</button>
          <button className="app-btn app-btn-primary"><DashIcon name="message-circle" size={14}/>Talk to hardware</button>
        </div>
      </div>

      <div className="app-segments">
        {cats.map(c => (
          <button key={c.id}
            className={"app-chip" + (cat === c.id ? " is-active" : "")}
            onClick={() => setCat(c.id)}>
            {c.l}<span className="app-chip-count">{c.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <button className="app-chip"><DashIcon name="filter" size={12}/> Sort: Newest</button>
          <button className="app-chip"><DashIcon name="filter" size={12}/> Price</button>
        </span>
      </div>

      <div className="app-shop-layout">
        <div>
          <div className="app-product-grid">
            {filtered.map(p => (
              <div key={p.id} className="app-product">
                <div className="app-product-img">
                  <span className="app-product-cat">{p.cat}</span>
                  <span className={"app-product-stock " + (p.stock === "low" ? "is-low" : p.stock === "out" ? "is-out" : "")}>
                    {stockLabel(p.stock)}
                  </span>
                  <DashIcon name={catIcon[p.cat] || "settings"} size={56}/>
                </div>
                <div className="app-product-body">
                  <div className="app-product-name">{p.name}</div>
                  <div className="app-product-meta">{p.desc}</div>
                  <div style={{ fontSize: 11.5, color: "#1d4ed8", fontWeight: 700, display: "flex", alignItems: "center", gap: 5 }}>
                    <DashIcon name="zap" size={11}/> {p.ship}
                  </div>
                  <div className="app-product-price">
                    <span style={{ fontSize: 13, color: "#6b7280", fontWeight: 700 }}>£</span>
                    <span className="app-product-price-v">{p.price}</span>
                    <span className="app-product-price-l">+ VAT</span>
                  </div>
                  <div className="app-product-actions">
                    <button className="app-btn app-btn-ghost"><DashIcon name="more-horizontal" size={12}/>Details</button>
                    <button className="app-btn app-btn-primary" disabled={p.stock === "out"}
                            onClick={() => addToCart(p.id)}>
                      <DashIcon name="plus" size={12}/>{p.stock === "out" ? "Out" : "Add"}
                    </button>
                  </div>
                </div>
              </div>
            ))}
          </div>
        </div>

        <aside className="app-cart">
          <div className="app-cart-head">
            <span className="app-cart-title">Your order</span>
            <span className="app-cart-count">{cartItems.length} item{cartItems.length === 1 ? "" : "s"}</span>
          </div>
          {cartItems.length === 0 ? (
            <div className="app-cart-empty">
              <div><DashIcon name="receipt" size={28}/></div>
              No items yet — add hardware from the catalogue.
            </div>
          ) : (
            <>
              <div className="app-cart-body">
                {cartItems.map(it => (
                  <div key={it.id} className="app-cart-row">
                    <div className="app-cart-thumb"><DashIcon name={catIcon[it.cat] || "settings"} size={22}/></div>
                    <div style={{ minWidth: 0 }}>
                      <div className="app-cart-name">{it.name}</div>
                      <div className="app-cart-meta">{it.cat} · £{it.price} ea</div>
                      <div style={{ display: "flex", alignItems: "center", gap: 8, marginTop: 6 }}>
                        <div className="app-cart-qty">
                          <button onClick={() => setQty(it.id, it.qty - 1)}>−</button>
                          <span className="app-cart-qty-v">{it.qty}</span>
                          <button onClick={() => setQty(it.id, it.qty + 1)}>+</button>
                        </div>
                      </div>
                    </div>
                    <div className="app-cart-row-price">£{(it.price * it.qty).toLocaleString()}</div>
                  </div>
                ))}
              </div>
              <div className="app-cart-foot">
                <div className="app-cart-row-totals">
                  <span>Subtotal</span><strong>£{subtotal.toLocaleString()}</strong>
                </div>
                <div className="app-cart-row-totals">
                  <span>Shipping</span><strong>£{shipping}</strong>
                </div>
                <div className="app-cart-row-totals">
                  <span>VAT (20%)</span><strong>£{vat.toLocaleString()}</strong>
                </div>
                <div className="app-cart-row-totals is-grand">
                  <span>Total due</span><strong>£{total.toLocaleString()}</strong>
                </div>
                <div className="app-cart-actions">
                  <button className="app-btn app-btn-secondary">Save quote</button>
                  <button className="app-btn app-btn-primary">
                    Checkout <DashIcon name="arrow-up-right" size={14}/>
                  </button>
                </div>
                <div style={{ fontSize: 11.5, color: "#6b7280", fontWeight: 600, textAlign: "center", marginTop: 4 }}>
                  Charged to your gyms.software invoice · pay on net 30
                </div>
              </div>
            </>
          )}
        </aside>
      </div>
    </>
  );
}

window.HardwarePage = HardwarePage;
