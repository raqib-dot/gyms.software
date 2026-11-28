import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import vue from '@vitejs/plugin-vue';
import { readFileSync } from 'node:fs';

// The icon modules the kiosk deep-imports (resources/js/kiosk/icons.ts is the
// source of truth — read here so adding an icon there is the whole job). They
// get their own small chunk: the kiosk boots parsing ~39 icons instead of the
// whole 635-icon shared chunk, which stays for the barrel-importing entries.
const kioskIconModules = new Set(
    [...readFileSync('resources/js/kiosk/icons.ts', 'utf8').matchAll(/lucide-react\/dist\/esm\/icons\/([a-z0-9-]+\.js)/g)]
        .map(([, file]) => file)
);

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/marketing-pricing/index.jsx', 'resources/css/contact-page.css', 'resources/js/marketing-features-index/index.jsx', 'resources/js/marketing-solutions-index/index.jsx', 'resources/js/marketing-martial-arts/index.jsx', 'resources/js/marketing-boxing/index.jsx', 'resources/js/marketing-pilates/index.jsx', 'resources/js/marketing-fitness/index.jsx', 'resources/js/marketing-wellness/index.jsx', 'resources/js/marketing-cycling/index.jsx', 'resources/js/marketing-personal-training/index.jsx', 'resources/js/marketing-yoga/index.jsx', 'resources/js/marketing-gyms/index.jsx', 'resources/js/marketing-feature-access-control/index.jsx', 'resources/js/marketing-feature-membership-management/index.jsx', 'resources/js/marketing-feature-branded-mobile-app/index.jsx', 'resources/js/marketing-feature-class-scheduling/index.jsx', 'resources/js/marketing-feature-member-crm/index.jsx', 'resources/js/marketing-feature-staff-management/index.jsx', 'resources/js/marketing-feature-billing-and-payments/index.jsx', 'resources/js/marketing-feature-reports/index.jsx', 'resources/js/marketing-feature-multi-location/index.jsx', 'resources/js/marketing-home/index.jsx', 'resources/css/app.css', 'resources/css/kiosk.css', 'resources/css/pos-register.css', 'resources/css/pos-register-react.css', 'resources/js/app.js', 'resources/js/kiosk/index.tsx', 'resources/js/pos-register/index.jsx', 'resources/js/admin-dashboard/index.jsx', 'resources/js/admin-support-centre/index.jsx', 'resources/js/admin/addons/index.jsx', 'resources/js/admin/addons/create.jsx', 'resources/js/admin-system-reports/index.jsx', 'resources/js/admin-gym-reports/index.jsx', 'resources/js/admin-user-reports/index.jsx', 'resources/js/admin-revenue-reports/index.jsx', 'resources/js/admin-server-reports/index.jsx', 'resources/js/admin-error-reports/index.jsx', 'resources/js/dashboard-activity/index.jsx', 'resources/js/classes-create/index.jsx', 'resources/js/classes-schedule-create/index.jsx', 'resources/js/classes-edit/index.jsx', 'resources/js/members-create/index.jsx', 'resources/js/members-edit/index.jsx', 'resources/js/members-import/index.jsx', 'resources/js/memberships-create/index.jsx', 'resources/js/membership-show/index.jsx', 'resources/js/payment-show/index.jsx', 'resources/js/classes-show/index.jsx', 'resources/js/schedule-show/index.jsx','resources/js/gocardless-members/index.jsx', 'resources/js/gocardless-member-show/index.jsx','resources/js/reach-automations/index.jsx', 'resources/js/reach-editor/main.ts', 'resources/js/reports-overview/index.jsx', 'resources/js/revenue-report/index.jsx', 'resources/js/membership-report/index.jsx', 'resources/js/attendance-report/index.jsx', 'resources/js/classes-report/index.jsx', 'resources/js/support-tickets/index.jsx', 'resources/js/support-ticket-show/index.jsx', 'resources/js/member-support/index.jsx', 'resources/js/member-support-show/index.jsx', 'resources/js/member-dashboard/index.jsx', 'resources/js/member-card/index.jsx', 'resources/js/member-visits/index.jsx', 'resources/js/member-profile/index.jsx', 'resources/js/member-billing/index.jsx', 'resources/js/member-billing-setup/index.jsx', 'resources/js/member-classes/index.jsx', 'resources/js/member-portal-support/index.jsx', 'resources/js/member-bookings/index.jsx', 'resources/js/pos-settings/index.jsx', 'resources/js/pos-products/index.jsx'],
            refresh: true,
        }),
        tailwindcss(),
        react(),
        vue(),
    ],
    build: {
        rollupOptions: {
            output: {
                // lucide-react ships a module per icon, so Rollup emitted ~35
                // chunks of a few hundred bytes each and the kiosk made 40 JS
                // requests per page. Those queue on HTTP/1.1 and are brutal
                // against `artisan serve`, which answers one at a time. So:
                // few chunks, but not ONE — the kiosk's ~39 deep-imported
                // icons and the tiny createLucideIcon runtime sit apart from
                // the 635-icon union chunk, or the kiosk would download and
                // parse all of it at boot to use a twentieth. The barrel file
                // itself must stay with the union chunk: putting it next to
                // the runtime would chain the kiosk chunk to every icon.
                manualChunks(id) {
                    if (!id.includes('node_modules/lucide-react')) {
                        return undefined;
                    }

                    const icon = id.match(/\/dist\/esm\/icons\/([a-z0-9-]+\.js)/)?.[1];
                    if (icon) {
                        return kioskIconModules.has(icon) ? 'lucide-kiosk-icons' : 'lucide-icons';
                    }

                    return /\/dist\/esm\/(createLucideIcon|defaultAttributes|Icon)\.js|\/dist\/esm\/shared\//.test(id)
                        ? 'lucide-core'
                        : 'lucide-icons';
                },
            },
        },
    },
});
