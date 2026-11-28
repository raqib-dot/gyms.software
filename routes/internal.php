<?php

use App\Http\Controllers\Internal\ClusterController;
use App\Http\Controllers\Internal\EmailPackageAllowanceClusterController;
use App\Http\Controllers\Internal\KioskAppReleaseClusterController;
use App\Http\Controllers\Internal\KioskPairingClusterController;
use App\Http\Controllers\Internal\ClusterMailRelayController;
use App\Http\Controllers\Internal\MailcowProvisioningClusterController;
use App\Http\Controllers\Internal\ReachConversationClusterController;
use App\Http\Controllers\Internal\SecurityAlertClusterController;
use App\Http\Controllers\Internal\SecurityEmergencyClusterController;
use App\Http\Controllers\Internal\StripePlatformEventClusterController;
use App\Http\Controllers\Internal\SupportTicketClusterController;
use App\Http\Middleware\ValidateInternalApiRequest;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Internal Cluster API Routes
|--------------------------------------------------------------------------
|
| These routes handle inter-server communication between cluster nodes.
| All requests are authenticated via HMAC signature validation.
|
| The first group takes calls from any registered node (client → admin, plus
| the connectivity check). The second group is admin → node only: on the
| admin node it refuses client nodes, because a client node's token must not
| let it provision, purge, export or read another gym's data on the admin.
|
*/

Route::prefix('api/internal')
    ->middleware(ValidateInternalApiRequest::class)
    ->group(function () {
        // Connectivity check.
        Route::get('/ping', [ClusterController::class, 'ping']);

        // Client → Admin: link a kiosk showing a pairing key to one of the gym's terminal licences.
        Route::post('/kiosk-pairings/claim', [KioskPairingClusterController::class, 'claim']);

        // Client → Admin: list and fetch the Android kiosk app builds.
        Route::get('/kiosk/app-releases', [KioskAppReleaseClusterController::class, 'index']);
        Route::get('/kiosk/app-releases/{release}/download', [KioskAppReleaseClusterController::class, 'download']);

        // Client → Admin: heartbeat with stats.
        Route::post('/heartbeat', [ClusterController::class, 'heartbeat']);

        // Client → Admin: resolve platform GoCardless partner config from the admin node.
        Route::get('/config/gocardless', [ClusterController::class, 'goCardlessPartnerConfig']);

        // Client → Admin: resolve platform MailCast config from the admin node.
        Route::get('/config/mailcast', [ClusterController::class, 'mailcastConfig']);

        // Client → Admin: resolve platform Mailcow provisioning config from the admin node.
        Route::get('/config/mailcow-provisioning', [ClusterController::class, 'mailcowProvisioningConfig']);

        // Client → Admin: provision a hosted gym's custom domain in Mailcow (only the admin IP may call its API).
        Route::post('/mailcow/tenant-domain/provision', [MailcowProvisioningClusterController::class, 'provisionTenantDomain']);

        // Client → Admin: resolve platform Stripe Connect partner config from the admin node.
        Route::get('/config/stripe-connect', [ClusterController::class, 'stripePartnerConfig']);

        // Client → Admin: validate a cross-server auth token.
        Route::post('/auth/validate-token', [ClusterController::class, 'validateAuthToken']);

        // Client → Admin: request cluster-wide logout propagation.
        Route::post('/auth/logout-sync', [ClusterController::class, 'syncLogout']);

        // Client → Admin: resolve Stripe billing config from main Gyms Software.
        Route::get('/config/stripe', [ClusterController::class, 'stripeBillingConfig']);
        Route::get('/config/package-addons', [ClusterController::class, 'packageAddonConfig']);
        Route::get('/config/twilio', [ClusterController::class, 'twilioConfig']);
        Route::get('/config/sms-catalogue', [ClusterController::class, 'smsCatalogueConfig']);

        // Client → Admin: sync gym billing state updates back to the admin node.
        Route::post('/billing/sync', [ClusterController::class, 'syncGymBillingState']);

        // Client → Admin: sync gym directory records so admin /admin/gyms stays complete.
        Route::post('/gyms/sync', [ClusterController::class, 'syncGymDirectoryState']);

        // Client → Admin: sync support tickets/messages so admin queue includes node-hosted gyms.
        Route::post('/support-tickets/sync', [SupportTicketClusterController::class, 'syncFromClient']);

        // Client → Admin: sync accepted/updated user directory records.
        Route::post('/users/directory/upsert', [ClusterController::class, 'syncUserDirectoryUpsert']);
        Route::post('/users/directory/delete', [ClusterController::class, 'syncUserDirectoryDelete']);

        // Client → Admin: resolve package catalog from main Gyms Software.
        Route::get('/packages/public', [ClusterController::class, 'listPublicGymPackages']);
        Route::get('/packages/public/{packageId}', [ClusterController::class, 'showPublicGymPackage'])->where('packageId', '[0-9]{1,18}');
        Route::get('/packages/{packageId}', [ClusterController::class, 'showGymPackage'])->where('packageId', '[0-9]{1,18}');

        // Client → Admin: resolve hardware shop catalog from main Gyms Software.
        Route::get('/shop/hardware', [ClusterController::class, 'hardwareCatalog']);
        Route::get('/shop/hardware/orders', [ClusterController::class, 'hardwareOrderHistory']);
        Route::post('/shop/hardware/orders', [ClusterController::class, 'storeHardwareOrder']);
        Route::post('/shop/hardware/orders/{orderUuid}/checkout', [ClusterController::class, 'createHardwareOrderCheckout'])->where('orderUuid', '[0-9a-fA-F-]{36}');
        Route::post('/shop/hardware/orders/{orderUuid}/confirm-payment', [ClusterController::class, 'confirmHardwareOrderPayment'])->where('orderUuid', '[0-9a-fA-F-]{36}');

        // Client → Admin: relay email payload for delivery from the main server.
        Route::post('/mail/relay', [ClusterMailRelayController::class, 'relay']);

        // Client → Admin: a suspicious login or role change; the admin node holds the alert settings and sends it.
        Route::post('/security/alerts', [SecurityAlertClusterController::class, 'store']);
    });

