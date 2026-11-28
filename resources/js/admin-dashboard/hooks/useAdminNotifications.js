import { useCallback, useEffect, useState } from 'react';
import { fetchAdminNotifications, markAdminNotificationsRead } from '../services/superAdminNotificationsApi';

export function useAdminNotifications(api) {
    const [items, setItems] = useState([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState(null);

    const refresh = useCallback((signal) => {
        setIsLoading(true);
        setError(null);

        return fetchAdminNotifications(api, signal)
            .then((payload) => {
                setItems(Array.isArray(payload?.items) ? payload.items : []);
                setUnreadCount(Number(payload?.unreadCount ?? 0));
            })
            .catch((requestError) => {
                if (requestError?.name === 'CanceledError' || requestError?.name === 'AbortError') {
                    return;
                }
                setError(requestError);
            })
            .finally(() => setIsLoading(false));
    }, [api]);

    useEffect(() => {
        const controller = new AbortController();
        refresh(controller.signal);

        return () => controller.abort();
    }, [refresh]);

    const markAllAsRead = useCallback(() => {
        const controller = new AbortController();

        return markAdminNotificationsRead(api, controller.signal).then((payload) => {
            setUnreadCount(Number(payload?.unreadCount ?? 0));
            setItems((current) => current.map((item) => ({ ...item, read: true })));
        });
    }, [api]);

    return {
        items,
        unreadCount,
        isLoading,
        error,
        refresh,
        markAllAsRead,
    };
}
