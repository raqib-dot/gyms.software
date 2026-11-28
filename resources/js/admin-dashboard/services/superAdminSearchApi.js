import { getJson, resolveApi } from './superAdminDashboardApi';

export const searchSuperAdmin = (api, query, signal) => (
    getJson(resolveApi(api).search, { q: query }, signal)
);
