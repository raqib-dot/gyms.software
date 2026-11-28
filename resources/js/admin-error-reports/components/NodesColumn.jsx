import React, { useState } from 'react';
import { formatNumber } from '../formatters';

const VISIBLE_NODES = 8;

const dotClass = (node) => {
    if (node.isAdminNode) {
        return 'is-admin';
    }
    if (!node.online) {
        return 'is-offline';
    }
    return node.health === 'degraded' ? 'is-degraded' : 'is-online';
};

export default function NodesColumn({ nodes, selectedUuid, onSelect }) {
    const [expanded, setExpanded] = useState(false);

    const shown = expanded ? nodes : nodes.slice(0, VISIBLE_NODES);
    const hiddenCount = nodes.length - shown.length;

    return (
        <aside className="aer-col aer-col-nodes">
            <div className="aer-col-head">Nodes</div>
            <div className="aer-col-body">
                {shown.map((node) => (
                    <button
                        key={node.uuid}
                        type="button"
                        className={`aer-node-row${node.uuid === selectedUuid ? ' is-selected' : ''}`}
                        onClick={() => onSelect(node.uuid)}
                    >
                        <span className={`aer-node-dot ${dotClass(node)}`} aria-hidden="true" />
                        <span className="aer-node-name">{node.name}</span>
                        <span className="aer-node-count">
                            {node.errorCount == null ? '—' : formatNumber(node.errorCount)}
                        </span>
                    </button>
                ))}
                {nodes.length === 0 && <p className="aer-col-empty">No nodes.</p>}
                {hiddenCount > 0 && (
                    <button type="button" className="aer-col-more" onClick={() => setExpanded(true)}>
                        + {hiddenCount} more node{hiddenCount === 1 ? '' : 's'}
                    </button>
                )}
                {expanded && nodes.length > VISIBLE_NODES && (
                    <button type="button" className="aer-col-more" onClick={() => setExpanded(false)}>
                        Show fewer nodes
                    </button>
                )}
            </div>
        </aside>
    );
}
