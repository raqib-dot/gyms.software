/* global React, DashIcon */
const { useState: useStateOrd } = React;

function OrdersPage() {
  const [tab, setTab] = useStateOrd("all");

  const orders = [
    { id: "HW-4821", date: "2 May 2026",  items: [["Kiosk Pro tablet bundle",1],["SecuGen Hamster Pro 20",1]],
      subtotal: 489+79, ship_cost: 19, vat: 117.40, total: 704.40, ship: "DPD", track: "DP-7741-882", invoice: "INV-2104", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Sara Bennett", eta: "Delivered 4 May" },
    { id: "HW-4810", date: "28 Apr 2026", items: [["Stripe Terminal",1]],
      subtotal: 299, ship_cost: 19, vat: 63.60, total: 381.60, ship: "Royal Mail", track: "RM-AA-3318", invoice: "INV-2098", pay: "net30",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "transit", placed: "Joel Park", eta: "Arrives 20 May" },
    { id: "HW-4805", date: "20 Apr 2026", items: [["OTG fingerprint reader",3],["Kiosk wall enclosure",1]],
      subtotal: 147+89, ship_cost: 19, vat: 51.00, total: 306.00, ship: "DPD", track: "DP-7710-219", invoice: "INV-2090", pay: "net30",
      address: "Iron Paradise, Hackney Wick, London E9 5LN", status: "transit", placed: "Sara Bennett", eta: "Arrives 22 May" },
    { id: "HW-4710", date: "14 Apr 2026", items: [["Epson TM-T20III",2],["POS cash drawer",1]],
      subtotal: 189*2+69, ship_cost: 19, vat: 93.20, total: 559.20, ship: "DPD", track: "DP-7635-104", invoice: "INV-2076", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Sara Bennett", eta: "Delivered 16 Apr" },
    { id: "HW-4665", date: "30 Mar 2026", items: [["Kiosk Mini bundle",1]],
      subtotal: 299, ship_cost: 19, vat: 63.60, total: 381.60, ship: "DPD", track: "DP-7501-330", invoice: "INV-2058", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Joel Park", eta: "Delivered 1 Apr" },
    { id: "HW-4581", date: "8 Mar 2026",  items: [["Stripe Terminal",1]],
      subtotal: 299, ship_cost: 19, vat: 63.60, total: 381.60, ship: "Royal Mail", track: "RM-XB-9921", invoice: "INV-2031", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Sara Bennett", eta: "Delivered 11 Mar" },
    { id: "HW-4520", date: "1 Mar 2026",  items: [["SecuGen Hamster Pro 20",2]],
      subtotal: 158, ship_cost: 19, vat: 35.40, total: 212.40, ship: "DPD", track: "DP-7340-018", invoice: "INV-2014", pay: "paid",
      address: "Iron Paradise, Hackney Wick, London E9 5LN", status: "delivered", placed: "Joel Park", eta: "Delivered 3 Mar" },
    { id: "HW-4480", date: "20 Feb 2026", items: [["OTG fingerprint reader",3]],
      subtotal: 147, ship_cost: 19, vat: 33.20, total: 199.20, ship: "DPD", track: "DP-7280-552", invoice: "INV-1992", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Sara Bennett", eta: "Delivered 22 Feb" },
    { id: "HW-4392", date: "10 Feb 2026", items: [["Kiosk Pro tablet bundle",2]],
      subtotal: 978, ship_cost: 19, vat: 199.40, total: 1196.40, ship: "DPD", track: "DP-7191-117", invoice: "INV-1971", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Sara Bennett", eta: "Delivered 13 Feb" },
    { id: "HW-4310", date: "28 Jan 2026", items: [["Honeywell Voyager",1]],
      subtotal: 109, ship_cost: 19, vat: 25.60, total: 153.60, ship: "Royal Mail", track: "RM-RT-7765", invoice: "INV-1948", pay: "refunded",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "returned", placed: "Joel Park", eta: "Refunded 8 Feb", note: "Wrong barcode standard" },
    { id: "HW-4255", date: "20 Jan 2026", items: [["QR code scanner stand",2]],
      subtotal: 238, ship_cost: 19, vat: 51.40, total: 308.40, ship: "DPD", track: "DP-6982-401", invoice: "INV-1922", pay: "paid",
      address: "Iron Paradise, Hackney Wick, London E9 5LN", status: "delivered", placed: "Sara Bennett", eta: "Delivered 22 Jan" },
    { id: "HW-4180", date: "12 Jan 2026", items: [["Star TSP100IIIBI",1]],
      subtotal: 219, ship_cost: 19, vat: 47.60, total: 285.60, ship: "Royal Mail", track: "RM-FK-8801", invoice: "INV-1899", pay: "paid",
      address: "Iron Paradise, 14 Brick Ln, London E1 6RF", status: "delivered", placed: "Joel Park", eta: "Delivered 15 Jan" },
  ];

  const tabs = [
    { id: "all",       l: "All orders", c: orders.length },
    { id: "transit",   l: "In transit", c: orders.filter(o => o.status === "transit").length },
    { id: "delivered", l: "Delivered",  c: orders.filter(o => o.status === "delivered").length },
    { id: "returned",  l: "Returned",   c: orders.filter(o => o.status === "returned").length },
  ];
  const filtered = tab === "all" ? orders : orders.filter(o => o.status === tab);

  const totalSpent  = orders.reduce((a, b) => a + b.total, 0);
  const ordersTotal = orders.length;
  const inTransit   = orders.filter(o => o.status === "transit").length;

  const statusPill = (s) => {
    if (s === "delivered") return <span className="app-pill app-pill-good">Delivered</span>;
    if (s === "transit")   return <span className="app-pill" style={{background:"#eff6ff",color:"#1d4ed8"}}>In transit</span>;
    if (s === "returned")  return <span className="app-pill app-pill-warn">Returned</span>;
    return <span className="app-pill app-pill-muted">—</span>;
  };

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Orders this year</span>
            <div className="app-metric-icon"><DashIcon name="receipt" size={16}/></div>
          </div>
          <div className="app-metric-value">{ordersTotal}</div>
          <span className="app-metric-delta app-delta-up">↗ Across two locations</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Total spent</span>
            <div className="app-metric-icon"><DashIcon name="credit-card" size={16}/></div>
          </div>
          <div className="app-metric-value">£{totalSpent.toLocaleString()}</div>
          <span className="app-metric-delta">VAT included · invoiced</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">In transit</span>
            <div className="app-metric-icon"><DashIcon name="zap" size={16}/></div>
          </div>
          <div className="app-metric-value">{inTransit}</div>
          <span className="app-metric-delta app-delta-up">↗ Both arriving this week</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg delivery time</span>
            <div className="app-metric-icon"><DashIcon name="clock" size={16}/></div>
          </div>
          <div className="app-metric-value">2.4d</div>
          <span className="app-metric-delta app-delta-up">↗ Under target 3d</span>
        </div>
      </div>

      <div className="app-filter-bar">
        <div className="app-filter-search">
          <DashIcon name="search" size={14}/>
          <input placeholder="Search by order ID, item, recipient…" />
        </div>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Date range</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Placed by</button>
        <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Export</button>
        <a href="hardware.html" className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>Place new order</a>
      </div>

      <div className="app-segments">
        {tabs.map(t => (
          <button key={t.id}
            className={"app-chip" + (tab === t.id ? " is-active" : "")}
            onClick={() => setTab(t.id)}>
            {t.l}<span className="app-chip-count">{t.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", color: "#6b7280", fontSize: 13, fontWeight: 600 }}>
          Showing {filtered.length} of {orders.length}
        </span>
      </div>

      <div className="app-card" style={{ padding: 0 }}>
        <table className="app-table">
          <thead>
            <tr>
              <th>Order</th>
              <th>Date</th>
              <th>Items</th>
              <th>Placed by</th>
              <th>Ship to</th>
              <th>Tracking</th>
              <th>Invoice</th>
              <th>Payment</th>
              <th style={{ textAlign: "right" }}>Total</th>
              <th>Status</th>
              <th style={{ width: 40 }}></th>
            </tr>
          </thead>
          <tbody>
            {filtered.map(o => {
              const payPill = o.pay === "paid"     ? <span className="app-pill app-pill-good">Paid</span>
                            : o.pay === "net30"    ? <span className="app-pill app-pill-warn">Net 30</span>
                            : o.pay === "refunded" ? <span className="app-pill app-pill-muted">Refunded</span>
                            : <span className="app-pill app-pill-muted">—</span>;
              return (
                <tr key={o.id}>
                  <td>
                    <div style={{ fontFamily: "var(--gs-font-mono)", fontSize: 13, fontWeight: 700 }}>{o.id}</div>
                    <div className="app-member-meta" style={{ fontFamily: "var(--gs-font-mono)" }}>{o.eta}</div>
                    {o.note && <div style={{ fontSize: 11, color: "#b91c1c", marginTop: 2 }}>{o.note}</div>}
                  </td>
                  <td style={{ color: "#6b7280" }}>{o.date}</td>
                  <td>
                    {o.items.map(([name, qty], i) => (
                      <div key={i} style={{ fontSize: 13, color: "#111827", fontWeight: 600, lineHeight: 1.45 }}>
                        <span style={{ color: "#6b7280", fontWeight: 700, marginRight: 4 }}>{qty}×</span>
                        {name}
                      </div>
                    ))}
                  </td>
                  <td style={{ color: "#6b7280" }}>{o.placed}</td>
                  <td style={{ color: "#6b7280", fontSize: 12, maxWidth: 180, lineHeight: 1.4 }}>{o.address}</td>
                  <td>
                    <div style={{ fontSize: 11.5, color: "#9ca3af", fontWeight: 700 }}>{o.ship}</div>
                    <div style={{ fontFamily: "var(--gs-font-mono)", fontSize: 12, color: "#1d4ed8", fontWeight: 700 }}>{o.track}</div>
                  </td>
                  <td>
                    <a href="#invoice" style={{ fontFamily: "var(--gs-font-mono)", fontSize: 12, fontWeight: 700, color: "#1d4ed8" }}>{o.invoice}</a>
                  </td>
                  <td>{payPill}</td>
                  <td style={{ textAlign: "right" }}>
                    <div style={{ fontFamily: "var(--gs-font-display)", fontWeight: 800, fontSize: 15, letterSpacing: "-0.01em" }}>
                      £{o.total.toLocaleString(undefined, { minimumFractionDigits: 2 })}
                    </div>
                    <div style={{ fontSize: 11, color: "#9ca3af", fontWeight: 600 }}>
                      £{o.subtotal} + £{o.ship_cost} ship + £{o.vat.toFixed(2)} VAT
                    </div>
                  </td>
                  <td>{statusPill(o.status)}</td>
                  <td>
                    <button className="app-btn app-btn-ghost" style={{ padding: 6 }}>
                      <DashIcon name="more-horizontal" size={16}/>
                    </button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        <div style={{ padding: "12px 16px", borderTop: "1px solid #f3f4f6", display: "flex", justifyContent: "space-between", color: "#6b7280", fontSize: 13 }}>
          <span>Showing 1–{filtered.length} of {orders.length}</span>
          <div style={{ display: "flex", gap: 6 }}>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>← Prev</button>
            <button className="app-btn app-btn-secondary" style={{ padding: "4px 10px" }}>1</button>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>Next →</button>
          </div>
        </div>
      </div>
    </>
  );
}

window.OrdersPage = OrdersPage;
