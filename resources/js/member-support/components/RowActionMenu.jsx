import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { CheckCircle2, Eye, MessageSquare, RotateCcw } from 'lucide-react';

/**
 * The "…" menu on a case row, portalled to the body so the table's
 * horizontal scroll container doesn't clip it.
 */
export default function RowActionMenu({
    supportCase,
    anchorRef,
    open,
    acting,
    onClose,
    onReply,
    onResolve,
    onReopen,
}) {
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
        <div className="member-support ms-menu-layer">
            <div
                ref={menuRef}
                className="ms-row-menu"
                role="menu"
                aria-label={`Case ${supportCase.reference} actions`}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                <a role="menuitem" className="ms-row-menu-item" href={supportCase.urls.show}>
                    <Eye size={14} aria-hidden="true" />
                    View conversation
                </a>
                {supportCase.can_reply && (
                    <button
                        type="button"
                        role="menuitem"
                        className="ms-row-menu-item"
                        onClick={() => {
                            onClose();
                            onReply(supportCase);
                        }}
                    >
                        <MessageSquare size={14} aria-hidden="true" />
                        Reply
                    </button>
                )}
                {supportCase.is_closed ? (
                    <button
                        type="button"
                        role="menuitem"
                        className="ms-row-menu-item"
                        disabled={acting}
                        onClick={() => {
                            onClose();
                            onReopen(supportCase);
                        }}
                    >
                        <RotateCcw size={14} aria-hidden="true" />
                        Reopen case
                    </button>
                ) : (
                    <button
                        type="button"
                        role="menuitem"
                        className="ms-row-menu-item"
                        disabled={acting}
                        onClick={() => {
                            onClose();
                            onResolve(supportCase);
                        }}
                    >
                        <CheckCircle2 size={14} aria-hidden="true" />
                        Mark resolved
                    </button>
                )}
            </div>
        </div>,
        document.body,
    );
}
