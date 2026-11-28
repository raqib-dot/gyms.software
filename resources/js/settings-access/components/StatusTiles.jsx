import React from 'react';
import { Activity, Fingerprint, Monitor, Radio, ShieldCheck } from 'lucide-react';
import { Spark } from './ui.jsx';

const ICONS = {
    shield: ShieldCheck,
    monitor: Monitor,
    fingerprint: Fingerprint,
    radio: Radio,
    activity: Activity,
};

export default function StatusTiles({ tiles = [] }) {
    return (
        <div className="ga-tiles">
            {tiles.map((tile) => {
                const Icon = ICONS[tile.icon] ?? Activity;

                return (
                    <article key={tile.key} className={`ga-tile is-${tile.tone}`}>
                        <span className="ga-tile-mark" aria-hidden="true">
                            <Icon size={19} />
                        </span>

                        <div className="ga-tile-body">
                            <p className="ga-tile-label">{tile.label}</p>
                            <p className="ga-tile-value">{tile.value}</p>
                            <p className="ga-tile-note">{tile.note}</p>
                        </div>

                        <Spark series={tile.series} tone={tile.tone} label={tile.seriesLabel} />
                    </article>
                );
            })}
        </div>
    );
}
