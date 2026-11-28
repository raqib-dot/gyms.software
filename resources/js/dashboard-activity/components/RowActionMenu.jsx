import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ExternalLink, Eye } from 'lucide-react';

export default function RowActionMenu({ record, anchorRef, open, onClose, onViewDetails }) {
    const menuRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            if (!anchorRef.current || !menuRef.current) {
                return;
            }
            const rect = anchorRef.current.getBoundingClientRect();
            const width = menuRef.current.offsetWidth;
            const height = menuRef.current.offsetHeight;
            const gap = 6;
            const margin = 12;
            const roomBelow = window.innerHeight - rect.bottom - gap - margin;
            const flipUp = roomBelow < height && rect.top - gap - margin > height;
            const maxLeft = Math.max(margin, window.innerWidth - width - margin);

            setPosition({
                left: Math.min(Math.max(margin, rect.right - width), maxLeft),
                top: flipUp ? rect.top - gap - height : rect.bottom + gap,
            });
        };

        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);
        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open, anchorRef]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onDocumentMousedown = (event) => {
            if (!menuRef.current?.contains(event.target) && !anchorRef.current?.contains(event.target)) {
                onClose();
            }
        };
        const onKeydown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('mousedown', onDocumentMousedown);
        document.addEventListener('keydown', onKeydown);
        return () => {
            document.removeEventListener('mousedown', onDocumentMousedown);
            document.removeEventListener('keydown', onKeydown);
        };
    }, [open, onClose, anchorRef]);

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div className="dashboard-activity act-menu-layer">
            <div
                ref={menuRef}
                className="act-row-menu"
                role="menu"
                aria-label={`${record.member?.name ?? 'Check-in'} actions`}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                <button
                    type="button"
                    role="menuitem"
                    className="act-row-menu-item"
                    onClick={() => {
                        onClose();
                        onViewDetails(record);
                    }}
                >
                    <Eye size={14} aria-hidden="true" />
                    View visit details
                </button>
                {record.member?.profile_url && (
                    <a role="menuitem" className="act-row-menu-item" href={record.member.profile_url}>
                        <ExternalLink size={14} aria-hidden="true" />
                        Open member profile
                    </a>
                )}
            </div>
        </div>,
        document.body,
    );
}
