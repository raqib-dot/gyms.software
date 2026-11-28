import React from 'react';

/**
 * Isometric server stack on a blue-violet gradient, as in the mockup hero.
 * Pure SVG so it needs no asset and follows the card's rounded corners.
 */
export default function ServerIllustration({ animated = false }) {
    return (
        <div className={`nld-illustration${animated ? ' is-animated' : ''}`} aria-hidden="true">
            <svg viewBox="0 0 220 300" width="100%" height="100%" preserveAspectRatio="xMidYMid slice">
                <defs>
                    <linearGradient id="nld-bg" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0%" stopColor="#7c5cff" />
                        <stop offset="55%" stopColor="#4f7bff" />
                        <stop offset="100%" stopColor="#1ea0ff" />
                    </linearGradient>
                    <linearGradient id="nld-top" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0%" stopColor="#c8d4ff" />
                        <stop offset="100%" stopColor="#8aa4ff" />
                    </linearGradient>
                    <linearGradient id="nld-left" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#5b6cff" />
                        <stop offset="100%" stopColor="#3641b8" />
                    </linearGradient>
                    <linearGradient id="nld-right" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#3f4fd8" />
                        <stop offset="100%" stopColor="#252d8f" />
                    </linearGradient>
                    <radialGradient id="nld-glow" cx="50%" cy="50%" r="50%">
                        <stop offset="0%" stopColor="#ffffff" stopOpacity="0.32" />
                        <stop offset="100%" stopColor="#ffffff" stopOpacity="0" />
                    </radialGradient>
                </defs>

                <rect width="220" height="300" fill="url(#nld-bg)" />
                <circle cx="110" cy="130" r="95" fill="url(#nld-glow)" />

                {/* main tower: 5 stacked slabs */}
                {[0, 1, 2, 3, 4].map((index) => {
                    const y = 176 - index * 22;
                    return (
                        <g key={index} className="nld-slab" style={{ '--i': index }}>
                            <polygon points={`110,${y - 24} 154,${y - 2} 110,${y + 20} 66,${y - 2}`} fill="url(#nld-top)" />
                            <polygon points={`66,${y - 2} 110,${y + 20} 110,${y + 34} 66,${y + 12}`} fill="url(#nld-left)" />
                            <polygon points={`110,${y + 20} 154,${y - 2} 154,${y + 12} 110,${y + 34}`} fill="url(#nld-right)" />
                            <circle cx="140" cy={y + 12} r="1.8" fill="#9ff0ff" opacity="0.95" />
                            <circle cx="146" cy={y + 9} r="1.8" fill="#9ff0ff" opacity="0.6" />
                        </g>
                    );
                })}

                {/* satellite blocks */}
                <g className="nld-slab" style={{ '--i': 5 }}>
                    <polygon points="44,214 74,229 44,244 14,229" fill="url(#nld-top)" />
                    <polygon points="14,229 44,244 44,256 14,241" fill="url(#nld-left)" />
                    <polygon points="44,244 74,229 74,241 44,256" fill="url(#nld-right)" />
                </g>
                <g className="nld-slab" style={{ '--i': 6 }}>
                    <polygon points="176,214 206,229 176,244 146,229" fill="url(#nld-top)" />
                    <polygon points="146,229 176,244 176,256 146,241" fill="url(#nld-left)" />
                    <polygon points="176,244 206,229 206,241 176,256" fill="url(#nld-right)" />
                </g>
                <g className="nld-slab" style={{ '--i': 7 }}>
                    <polygon points="110,236 140,251 110,266 80,251" fill="url(#nld-top)" />
                    <polygon points="80,251 110,266 110,278 80,263" fill="url(#nld-left)" />
                    <polygon points="110,266 140,251 140,263 110,278" fill="url(#nld-right)" />
                </g>

                {/* base plate */}
                <ellipse cx="110" cy="272" rx="92" ry="12" fill="#1b2a8a" opacity="0.28" />
            </svg>
        </div>
    );
}
