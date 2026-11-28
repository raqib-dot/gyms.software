import React, { useEffect, useRef, useState } from 'react';
import { Globe2 } from 'lucide-react';
import { fetchAdminNodes } from '../../services/superAdminDashboardApi';

export default function AdminNodeSelector({ api, value, onChange, compact = false }) {
    const [isOpen, setIsOpen] = useState(false);
    const [nodes, setNodes] = useState([{ id: null, name: 'Global (All Gyms)' }]);
    const [isLoading, setIsLoading] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        const controller = new AbortController();
        setIsLoading(true);

        fetchAdminNodes(api, controller.signal)
            .then((payload) => {
                setNodes(Array.isArray(payload?.nodes) && payload.nodes.length > 0 ? payload.nodes : [{ id: null, name: 'Global (All Gyms)' }]);
            })
            .catch(() => setNodes([{ id: null, name: 'Global (All Gyms)', description: 'Only global platform view is available' }]))
            .finally(() => setIsLoading(false));

        return () => controller.abort();
    }, [api]);

    useEffect(() => {
        const onPointerDown = (event) => {
            if (!rootRef.current?.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, []);

    const selected = nodes.find((node) => String(node.id ?? '') === String(value ?? '')) ?? nodes[0];
    const onlyGlobal = nodes.length === 1;

    return (
        <div className={`ad-node-selector ${compact ? 'is-compact' : ''}`} ref={rootRef}>
            <button
                type="button"
                className="ad-node-button"
                onClick={() => setIsOpen((open) => !open)}
                aria-expanded={isOpen}
                aria-haspopup="menu"
            >
                <Globe2 size={17} aria-hidden="true" />
                <span>
                    <small>Admin Node</small>
                    {selected?.name ?? 'Global (All Gyms)'}
                </span>
            </button>
            {isOpen && (
                <div className="ad-dropdown ad-node-menu" role="menu">
                    {isLoading ? (
                        <span className="ad-menu-note">Loading admin nodes...</span>
                    ) : (
                        nodes.map((node) => (
                            <button
                                type="button"
                                role="menuitemradio"
                                aria-checked={String(node.id ?? '') === String(value ?? '')}
                                className="ad-menu-item"
                                key={node.id ?? 'global'}
                                onClick={() => {
                                    onChange(node.id ?? null);
                                    setIsOpen(false);
                                }}
                            >
                                <span>{node.name}</span>
                                {node.description && <small>{node.description}</small>}
                            </button>
                        ))
                    )}
                    {onlyGlobal && !isLoading && (
                        <span className="ad-menu-note">Only global platform view is available.</span>
                    )}
                </div>
            )}
        </div>
    );
}
