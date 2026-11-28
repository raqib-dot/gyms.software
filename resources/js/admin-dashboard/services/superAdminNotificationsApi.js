import { getJson, postJson, resolveApi } from './superAdminDashboardApi';

export const fetchAdminNotifications = (api, signal) => getJson(resolveApi(api).notifications, {}, signal);

export const markAdminNotificationsRead = (api, signal) => (
    postJson(resolveApi(api).markAllNotificationsRead, {}, signal)
);
