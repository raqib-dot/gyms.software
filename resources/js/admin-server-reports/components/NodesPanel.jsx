import React, { useMemo, useState } from 'react';
import { ChevronLeft, ChevronRight, Search, Server } from 'lucide-react';
import { formatPct } from '../formatters';

const PAGE_SIZE = 8;

const stateLabel = { online: 'Online', warning: 'Warning', offline: 'Offline' };

const loadTone = (pct) => {
    if (pct == null) {
        return 'none';
    }
    if (pct >= 90) {
        return 'risk';
    }
    if (pct >= 75) {
        return 'warn';
    }
    return 'good';
};

export default function NodesPanel({ nodes, selectedId, onSelect }) {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(0);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();
        if (!term) {
            return nodes;
        }
        return nodes.filter((node) => [node.name, node.region, node.host]
            .some((field) => field && field.toLowerCase().includes(term)));
    }, [nodes, search]);

    const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
    const safePage = Math.min(page, pageCount - 1);
    const visible = filtered.slice(safePage * PAGE_SIZE, safePage * PAGE_SIZE + PAGE_SIZE);
    const rangeStart = filtered.length === 0 ? 0 : safePage * PAGE_SIZE + 1;
    const rangeEnd = Math.min(filtered.length, (safePage + 1) * PAGE_SIZE);

    return (
        <section className="asr-card asr-panel asr-nodes-panel">
            <div className="asr-panel-head">
                <h2>Nodes</h2>
                <label className="asr-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder="Search nodes…"
                        value={search}
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setPage(0);
                        }}
                        aria-label="Search nodes"
                    />
                </label>
            </div>

            <div className="asr-table-scroll">
                <table className="asr-nodes-table">
                    <thead>
                        <tr>
                            <th scope="col">Node</th>
                            <th scope="col">Status</th>
                            <th scope="col">Region</th>
                            <th scope="col">Load</th>
                            <th scope="col">Issues</th>
                        </tr>
                    </thead>
                    <tbody>
                        {visible.map((node) => (
                            <tr
                                key={node.id}
                                className={node.id === selectedId ? 'is-selected' : ''}
                                onClick={() => onSelect(node.id)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter' || event.key === ' ') {
                                        event.preventDefault();
                                        onSelect(node.id);
                                    }
                                }}
                                tabIndex={0}
                                aria-selected={node.id === selectedId}
                            >
                                <td>
                                    <span className="asr-node-name">
                                        <span className="asr-node-icon" aria-hidden="true"><Server size={14} /></span>
                                        <span className="asr-node-name-text">
                                            <span title={node.name}>{node.name}</span>
                                            {node.isAdmin && <span className="asr-badge-primary">Primary</span>}
                                        </span>
                                    </span>
                                </td>
                                <td>
                                    <span className={`asr-state asr-state-${node.state}`}>
                                        <span className="asr-state-dot" aria-hidden="true" />
                                        {stateLabel[node.state] ?? node.state}
                                    </span>
                                </td>
                                <td className="asr-cell-muted">{node.region ?? '—'}</td>
                                <td>
                                    {node.cpuPct != null ? (
                                        <span className="asr-load">
                                            <span>{formatPct(node.cpuPct, 0)}</span>
                                            <span className={`asr-load-bar tone-${loadTone(node.cpuPct)}`}>
                                                <span style={{ width: `${Math.min(100, node.cpuPct)}%` }} />
                                            </span>
                                        </span>
                                    ) : (
                                        <span className="asr-cell-muted">—</span>
                                    )}
                                </td>
                                <td>
                                    <span className={`asr-issues${node.issues > 0 ? ' has-issues' : ''}`}>{node.issues}</span>
                                </td>
                            </tr>
                        ))}
                        {visible.length === 0 && (
                            <tr>
                                <td colSpan={5} className="asr-empty-cell">No nodes match this search.</td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="asr-table-footer">
                <span>Showing {rangeStart} to {rangeEnd} of {filtered.length} nodes</span>
                {pageCount > 1 && (
                    <span className="asr-pager">
                        <button
                            type="button"
                            onClick={() => setPage(Math.max(0, safePage - 1))}
                            disabled={safePage === 0}
                            aria-label="Previous page"
                        >
                            <ChevronLeft size={14} />
                        </button>
                        {Array.from({ length: pageCount }, (_, index) => (
                            <button
                                key={index}
                                type="button"
                                className={index === safePage ? 'is-active' : ''}
                                onClick={() => setPage(index)}
                            >
                                {index + 1}
                            </button>
                        ))}
                        <button
                            type="button"
                            onClick={() => setPage(Math.min(pageCount - 1, safePage + 1))}
                            disabled={safePage === pageCount - 1}
                            aria-label="Next page"
                        >
                            <ChevronRight size={14} />
                        </button>
                    </span>
                )}
            </div>
        </section>
    );
}
