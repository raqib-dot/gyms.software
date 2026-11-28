/* global React, DashIcon */

function Sparkline({ data, up = true, w = 120, h = 32 }) {
  const max = Math.max(...data), min = Math.min(...data);
  const range = Math.max(1, max - min);
  const xs = data.map((_, i) => (i * w) / (data.length - 1));
  const ys = data.map(v => h - ((v - min) / range) * (h - 4) - 2);
  const points = xs.map((x, i) => `${x.toFixed(1)},${ys[i].toFixed(1)}`).join(" ");
  const area = `M ${points.split(" ").join(" L ")} L ${w},${h} L 0,${h} Z`;
  const color = up ? "#10b981" : "#ef4444";
  const id = "spk-" + Math.floor(Math.random() * 1e6);
  return (
    <svg viewBox={`0 0 ${w} ${h}`} preserveAspectRatio="none" width="100%" height={h}>
      <defs>
        <linearGradient id={id} x1="0" x2="0" y1="0" y2="1">
          <stop offset="0%"   stopColor={color} stopOpacity="0.22"/>
          <stop offset="100%" stopColor={color} stopOpacity="0"/>
        </linearGradient>
      </defs>
      <path d={area} fill={`url(#${id})`} />
      <polyline points={points} fill="none" stroke={color} strokeWidth="1.8" strokeLinejoin="round"/>
    </svg>
  );
}

function MetricCards({ range = "30d" }) {
  // Tiny stub variation so range changes feel real
  const mult = range === "today" ? 0.05 : range === "7d" ? 0.3 : range === "30d" ? 1 : range === "qtd" ? 2.8 : 9.2;
  const fmt = (n, prefix = "", suffix = "") => prefix + Math.round(n).toLocaleString() + suffix;

  const metrics = [
    { label: "Active members", value: "2,481", delta: "+128 vs last", up: true,  icon: "users",
      spark: [2200,2230,2255,2280,2295,2320,2340,2360,2380,2410,2430,2450,2470,2481] },
    { label: "Revenue",          value: fmt(48920 * (range === "today" ? 0.04 : range === "7d" ? 0.25 : 1), "£"),
      delta: "+12.4% vs last", up: true, icon: "trending-up",
      spark: [38,40,39,42,44,43,46,48,47,50,52,49,51,54] },
    { label: "Check-ins",       value: fmt(614 * mult), delta: "+9% on avg", up: true, icon: "fingerprint",
      spark: [420,460,510,540,520,580,610,590,640,620,660,690,710,720] },
    { label: "At-risk members", value: "37", delta: "+4 since Mon", up: false, icon: "alert-circle",
      spark: [22,23,25,27,26,28,30,32,33,32,34,35,36,37] },
  ];
  return (
    <div className="app-metric-grid">
      {metrics.map(m => (
        <div key={m.label} className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">{m.label}</span>
            <div className="app-metric-icon"><DashIcon name={m.icon} size={16}/></div>
          </div>
          <div className="app-metric-value">{m.value}</div>
          <span className={"app-metric-delta " + (m.up ? "app-delta-up" : "app-delta-down")}>
            <span style={{ fontSize: 14, lineHeight: 1 }}>{m.up ? "↗" : "↘"}</span>
            {m.delta}
          </span>
          <div className="app-metric-spark">
            <Sparkline data={m.spark} up={m.up} />
          </div>
        </div>
      ))}
    </div>
  );
}

window.Sparkline = Sparkline;
window.MetricCards = MetricCards;
