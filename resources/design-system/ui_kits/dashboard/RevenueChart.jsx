/* global React, DashIcon */
const { useState: useStateRC } = React;

function RevenueChart() {
  const [tab, setTab] = useStateRC("30d");
  // Hand-made path so we don't ship Recharts
  const dataSets = {
    "30d": [42, 48, 44, 51, 49, 55, 58, 53, 60, 64, 61, 68, 70, 65, 72, 76, 74, 81, 79, 84, 88, 86, 93, 91, 96, 98, 102, 100, 108, 112],
    "12m": [320, 340, 360, 380, 420, 410, 460, 480, 520, 540, 580, 620],
    "ytd": [320, 340, 380, 420, 480, 540, 600, 660, 720, 780, 840, 900].slice(0, new Date().getMonth() + 1),
  };
  const data = dataSets[tab];
  const w = 720, h = 240, pad = 32;
  const max = Math.max(...data);
  const xs = data.map((_, i) => pad + (i * (w - pad * 2)) / (data.length - 1));
  const ys = data.map(v => h - pad - (v / max) * (h - pad * 2 - 12));
  const points = xs.map((x, i) => `${x},${ys[i]}`).join(" ");
  const areaPath = `M ${pad},${h - pad} L ${points.replace(/ /g, " L ")} L ${w - pad},${h - pad} Z`;

  return (
    <div className="app-card" style={{ minHeight: 320 }}>
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Revenue</div>
          <div className="app-card-sub">Across memberships, classes, and POS</div>
        </div>
        <div className="app-chart-tabs">
          {["30d","12m","ytd"].map(t => (
            <button key={t} className={"app-chart-tab " + (tab === t ? "is-active" : "")} onClick={() => setTab(t)}>
              {t.toUpperCase()}
            </button>
          ))}
        </div>
      </div>
      <svg viewBox={`0 0 ${w} ${h}`} className="app-chart" preserveAspectRatio="none" width="100%">
        <defs>
          <linearGradient id="rev-fill" x1="0" x2="0" y1="0" y2="1">
            <stop offset="0%"   stopColor="#006bff" stopOpacity="0.18" />
            <stop offset="100%" stopColor="#006bff" stopOpacity="0" />
          </linearGradient>
        </defs>
        {/* horizontal grid */}
        {[0.25,0.5,0.75].map((g,i) => (
          <line key={i} x1={pad} x2={w-pad} y1={pad + (h-pad*2)*g} y2={pad + (h-pad*2)*g}
                stroke="#f1f5f9" strokeWidth="1"/>
        ))}
        <path d={areaPath} fill="url(#rev-fill)" />
        <polyline points={points} fill="none" stroke="#006bff" strokeWidth="2.5" strokeLinejoin="round" />
        {/* end dot */}
        <circle cx={xs[xs.length-1]} cy={ys[ys.length-1]} r="5" fill="#fff" stroke="#006bff" strokeWidth="2.5" />
      </svg>
    </div>
  );
}

window.RevenueChart = RevenueChart;
