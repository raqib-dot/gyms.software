import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchSuperAdminDashboard } from '../services/superAdminDashboardApi';

export function useSuperAdminDashboard(api, filters) {
    const [data, setData] = useState(null);
    const [isLoading, setIsLoading] = useState(true);
    const [isRefetching, setIsRefetching] = useState(false);
    const [error, setError] = useState(null);
    const refreshIndex = useRef(0);
    const [, forceRefreshRender] = useState(0);

    const refresh = useCallback(() => {
        refreshIndex.current += 1;
        forceRefreshRender(refreshIndex.current);
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        let active = true;

        setError(null);
        setIsLoading((current) => data === null || current);
        setIsRefetching(data !== null);

        fetchSuperAdminDashboard(api, filters, controller.signal)
            .then((payload) => {
                if (!active) {
                    return;
                }

                setData(payload);
                setError(null);
            })
            .catch((requestError) => {
                if (!active || requestError?.name === 'CanceledError' || requestError?.name === 'AbortError') {
                    return;
                }

                setError(requestError);
            })
            .finally(() => {
                if (!active) {
                    return;
                }

                setIsLoading(false);
                setIsRefetching(false);
            });

        return () => {
            active = false;
            controller.abort();
        };
    }, [api, filters, refreshIndex.current]);

    return {
        data,
        isLoading,
        isRefetching,
        isError: Boolean(error),
        error,
        refresh,
    };
}