Route::prefix('api/internal')
    ->middleware(ValidateInternalApiRequest::class.':'.ValidateInternalApiRequest::ADMIN_CALLERS_ONLY)
    ->group(function () {
        // Admin → Client: a build was just published; drop the cached list.
        Route::post('/kiosk/app-releases/refresh', [KioskAppReleaseClusterController::class, 'refresh']);

        // Admin → Node: browse and read log files.
        Route::get('/logs', [ClusterController::class, 'listLogs']);
        Route::get('/logs/read', [ClusterController::class, 'readLog']);

        // Admin → Client: sync IP block / whitelist security rules.
        Route::post('/security/ip-rules/sync', [ClusterController::class, 'syncIpSecurityRules']);

        // Admin → Client: Security tab emergency actions and login lockout settings.
        Route::post('/security/emergency', [SecurityEmergencyClusterController::class, 'store']);

        // Admin → Client: sync platform GoCardless partner config to node-local settings.
        Route::post('/config/gocardless/sync', [ClusterController::class, 'syncGoCardlessPartnerSettings']);

        // Admin → Client: sync platform MailCast config to node-local settings.
        Route::post('/config/mailcast/sync', [ClusterController::class, 'syncMailcastSettings']);

        // Admin → Client: sync platform Mailcow provisioning config to node-local settings.
        Route::post('/config/mailcow-provisioning/sync', [ClusterController::class, 'syncMailcowProvisioningSettings']);

        // Admin → Client: sync platform Stripe Connect partner config to node-local settings.
        Route::post('/config/stripe-connect/sync', [ClusterController::class, 'syncStripePartnerSettings']);

        // Admin → Client: fetch local GoCardless connection summaries.
        Route::get('/billing/gocardless/connections-summary', [ClusterController::class, 'gocardlessConnectionsSummary']);

        // Admin → Client: disconnect a gym GoCardless connection on the hosting node.
        Route::post('/billing/gocardless/disconnect', [ClusterController::class, 'disconnectGymGoCardlessConnection']);

        // Admin → Client: fetch local Stripe Connect connection summaries.
        Route::get('/billing/stripe-connect/connections-summary', [ClusterController::class, 'stripeConnectionsSummary']);

        // Admin → Client: disconnect a gym Stripe Connect connection on the hosting node.
        Route::post('/billing/stripe-connect/disconnect', [ClusterController::class, 'disconnectGymStripeConnection']);

        // Admin → Client: reset stale gym Stripe Connect connections on the hosting node.
        Route::post('/billing/stripe-connect/reset-stale', [ClusterController::class, 'resetStaleStripeConnections']);

        // Admin → Client: how many gyms on the hosting node have each package add-on.
        Route::get('/billing/package-addons/usage', [ClusterController::class, 'packageAddonUsage']);

        // Admin → Client: a platform Stripe webhook about a gym this node hosts (by event id; re-read from Stripe).
        Route::post('/billing/stripe-events/forwarded', [StripePlatformEventClusterController::class, 'forwarded']);

        // Admin → Client: fetch/manage gym-owner account on the hosting node.
        Route::post('/admin/gym-owner/profile', [ClusterController::class, 'adminGymOwnerProfile']);
        Route::post('/admin/gym-owner/action', [ClusterController::class, 'adminGymOwnerAction']);

        // Admin → Node: read local outbox status for visibility.
        Route::get('/sync-jobs/summary', [ClusterController::class, 'syncJobsSummary']);

        // Admin → Client: provision a tenant database.
        Route::post('/tenants/provision', [ClusterController::class, 'provisionTenant']);

        // Admin → Client: a gym's email-package allowance (assignments are kept on the admin node).
        Route::post('/tenants/email-package', [EmailPackageAllowanceClusterController::class, 'store']);

        // Admin → Client: verify user credentials (proxy auth for migrated users).
        Route::post('/auth/verify-credentials', [ClusterController::class, 'verifyCredentials']);

        // Admin → Client: revoke local sessions for a specific user identity.
        Route::post('/auth/logout-user', [ClusterController::class, 'logoutUser']);

        // Admin → Client: get node stats.
        Route::get('/stats', [ClusterController::class, 'stats']);

        // Admin → Client: get per-gym stats (members, memberships, check-ins).
        Route::post('/gym-stats', [ClusterController::class, 'gymStats']);

        // Admin → Client: fetch gym media bytes (logo/banner) for remote rendering.
        Route::post('/gym-media', [ClusterController::class, 'gymMedia']);

        // Admin → Client: apply admin reply/status updates back to the source node ticket.
        Route::post('/support-tickets/apply-admin-update', [SupportTicketClusterController::class, 'applyAdminUpdate']);

        // Admin → Client: sync parsed inbound conversations to the hosting node tenant dataset.
        Route::post('/reach/conversations/inbound-sync', [ReachConversationClusterController::class, 'inboundSync']);

        // Admin → Client: export tenant data for migration.
        Route::post('/tenants/export', [ClusterController::class, 'exportTenant']);

        // Admin → Client: export tenant dump + gym/user metadata for a safe cross-node migration.
        Route::post('/tenants/export-package', [ClusterController::class, 'exportTenantPackage']);

        // Admin → Client: export a single-db (row-scoped) package for migration.
        Route::post('/tenants/export-single-db-package', [ClusterController::class, 'exportSingleDbPackage']);

        // Admin → Client: import tenant data for migration.
        Route::post('/tenants/import', [ClusterController::class, 'importTenant']);

        // Admin → Client: import tenant dump + gym/users and remap IDs to the target node.
        Route::post('/tenants/import-package', [ClusterController::class, 'importTenantPackage']);

        // Admin → Client: import a single-db (row-scoped) package for migration.
        Route::post('/tenants/import-single-db-package', [ClusterController::class, 'importSingleDbPackage']);

        // Admin → Client: purge a single-db gym dataset from this node (cleanup after migration).
        Route::post('/tenants/purge-single-db', [ClusterController::class, 'purgeSingleDbTenant']);

        // Admin → Client: purge a multi-db gym dataset from this node (drop tenant DB + cleanup after migration).
        Route::post('/tenants/purge-multi-db', [ClusterController::class, 'purgeMultiDbTenant']);

        // Admin → Client: export member photos + webcam captures for migration.
        Route::post('/tenants/export-photos', [ClusterController::class, 'exportTenantPhotos']);

        // Admin → Client: import member photos + webcam captures for migration.
        Route::post('/tenants/import-photos', [ClusterController::class, 'importTenantPhotos']);

        // Admin → Client: a gym's documents, email attachments, class and profile pictures, a page at a time.
        Route::post('/tenants/export-files', [ClusterController::class, 'exportTenantFiles']);
        Route::post('/tenants/import-files', [ClusterController::class, 'importTenantFiles']);
    });
