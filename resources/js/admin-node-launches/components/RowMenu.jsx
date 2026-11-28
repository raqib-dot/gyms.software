import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconBroom, IconBuilding, IconCopy, IconEye, IconInfo, IconMore, IconRefresh, IconServer } from './icons';

/**
 * The "…" menu on a launch row, portalled to the body so the table's
 * horizontal scroll container doesn't clip it.
 */
export default function RowMenu({ launch, busy, onDetails, onRetry, onCleanup, onCopyUuid }) {
    const [open, setOpen] = useState(false);
    const [position, setPosition] = useState(null);
    const buttonRef = useRef(null);
    const menuRef = useRef(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            if (!buttonRef.current || !menuRef.current) {
                return;
            }
            const rect = buttonRef.current.getBoundingClientRect();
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
    }, [open]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const close = (event) => {
            if (!menuRef.current?.contains(event.target) && !buttonRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', close);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    const run = (action) => () => {
        setOpen(false);
        action(launch);
    };

    return (
        <div className="nl-rowmenu">
            <button
                ref={buttonRef}
                type="button"
                className="nl-rowmenu-btn"
                aria-label={`Actions for launch #${launch.id}`}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                <IconMore />
            </button>
            {open ? createPortal(
                <div className="admin-node-launches nl-rowmenu-layer">
                    <div
                        ref={menuRef}
                        className="nl-rowmenu-list"
                        role="menu"
                        aria-label={`Actions for launch #${launch.id}`}
                        style={{
                            left: `${position?.left ?? 0}px`,
                            top: `${position?.top ?? 0}px`,
                            visibility: position ? 'visible' : 'hidden',
                        }}
                    >
                        <button type="button" role="menuitem" onClick={run(onDetails)}>
                            <IconInfo />
                            Quick view
                        </button>
                        <a role="menuitem" href={launch.urls?.show}>
                            <IconEye />
                            Open launch page
                        </a>
                        {launch.server?.showUrl ? (
                            <a role="menuitem" href={launch.server.showUrl}>
                                <IconServer />
                                Open server node
                            </a>
                        ) : null}
                        {launch.gym?.url ? (
                            <a role="menuitem" href={launch.gym.url}>
                                <IconBuilding />
                                Open gym
                            </a>
                        ) : null}
                        <button type="button" role="menuitem" onClick={run(onCopyUuid)}>
                            <IconCopy />
                            Copy launch UUID
                        </button>
                        {launch.canRetry || launch.canCleanup ? <div className="nl-rowmenu-sep" role="separator" /> : null}
                        {launch.canRetry ? (
                            <button type="button" role="menuitem" disabled={busy} onClick={run(onRetry)}>
                                <IconRefresh />
                                Retry launch
                            </button>
                        ) : null}
                        {launch.canCleanup ? (
                            <button type="button" role="menuitem" className="is-danger" disabled={busy} onClick={run(onCleanup)}>
                                <IconBroom />
                                Run cleanup
                            </button>
                        ) : null}
                    </div>
                </div>,
                document.body,
            ) : null}
        </div>
    );
}
