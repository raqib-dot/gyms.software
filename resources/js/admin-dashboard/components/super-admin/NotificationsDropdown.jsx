import React, { useEffect, useRef, useState } from 'react';
import { Bell } from 'lucide-react';
import { timeAgo } from './formatters';

export default function NotificationsDropdown({ notifications }) {
    const [isOpen, setIsOpen] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        const onPointerDown = (event) => {
            if (!rootRef.current?.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, []);

    return (
        <div className="ad-menu-root" id="notifications" ref={rootRef}>
            <button
                type="button"
                className="ad-icon-button ad-bell"
                onClick={() => setIsOpen((open) => !open)}
                aria-label={`Notifications${notifications.unreadCount ? `, ${notifications.unreadCount} unread` : ''}`}
                aria-expanded={isOpen}
                aria-haspopup="menu"
            >
                <Bell size={18} aria-hidden="true" />
                {notifications.unreadCount > 0 && <span>{notifications.unreadCount}</span>}
            </button>
            {isOpen && (
                <div className="ad-dropdown ad-notification-menu" role="menu">
                    <div className="ad-dropdown-head">
                        <strong>Notifications</strong>
                        <button type="button" onClick={notifications.markAllAsRead}>Mark all as read</button>
                    </div>
                    {notifications.isLoading ? (
                        <div className="ad-empty">Loading notifications...</div>
                    ) : notifications.items.length === 0 ? (
                        <div className="ad-empty">No notifications yet.</div>
                    ) : (
                        notifications.items.map((item) => (
                            <a className={`ad-notification-item ${item.read ? '' : 'is-unread'}`} role="menuitem" href={item.route} key={item.id}>
                                <strong>{item.title}</strong>
                                <span>{item.description}</span>
                                <time dateTime={item.createdAt}>{timeAgo(item.createdAt)}</time>
                            </a>
                        ))
                    )}
                    <a className="ad-panel-link" href="/super-admin/notifications">
                        <span>View all notifications</span>
                        <span aria-hidden="true">-&gt;</span>
                    </a>
                </div>
            )}
        </div>
    );
}
