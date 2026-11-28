import React from 'react';
import SuperAdminDashboard from './pages/super-admin/SuperAdminDashboard';

export default function AdminDashboard({ payload }) {
    return <SuperAdminDashboard bootstrap={payload} />;
}
