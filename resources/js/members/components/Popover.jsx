import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

/**
 * Menu surface rendered on document.body.
 *
 * The table's sticky actions column and the panel's own overflow both clip and
 * re-stack anything drawn inside a cell, so every menu on this page is
 * positioned against its trigger from outside the table instead.
 */
export default function Popover({
    open,
    anchorRef,
    onClose,
    align = 'start',
    matchWidth = false,
    className = '',
    label,
    children,
}) {
    const surfaceRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            const trigger = anchorRef.current;
            const surface = surfaceRef.current;

            if (!trigger || !surface) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            const width = matchWidth ? rect.width : surface.offsetWidth;
            const height = surface.offsetHeight;
            const gap = 6;
            const margin = 12;
            const roomBelow = window.innerHeight - rect.bottom - gap - margin;
            const flipUp = roomBelow < height && rect.top - gap - margin > height;
            const rawLeft = align === 'end' ? rect.right - width : rect.left;
            const maxLeft = Math.max(margin, window.innerWidth - width - margin);

            setPosition({
                left: Math.min(Math.max(margin, rawLeft), maxLeft),
                top: flipUp ? rect.top - gap - height : rect.bottom + gap,
                width: matchWidth ? rect.width : undefined,
            });
        };

        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);

        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open, anchorRef, align, matchWidth, children]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (surfaceRef.current?.contains(event.target) || anchorRef.current?.contains(event.target)) {
                return;
            }

            onClose();
        };

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open, anchorRef, onClose]);

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div className="members-react mbr-layer">
            <div
                ref={surfaceRef}
                className={`mbr-popover ${className}`.trim()}
                role="menu"
                aria-label={label}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    width: position?.width ? `${position.width}px` : undefined,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                {children}
            </div>
        </div>,
        document.body,
    );
}
