<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Services\MemberCsvService;
use App\Support\Billing\EmailPackageAllowance;
use App\Support\MemberFilePaths;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * TenantMigrationService
 *
 * Handles the physical transfer of a tenant's data between server nodes.
 *
 * Migration Flow:
 * 1. Admin initiates transfer: source server → target server.
 * 2. Pre-flight checks (disk space, MySQL version compat, tenant size).
 * 3. Export tenant data from source (mysqldump of tenant DB).
 * 4. Transfer the dump to the target server.
 * 5. Target server imports the dump.
 * 6. Admin updates gym.server_node_id and Cloudflare custom hostname origin.
 * 7. Source server cleans up the old tenant DB + data.
 *
 * All state transitions and detailed step logs are tracked in the tenant_migrations table.
 */
class TenantMigrationService
{
    // Why a move kept the source copy. Kept as constants so heldPurgeMessage()
    // can tell the routing holds from the holds about rows on the source.
    private const HOLD_ROUTING_FAILED = 'Cloudflare routing did not switch to the target node, so traffic may still reach the source copy.';

    private const HOLD_ROUTING_UNCONFIRMED = 'the move stopped before Cloudflare routing to the target node was confirmed, so traffic may still reach the source copy.';

    /** How often, and how many seconds apart, a moved gym's custom domain is opened to see which node answers. */
    private const CUSTOM_DOMAIN_CHECK_ATTEMPTS = 6;

    private const CUSTOM_DOMAIN_CHECK_PAUSE_SECONDS = 10;

    private const HOLD_ROUTING_LATE = 'Cloudflare routing to the target node was only confirmed on Resume, so members may have used the source copy until then, and edits made there do not show in the row counts.';

    private const HOLD_SOURCE_NOT_RECHECKED = 'the source could not be re-checked for writes made during the move.';

    private const HOLD_HOST_CHANGED = 'the gym is no longer assigned to the target node of this move, so it is not clear which node serves it.';

    // Most kept-file paths one migration log entry holds when no list file
    // could be saved. Past this the full list goes to the application log.
    private const KEPT_PATHS_LOG_LIMIT = 1000;

    /** How the move log names each part of the photo package. */
    private const PHOTO_LABELS = [
        'member_photos' => 'member photos',
        'webcam_photos' => 'check-in pictures',
        'gym_media' => 'logos and banners',
    ];

    // When a gym moves back onto the admin node, these columns of its row come
    // from the node that served it: the owner edits them there. Every other
    // column (billing, package, hosting, routing) is the admin's to decide and
    // keeps the admin's value.
    private const OWNER_MANAGED_GYM_COLUMNS = [
        'name',
        'description',
        'email',
        'phone',
        'website',
        'address_line_1',
        'address_line_2',
        'city',
        'county',
        'postcode',
        'country',
        'timezone',
        'currency',
        'locale',
    ];

    // The settings keys the admin node pushes to a gym's node (see
    // TenantProvisioningService::serializeGymForNode). On a move back to the
    // admin node the admin's values win; the rest of the settings are the
    // owner's and come from the gym's node.
    private const ADMIN_OWNED_SETTINGS_KEYS = [
        'package_assignment',
        EmailPackageAllowance::SETTINGS_KEY,
        'features.reach_enabled',
        'features.member_import_enabled',
        'billing.skipped',
        'mailcow.provisioning',
        'biometric.tunnel',
        'server.migration',
    ];

    // Tables with a gym_id that are the platform's own record of a gym, not
    // the gym's data: the email package an admin assigned, hardware orders,
    // the launch of the gym's node, failed platform invoice payments. They
    // stay on the admin node wherever the gym is hosted, so a move off the
    // admin neither copies them to the target nor purges them here. A move
    // back onto the admin keeps the admin's rows too (see
    // SingleDbTenantPackageImporter::ADMIN_NODE_OWNED_TABLES), and a gym
    // delete keeps GymDataPurgeService::PLATFORM_OWNED_TABLES.
    private const ADMIN_OWNED_GYM_TABLES = [
        'email_package_assignments',
        'shop_orders',
        'server_node_launches',
        'stripe_payment_failures',
    ];

    public function __construct(
        private ServerConnector $connector,
        private CloudflareSaasService $cloudflare,
        private SingleDbTenantPackageImporter $packageImporter,
        private TenantPhotoPackageImporter $photoImporter,
        private TenantFileTransferService $fileTransfer,
    ) {}

    /**
     * Whether the admin node serves the gym: no host node recorded, or the admin
     * node's own row. The code base reads both as "hosted on the admin node".
     */
    public static function gymHostedOnAdminNode(Gym $gym): bool
    {
        if ($gym->server_node_id === null) {
            return true;
        }

        $node = $gym->relationLoaded('serverNode') ? $gym->serverNode : $gym->serverNode()->first();

        return $node !== null && (bool) $node->is_admin_node;
    }

    /**
     * Run a non-destructive readiness check for moving a gym to a target node.
     *
     * @return array{
     *   success: bool,
     *   passed: bool,
     *   reason?: string,
     *   checks: array<string,mixed>,
     *   tenancy_mode: string
     * }
     */
    public function previewMove(Gym $gym, ServerNode $targetNode): array
    {
        $tenancyMode = (string) config('tenancy.mode', 'single_db');
        $useSingleDb = $tenancyMode === 'single_db';

        $eligibilityError = $this->resolveMoveEligibilityError($gym, $targetNode, $useSingleDb);
        if ($eligibilityError !== null) {
            return [
                'success' => false,
                'passed' => false,
                'reason' => $eligibilityError,
                'checks' => [],
                'tenancy_mode' => $tenancyMode,
            ];
        }

        $preflight = $this->runPreflightChecks($gym, $targetNode);

        return [
            'success' => (bool) ($preflight['passed'] ?? false),
            'passed' => (bool) ($preflight['passed'] ?? false),
            'reason' => isset($preflight['reason']) ? (string) $preflight['reason'] : null,
            'checks' => is_array($preflight['checks'] ?? null) ? $preflight['checks'] : [],
            'tenancy_mode' => $tenancyMode,
        ];
    }

    /**
     * Migrate a gym from its current server to a new server.
     *
     * @return array{success: bool, message?: string, steps?: array, migration_id?: int}
     */
    public function migrate(Gym $gym, ServerNode $targetNode, ?bool $purgeSourceAfterMigration = null): array
    {
        // null = currently on the admin node. A gym pointed at the admin node's
        // own row is on the admin node too, and the admin does not call itself.
        $sourceNode = $gym->serverNode;
        if ($sourceNode !== null && (bool) $sourceNode->is_admin_node) {
            $sourceNode = null;
        }
        $targetIsAdminNode = (bool) $targetNode->is_admin_node;

        $tenancyMode = (string) config('tenancy.mode', 'single_db');
        $useSingleDb = $tenancyMode === 'single_db';
        $shouldPurgeSource = $purgeSourceAfterMigration ?? (bool) config('tenancy.purge_source_after_migration');

        $eligibilityError = $this->resolveMoveEligibilityError($gym, $targetNode, $useSingleDb);
        if ($eligibilityError !== null) {
            return [
                'success' => false,
                'message' => $eligibilityError,
            ];
        }

        $tenantDb = $gym->tenant_database;

        // Create the migration tracking record.
        $migration = TenantMigration::create([
            'gym_id' => $gym->id,
            'from_node_id' => $sourceNode?->id,
            'to_node_id' => $targetNode->id,
            'status' => 'pending',
            'metadata' => [
                'flow_version' => 2,
                'tenancy_mode' => $tenancyMode,
                'target_is_admin_node' => $targetIsAdminNode,
                'purge_source_after_migration' => $shouldPurgeSource,
                'old_tenant_database' => $tenantDb,
                'new_tenant_database' => null,
                'cutover_applied' => false,
                'source_cleanup_succeeded' => false,
            ],
        ]);

        $gym->update([
            'pending_server_node_id' => $targetNode->id,
        ]);

        $migration->addLogEntry('initiated', 'Migration initiated', [
            'gym_id' => $gym->id,
            'gym_name' => $gym->name,
            'gym_uuid' => $gym->uuid,
            'tenancy_mode' => $tenancyMode,
            'from_node' => $sourceNode?->name ?? 'admin (local)',
            'from_node_id' => $sourceNode?->id,
            'to_node' => $targetNode->name,
            'to_node_id' => $targetNode->id,
            'tenant_database' => $tenantDb,
            'purge_source_after_migration' => $shouldPurgeSource,
        ]);

        // Pre-flight checks.
        $preflightStart = microtime(true);
        $preflight = $this->runPreflightChecks($gym, $targetNode);
        $preflightDuration = round(microtime(true) - $preflightStart, 2);
        $this->mergeMigrationMetadata($migration, [
            'preflight' => $preflight,
        ]);

        $migration->addLogEntry('preflight', $preflight['passed'] ? 'Pre-flight checks passed' : 'Pre-flight checks failed', [
            'passed' => $preflight['passed'],
            'checks' => $preflight['checks'] ?? [],
            'reason' => $preflight['reason'] ?? null,
            'duration_s' => $preflightDuration,
        ]);

        if (!$preflight['passed']) {
            $this->clearPendingMove($gym);
            $migration->fail('Pre-flight checks failed: ' . ($preflight['reason'] ?? 'unknown'));
            return [
                'success' => false,
                'message' => 'Pre-flight checks failed: ' . ($preflight['reason'] ?? 'unknown'),
                'migration_id' => $migration->id,
            ];
        }

        // Count source data before export for logging.
        $sourceDataSummary = $this->buildSourceDataSummary($gym, $useSingleDb);
        $migration->addLogEntry('source_data_summary', 'Source data inventory before export', $sourceDataSummary);

        // Step 1: Export from source (dump + users + source gym_id).
        $migration->markStatus('exporting');
        $exportStart = microtime(true);

        $migration->addLogEntry('export_start', 'Starting data export from ' . ($sourceNode?->name ?? 'admin (local)'));

        $exportResult = $useSingleDb
            ? $this->exportSingleDbPackageFromSource($gym, $sourceNode)
            : $this->exportPackageFromSource($gym, $sourceNode);

        $exportDuration = round(microtime(true) - $exportStart, 2);

        if (!$exportResult['success']) {
            $this->clearPendingMove($gym);
            $migration->addLogEntry('export_failed', 'Export failed: ' . ($exportResult['message'] ?? 'unknown'), [
                'duration_s' => $exportDuration,
            ]);
            $migration->fail('Export failed: ' . $exportResult['message']);
            return [
                'success' => false,
                'message' => 'Export failed: ' . $exportResult['message'],
                'migration_id' => $migration->id,
            ];
        }

        $sourceGymSnapshot = is_array($exportResult['gym'] ?? null) ? $exportResult['gym'] : null;
        if ($sourceNode !== null) {
            $sourceSnapshotValidation = $this->validateSourceGymSnapshot($sourceGymSnapshot);
            if (!($sourceSnapshotValidation['success'] ?? false)) {
                $this->clearPendingMove($gym);
                $errorMessage = (string) ($sourceSnapshotValidation['message'] ?? 'Source node gym snapshot is invalid.');
                $migration->addLogEntry('export_failed', $errorMessage, [
                    'duration_s' => $exportDuration,
                    'source_node_id' => $sourceNode->id,
                    'source_node_name' => $sourceNode->name,
                ]);
                $migration->fail($errorMessage);

                return [
                    'success' => false,
                    'message' => $errorMessage,
                    'migration_id' => $migration->id,
                ];
            }
        }

        // Keep the export's row counts: the checks before the switch-over and
        // before any purge (here, on Resume, and in tenant:purge-source-copy)
        // compare the source against them.
        $exportCounts = $this->exportCountsFrom($exportResult);
        $this->mergeMigrationMetadata($migration, [
            'export_counts' => $exportCounts,
        ]);

        $exportLogContext = [
            'duration_s' => $exportDuration,
            'user_count' => isset($exportResult['user_count']) && is_numeric($exportResult['user_count'])
                ? (int) $exportResult['user_count']
                : (is_array($exportResult['users'] ?? null) ? count($exportResult['users']) : 0),
        ];

        if ($useSingleDb) {
            $exportLogContext['package_encoding'] = $exportResult['package_encoding'] ?? 'json';
            $packageSize = strlen((string) ($exportResult['package_data'] ?? ''));
            $exportLogContext['package_size_bytes'] = $packageSize;
            $exportLogContext['package_size_human'] = $this->humanFileSize($packageSize);
        } else {
            $dumpSize = strlen((string) ($exportResult['dump_data'] ?? ''));
            $exportLogContext['dump_size_bytes'] = $dumpSize;
            $exportLogContext['dump_size_human'] = $this->humanFileSize($dumpSize);
            $exportLogContext['tenant_database'] = $exportResult['tenant_database'] ?? null;
        }

        $migration->addLogEntry('export_complete', 'Data export completed successfully', $exportLogContext);

        // Generate a fresh tenant_database name for the target node to avoid
        // collisions with stale schemas from previous migrations or partial cleanups.
        $oldTenantDb = $gym->tenant_database;
        $newTenantDb = 'gym_' . str_replace('-', '', (string) \Illuminate\Support\Str::uuid());
        $gym->update(['tenant_database' => $newTenantDb]);
        $this->mergeMigrationMetadata($migration, [
            'old_tenant_database' => $oldTenantDb,
            'new_tenant_database' => $newTenantDb,
        ]);

        $migration->addLogEntry('tenant_db_renamed', 'Tenant database name updated for target', [
            'old_tenant_database' => $oldTenantDb,
            'new_tenant_database' => $newTenantDb,
        ]);

        // Step 2: Import on target (dump + users + ID remap).
        $migration->markStatus('importing');
        $importStart = microtime(true);

        $migration->addLogEntry('import_start', 'Starting data import on ' . $targetNode->name);

        $requireSourceSnapshot = $sourceNode !== null;
        $importResult = $useSingleDb
            ? $this->importSingleDbPackageOnTarget($gym, $targetNode, $exportResult, $requireSourceSnapshot)
            : $this->importPackageOnTarget($gym, $targetNode, $exportResult, $requireSourceSnapshot);

        $importDuration = round(microtime(true) - $importStart, 2);

        if (!$importResult['success']) {
            $this->clearPendingMove($gym);
            $migration->addLogEntry('import_failed', 'Import failed: ' . ($importResult['message'] ?? 'unknown'), [
                'duration_s' => $importDuration,
            ]);
            $migration->fail('Import failed: ' . $importResult['message']);
            return [
                'success' => false,
                'message' => 'Import failed: ' . $importResult['message'],
                'migration_id' => $migration->id,
            ];
        }

        $importVerification = $this->verifyImportParity($exportResult, $importResult);
        $migration->addLogEntry(
            'import_verification',
            $importVerification['passed'] ? 'Import parity checks passed' : 'Import parity checks failed',
            [
                'passed' => $importVerification['passed'],
                'expected_user_count' => $importVerification['expected_user_count'] ?? null,
                'reported_user_count' => $importVerification['reported_user_count'] ?? null,
                'warnings' => $importVerification['warnings'] ?? [],
                'table_mismatches' => $importVerification['table_mismatches'] ?? [],
            ]
        );

        if (!($importVerification['passed'] ?? false)) {
            $this->clearPendingMove($gym);
            $migration->fail((string) ($importVerification['reason'] ?? 'Import verification failed.'));
            return [
                'success' => false,
                'message' => (string) ($importVerification['reason'] ?? 'Import verification failed.'),
                'migration_id' => $migration->id,
            ];
        }

        $migration->addLogEntry('import_complete', 'Data import completed successfully on ' . $targetNode->name, [
            'duration_s' => $importDuration,
        ]);

        $skippedTables = is_array($importResult['skipped_tables'] ?? null) ? $importResult['skipped_tables'] : [];
        if ($skippedTables !== []) {
            $migration->addLogEntry('import_tables_kept', 'The admin node kept its own records in these tables and did not import the source copies: ' . implode(', ', $skippedTables) . '.', [
                'tables' => $skippedTables,
            ]);
        }

        // Step 2b: Transfer photos (member photos, check-in pictures, logos).
        // The target says how many of each it saved. When it saved fewer
        // than the source sent, or the transfer failed, stop before the
        // switch-over, as for the other files: a move that went on regardless
        // left members without photos once the old node was cleared.
        $migration->markStatus('transferring_photos');
        $photoStart = microtime(true);

        $migration->addLogEntry('photo_transfer_start', 'Starting photo transfer');

        $photoResult = $this->transferPhotos($gym, $sourceNode, $targetNode);
        $photoDuration = round(microtime(true) - $photoStart, 2);
        $this->mergeMigrationMetadata($migration, [
            'photo_transfer' => ['counts' => $photoResult['counts'] ?? []],
        ]);

        if (!$photoResult['success']) {
            Log::warning('Tenant migration photo transfer failed', [
                'gym_id' => $gym->id,
                'migration_id' => $migration->id,
                'error' => $photoResult['message'] ?? 'unknown',
            ]);

            $this->clearPendingMove($gym);
            $errorMessage = 'The move was stopped before the switch-over, so the gym stays on the source: the photos did not all reach the target. '
                . ($photoResult['message'] ?? 'unknown') . ' Start the move again to retry.';
            $migration->addLogEntry('photo_transfer_failed', $errorMessage, [
                'duration_s' => $photoDuration,
                'counts' => $photoResult['counts'] ?? [],
            ]);
            $this->mergeMigrationMetadata($migration, ['photo_transfer_error' => $photoResult['message'] ?? 'unknown']);
            $migration->fail($errorMessage);

            return [
                'success' => false,
                'message' => $errorMessage,
                'migration_id' => $migration->id,
            ];
        }

        $migration->addLogEntry('photo_transfer_complete', $photoResult['message'] ?? 'Photo transfer completed', [
            'duration_s' => $photoDuration,
            'counts' => $photoResult['counts'] ?? [],
        ]);

        // Step 2b-2: Copy the gym's other files: member documents, email
        // attachments, class and profile pictures, till pictures, support
        // attachments, the public website's pictures and icons, and everything
        // else in the gym's own folders. Their rows are already on the
        // target, so without the files the new node shows broken documents,
        // and the only copy goes when the old node is cleared by hand. When any
        // file the source has did not arrive, stop before the switch-over: the
        // gym stays on the source with every file, and the move can run again.
        $filesStart = microtime(true);
        $migration->addLogEntry('file_transfer_start', 'Copying the gym\'s files: ' . implode(', ', TenantFileTransferService::LABELS) . '.');

        $fileResult = $this->copyGymFiles($gym, $sourceNode, $targetNode);
        $filesDuration = round(microtime(true) - $filesStart, 2);
        $fileFailures = array_slice($fileResult['failed'], 0, 50);
        $this->mergeMigrationMetadata($migration, [
            'file_transfer' => [
                'counts' => $fileResult['counts'],
                'failed' => $fileFailures,
                'settings_changed' => $fileResult['settings_changed'],
            ],
        ]);

        if (!$fileResult['success']) {
            $this->clearPendingMove($gym);
            $errorMessage = 'The move was stopped before the switch-over, so the gym stays on the source: '
                . $fileResult['message'] . ' Start the move again to retry.';
            $migration->addLogEntry('file_transfer_failed', $errorMessage, [
                'duration_s' => $filesDuration,
                'counts' => $fileResult['counts'],
                'failed' => $fileFailures,
            ]);
            $migration->fail($errorMessage);

            return [
                'success' => false,
                'message' => $errorMessage,
                'migration_id' => $migration->id,
            ];
        }

        $migration->addLogEntry('file_transfer_complete', $fileResult['message'], [
            'duration_s' => $filesDuration,
            'counts' => $fileResult['counts'],
        ]);

        // Where Cloudflare will send the gym's traffic after the switch-over: a
        // client node's host, or null for Cloudflare's Default origin server
        // (the zone's fallback origin) when the admin node takes the gym.
        // Nothing to name while Cloudflare SaaS is off: the sync below does
        // nothing then.
        $dnsOrigin = null;
        try {
            if ($this->cloudflare->isEnabled()) {
                $dnsOrigin = $this->resolveCloudflareOriginForNode($targetNode);
            }
        } catch (RuntimeException $e) {
            $this->clearPendingMove($gym);
            $errorMessage = $e->getMessage();
            $migration->addLogEntry('dns_origin_resolution_failed', $errorMessage, [
                'target_node_id' => $targetNode->id,
                'target_node_name' => $targetNode->name,
            ]);
            $migration->fail($errorMessage);

            return [
                'success' => false,
                'message' => $errorMessage,
                'migration_id' => $migration->id,
            ];
        }

        // Step 2c: Last look at the source before the switch-over. Nothing
        // freezes the source during the move, so members may have checked in,
        // signed up or paid there since the export. Those rows are not on the
        // target. While the source is still the live copy, stop here so the
        // move can be run again with a fresh export, instead of switching the
        // gym to a target that is missing them. Row counts do not show edits to
        // existing rows; only a read-only source during the move would.
        if ($useSingleDb) {
            $preCutoverChange = $this->sourceChangedSinceExport($gym, $sourceNode, true, $exportCounts);
            if ($preCutoverChange !== null) {
                $this->clearPendingMove($gym);
                $errorMessage = 'The move was stopped before the switch-over, so the gym stays on the source: '
                    . $preCutoverChange . ' Start the move again to take a fresh copy.';
                $migration->addLogEntry('pre_cutover_check_failed', $errorMessage, [
                    'source_node_id' => $sourceNode?->id,
                ]);
                $migration->fail($errorMessage);

                return [
                    'success' => false,
                    'message' => $errorMessage,
                    'migration_id' => $migration->id,
                ];
            }

            $migration->addLogEntry('pre_cutover_check', 'The source took no new rows since the export.');
        }

        // On Cloudflare's Default origin the admin node is asked for the gym's
        // own hostname, and its nginx answers only names attached to its
        // NodePanel site (a bare 404 otherwise). So the custom domain goes onto
        // the site before Cloudflare sends it over. A problem here does not
        // stop the move; the check after the switch-over reports it.
        $customDomainAttachProblem = $targetIsAdminNode
            ? $this->attachCustomDomainToAdminSite($gym, $targetNode, $migration)
            : null;

        // Step 3: Update DNS / Cloudflare. A gym served by the admin node has no
        // host node recorded (server_node_id null), as everywhere else here.
        $migration->markStatus('updating_dns');
        $newServerNodeId = $targetIsAdminNode ? null : $targetNode->id;
        $gym->update([
            'server_node_id' => $newServerNodeId,
            'pending_server_node_id' => null,
        ]);
        $this->mergeMigrationMetadata($migration, [
            'cutover_applied' => true,
        ]);

        $migration->addLogEntry('dns_updated', 'Gym server assignment updated', [
            'new_server_node_id' => $newServerNodeId,
            'new_server_name' => $targetNode->name,
        ]);

        $dnsWarning = null;
        $migration->addLogEntry('dns_sync_start', 'Syncing Cloudflare routing to target origin', [
            'origin' => $dnsOrigin ?? 'default',
            'subdomain' => $gym->subdomain,
            'custom_domain' => $gym->custom_domain,
            'platform_hostname_id' => $gym->cloudflare_hostname_id,
            'custom_domain_hostname_id' => $gym->custom_domain_hostname_id,
        ]);

        $cloudflareResult = $this->syncGymCloudflareRouting($gym, $targetNode);
        if (!($cloudflareResult['success'] ?? false)) {
            $dnsWarning = (string) ($cloudflareResult['message'] ?? 'Cloudflare DNS sync failed.');
            $this->mergeMigrationMetadata($migration, [
                'dns_error' => $dnsWarning,
            ]);

            $migration->addLogEntry('dns_update_warning', $dnsWarning);
        } else {
            $this->mergeMigrationMetadata($migration, [
                'dns_error' => null,
            ]);
            $migration->addLogEntry('dns_sync_complete', 'Cloudflare routing synced to target origin.', [
                'origin' => $dnsOrigin ?? 'default',
                'platform_hostname_id' => $gym->cloudflare_hostname_id,
                'custom_domain_hostname_id' => $gym->custom_domain_hostname_id,
            ]);
            if (isset($cloudflareResult['warning'])) {
                $migration->addLogEntry('custom_domain_twin_warning', (string) $cloudflareResult['warning']);
            }
        }

        // Cloudflare accepting the new origin does not mean visitors on the
        // custom domain reach the admin node, so look.
        $customDomainWarning = $targetIsAdminNode && $dnsWarning === null
            ? $this->confirmCustomDomainServedHere($gym, $sourceNode, $customDomainAttachProblem, $migration)
            : $customDomainAttachProblem;
        $this->mergeMigrationMetadata($migration, [
            'custom_domain_error' => $customDomainWarning,
        ]);

        $goCardlessSyncWarning = null;
        $migration->addLogEntry('partner_settings_sync_start', 'Syncing platform GoCardless partner settings to target node.');
        $goCardlessSyncResult = $this->syncPlatformGoCardlessSettingsToTargetNode($targetNode);
        if (!($goCardlessSyncResult['success'] ?? false)) {
            $goCardlessSyncWarning = (string) ($goCardlessSyncResult['message'] ?? 'GoCardless partner settings sync failed.');
            $this->mergeMigrationMetadata($migration, [
                'platform_gocardless_sync_error' => $goCardlessSyncWarning,
            ]);
            $migration->addLogEntry('partner_settings_sync_warning', $goCardlessSyncWarning);
        } else {
            $this->mergeMigrationMetadata($migration, [
                'platform_gocardless_sync_error' => null,
            ]);
            $migration->addLogEntry('partner_settings_sync_complete', 'Platform GoCardless partner settings synced.', [
                'skipped' => $goCardlessSyncResult['skipped'] ?? null,
            ]);
        }

        // Step 4: Clean up source data.
        // The purge deletes the only copy of anything the target does not have.
        // Hold it when traffic may still be going to the source (Cloudflare did
        // not switch), or when the source took writes after the export. The
        // check before the switch-over does not cover the Cloudflare switch
        // itself, so the counts are compared again here.
        // A custom domain that does not reach the target yet may still reach
        // the source, so it holds the purge like a failed Cloudflare switch.
        $purgeHoldReason = null;
        if ($shouldPurgeSource) {
            $purgeHoldReason = $this->sourcePurgeHoldReason($gym, $sourceNode, $useSingleDb, $dnsWarning ?? $customDomainWarning, true, $exportCounts);
        }

        $cleanupError = null;
        if ($purgeHoldReason !== null) {
            $this->holdSourcePurge($migration, $purgeHoldReason);
            $cleanupResult = null;
        } else {
            $cleanupResult = $this->cleanupSourceData($gym, $sourceNode, $migration, $useSingleDb, $oldTenantDb, $shouldPurgeSource);
        }

        if ($cleanupResult !== null && !$cleanupResult['success']) {
            $cleanupError = $cleanupResult['message'] ?? 'unknown';
        }

        if ($cleanupError !== null) {
            $this->mergeMigrationMetadata($migration, [
                'cleanup_error' => $cleanupError,
                'source_cleanup_succeeded' => false,
            ]);
            $migration->markStatus('cleanup_failed', $cleanupError);
            $migration->addLogEntry('cleanup_resume_required', 'Source cleanup must be resumed to remove stale source data.', [
                'migration_id' => $migration->id,
            ]);

            return [
                'success' => false,
                'partial_success' => true,
                'requires_cleanup_resume' => true,
                'message' => 'Target import and cutover succeeded, but source cleanup failed. Resume cleanup to remove stale source data.',
                'migration_id' => $migration->id,
            ];
        }

        // Step 5: Complete.
        $migration->markStatus('completed');
        $this->mergeMigrationMetadata($migration, [
            'cleanup_error' => null,
            'source_cleanup_succeeded' => $cleanupResult !== null,
            'cleanup_skipped' => $cleanupResult === null,
        ]);

        Log::info('Tenant migration completed', [
            'gym_id' => $gym->id,
            'migration_id' => $migration->id,
            'from' => $sourceNode?->name ?? 'admin',
            'to' => $targetNode->name,
        ]);

        $message = $customDomainWarning !== null
            ? 'Tenant migrated, but its custom domain does not work from the new node yet.'
            : 'Tenant migrated successfully.';
        if ($dnsWarning !== null) {
            $message .= ' (Warning: Cloudflare subdomain update failed — route this tenant manually in Cloudflare before traffic cutover.)';
        }
        if ($customDomainWarning !== null) {
            $message .= ' (Warning: ' . $customDomainWarning . ')';
        }
        if ($goCardlessSyncWarning !== null) {
            $message .= ' (Warning: platform GoCardless partner settings did not sync to the target node automatically.)';
        }
        if ($cleanupResult === null && !$shouldPurgeSource) {
            $message .= ' (Warning: source cleanup is disabled for this migration, so stale data remains on the source server until a manual purge runs.)';
        }
        if ($purgeHoldReason !== null) {
            $message .= ' (Warning: ' . $this->heldPurgeMessage($migration, $purgeHoldReason) . ')';
        }
        if ($cleanupError !== null) {
            $message .= ' (Warning: source cleanup failed — data may still exist on the original server.)';
        }
        if ($useSingleDb) {
            $message .= ' (Note: the source was checked for new rows added during the move. Changes to existing rows, such as an edited member, are not detected.)';
        }

        $migration->addLogEntry('completed', $message, [
            'total_duration_s' => $migration->started_at
                ? round(now()->diffInSeconds($migration->started_at), 1)
                : null,
            'dns_warning' => $dnsWarning,
            'custom_domain_warning' => $customDomainWarning,
        ]);

        $this->queueOwnerNodeReadyEmail($gym, $targetNode);

        return [
            'success' => true,
            'message' => $message,
            'migration_id' => $migration->id,
            'custom_domain_warning' => $customDomainWarning,
        ];
    }

    /**
     * A gym landing on the node launched for it gets its owner a "your server
     * is ready" email once the gym's address answers there. Shared nodes: no-op.
     */
    private function queueOwnerNodeReadyEmail(Gym $gym, ServerNode $targetNode): void
    {
        try {
            GymNodeReadyNotifier::queueIfDedicatedNode($gym->fresh() ?? $gym, $targetNode);
        } catch (\Throwable $e) {
            Log::warning('Could not queue the gym node ready email.', [
                'gym_id' => $gym->id,
                'node_id' => $targetNode->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resume a failed or incomplete migration from the admin UI.
     *
     * @return array{success: bool, partial_success?: bool, requires_cleanup_resume?: bool, message?: string, migration_id?: int}
     */
    public function resume(Gym $gym, TenantMigration $migration): array
    {
        if ((int) $migration->gym_id !== (int) $gym->id) {
            return [
                'success' => false,
                'message' => 'Migration does not belong to this gym.',
            ];
        }

        $targetNode = ServerNode::query()->find($migration->to_node_id);
        if (!$targetNode) {
            return [
                'success' => false,
                'message' => 'Target node for this migration no longer exists.',
            ];
        }

        if ($migration->status === 'completed') {
            return [
                'success' => true,
                'message' => 'Migration is already completed.',
                'migration_id' => (int) $migration->id,
            ];
        }

        $status = (string) $migration->status;
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $cutoverApplied = (bool) ($metadata['cutover_applied'] ?? false);
        if (!$cutoverApplied) {
            // Legacy rows may miss metadata; use explicit log step evidence only.
            $cutoverApplied = $this->migrationLogHasStep($migration, 'dns_updated');
        }

        // Cleanup-only resume is safe only for explicit cleanup_failed rows, or
        // in-progress rows that already show cutover evidence.
        $cleanupOnlyResume = $status === 'cleanup_failed'
            || ($cutoverApplied && !in_array($status, ['failed', 'completed'], true));

        if ($cleanupOnlyResume) {
            $sourceNode = $migration->fromNode;
            $useSingleDb = ((string) config('tenancy.mode', 'single_db')) === 'single_db';
            $oldTenantDb = $this->resolveOldTenantDatabaseForCleanup($migration, $gym);
            // Resume must not purge a source the move itself was told to keep.
            $shouldPurgeSource = array_key_exists('purge_source_after_migration', $metadata)
                ? (bool) $metadata['purge_source_after_migration']
                : (bool) config('tenancy.purge_source_after_migration');

            $migration->addLogEntry('resume_cleanup_start', 'Resume requested: retrying source cleanup.');

            $hostIsTarget = (bool) $targetNode->is_admin_node
                ? self::gymHostedOnAdminNode($gym)
                : ($gym->server_node_id !== null && (int) $gym->server_node_id === (int) $migration->to_node_id);

            // tenant:purge-source-copy already removed the source copy. Rows it
            // purged before it closed them itself are still cleanup_failed, so
            // they block new moves. Close the row; there is nothing to delete.
            if ($this->sourceAlreadyPurged($migration, $metadata)) {
                $heldReason = trim((string) ($metadata['source_purge_held'] ?? ''));
                $updates = [
                    'cleanup_error' => null,
                    'source_cleanup_succeeded' => true,
                    'cleanup_skipped' => false,
                    'source_purge_held' => null,
                ];
                if ($heldReason !== '') {
                    $updates['source_purge_held_resolved'] = $heldReason;
                }
                $this->mergeMigrationMetadata($migration, $updates);
                $migration->markStatus('completed');
                $migration->addLogEntry('resume_completed', 'Resume completed. The source copy was already purged, so nothing was deleted.');

                // The owner email only when members are known to reach the target.
                if ($hostIsTarget
                    && trim((string) ($metadata['dns_error'] ?? '')) === ''
                    && $this->migrationLogHasStep($migration, 'dns_sync_complete')) {
                    $this->queueOwnerNodeReadyEmail($gym, $targetNode);
                }

                return [
                    'success' => true,
                    'message' => 'The move is complete. The source copy was already purged, so nothing was deleted.',
                    'migration_id' => (int) $migration->id,
                ];
            }

            // The gym's host was changed after this move stopped, for example by
            // an operator fixing a wrong host record. Pointing Cloudflare at this
            // move's target, or purging its source, could then send members and
            // payments to a node that does not serve the gym, or delete the live
            // copy. Change nothing and hold the purge.
            if (!$hostIsTarget) {
                if ($shouldPurgeSource) {
                    $this->holdSourcePurge($migration, self::HOLD_HOST_CHANGED);
                }
                $refusedContext = [
                    'gym_server_node_id' => $gym->server_node_id,
                    'to_node_id' => $migration->to_node_id,
                ];

                // Whether the source still has the whole gym. With no purge started it
                // does. A single_db purge is one transaction, so after a failed one
                // the source either still has the gym, untouched, or has lost it
                // completely: ask it. Otherwise the answer is unknown.
                $sourceHasGym = null;
                $sourceIsWhole = !$this->sourcePurgeStarted($migration);
                if (!$sourceIsWhole) {
                    $sourceHasGym = $this->singleDbSourceStillHasGym($gym, $sourceNode, $useSingleDb);
                    $refusedContext['source_has_gym'] = $sourceHasGym;
                    $sourceIsWhole = $sourceHasGym === true;
                }

                // The source copy is gone, or may be. Keep the row open: it blocks a
                // new move, which would copy what is left of the source over the
                // target. If the gym really runs on the target, setting its host
                // back there and clicking Resume finishes this move.
                if (!$sourceIsWhole) {
                    if ($sourceHasGym === false) {
                        $migration->addLogEntry('resume_refused', 'Resume changed nothing: the gym is no longer assigned to the target node of this move, and the source node no longer has the gym.', $refusedContext);

                        return [
                            'success' => false,
                            'message' => 'The gym is no longer assigned to the target node of this move, so Resume changed nothing. Cloudflare routing was not touched. The source node no longer has the gym: its copy there has been deleted. This move stays open and blocks a new one. Set the gym\'s host back to the target node, then click Resume to finish this move.',
                            'migration_id' => (int) $migration->id,
                        ];
                    }

                    $migration->addLogEntry('resume_refused', 'Resume changed nothing: the gym is no longer assigned to the target node of this move, and a purge of the source had already started.', $refusedContext);

                    return [
                        'success' => false,
                        'message' => 'The gym is no longer assigned to the target node of this move, so Resume changed nothing. Cloudflare routing was not touched. '
                            . ($useSingleDb ? 'The source copy may already be deleted' : 'Part of the source copy may already be deleted')
                            . ', so this move stays open and blocks a new one. If the gym really runs on the target node, set it back there and click Resume. That Resume deletes the source copy, so first check that members use the target node.',
                        'migration_id' => (int) $migration->id,
                    ];
                }

                // Both copies are whole. Close the row as failed: an open row blocks
                // every new move for the gym, and neither Resume nor
                // tenant:purge-source-copy can finish it while the gym is on another
                // node. A failed row never has its source purged. Resume stays off
                // for it: restarting it would copy the gym from wherever it runs now
                // over the target, so a new move goes through the Migrate form.
                $refusedMessage = 'The gym is no longer assigned to the target node of this move, so Resume changed nothing and closed the move as failed. Cloudflare routing was not touched and both copies were kept. '
                    . ($sourceHasGym === true ? 'The source node still has the gym, so the earlier purge deleted nothing. ' : '')
                    . 'Check which node really serves the gym. If it still needs to move, start a new move with Migrate Tenant Data. Resume is turned off for this move.';
                $migration->addLogEntry('resume_refused', 'Resume changed nothing and closed the move as failed: the gym is no longer assigned to the target node of this move.', $refusedContext);
                $this->mergeMigrationMetadata($migration, ['closed_after_host_change' => true]);
                $migration->markStatus('failed', $refusedMessage);

                return [
                    'success' => false,
                    'message' => $refusedMessage,
                    'migration_id' => (int) $migration->id,
                ];
            }

            // An earlier Resume held the purge because the host had changed. The gym
            // is on the target again, so that reason is stale: decide afresh below,
            // or the row would complete with a hold that names the wrong cause.
            if (trim((string) ($metadata['source_purge_held'] ?? '')) === self::HOLD_HOST_CHANGED) {
                $this->mergeMigrationMetadata($migration, ['source_purge_held' => null]);
                $migration->addLogEntry('cleanup_hold_cleared', 'The gym is on the target node again, so the hold for a changed host no longer applies. The purge checks run again.');
                $metadata = is_array($migration->metadata) ? $migration->metadata : [];
            }

            // The gym already points at the target on the admin. If the run
            // stopped during the Cloudflare switch, or the switch failed,
            // Cloudflare may still send members to the source, whose syncs the
            // admin now refuses. Retry the switch (it is an idempotent upsert)
            // so Resume finishes the move instead of only closing the row. This
            // includes rows whose purge already started: members must reach the
            // target either way. When the switch was needed and works now, the
            // purge is held (see resumePurgeHoldReason): until this Resume the
            // source took the gym's traffic.
            $routingRetried = false;
            if (!$this->migrationLogHasStep($migration, 'dns_sync_complete')
                || trim((string) ($metadata['dns_error'] ?? '')) !== '') {
                $this->retryCloudflareRouting($gym, $targetNode, $migration);
                $routingRetried = true;
                $metadata = is_array($migration->metadata) ? $migration->metadata : [];
            }
            $routingError = trim((string) ($metadata['dns_error'] ?? ''));
            $routingWarning = $routingError !== ''
                ? ' Cloudflare still does not send the gym\'s address to the target node (' . rtrim($routingError, '.')
                    . '). Fix the routing in Cloudflare: members may still reach the old node.'
                : '';

            // The same checks as migrate(): a worker that died between the
            // switch-over and the purge leaves this row mid-way, and Resume
            // would otherwise purge a source that may still be taking traffic
            // or holds rows the target does not have.
            $purgeHoldReason = $shouldPurgeSource
                ? $this->resumePurgeHoldReason($gym, $sourceNode, $migration, $useSingleDb, $metadata, $routingRetried)
                : null;

            if ($purgeHoldReason !== null) {
                $this->holdSourcePurge($migration, $purgeHoldReason);
                $this->mergeMigrationMetadata($migration, [
                    'cleanup_error' => null,
                    'source_cleanup_succeeded' => false,
                    'cleanup_skipped' => true,
                ]);

                $migration->markStatus('completed');
                $migration->addLogEntry('resume_completed', 'Resume completed. The source copy was kept.');

                // Tell the owner their node is ready only once members reach it.
                if ($routingError === '') {
                    $this->queueOwnerNodeReadyEmail($gym, $targetNode);
                }

                // A routing hold already says Cloudflare failed; any other hold
                // reason would hide it.
                return [
                    'success' => $routingError === '',
                    'partial_success' => $routingError !== '',
                    'message' => 'The move is complete. ' . ucfirst($this->heldPurgeMessage($migration, $purgeHoldReason))
                        . ($purgeHoldReason !== self::HOLD_ROUTING_FAILED ? $routingWarning : ''),
                    'migration_id' => (int) $migration->id,
                ];
            }

            $cleanupResult = $this->cleanupSourceData($gym, $sourceNode, $migration, $useSingleDb, $oldTenantDb, $shouldPurgeSource);

            if ($cleanupResult !== null && !($cleanupResult['success'] ?? false)) {
                $cleanupError = (string) ($cleanupResult['message'] ?? 'unknown');
                $this->mergeMigrationMetadata($migration, [
                    'cleanup_error' => $cleanupError,
                    'source_cleanup_succeeded' => false,
                ]);
                $migration->markStatus('cleanup_failed', $cleanupError);

                return [
                    'success' => false,
                    'partial_success' => true,
                    'requires_cleanup_resume' => true,
                    'message' => 'Cleanup retry failed: ' . $cleanupError,
                    'migration_id' => (int) $migration->id,
                ];
            }

            $this->mergeMigrationMetadata($migration, [
                'cleanup_error' => null,
                'source_cleanup_succeeded' => $cleanupResult !== null,
                'cleanup_skipped' => $cleanupResult === null,
            ]);

            $migration->markStatus('completed');
            $migration->addLogEntry('resume_completed', 'Resume completed successfully.');

            if ($routingError === '') {
                $this->queueOwnerNodeReadyEmail($gym, $targetNode);
            }

            return [
                'success' => $routingError === '',
                'partial_success' => $routingError !== '',
                'message' => ($cleanupResult === null
                    ? 'The move is complete. Source cleanup is turned off for this move, so the source copy was kept.'
                    : 'Migration cleanup resumed and completed successfully.') . $routingWarning,
                'migration_id' => (int) $migration->id,
            ];
        }

        // Resume closed this move because the gym's host had changed. Starting it
        // again would copy the gym from the node that serves it now onto the
        // target, over anything saved there since the switch. A new move has to
        // be started on purpose, from the Migrate form.
        if ($status === 'failed' && ($metadata['closed_after_host_change'] ?? false) === true) {
            $migration->addLogEntry('resume_refused', 'Resume did not restart this move: it was closed because the gym\'s host had changed.');

            return [
                'success' => false,
                'message' => 'Resume does not restart this move, because it was closed after the gym\'s host changed. A restart would copy the gym from the node that serves it now onto the target, over anything saved there since. If the gym still needs to move, start a new move with Migrate Tenant Data.',
                'migration_id' => (int) $migration->id,
            ];
        }

        // If a stale in-progress row exists, close it first so a fresh attempt can start.
        if (!in_array($status, ['failed', 'completed'], true)) {
            $migration->addLogEntry('resume_mark_failed', 'Resume requested: previous in-progress attempt marked failed before restart.');
            $migration->fail('Resume requested: previous attempt marked failed.');
            $this->clearPendingMove($gym);
        } else {
            $migration->addLogEntry('resume_restart', 'Resume requested: starting a fresh migration attempt.');
        }

        return $this->migrate($gym, $targetNode);
    }

    /**
     * Build a summary of source data for migration logging.
     *
     * Counts rows in key tables so the migration log shows exactly what was transferred.
     */
    private function buildSourceDataSummary(Gym $gym, bool $useSingleDb): array
    {
        $summary = [
            'gym_id' => $gym->id,
            'gym_name' => $gym->name,
        ];

        try {
            $summary['user_count'] = User::where('gym_id', $gym->id)->count();
            $summary['member_count'] = User::where('gym_id', $gym->id)->where('role', 'member')->count();
            $summary['staff_count'] = User::where('gym_id', $gym->id)->whereIn('role', ['gym_owner', 'gym_trainer'])->count();

            // Key business tables — count if they exist and have gym_id.
            $tablesToCount = [
                'memberships' => 'Memberships',
                'membership_plans' => 'Membership Plans',
                'payments' => 'Payments',
                'transactions' => 'Transactions',
                'check_ins' => 'Check-ins',
                'class_bookings' => 'Class Bookings',
                'feedback' => 'Feedback',
                'products' => 'Products',
                'passes' => 'Passes',
                'webcam_captures' => 'Webcam Captures',
                'settings' => 'Settings',
                'incidents' => 'Incidents',
                'audit_logs' => 'Audit Logs',
            ];

            $tableCounts = [];
            foreach ($tablesToCount as $table => $label) {
                if (Schema::hasTable($table)) {
                    try {
                        $count = DB::table($table)->where('gym_id', $gym->id)->count();
                        if ($count > 0) {
                            $tableCounts[$table] = $count;
                        }
                    } catch (\Throwable) {
                        // Table may not have gym_id column.
                    }
                }
            }

            $summary['table_row_counts'] = $tableCounts;

            // Revenue summary.
            if (Schema::hasTable('payments')) {
                try {
                    $revenueSummary = DB::table('payments')
                        ->where('gym_id', $gym->id)
                        ->selectRaw('COUNT(*) as total_payments, COALESCE(SUM(amount), 0) as total_amount, MIN(created_at) as earliest_payment, MAX(created_at) as latest_payment')
                        ->first();

                    if ($revenueSummary) {
                        $summary['revenue'] = [
                            'total_payments' => (int) $revenueSummary->total_payments,
                            'total_amount' => (float) $revenueSummary->total_amount,
                            'earliest_payment' => $revenueSummary->earliest_payment,
                            'latest_payment' => $revenueSummary->latest_payment,
                        ];
                    }
                } catch (\Throwable) {
                    // Revenue summary is best-effort.
                }
            }

            if (Schema::hasTable('transactions')) {
                try {
                    $txSummary = DB::table('transactions')
                        ->where('gym_id', $gym->id)
                        ->selectRaw('COUNT(*) as total_transactions, COALESCE(SUM(total), 0) as total_revenue')
                        ->first();

                    if ($txSummary) {
                        $summary['transactions'] = [
                            'total_transactions' => (int) $txSummary->total_transactions,
                            'total_revenue' => (float) $txSummary->total_revenue,
                        ];
                    }

                    // Also count transaction_items.
                    if (Schema::hasTable('transaction_items')) {
                        $txIds = DB::table('transactions')
                            ->where('gym_id', $gym->id)
                            ->pluck('id');

                        if ($txIds->isNotEmpty()) {
                            $itemCount = DB::table('transaction_items')
                                ->whereIn('transaction_id', $txIds)
                                ->count();
                            $summary['transactions']['total_items'] = $itemCount;
                        }
                    }
                } catch (\Throwable) {
                    // Transaction summary is best-effort.
                }
            }

            // Photo counts.
            $memberPhotos = User::where('gym_id', $gym->id)
                ->whereNotNull('photo_path')
                ->where('photo_path', '!=', '')
                ->where('photo_path', '!=', MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN)
                ->count();
            $webcamPhotos = WebcamCapture::where('gym_id', $gym->id)
                ->whereNotNull('local_path')
                ->where('local_path', '!=', '')
                ->count();

            $summary['photos'] = [
                'member_photos' => $memberPhotos,
                'webcam_captures' => $webcamPhotos,
            ];
        } catch (\Throwable $e) {
            $summary['error'] = 'Could not build complete summary: ' . mb_substr($e->getMessage(), 0, 200);
        }

        return $summary;
    }

    /**
     * Clean up source data after a successful migration.
     *
     * Handles:
     * - single_db: purge gym-scoped rows on source node via internal API
     * - multi_db: drop tenant database on source node via internal API
     * - admin (local) source: purge local gym-scoped rows, users, and photos
     *
     * @return array{success: bool, message?: string}|null  Null if cleanup was skipped.
     */
    private function cleanupSourceData(
        Gym $gym,
        ?ServerNode $sourceNode,
        TenantMigration $migration,
        bool $useSingleDb,
        ?string $oldTenantDb,
        bool $purgeSourceAfterMigration,
    ): ?array {
        if (!$purgeSourceAfterMigration) {
            $migration->addLogEntry('cleanup_skipped', 'Source cleanup skipped (purge_source_after_migration=false). Old data remains on source.');
            return null;
        }

        $migration->markStatus('cleaning_source');
        $cleanupStart = microtime(true);

        $migration->addLogEntry('cleanup_start', 'Starting source data cleanup', [
            'source_node' => $sourceNode?->name ?? 'admin (local)',
            'tenancy_mode' => $useSingleDb ? 'single_db' : 'multi_db',
        ]);

        $result = null;

        if ($sourceNode === null) {
            // Source is admin (local) — clean up locally.
            $result = $this->purgeLocalSourceData($gym, $migration, $useSingleDb, $oldTenantDb);
        } elseif ($useSingleDb) {
            // Remote single_db cleanup.
            $result = $this->purgeSingleDbTenantOnSourceNode($gym, $sourceNode, $migration);
        } else {
            // Remote multi_db cleanup — drop the tenant database.
            $result = $this->purgeMultiDbTenantOnSourceNode($gym, $sourceNode, $oldTenantDb);
        }

        $cleanupDuration = round(microtime(true) - $cleanupStart, 2);

        if ($result !== null && !$result['success']) {
            $migration->addLogEntry('cleanup_failed', 'Source cleanup failed: ' . ($result['message'] ?? 'unknown'), [
                'duration_s' => $cleanupDuration,
            ]);

            Log::warning('Tenant migration source cleanup failed', [
                'gym_id' => $gym->id,
                'migration_id' => $migration->id,
                'from_node_id' => $sourceNode?->id,
                'error' => $result['message'] ?? 'unknown',
            ]);
        } else {
            $migration->addLogEntry('cleanup_complete', 'Source data cleanup completed', [
                'duration_s' => $cleanupDuration,
                'details' => $result['details'] ?? null,
            ]);
        }

        return $result;
    }

    /**
     * Purge local (admin node) source data after migration.
     *
     * Removes gym-scoped rows from all tables and users, and optionally drops
     * the old tenant database (multi_db mode). Files stay on disk.
     */
    private function purgeLocalSourceData(
        Gym $gym,
        TenantMigration $migration,
        bool $useSingleDb,
        ?string $oldTenantDb,
    ): array {
        $purged = [];
        $preservedUserIds = [];

        try {
            $gymId = (int) $gym->id;

            // Keep the files, the same rule as the clean-up on a client node
            // (GymDataPurgeService after a move). The move copies only member
            // photos, check-in pictures and logos, and a failed copy does not stop
            // it, so this disk may hold the only copy of a file the target's rows
            // point at. List them first: once the rows are gone, nothing says
            // which files were this gym's.
            $keptReport = $this->localGymFilesKeptReport($gym);
            if (!$useSingleDb && $oldTenantDb !== null && $oldTenantDb !== '') {
                // In multi_db the rows that name member documents, attachments and
                // the like live in the old tenant database, which is dropped below.
                // The central listing above does not see them.
                $keptReport = $this->withOldTenantDatabaseFiles($keptReport, $oldTenantDb, $migration);
            }
            $keptFiles = $this->recordSourceFilesKept($migration, null, $keptReport);
            $purged['files_kept'] = $keptFiles;

            if ($useSingleDb) {
                // Delete gym-scoped rows from all relevant tables.
                $dbRow = DB::selectOne('SELECT DATABASE() as db');
                $dbName = (string) (($dbRow->db ?? null) ?: DB::connection()->getDatabaseName());

                // Before ANY table sweep, identify and shield users that must be preserved
                // (awaiting-approval gym owners). Temporarily detach them from the gym so that
                // no FK cascade, trigger, or information_schema-driven sweep can affect them.
                $preservedUserIds = $this->identifyPreservedUsers($gymId);
                if ($preservedUserIds !== []) {
                    DB::table('users')
                        ->whereIn('id', $preservedUserIds)
                        ->update(['gym_id' => null]);

                    Log::info('Tenant migration: shielded preserved users before purge sweep', [
                        'gym_id' => $gymId,
                        'preserved_user_ids' => $preservedUserIds,
                    ]);

                    $migration->addLogEntry('users_shielded', 'Preserved users detached from gym before purge sweep', [
                        'preserved_user_ids' => $preservedUserIds,
                    ]);
                }

                // Tables that don't cascade on gym deletion.
                $purgeTables = [
                    'audit_logs',
                    'login_attempts',
                    'email_logs',
                    'reach_automation_sends',
                    'reach_automation_settings',
                    'reach_email_campaign_recipients',
                    'reach_email_campaigns',
                    'reach_email_templates',
                ];

                foreach ($purgeTables as $table) {
                    if (Schema::hasTable($table)) {
                        $deleted = DB::table($table)->where('gym_id', $gymId)->delete();
                        if ($deleted > 0) {
                            $purged[$table] = $deleted;
                        }
                    }
                }

                // Delete dependent rows without gym_id.
                if (Schema::hasTable('transaction_items')) {
                    $txIds = DB::table('transactions')->where('gym_id', $gymId)->pluck('id');
                    if ($txIds->isNotEmpty()) {
                        $itemsDeleted = 0;
                        foreach ($txIds->chunk(1000) as $chunk) {
                            $itemsDeleted += DB::table('transaction_items')->whereIn('transaction_id', $chunk->all())->delete();
                        }
                        if ($itemsDeleted > 0) {
                            $purged['transaction_items'] = $itemsDeleted;
                        }
                    }
                }

                if (Schema::hasTable('feedback_internal_notes')) {
                    $fbIds = DB::table('feedback')->where('gym_id', $gymId)->pluck('id');
                    if ($fbIds->isNotEmpty()) {
                        $notesDeleted = 0;
                        foreach ($fbIds->chunk(1000) as $chunk) {
                            $notesDeleted += DB::table('feedback_internal_notes')->whereIn('feedback_id', $chunk->all())->delete();
                        }
                        if ($notesDeleted > 0) {
                            $purged['feedback_internal_notes'] = $notesDeleted;
                        }
                    }
                }

                // Now delete from all gym_id-scoped tables.
                $tables = DB::select(
                    "SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = ? AND column_name = 'gym_id'",
                    [$dbName]
                );

                // The platform's own records of the gym (its node launch, hardware
                // orders, email package, failed platform payments) are not a copy of
                // the gym's data. They stay here.
                $excludedTables = [
                    'gyms',
                    'users',
                    'tenant_migrations',
                    ...GymDataPurgeService::PLATFORM_OWNED_TABLES,
                    ...self::ADMIN_OWNED_GYM_TABLES,
                ];

                foreach ($tables as $row) {
                    $table = (string) ($row->table_name ?? '');
                    if ($table === '' || in_array($table, $excludedTables, true)) {
                        continue;
                    }
                    if (isset($purged[$table])) {
                        continue; // Already handled above.
                    }

                    try {
                        $deleted = DB::table($table)->where('gym_id', $gymId)->delete();
                        if ($deleted > 0) {
                            $purged[$table] = $deleted;
                        }
                    } catch (\Throwable) {
                        // Best-effort; some tables may have FK constraints.
                    }
                }

                // Delete users last (the preserved owners are already detached from gym_id).
                $userPurge = $this->purgeLocalGymUsers($gymId);
                $purged['users'] = $userPurge['deleted'];
                if ($userPurge['preserved_awaiting_approval_owners'] > 0) {
                    $purged['users_preserved_awaiting_approval_owners'] = $userPurge['preserved_awaiting_approval_owners'];
                }

                // Restore gym_id on preserved users so they remain associated with the gym
                // on the admin node (visible in All Users, awaiting-approval queue, etc.).
                if ($preservedUserIds !== []) {
                    $stillExist = DB::table('users')
                        ->whereIn('id', $preservedUserIds)
                        ->pluck('id')
                        ->all();

                    if ($stillExist !== []) {
                        DB::table('users')
                            ->whereIn('id', $stillExist)
                            ->update(['gym_id' => $gymId]);
                    }

                    $missing = array_diff($preservedUserIds, $stillExist);
                    if ($missing !== []) {
                        Log::error('Tenant migration: preserved users were unexpectedly deleted during purge sweep', [
                            'gym_id' => $gymId,
                            'missing_user_ids' => array_values($missing),
                        ]);

                        $migration->addLogEntry('users_shield_failure', 'Some preserved users were deleted despite shielding', [
                            'missing_user_ids' => array_values($missing),
                        ]);
                    } else {
                        $migration->addLogEntry('users_restored', 'Preserved users re-associated with gym after purge', [
                            'restored_user_ids' => $stillExist,
                        ]);
                    }

                    $purged['users_preserved_and_restored'] = count($stillExist);
                }

                $migration->addLogEntry('cleanup_rows_purged', 'Source rows deleted from local database (single_db)', [
                    'tables_purged' => $purged,
                ]);
            } else {
                // multi_db: drop the old tenant database.
                if ($oldTenantDb !== null && $oldTenantDb !== '') {
                    $safeName = preg_replace('/[^A-Za-z0-9_]/', '', $oldTenantDb);
                    if ($safeName !== '') {
                        DB::statement("DROP DATABASE IF EXISTS `{$safeName}`");
                        $purged['tenant_database_dropped'] = $safeName;

                        $migration->addLogEntry('cleanup_db_dropped', 'Old tenant database dropped on admin node', [
                            'database' => $safeName,
                        ]);
                    }
                }

                // Also delete users from central DB.
                $userPurge = $this->purgeLocalGymUsers($gymId);
                $purged['users'] = $userPurge['deleted'];
                if ($userPurge['preserved_awaiting_approval_owners'] > 0) {
                    $purged['users_preserved_awaiting_approval_owners'] = $userPurge['preserved_awaiting_approval_owners'];
                }
            }

            return ['success' => true, 'details' => $purged];
        } catch (\Throwable $e) {
            // If an exception occurred after shielding preserved users (gym_id set to null),
            // restore their gym_id so they don't become orphaned.
            if ($preservedUserIds !== []) {
                try {
                    DB::table('users')
                        ->whereIn('id', $preservedUserIds)
                        ->whereNull('gym_id')
                        ->update(['gym_id' => (int) $gym->id]);
                } catch (\Throwable) {
                    // Best effort — log but don't mask the original error.
                    Log::error('Tenant migration: failed to restore preserved users after purge error', [
                        'gym_id' => $gym->id,
                        'preserved_user_ids' => $preservedUserIds,
                    ]);
                }
            }

            return ['success' => false, 'message' => $e->getMessage(), 'details' => $purged];
        }
    }

    /**
     * Identify users that must be preserved during a gym purge.
     *
     * Returns IDs of gym owners who are awaiting approval (approved_at IS NULL).
     * These users must remain on the admin node even after the tenant data is migrated.
     *
     * @return int[]
     */
    private function identifyPreservedUsers(int $gymId): array
    {
        return DB::table('users')
            ->where('gym_id', $gymId)
            ->where('role', 'gym_owner')
            ->whereNull('approved_at')
            ->pluck('id')
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Purge local users for a migrated gym while preserving awaiting-approval gym owners.
     *
     * Awaiting-approval owners must remain visible on the admin node (All Users / approval queue)
     * even after the tenant is moved to a client node.
     *
     * Note: In the single_db path, preserved users are already detached from gym_id before this
     * method is called (shielded by purgeLocalSourceData). This method still performs its own
     * identification as a safety net for the multi_db path and for direct invocations.
     *
     * @return array{deleted: int, preserved_awaiting_approval_owners: int}
     */
    private function purgeLocalGymUsers(int $gymId): array
    {
        $preservedOwnerIds = $this->identifyPreservedUsers($gymId);

        if ($preservedOwnerIds !== []) {
            Log::info('Tenant migration: preserving awaiting-approval gym owners during user purge', [
                'gym_id' => $gymId,
                'preserved_owner_ids' => $preservedOwnerIds,
            ]);
        }

        $deleteQuery = DB::table('users')->where('gym_id', $gymId);
        if ($preservedOwnerIds !== []) {
            $deleteQuery->whereNotIn('id', $preservedOwnerIds);
        }

        $deleted = $deleteQuery->delete();

        // Safety check: verify preserved users still exist after the delete.
        if ($preservedOwnerIds !== []) {
            $survivingCount = DB::table('users')
                ->whereIn('id', $preservedOwnerIds)
                ->count();

            if ($survivingCount !== count($preservedOwnerIds)) {
                Log::error('Tenant migration: some preserved gym owners were unexpectedly deleted', [
                    'gym_id' => $gymId,
                    'expected_preserved' => count($preservedOwnerIds),
                    'actual_surviving' => $survivingCount,
                    'preserved_owner_ids' => $preservedOwnerIds,
                ]);
            }
        }

        return [
            'deleted' => $deleted,
            'preserved_awaiting_approval_owners' => count($preservedOwnerIds),
        ];
    }

    /**
     * Determine if a gym move is eligible before running preflight/runtime checks.
     */
    private function resolveMoveEligibilityError(Gym $gym, ServerNode $targetNode, bool $useSingleDb): ?string
    {
        if (!$useSingleDb && $gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            return 'This gym is in a linked-gym network with share_dataset=true. Moving a single gym would require splitting the shared dataset; migrate the entire network or disable shared dataset first.';
        }

        if ((bool) $targetNode->is_admin_node) {
            if (self::gymHostedOnAdminNode($gym)) {
                return 'Gym is already on the admin node.';
            }
        } elseif ($targetNode->id === $gym->server_node_id) {
            return 'Gym is already on this server.';
        }

        $sourceNode = $gym->relationLoaded('serverNode')
            ? $gym->serverNode
            : ($gym->server_node_id ? $gym->serverNode()->first() : null);
        if ($sourceNode && !$sourceNode->is_admin_node && $this->sourceNodeHostnameConflictsWithGymHostname($gym, $sourceNode)) {
            $gymHostname = $this->resolveGymHostname($gym);
            return "This gym cannot be migrated while the source node uses the same public hostname ({$gymHostname}). Rehome or decommission the source node first, then retry.";
        }

        if (!$useSingleDb && !$gym->tenant_database) {
            return 'Gym has no tenant_database. Run `php artisan tenant:backfill-tenant-databases` then retry.';
        }

        $existing = TenantMigration::where('gym_id', $gym->id)->inProgress()->first();
        if ($existing) {
            return 'A migration is already in progress for this gym.';
        }

        return null;
    }

    private function sourceNodeHostnameConflictsWithGymHostname(Gym $gym, ServerNode $sourceNode): bool
    {
        $gymHostname = $this->resolveGymHostname($gym);
        if ($gymHostname === null) {
            return false;
        }

        $sourceHost = $this->extractHost((string) ($sourceNode->url ?? ''));
        if ($sourceHost === null) {
            return false;
        }

        return $sourceHost === $gymHostname;
    }

    private function resolveGymHostname(Gym $gym): ?string
    {
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')));
        if ($subdomain === '') {
            return null;
        }

        $baseDomain = trim(mb_strtolower((string) $this->cloudflare->baseDomain()), '.');
        if ($baseDomain === '') {
            return null;
        }

        return $subdomain . '.' . $baseDomain;
    }

    private function extractHost(string $value): ?string
    {
        $candidate = trim(mb_strtolower($value));
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && trim($host) !== '') {
                return trim(mb_strtolower($host));
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = trim($candidate, '/');

        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        if (str_contains($candidate, ':')) {
            $candidate = explode(':', $candidate, 2)[0];
        }

        $candidate = trim($candidate, '.');
        return $candidate !== '' ? $candidate : null;
    }

    private function clearPendingMove(Gym $gym): void
    {
        if ($gym->pending_server_node_id !== null) {
            $gym->update([
                'pending_server_node_id' => null,
            ]);
        }
    }

    /**
     * The row counts an export reported, in the shape kept in the migration's
     * metadata as `export_counts`.
     *
     * @param array<string,mixed> $exportResult
     * @return array{user_count: int|null, table_counts: array<string,int>|null}
     */
    private function exportCountsFrom(array $exportResult): array
    {
        $tableCounts = null;
        if (is_array($exportResult['table_counts'] ?? null)) {
            $tableCounts = [];
            foreach ($exportResult['table_counts'] as $table => $count) {
                $tableCounts[(string) $table] = (int) $count;
            }
        }

        return [
            'user_count' => is_numeric($exportResult['user_count'] ?? null) ? (int) $exportResult['user_count'] : null,
            'table_counts' => $tableCounts,
        ];
    }

    /**
     * Why the source copy must be kept for now, or null when purging it is
     * safe. migrate() and the cleanup-only Resume both ask this, so a Resume
     * click cannot get round the checks.
     *
     * @param array<string,mixed>|null $exportCounts null skips the row count comparison
     */
    private function sourcePurgeHoldReason(
        Gym $gym,
        ?ServerNode $sourceNode,
        bool $useSingleDb,
        ?string $dnsError,
        bool $routingConfirmed,
        ?array $exportCounts,
    ): ?string {
        if ($dnsError !== null && trim($dnsError) !== '') {
            return self::HOLD_ROUTING_FAILED;
        }

        if (!$routingConfirmed) {
            return self::HOLD_ROUTING_UNCONFIRMED;
        }

        if ($exportCounts === null) {
            return null;
        }

        return $this->sourceChangedSinceExport($gym, $sourceNode, $useSingleDb, $exportCounts);
    }

    /**
     * The hold decision for a cleanup-only Resume, read from what the
     * interrupted run recorded.
     *
     * @param array<string,mixed> $metadata
     */
    private function resumePurgeHoldReason(
        Gym $gym,
        ?ServerNode $sourceNode,
        TenantMigration $migration,
        bool $useSingleDb,
        array $metadata,
        bool $routingRetried = false,
    ): ?string {
        $alreadyHeld = trim((string) ($metadata['source_purge_held'] ?? ''));
        if ($alreadyHeld !== '') {
            return $alreadyHeld;
        }

        $dnsError = is_string($metadata['dns_error'] ?? null) ? $metadata['dns_error'] : null;

        // Routing reached the target only on this Resume. Until now members may
        // have used the source for as long as the row sat unfinished, and their
        // edits there do not change the row counts the check compares. Keep the
        // source for the operator to check. This comes before the purge-started
        // case below on purpose: a single_db purge is one transaction, so a row
        // left cleanup_failed usually still has the whole source, with every
        // payment, renewal, check-in and new member since the move. Purging it
        // now would delete the only copy of those. A failed retry leaves
        // dns_error set, and the checks below hold the purge for that.
        if ($routingRetried && ($dnsError === null || trim($dnsError) === '')) {
            return self::HOLD_ROUTING_LATE;
        }

        // Once a purge has started with routing in place, the checks passed on
        // that run, and part of the source may already be gone, which changes
        // its counts. Finishing the purge is then the only way to a clean state.
        if ($this->sourcePurgeStarted($migration)) {
            return $this->sourcePurgeHoldReason($gym, $sourceNode, $useSingleDb, $dnsError, true, null);
        }

        $routingConfirmed = $this->migrationLogHasStep($migration, 'dns_sync_complete');
        $exportCounts = is_array($metadata['export_counts'] ?? null) ? $metadata['export_counts'] : [];

        return $this->sourcePurgeHoldReason($gym, $sourceNode, $useSingleDb, $dnsError, $routingConfirmed, $exportCounts);
    }

    /**
     * Whether tenant:purge-source-copy already removed the source copy. Runs
     * before it set the flag left only the log entry.
     *
     * @param array<string,mixed> $metadata
     */
    private function sourceAlreadyPurged(TenantMigration $migration, array $metadata): bool
    {
        return ($metadata['source_cleanup_succeeded'] ?? false) === true
            || $this->migrationLogHasStep($migration, 'manual_purge');
    }

    /**
     * Whether a run already began deleting the source copy.
     */
    private function sourcePurgeStarted(TenantMigration $migration): bool
    {
        return in_array((string) $migration->status, ['cleanup_failed', 'cleaning_source'], true)
            || $this->migrationLogHasStep($migration, 'cleanup_start');
    }

    /**
     * Ask a single_db source node whether it still has the gym. Its purge
     * deletes the gym's rows and the gym itself in one transaction, so a gym
     * that is still there is whole, and one that is gone is gone completely.
     *
     * @return bool|null true when the source answers with the gym's counts,
     *                   false when it says the gym is not there, null when
     *                   that cannot be known (multi_db, the admin node as
     *                   source, or no clear answer)
     */
    private function singleDbSourceStillHasGym(Gym $gym, ?ServerNode $sourceNode, bool $useSingleDb): ?bool
    {
        if (!$useSingleDb || $sourceNode === null) {
            return null;
        }

        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/export-single-db-package', [
                    'gym_uuid' => $gym->uuid,
                    'counts_only' => true,
                ]);
        } catch (\Throwable) {
            return null;
        }

        if ($response->successful() && $response->json('success') === true && is_numeric($response->json('user_count'))) {
            return true;
        }

        // Only the export endpoint's own answer counts as "gone". Any other 404
        // (an old route, a proxy) says nothing about the gym.
        if ($response->status() === 404
            && $response->json('success') === false
            && $response->json('message') === 'Gym not found.') {
            return false;
        }

        return null;
    }

    /**
     * Point Cloudflare at the target again for a Resume, and record the result
     * the same way migrate() does, so the hold decision and the admin page see it.
     */
    private function retryCloudflareRouting(Gym $gym, ServerNode $targetNode, TenantMigration $migration): void
    {
        $migration->addLogEntry('dns_sync_start', 'Resume: syncing Cloudflare routing to target origin again.', [
            'subdomain' => $gym->subdomain,
            'custom_domain' => $gym->custom_domain,
        ]);

        $result = $this->syncGymCloudflareRouting($gym, $targetNode);
        if (!($result['success'] ?? false)) {
            $dnsError = (string) ($result['message'] ?? 'Cloudflare DNS sync failed.');
            $this->mergeMigrationMetadata($migration, [
                'dns_error' => $dnsError,
            ]);
            $migration->addLogEntry('dns_update_warning', $dnsError);

            return;
        }

        $this->mergeMigrationMetadata($migration, [
            'dns_error' => null,
        ]);
        $migration->addLogEntry('dns_sync_complete', 'Cloudflare routing synced to target origin on Resume.', [
            'platform_hostname_id' => $gym->cloudflare_hostname_id,
            'custom_domain_hostname_id' => $gym->custom_domain_hostname_id,
        ]);
        if (isset($result['warning'])) {
            $migration->addLogEntry('custom_domain_twin_warning', (string) $result['warning']);
        }
    }

    /**
     * Record that the source copy is being kept, and why.
     */
    private function holdSourcePurge(TenantMigration $migration, string $reason): void
    {
        $this->mergeMigrationMetadata($migration, [
            'source_purge_held' => $reason,
        ]);
        $migration->addLogEntry('cleanup_held', 'Source purge held: ' . $reason . ' The source copy was kept.', [
            'migration_id' => $migration->id,
        ]);
    }

    /**
     * What the operator is told when the purge is held: why, and the command
     * that finishes it once they have checked. The command checks again.
     */
    private function heldPurgeMessage(TenantMigration $migration, string $reason): string
    {
        $message = 'the source copy was not purged. ' . ucfirst(rtrim($reason, '.')) . '.';
        $command = 'php artisan tenant:purge-source-copy ' . $migration->id . ' --routing-verified';

        if ($reason === self::HOLD_HOST_CHANGED) {
            // No command here: the source may be the node that serves the gym now.
            return $message . ' Check which node really serves the gym before you purge anything.';
        }

        if ($reason === self::HOLD_ROUTING_LATE) {
            // Row counts miss edits, so say what to look for.
            $message .= ' On the source, look for payments, check-ins, bookings and member changes made since the move started, and copy any the gym needs to the target.';
        }

        // tenant:purge-source-copy also demands --discard-source-changes when it
        // cannot rule out rows written on the source since the export: always for
        // multi_db and for moves that did not record export counts, and whenever
        // the source took writes. Name it here, or the first run the operator
        // copies from this message is refused. When the re-check only could not
        // reach the source, leave the flag out: the command checks again, and
        // the flag would skip that check.
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $useSingleDb = ((string) config('tenancy.mode', 'single_db')) === 'single_db';
        $sourceMayHaveChanged = !in_array($reason, [
            self::HOLD_ROUTING_FAILED,
            self::HOLD_ROUTING_UNCONFIRMED,
            self::HOLD_ROUTING_LATE,
            self::HOLD_SOURCE_NOT_RECHECKED,
        ], true);

        if (!$useSingleDb || !is_array($metadata['export_counts'] ?? null) || $sourceMayHaveChanged) {
            return $message
                . ' Rows written on the source since the move may not be on the target. Check them and copy any the gym needs to the target, then run `'
                . $command . ' --discard-source-changes --force`. The command checks the source again before it deletes anything.';
        }

        return $message
            . ' Check the source, then run `' . $command . ' --force`. The command checks the source again before it deletes anything.';
    }

    /**
     * Compare a finished move's source with the counts its export recorded.
     * Returns why the source copy must be kept, or null when nothing changed.
     */
    public function sourceWritesSinceExport(TenantMigration $migration, Gym $gym): ?string
    {
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $exportCounts = is_array($metadata['export_counts'] ?? null) ? $metadata['export_counts'] : [];

        $sourceNode = null;
        if ($migration->from_node_id !== null) {
            $sourceNode = ServerNode::query()->find($migration->from_node_id);
            if (!$sourceNode) {
                return 'the source node is no longer registered, so it cannot be checked.';
            }
        }

        $useSingleDb = ((string) config('tenancy.mode', 'single_db')) === 'single_db';

        return $this->sourceChangedSinceExport($gym, $sourceNode, $useSingleDb, $exportCounts);
    }

    /**
     * Purge the admin node's own copy of a gym that moved to a client node.
     * The caller (tenant:purge-source-copy) has already checked that the move
     * finished and the gym no longer lives here.
     *
     * @return array{success: bool, message?: string, details?: array<string,mixed>}
     */
    public function purgeAdminLocalSourceCopy(TenantMigration $migration, Gym $gym): array
    {
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $useSingleDb = ((string) config('tenancy.mode', 'single_db')) === 'single_db';
        $oldTenantDb = is_string($metadata['old_tenant_database'] ?? null) ? $metadata['old_tenant_database'] : null;

        $migration->addLogEntry('manual_purge_start', 'Manual purge of the admin node copy started via artisan command.');
        $result = $this->purgeLocalSourceData($gym, $migration, $useSingleDb, $oldTenantDb);

        if ($result['success'] ?? false) {
            $this->recordManualSourcePurge($migration, 'Manual purge via artisan command (admin node copy)', [
                'details' => $result['details'] ?? null,
            ]);
        } else {
            $migration->addLogEntry(
                'manual_purge_failed',
                'Manual purge of the admin node copy failed: ' . ($result['message'] ?? 'unknown'),
                ['details' => $result['details'] ?? null]
            );
        }

        return $result;
    }

    /**
     * Mark a move's source copy as purged by tenant:purge-source-copy. Without
     * this the row still says the purge was held, the admin page keeps the
     * warning, and nothing stops the command from being run a second time.
     *
     * @param array<string,mixed> $context
     */
    public function recordManualSourcePurge(TenantMigration $migration, string $message, array $context = []): void
    {
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $heldReason = trim((string) ($metadata['source_purge_held'] ?? ''));

        $migration->addLogEntry('manual_purge', $message, $context);

        $updates = [
            'source_cleanup_succeeded' => true,
            'manual_purge_at' => now()->toIso8601String(),
            'cleanup_error' => null,
            'cleanup_skipped' => false,
            'source_purge_held' => null,
        ];
        if ($heldReason !== '') {
            // Keep why it was held, for the record.
            $updates['source_purge_held_resolved'] = $heldReason;
        }
        $this->mergeMigrationMetadata($migration, $updates);

        // The gym already runs on the target; with the source gone, nothing is left to resume.
        if ((string) $migration->status === 'cleanup_failed') {
            $migration->markStatus('completed');
        }
    }

    /**
     * Record the files a source purge left on the source node's disk (it keeps
     * them, see GymDataPurgeService). The rows that named them are gone, so
     * this list is the only trail to member photos and ID proofs on a node that
     * no longer serves the gym. The full list goes to a file on the admin
     * node, and the log gets the count, where, and a sample.
     *
     * A purge can run more than once for the same move (a Resume, or the
     * command after a failed attempt). A later run sees only the rows the
     * earlier one left, so it never replaces what an earlier run recorded: its
     * paths are added to the same list. This is bookkeeping for a purge that
     * already happened, so it never throws.
     *
     * @return array{count: int|null, source_node: string, list_file: string|null}
     */
    public function recordSourceFilesKept(TenantMigration $migration, ?ServerNode $sourceNode, mixed $fileCleanup): array
    {
        $sourceLabel = $sourceNode ? $sourceNode->name . ' (node #' . $sourceNode->id . ')' : 'the admin node';

        try {
            return $this->recordSourceFilesKeptOrFail($migration, $sourceNode, $sourceLabel, $fileCleanup);
        } catch (\Throwable $e) {
            Log::warning('Could not record the files a moved gym left on its old node', [
                'migration_id' => $migration->id,
                'source_node_id' => $sourceNode?->id,
                'message' => $e->getMessage(),
            ]);

            $previous = is_array($migration->metadata['source_files_kept'] ?? null) ? $migration->metadata['source_files_kept'] : [];

            return [
                'count' => is_int($previous['count'] ?? null) ? $previous['count'] : null,
                'source_node' => $sourceLabel,
                'list_file' => is_string($previous['list_file'] ?? null) ? $previous['list_file'] : null,
            ];
        }
    }

    /**
     * @return array{count: int|null, source_node: string, list_file: string|null}
     */
    private function recordSourceFilesKeptOrFail(TenantMigration $migration, ?ServerNode $sourceNode, string $sourceLabel, mixed $fileCleanup): array
    {
        $metadata = is_array($migration->metadata) ? $migration->metadata : [];
        $previous = is_array($metadata['source_files_kept'] ?? null) ? $metadata['source_files_kept'] : [];
        $previousListFile = is_string($previous['list_file'] ?? null) && $previous['list_file'] !== '' ? $previous['list_file'] : null;
        $previousCount = is_int($previous['count'] ?? null) ? $previous['count'] : null;

        // Newer source nodes also write the list to their own disk before they purge.
        $sourceListFile = is_array($fileCleanup) && is_string($fileCleanup['source_list_file'] ?? null) && $fileCleanup['source_list_file'] !== ''
            ? $fileCleanup['source_list_file']
            : (is_string($previous['source_list_file'] ?? null) ? $previous['source_list_file'] : null);

        $keptPaths = is_array($fileCleanup) && is_array($fileCleanup['kept_paths'] ?? null)
            ? array_values(array_filter($fileCleanup['kept_paths'], fn ($file): bool => is_array($file) && is_string($file['path'] ?? null)))
            : null;

        if ($keptPaths === null) {
            if ($previousListFile !== null || $previousCount !== null) {
                // An earlier run already listed the files (for example the source
                // was purged but its reply was lost, and this retry found nothing
                // left). Keep that record; only note this run.
                $summary = array_merge($previous, ['source_node' => $sourceLabel]);
                if ($sourceListFile !== null) {
                    $summary['source_list_file'] = $sourceListFile;
                }
                $this->mergeMigrationMetadata($migration, ['source_files_kept' => $summary]);
                $migration->addLogEntry('source_files_kept', "No new file list came back from {$sourceLabel}. The list from the earlier attempt is kept.", [
                    'source_node_id' => $sourceNode?->id,
                    'list_file' => $previousListFile,
                    'source_list_file' => $sourceListFile,
                ]);

                return [
                    'count' => $previousCount,
                    'source_node' => $sourceLabel,
                    'list_file' => $previousListFile,
                ];
            }

            // An older source node keeps the files but does not list them.
            $summary = ['count' => null, 'source_node' => $sourceLabel, 'list_file' => null];
            if ($sourceListFile !== null) {
                $summary['source_list_file'] = $sourceListFile;
            }
            $this->mergeMigrationMetadata($migration, ['source_files_kept' => $summary]);
            $migration->addLogEntry('source_files_kept', $sourceListFile !== null
                ? "The gym's files were kept on {$sourceLabel}. The list is on that node at storage/app/private/{$sourceListFile}. Check it before removing anything."
                : "The gym's files were kept on {$sourceLabel}, but they could not be listed. Check that disk before removing anything.", [
                    'source_node_id' => $sourceNode?->id,
                    'source_list_file' => $sourceListFile,
                ]);

            return ['count' => null, 'source_node' => $sourceLabel, 'list_file' => null];
        }

        // A newer source node sends only the first paths of a long list (see
        // GymDataPurgeService::REPLY_KEPT_PATHS_LIMIT), with the total and counts
        // per source for the whole list. The rest is in its own list file.
        $notSent = 0;
        if (($fileCleanup['kept_paths_truncated'] ?? false) === true && is_numeric($fileCleanup['total_paths'] ?? null)) {
            $notSent = max(0, (int) $fileCleanup['total_paths'] - count($keptPaths));
        }

        $bySource = [];
        if ($notSent > 0 && is_array($fileCleanup['by_source'] ?? null)) {
            foreach ($fileCleanup['by_source'] as $source => $count) {
                $bySource[(string) $source] = (int) $count;
            }
        } else {
            foreach ($keptPaths as $file) {
                foreach ((array) ($file['sources'] ?? []) as $source) {
                    $bySource[(string) $source] = ($bySource[(string) $source] ?? 0) + 1;
                }
            }
        }
        $newPaths = array_map(fn (array $file): string => (string) $file['path'], $keptPaths);
        $newCount = count($newPaths) + $notSent;

        // Add this run's paths to what earlier runs recorded. If the earlier
        // list cannot be read, never write over it: start a separate file.
        $disk = Storage::disk('local');
        $defaultListFile = 'tenant-migrations/' . $migration->id . '/source-files-kept.json';
        $listFile = $previousListFile ?? $defaultListFile;
        $earlierFiles = [];
        $earlierNotListed = 0;
        $runs = [];
        $earlierListFiles = is_array($previous['earlier_list_files'] ?? null) ? $previous['earlier_list_files'] : [];
        $separateFile = fn (): string => 'tenant-migrations/' . $migration->id . '/source-files-kept-'
            . now()->format('Ymd-His') . '-' . Str::lower(Str::random(6)) . '.json';
        try {
            if ($disk->exists($listFile)) {
                $existing = json_decode((string) $disk->get($listFile), true);
                if (is_array($existing) && is_array($existing['files'] ?? null)) {
                    $earlierFiles = $existing['files'];
                    $earlierNotListed = is_int($existing['not_listed_here'] ?? null) ? $existing['not_listed_here'] : 0;
                    $runs = is_array($existing['runs'] ?? null) ? $existing['runs'] : [[
                        'recorded_at' => $existing['recorded_at'] ?? null,
                        'source_node_id' => $existing['source_node_id'] ?? null,
                        'count' => count($existing['files']),
                    ]];
                } else {
                    $earlierListFiles[] = $listFile;
                    $listFile = $separateFile();
                }
            }
        } catch (\Throwable) {
            $earlierListFiles[] = $listFile;
            $listFile = $separateFile();
            $earlierFiles = [];
            $earlierNotListed = 0;
            $runs = [];
        }
        $earlierListFiles = array_values(array_unique(array_filter($earlierListFiles, 'is_string')));

        $merged = [];
        foreach (array_merge($earlierFiles, $keptPaths) as $file) {
            if (!is_array($file) || !is_string($file['path'] ?? null)) {
                continue;
            }
            $path = $file['path'];
            $merged[$path] = [
                'path' => $path,
                'sources' => array_values(array_unique(array_merge($merged[$path]['sources'] ?? [], array_map('strval', (array) ($file['sources'] ?? []))))),
                'disks' => array_values(array_unique(array_merge($merged[$path]['disks'] ?? [], array_map('strval', (array) ($file['disks'] ?? []))))),
            ];
        }
        $run = [
            'recorded_at' => now()->toIso8601String(),
            'source_node_id' => $sourceNode?->id,
            'count' => $newCount,
        ];
        if ($notSent > 0) {
            $run['not_listed_here'] = $notSent;
            $run['full_list_on_source'] = $sourceListFile;
        }
        $runs[] = $run;

        try {
            $written = (bool) $disk->put($listFile, (string) json_encode([
                'migration_id' => $migration->id,
                'gym_id' => $migration->gym_id,
                'source_node_id' => $sourceNode?->id,
                'source_node' => $sourceLabel,
                'source_list_file' => $sourceListFile,
                'recorded_at' => now()->toIso8601String(),
                'runs' => $runs,
                // Files the source counted but did not send. Their paths are in
                // source_list_file on that node.
                'not_listed_here' => $earlierNotListed + $notSent,
                'files' => array_values($merged),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable) {
            $written = false;
        }

        if ($written) {
            $summary = [
                'count' => count($merged) + $earlierNotListed + $notSent,
                'source_node' => $sourceLabel,
                'list_file' => $listFile,
            ];
        } else {
            // The earlier list, if any, is still on disk untouched. This run's
            // paths go into the log entry below.
            $summary = [
                'count' => $previousListFile !== null ? $previousCount : null,
                'source_node' => $sourceLabel,
                'list_file' => $previousListFile,
            ];
        }
        if ($earlierListFiles !== []) {
            $summary['earlier_list_files'] = $earlierListFiles;
        }
        if ($sourceListFile !== null) {
            $summary['source_list_file'] = $sourceListFile;
        }
        $this->mergeMigrationMetadata($migration, ['source_files_kept' => $summary]);

        $message = sprintf('%d files stayed on %s.', $newCount, $sourceLabel);
        $logPaths = array_slice($newPaths, 0, 50);
        if ($notSent > 0) {
            $message .= sprintf(' Only the first %d came back to this node.', count($newPaths));
            if (!$written) {
                $message .= ' The list could not be saved on this node.';
            }
            $message .= sprintf(' The full list is on that node at storage/app/private/%s.', (string) $sourceListFile);
        } elseif (!$written && $sourceListFile !== null) {
            $message .= " The list could not be saved on this node. The full list is on that node at storage/app/private/{$sourceListFile}.";
        } elseif (!$written) {
            // No list file on either node, so this entry is the only record. A
            // very long list can be too big for the log column, and a failed
            // write here is swallowed, so past the cap the full list goes to the
            // application log instead.
            $logPaths = $newPaths;
            if (count($newPaths) > self::KEPT_PATHS_LOG_LIMIT) {
                Log::warning('Files a moved gym left on its old node (no list file could be saved)', [
                    'migration_id' => $migration->id,
                    'source_node_id' => $sourceNode?->id,
                    'paths' => $newPaths,
                ]);
                $logPaths = array_slice($newPaths, 0, self::KEPT_PATHS_LOG_LIMIT);
                $message .= sprintf(' The list could not be saved on either node. The first %d are in this entry and the full list is in the application log on this node.', self::KEPT_PATHS_LOG_LIMIT);
            } else {
                $message .= ' The list could not be saved on either node, so every path is in this entry.';
            }
        }
        $message .= ' Copy any the target still needs, then delete them there.';

        $migration->addLogEntry('source_files_kept', $message, [
            'source_node_id' => $sourceNode?->id,
            'by_source' => $bySource,
            'list_file' => $written ? $listFile : null,
            'listed_in_total' => $written ? count($merged) : null,
            'not_listed_here' => $notSent,
            'source_list_file' => $sourceListFile,
            'paths' => $logPaths,
        ]);

        return [
            'count' => $summary['count'],
            'source_node' => $sourceLabel,
            'list_file' => $summary['list_file'],
        ];
    }

    /**
     * The files this node holds for a gym, listed before its rows are purged.
     */
    private function localGymFilesKeptReport(Gym $gym): ?array
    {
        try {
            return app(GymDataPurgeService::class)->gymFilesKeptReport($gym);
        } catch (\Throwable $e) {
            Log::warning('Could not list the files a moved gym left on the admin node', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Add the files named in a multi_db gym's old tenant database to the list
     * of files kept on the admin node. The purge drops that database, and with
     * it the only rows that say which files were the gym's. When it cannot be
     * read, the log says so, so the list is never taken as complete.
     *
     * @param array<string,mixed>|null $report
     * @return array<string,mixed>|null
     */
    private function withOldTenantDatabaseFiles(?array $report, string $oldTenantDb, TenantMigration $migration): ?array
    {
        try {
            $tenantFiles = $this->oldTenantDatabaseFileReferences($oldTenantDb);
        } catch (\Throwable $e) {
            Log::warning('Could not list the files named in a moved gym\'s old tenant database', [
                'migration_id' => $migration->id,
                'tenant_database' => $oldTenantDb,
                'message' => $e->getMessage(),
            ]);
            $migration->addLogEntry('source_files_not_listed', "The files named in the old tenant database ({$oldTenantDb}) could not be listed before it was dropped, so the list of kept files is missing them. Check this node's disk before removing anything.", [
                'message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $report;
        }

        $kept = is_array($report['kept_paths'] ?? null) ? $report['kept_paths'] : null;
        if ($kept === null) {
            $migration->addLogEntry('source_files_not_listed', 'The files named in the central database could not be listed. The list of kept files has only those named in the old tenant database.');
            $kept = [];
        }

        $byPath = [];
        foreach (array_merge($kept, $tenantFiles) as $file) {
            if (!is_array($file) || !is_string($file['path'] ?? null)) {
                continue;
            }
            $path = $file['path'];
            $byPath[$path] = [
                'path' => $path,
                'sources' => array_values(array_unique(array_merge($byPath[$path]['sources'] ?? [], (array) ($file['sources'] ?? [])))),
                'disks' => array_values(array_unique(array_merge($byPath[$path]['disks'] ?? [], (array) ($file['disks'] ?? [])))),
            ];
        }

        $report = is_array($report) ? $report : [];
        $report['kept_paths'] = array_values($byPath);
        $report['total_paths'] = count($byPath);

        return $report;
    }

    /**
     * File paths held in a tenant database on this MySQL server, by the same
     * naming rule as GymDataPurgeService: `*_path` and `s3_key` columns, plus
     * the plain `path` columns of member documents and email attachments.
     * Every row in it goes when the database is dropped, so all are listed.
     *
     * @return array<int,array{path:string,sources:array<int,string>,disks:array<int,string>}>
     */
    private function oldTenantDatabaseFileReferences(string $oldTenantDb): array
    {
        $database = (string) preg_replace('/[^A-Za-z0-9_]/', '', $oldTenantDb);
        if ($database === '') {
            return [];
        }

        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Another database can only be read on MySQL.');
        }

        $columns = DB::select(
            'SELECT table_name AS table_name_value, column_name AS column_name_value FROM information_schema.columns WHERE table_schema = ?',
            [$database]
        );

        $tableColumns = [];
        foreach ($columns as $row) {
            $tableColumns[(string) ($row->table_name_value ?? '')][] = (string) ($row->column_name_value ?? '');
        }

        // The same disks GymDataPurgeService names for these files: every file
        // may be on the local disk, s3_key files on the media disks too, and a
        // Reach attachment on the disk its row records.
        $mediaDisks = array_values(array_filter([
            config('filesystems.media'),
            's3',
            'gym-media',
        ], fn ($disk): bool => is_string($disk) && $disk !== ''));
        $quote = fn (string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';

        $refs = [];
        foreach ($tableColumns as $table => $tableColumnNames) {
            if ($table === '') {
                continue;
            }

            $hasDiskColumn = $table === 'reach_conversation_attachments' && in_array('disk', $tableColumnNames, true);
            foreach ($tableColumnNames as $column) {
                $isFileColumn = $column === 's3_key'
                    || str_ends_with($column, '_path')
                    || ($column === 'path' && in_array($table, ['user_documents', 'reach_conversation_attachments'], true));
                if (!$isFileColumn) {
                    continue;
                }

                // Raw SQL with the database named, so no connection table prefix
                // is added to a table in another database.
                $rows = DB::select(sprintf(
                    'SELECT %1$s AS path_value%2$s FROM %3$s.%4$s WHERE %1$s IS NOT NULL AND %1$s <> ?',
                    $quote($column),
                    $hasDiskColumn && $column === 'path' ? ', ' . $quote('disk') . ' AS disk_value' : '',
                    $quote($database),
                    $quote($table)
                ), ['']);

                foreach ($rows as $fileRow) {
                    $value = $fileRow->path_value ?? null;
                    if (!is_string($value)) {
                        continue;
                    }

                    $path = ltrim(trim($value), '/');
                    if ($path === '' || $path === MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN) {
                        continue;
                    }

                    $disks = ['local'];
                    if ($column === 's3_key') {
                        $disks = array_merge($disks, $mediaDisks);
                    }
                    if (is_string($fileRow->disk_value ?? null) && $fileRow->disk_value !== '') {
                        $disks[] = $fileRow->disk_value;
                    }

                    $refs[$path]['path'] = $path;
                    $refs[$path]['sources'][] = $database . '.' . $table . '.' . $column;
                    $refs[$path]['disks'] = array_values(array_unique(array_merge($refs[$path]['disks'] ?? [], $disks)));
                }
            }
        }

        foreach ($refs as $path => $ref) {
            $refs[$path]['sources'] = array_values(array_unique($ref['sources']));
        }

        return array_values($refs);
    }

    /**
     * Re-count the gym's rows on the source and compare them with the export.
     * Anything added or removed since then exists only on the source, so the
     * purge must wait. Returns why the purge is held, or null when it is safe.
     *
     * Row counts catch new check-ins, members and payments; an edit to an
     * existing row does not change them.
     *
     * @param array<string,mixed> $exportCounts user_count and table_counts from the export
     */
    private function sourceChangedSinceExport(Gym $gym, ?ServerNode $sourceNode, bool $useSingleDb, array $exportCounts): ?string
    {
        if (!$useSingleDb) {
            return 'multi_db moves cannot check the source for writes made during the move.';
        }

        $exportedCounts = is_array($exportCounts['table_counts'] ?? null) ? $exportCounts['table_counts'] : null;
        $exportedUsers = $exportCounts['user_count'] ?? null;
        if ($exportedCounts === null || !is_numeric($exportedUsers)) {
            return 'the export did not report row counts, so writes made during the move cannot be ruled out.';
        }

        if ($sourceNode === null) {
            $current = $this->exportSingleDbPackageLocal($gym, countsOnly: true);
        } else {
            try {
                $response = $this->connector
                    ->toNode($sourceNode)
                    ->timeout(300)
                    ->post('/api/internal/tenants/export-single-db-package', [
                        'gym_uuid' => $gym->uuid,
                        'counts_only' => true,
                    ]);

                $current = $response->successful() && $response->json('success')
                    ? [
                        'success' => true,
                        'user_count' => $response->json('user_count'),
                        'table_counts' => $response->json('table_counts'),
                    ]
                    : ['success' => false];
            } catch (\Throwable) {
                $current = ['success' => false];
            }
        }

        $currentCounts = is_array($current['table_counts'] ?? null) ? $current['table_counts'] : null;
        if (!($current['success'] ?? false) || $currentCounts === null || !is_numeric($current['user_count'] ?? null)) {
            return self::HOLD_SOURCE_NOT_RECHECKED;
        }

        $changed = [];
        if ((int) $current['user_count'] !== (int) $exportedUsers) {
            $changed[] = 'users';
        }

        foreach (array_unique(array_merge(array_keys($exportedCounts), array_keys($currentCounts))) as $table) {
            // An export made before these tables were left out counted them.
            // They are not part of the copy, so they cannot hold the purge.
            if (in_array($table, self::ADMIN_OWNED_GYM_TABLES, true)) {
                continue;
            }

            if ((int) ($exportedCounts[$table] ?? 0) !== (int) ($currentCounts[$table] ?? 0)) {
                $changed[] = (string) $table;
            }
        }

        if ($changed === []) {
            return null;
        }

        return 'the source took writes after the export (' . implode(', ', array_slice($changed, 0, 10))
            . '), and those rows are not on the target.';
    }

    /**
     * Verify import parity before cutover to avoid partial migrations.
     *
     * @param array<string,mixed> $exportResult
     * @param array<string,mixed> $importResult
     * @return array{
     *   passed: bool,
     *   reason?: string,
     *   expected_user_count?: int|null,
     *   reported_user_count?: int|null,
     *   warnings: array<int,string>,
     *   table_mismatches: array<int,array<string,mixed>>
     * }
     */
    private function verifyImportParity(array $exportResult, array $importResult): array
    {
        $warnings = [];
        $tableMismatches = [];

        $expectedUserCount = null;
        if (isset($exportResult['user_count']) && is_numeric($exportResult['user_count'])) {
            $expectedUserCount = (int) $exportResult['user_count'];
        } elseif (is_array($exportResult['users'] ?? null)) {
            $expectedUserCount = count($exportResult['users']);
        }

        $reportedUserCount = null;
        if (isset($importResult['migrated_users']) && is_numeric($importResult['migrated_users'])) {
            $reportedUserCount = (int) $importResult['migrated_users'];
        }

        if ($expectedUserCount !== null && $reportedUserCount !== null && $reportedUserCount < $expectedUserCount) {
            return [
                'passed' => false,
                'reason' => "Import verification failed: migrated_users={$reportedUserCount}, expected_at_least={$expectedUserCount}. Cutover aborted.",
                'expected_user_count' => $expectedUserCount,
                'reported_user_count' => $reportedUserCount,
                'warnings' => $warnings,
                'table_mismatches' => $tableMismatches,
            ];
        }

        if ($expectedUserCount !== null && $reportedUserCount === null) {
            $warnings[] = 'Target node did not report migrated_users; user parity check skipped.';
        }

        $expectedTableCounts = is_array($exportResult['table_counts'] ?? null) ? $exportResult['table_counts'] : [];
        $reportedTableCounts = is_array($importResult['table_counts'] ?? null) ? $importResult['table_counts'] : [];

        if ($expectedTableCounts !== [] && $reportedTableCounts === []) {
            $warnings[] = 'Target node did not report table_counts; table parity checks skipped.';
        }

        foreach ($expectedTableCounts as $table => $expectedCountRaw) {
            if (!is_string($table) || !is_numeric($expectedCountRaw)) {
                continue;
            }

            $expectedCount = (int) $expectedCountRaw;
            if (!array_key_exists($table, $reportedTableCounts) || !is_numeric($reportedTableCounts[$table])) {
                $warnings[] = "Target did not report count for table '{$table}'.";
                continue;
            }

            $reportedCount = (int) $reportedTableCounts[$table];
            if ($reportedCount < $expectedCount) {
                $tableMismatches[] = [
                    'table' => $table,
                    'expected_at_least' => $expectedCount,
                    'reported' => $reportedCount,
                ];
            }
        }

        if ($tableMismatches !== []) {
            return [
                'passed' => false,
                'reason' => 'Import verification failed: one or more table counts were lower than the exported payload.',
                'expected_user_count' => $expectedUserCount,
                'reported_user_count' => $reportedUserCount,
                'warnings' => $warnings,
                'table_mismatches' => $tableMismatches,
            ];
        }

        return [
            'passed' => true,
            'expected_user_count' => $expectedUserCount,
            'reported_user_count' => $reportedUserCount,
            'warnings' => $warnings,
            'table_mismatches' => $tableMismatches,
        ];
    }

    /**
     * Run pre-flight checks before migration.
     */
    private function runPreflightChecks(Gym $gym, ServerNode $targetNode): array
    {
        $result = [
            'passed' => true,
            'checks' => [],
        ];

        $tenancyMode = (string) config('tenancy.mode', 'single_db');
        $requiresShellExec = $tenancyMode === 'multi_db';

        // Check 1: Target node is active and can accept tenants.
        if ($targetNode->status !== 'active') {
            $result['passed'] = false;
            $result['reason'] = 'Target node is not active (status: ' . $targetNode->status . ').';
            $result['checks']['target_active'] = false;
            return $result;
        }
        $result['checks']['target_active'] = true;

        // Check 2: Target node health is not unreachable.
        if ($targetNode->health_status === 'unreachable') {
            $result['passed'] = false;
            $result['reason'] = 'Target node is unreachable.';
            $result['checks']['target_reachable'] = false;
            return $result;
        }
        $result['checks']['target_reachable'] = true;

        // Check 3: Target has capacity.
        if (!$targetNode->can_accept_tenants) {
            $result['passed'] = false;
            $result['reason'] = 'Target node cannot accept more tenants.';
            $result['checks']['target_capacity'] = false;
            return $result;
        }
        $result['checks']['target_capacity'] = true;

        // Check 3b: Where Cloudflare will send the gym's traffic. A client node
        // is reached at its own hostname. The admin node is reached through
        // Cloudflare's Default origin server, the zone's fallback origin, so
        // that has to exist and be active before any data moves. (The first
        // move onto the admin node pointed the hostnames at its URL host, and
        // they answered 421.)
        if ((bool) $targetNode->is_admin_node && $this->cloudflare->isEnabled()) {
            $originCheck = $this->checkAdminNodeCloudflareOrigin();
            $result['checks']['admin_origin'] = $originCheck['origin'];
            $result['checks']['admin_origin_ok'] = $originCheck['passed'];
            if (!$originCheck['passed']) {
                $result['passed'] = false;
                $result['reason'] = $originCheck['reason'];
                return $result;
            }
        }

        // Check 4: Target runtime capabilities. The admin node is this node, so
        // it reads its own instead of calling itself.
        $targetStatsFetch = (bool) $targetNode->is_admin_node
            ? $this->localNodeStats()
            : $this->fetchLiveNodeStats($targetNode);
        $result['checks']['target_live_stats_fetch'] = $targetStatsFetch['success'];
        if (!$targetStatsFetch['success']) {
            $result['passed'] = false;
            $result['reason'] = 'Could not fetch live stats from target node: ' . ($targetStatsFetch['message'] ?? 'unknown');
            return $result;
        }

        $targetStats = $targetStatsFetch['stats'] ?? [];
        $result['checks']['target_stats_version'] = $targetStats['version'] ?? null;
        $result['checks']['target_php_sapi'] = $targetStats['php_sapi'] ?? null;
        $result['checks']['target_shell_exec_available'] = $targetStats['shell_exec_available'] ?? null;
        $result['checks']['target_proc_open_available'] = $targetStats['proc_open_available'] ?? null;
        $result['checks']['target_disable_functions'] = $targetStats['disable_functions'] ?? null;

        if ($requiresShellExec && (($targetStats['shell_exec_available'] ?? null) === false)) {
            $result['passed'] = false;
            $reason = 'Target node has shell_exec disabled (php_sapi=' . ($targetStats['php_sapi'] ?? 'unknown') . '). Enable shell_exec in PHP-FPM to allow tenant import/migration.';
            if (!empty($targetStats['disable_functions'])) {
                $reason .= ' disable_functions=' . mb_substr((string) $targetStats['disable_functions'], 0, 200);
            }
            $result['reason'] = $reason;
            return $result;
        }

        // Check 5: Source runtime capabilities.
        $sourceNode = $gym->serverNode;
        if ($sourceNode === null) {
            $result['checks']['source_shell_exec_available'] = function_exists('shell_exec');
            if ($requiresShellExec && !$result['checks']['source_shell_exec_available']) {
                $result['passed'] = false;
                $result['reason'] = 'Source is local (admin node) but shell_exec is disabled in this PHP runtime; cannot run mysqldump for export.';
                return $result;
            }
        } else {
            $sourceStatsFetch = $this->fetchLiveNodeStats($sourceNode);
            $result['checks']['source_live_stats_fetch'] = $sourceStatsFetch['success'];
            if (!$sourceStatsFetch['success']) {
                $result['passed'] = false;
                $result['reason'] = 'Could not fetch live stats from source node: ' . ($sourceStatsFetch['message'] ?? 'unknown');
                return $result;
            }

            $sourceStats = $sourceStatsFetch['stats'] ?? [];
            $result['checks']['source_stats_version'] = $sourceStats['version'] ?? null;
            $result['checks']['source_php_sapi'] = $sourceStats['php_sapi'] ?? null;
            $result['checks']['source_shell_exec_available'] = $sourceStats['shell_exec_available'] ?? null;
            $result['checks']['source_proc_open_available'] = $sourceStats['proc_open_available'] ?? null;
            $result['checks']['source_disable_functions'] = $sourceStats['disable_functions'] ?? null;

            if ($requiresShellExec && (($sourceStats['shell_exec_available'] ?? null) === false)) {
                $result['passed'] = false;
                $reason = 'Source node has shell_exec disabled (php_sapi=' . ($sourceStats['php_sapi'] ?? 'unknown') . '). Enable shell_exec in PHP-FPM to allow tenant export/migration.';
                if (!empty($sourceStats['disable_functions'])) {
                    $reason .= ' disable_functions=' . mb_substr((string) $sourceStats['disable_functions'], 0, 200);
                }
                $result['reason'] = $reason;
                return $result;
            }
        }

        // Check 6: Estimate tenant size (multi_db only, best-effort).
        $sizeEstimate = null;
        if ($requiresShellExec) {
            $tenantDb = (string) ($gym->tenant_database ?? '');
            if ($tenantDb !== '') {
                $sizeEstimate = $this->estimateTenantSizeMb($tenantDb);
            }
        }
        $result['checks']['size_estimate_mb'] = $sizeEstimate;

        // Check 7: Target disk space (from last heartbeat stats, or this node's own disk).
        $targetDiskFreeGb = $targetNode->stats['disk_free_gb'] ?? $targetStats['disk_free_gb'] ?? null;
        if ($targetDiskFreeGb !== null && $sizeEstimate !== null) {
            $sizeEstimateGb = $sizeEstimate / 1024;
            if ($targetDiskFreeGb < ($sizeEstimateGb * 2)) {
                $result['passed'] = false;
                $result['reason'] = "Insufficient disk space on target ({$targetDiskFreeGb}GB free, need " . round($sizeEstimateGb * 2, 2) . 'GB).';
                $result['checks']['target_disk_space'] = false;
                return $result;
            }
            $result['checks']['target_disk_space'] = true;
        }

        // Check 8: MySQL version compatibility.
        $targetMysqlVersion = $targetNode->stats['mysql_version'] ?? null;
        if ($targetMysqlVersion) {
            try {
                $localVersion = DB::selectOne('SELECT VERSION() as version');
                $localMajorMinor = implode('.', array_slice(explode('.', $localVersion->version), 0, 2));
                $targetMajorMinor = implode('.', array_slice(explode('.', $targetMysqlVersion), 0, 2));
                $result['checks']['mysql_compat'] = $localMajorMinor === $targetMajorMinor;
                if (!$result['checks']['mysql_compat']) {
                    $result['checks']['mysql_version_warning'] = "Local: {$localMajorMinor}, Target: {$targetMajorMinor}";
                }
            } catch (\Throwable) {
                $result['checks']['mysql_compat'] = null;
            }
        }

        return $result;
    }

    /**
     * Estimate the size of a tenant database in MB.
     */
    private function estimateTenantSizeMb(string $tenantDb): ?float
    {
        try {
            $result = DB::selectOne(
                "SELECT SUM(data_length + index_length) / 1024 / 1024 AS size_mb FROM information_schema.TABLES WHERE table_schema = ?",
                [$tenantDb]
            );

            return $result->size_mb ? round((float) $result->size_mb, 2) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Fetch live stats from a node via the internal API.
     *
     * @return array{success: bool, stats?: array, message?: string}
     */
    /**
     * What /api/internal/stats would say about this node, for a move whose
     * target is the admin node itself.
     *
     * @return array{success: bool, stats: array<string,mixed>}
     */
    private function localNodeStats(): array
    {
        $diskFreeGb = null;
        try {
            $free = @disk_free_space(storage_path());
            $diskFreeGb = is_float($free) || is_int($free) ? round($free / 1024 / 1024 / 1024, 2) : null;
        } catch (\Throwable) {
            $diskFreeGb = null;
        }

        return [
            'success' => true,
            'stats' => [
                'version' => 'local',
                'php_sapi' => php_sapi_name(),
                'disable_functions' => ini_get('disable_functions') ?: null,
                'shell_exec_available' => function_exists('shell_exec'),
                'proc_open_available' => function_exists('proc_open'),
                'disk_free_gb' => $diskFreeGb,
            ],
        ];
    }

    private function fetchLiveNodeStats(ServerNode $node): array
    {
        try {
            $response = $this->connector
                ->toNode($node)
                ->timeout(15)
                ->get('/api/internal/stats');

            if ($response->successful() && $response->json('success')) {
                $stats = $response->json('stats', []);
                if (!is_array($stats)) {
                    return ['success' => false, 'message' => 'Stats response malformed.'];
                }

                $node->recordHeartbeat($stats);

                return ['success' => true, 'stats' => $stats];
            }

            $message = (string) ($response->json('message') ?? 'Stats API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Export tenant data from the source server.
     */
    private function exportPackageFromSource(Gym $gym, ?ServerNode $sourceNode): array
    {
        $tenantDb = $gym->tenant_database;

        if (!$tenantDb) {
            return ['success' => false, 'message' => 'Gym has no tenant_database.'];
        }

        if ($sourceNode === null) {
            // Source is the admin node (local).
            $dump = $this->exportLocal($tenantDb);
            if (!$dump['success']) {
                return $dump;
            }

            $users = User::query()->where('gym_id', $gym->id)->get();
            $userPayload = $users->map(fn (User $u) => TenantMoveSecrets::openUser(array_merge(
                ['id' => $u->id, 'uuid' => $u->uuid],
                collect($u->getAttributes())->only($u->getFillable())->except(['password', 'gym_id'])->toArray(),
                ['password_hash' => $u->getAttributes()['password'] ?? null]
            )))->values()->toArray();

            return [
                'success' => true,
                'tenant_database' => $tenantDb,
                'source_gym_id' => $gym->id,
                'dump_data' => $dump['dump_data'] ?? '',
                'gym' => $this->buildGymPayloadForTargetImport($gym),
                'users' => $userPayload,
                'user_count' => count($userPayload),
            ];
        }

        // Remote export via internal API.
        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/export-package', [
                    'gym_uuid' => $gym->uuid,
                ]);

            if ($response->successful() && $response->json('success')) {
                $remoteUsers = $response->json('users', []);
                return [
                    'success' => true,
                    'tenant_database' => $response->json('tenant_database', $tenantDb),
                    'source_gym_id' => $response->json('source_gym_id'),
                    'dump_data' => $response->json('dump_data', ''),
                    'gym' => is_array($response->json('gym')) ? $response->json('gym') : null,
                    'users' => is_array($remoteUsers) ? $remoteUsers : [],
                    'user_count' => is_array($remoteUsers) ? count($remoteUsers) : null,
                ];
            }

            $message = (string) ($response->json('message') ?? 'Export package API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Export a local tenant database to SQL dump.
     */
    private function exportLocal(string $tenantDb): array
    {
        try {
            $host = config('database.connections.mysql.host');
            $port = config('database.connections.mysql.port');
            $user = config('database.connections.mysql.username');
            $pass = config('database.connections.mysql.password');

            if (!function_exists('shell_exec')) {
                return ['success' => false, 'message' => 'shell_exec is disabled on this node; cannot run mysqldump.'];
            }

            $cmd = sprintf(
                'mysqldump -h%s -P%s -u%s -p%s %s --single-transaction --quick --no-tablespaces 2>&1',
                escapeshellarg($host),
                escapeshellarg($port),
                escapeshellarg($user),
                escapeshellarg($pass),
                escapeshellarg($tenantDb)
            );

            $output = \shell_exec($cmd);

            if ($output === null) {
                return ['success' => false, 'message' => 'mysqldump produced no output (null).'];
            }

            // mysqldump prints benign warnings to stderr; we use 2>&1 to capture real errors,
            // so strip known warning lines before deciding if the dump failed.
            $lines = preg_split("/\r\n|\n|\r/", $output) ?: [];
            $kept = [];
            foreach ($lines as $line) {
                if (preg_match('/^\s*mysqldump: \[Warning\]/', $line)) {
                    continue;
                }
                $kept[] = $line;
            }
            $cleanOutput = implode("\n", $kept);

            if (trim($cleanOutput) === '' || preg_match('/^mysqldump:\s+/m', $cleanOutput)) {
                $snippet = trim($cleanOutput) !== '' ? $cleanOutput : $output;
                return ['success' => false, 'message' => 'mysqldump failed: ' . mb_substr((string) $snippet, 0, 500)];
            }

            return ['success' => true, 'dump_data' => $cleanOutput];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Import tenant data on the target server.
     */
    private function importPackageOnTarget(
        Gym $gym,
        ServerNode $targetNode,
        array $package,
        bool $requireSourceSnapshot = false
    ): array
    {
        try {
            $payload = [
                'gym' => $this->buildGymPayloadForTargetImport(
                    $gym,
                    is_array($package['gym'] ?? null) ? $package['gym'] : null,
                    $requireSourceSnapshot,
                ),
                'dump_data' => (string) ($package['dump_data'] ?? ''),
                'source_gym_id' => (int) ($package['source_gym_id'] ?? 0),
                'users' => $package['users'] ?? [],
            ];

            $response = $this->connector
                ->toNode($targetNode)
                ->timeout(300)
                ->post('/api/internal/tenants/import-package', $payload);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'target_gym_id' => $response->json('target_gym_id'),
                    'migrated_users' => $response->json('migrated_users'),
                ];
            }

            $message = (string) ($response->json('message') ?? 'Import API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Export a single-db (row-scoped) package from the source node.
     */
    private function exportSingleDbPackageFromSource(Gym $gym, ?ServerNode $sourceNode): array
    {
        if ($sourceNode === null) {
            return $this->exportSingleDbPackageLocal($gym);
        }

        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/export-single-db-package', [
                    'gym_uuid' => $gym->uuid,
                ]);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'source_gym_id' => $response->json('source_gym_id'),
                    'package_encoding' => $response->json('package_encoding', 'json'),
                    'package_data' => $response->json('package_data', ''),
                    'gym' => is_array($response->json('gym')) ? $response->json('gym') : null,
                    'user_count' => $response->json('user_count'),
                    'table_counts' => $response->json('table_counts', []),
                ];
            }

            $message = (string) ($response->json('message') ?? 'Export single-db package API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Export a single-db package locally (admin node as source).
     */
    private function exportSingleDbPackageLocal(Gym $gym, bool $countsOnly = false): array
    {
        try {
            $dbRow = DB::selectOne('SELECT DATABASE() as db');
            $dbName = (string) (($dbRow->db ?? null) ?: DB::connection()->getDatabaseName());

            $tables = DB::select(
                "SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = ? AND column_name = 'gym_id'",
                [$dbName]
            );

            $excludedTables = [
                'gyms',
                'users',
                'tenant_migrations',
                ...self::ADMIN_OWNED_GYM_TABLES,
            ];

            $tableNames = [];
            foreach ($tables as $row) {
                $table = (string) ($row->table_name ?? '');
                if ($table === '' || in_array($table, $excludedTables, true)) {
                    continue;
                }
                $tableNames[] = $table;
            }

            if ($tableNames === []) {
                $showTables = DB::select('SHOW TABLES');
                foreach ($showTables as $r) {
                    $vals = array_values((array) $r);
                    $table = isset($vals[0]) ? (string) $vals[0] : '';
                    if ($table === '' || in_array($table, $excludedTables, true)) {
                        continue;
                    }

                    $safeTable = str_replace('`', '``', $table);
                    $hasGymId = DB::selectOne("SHOW COLUMNS FROM `{$safeTable}` LIKE 'gym_id'");
                    if ($hasGymId !== null) {
                        $tableNames[] = $table;
                    }
                }
            }

            if ($tableNames === []) {
                return [
                    'success' => false,
                    'message' => "No gym_id-scoped tables found in database '{$dbName}'. Cannot build a single_db migration package on this node.",
                ];
            }

            $exportTables = [];
            $tableCounts = [];
            foreach ($tableNames as $table) {
                $rows = DB::table($table)->where('gym_id', $gym->id)->get();
                $payload = $rows->map(fn ($r) => (array) $r)->values()->toArray();
                $exportTables[$table] = $payload;
                $tableCounts[$table] = count($payload);
            }

            // Dependent tables without gym_id.
            $hasTransactionItems = DB::selectOne(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1',
                [$dbName, 'transaction_items']
            ) !== null;

            if ($hasTransactionItems && isset($exportTables['transactions'])) {
                $transactionIds = array_values(array_filter(array_map(
                    fn ($row) => isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null,
                    $exportTables['transactions']
                )));

                if ($transactionIds !== []) {
                    $items = [];
                    foreach (array_chunk($transactionIds, 1000) as $chunk) {
                        $chunkRows = DB::table('transaction_items')->whereIn('transaction_id', $chunk)->get();
                        foreach ($chunkRows as $r) {
                            $items[] = (array) $r;
                        }
                    }
                    $exportTables['transaction_items'] = $items;
                    $tableCounts['transaction_items'] = count($items);
                }
            }

            $hasFeedbackInternalNotes = DB::selectOne(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1',
                [$dbName, 'feedback_internal_notes']
            ) !== null;

            if ($hasFeedbackInternalNotes && isset($exportTables['feedback'])) {
                $feedbackIds = array_values(array_filter(array_map(
                    fn ($row) => isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null,
                    $exportTables['feedback']
                )));

                if ($feedbackIds !== []) {
                    $notes = [];
                    foreach (array_chunk($feedbackIds, 1000) as $chunk) {
                        $chunkRows = DB::table('feedback_internal_notes')->whereIn('feedback_id', $chunk)->get();
                        foreach ($chunkRows as $r) {
                            $notes[] = (array) $r;
                        }
                    }
                    $exportTables['feedback_internal_notes'] = $notes;
                    $tableCounts['feedback_internal_notes'] = count($notes);
                }
            }

            // Every other child table, found by its foreign keys, as a client
            // node's export does. Without this, a gym leaving the admin node
            // lost its support messages, SMS history and shop order items,
            // and the parity check passed, because the export never counted
            // them either.
            $dependentTables = app(SingleDbDependentRows::class)->export($dbName, $exportTables, $excludedTables);
            foreach ($dependentTables as $table => $rows) {
                $exportTables[$table] = $rows;
                $tableCounts[$table] = count($rows);
            }

            if ($countsOnly) {
                return [
                    'success' => true,
                    'user_count' => User::query()->where('gym_id', $gym->id)->count(),
                    'table_counts' => $tableCounts,
                ];
            }

            $users = User::query()->where('gym_id', $gym->id)->get();
            $userPayload = $users->map(fn (User $u) => TenantMoveSecrets::openUser(array_merge(
                ['id' => $u->id, 'uuid' => $u->uuid],
                collect($u->getAttributes())->only($u->getFillable())->except(['password', 'gym_id'])->toArray(),
                ['password_hash' => $u->getAttributes()['password'] ?? null]
            )))->values()->toArray();

            $package = [
                'version' => 1,
                'gym_uuid' => $gym->uuid,
                'source_gym_id' => $gym->id,
                'exported_at' => now()->toIso8601String(),
                'users' => $userPayload,
                'tables' => TenantMoveSecrets::openTables($exportTables),
            ];

            $packageJson = json_encode($package, JSON_THROW_ON_ERROR);
            $encoding = 'json';
            $data = $packageJson;

            if (function_exists('gzencode')) {
                $gz = gzencode($packageJson, 6);
                if ($gz !== false) {
                    $encoding = 'gzip+base64';
                    $data = base64_encode($gz);
                }
            }

            return [
                'success' => true,
                'source_gym_id' => $gym->id,
                'package_encoding' => $encoding,
                'package_data' => $data,
                'gym' => $this->buildGymPayloadForTargetImport($gym),
                'user_count' => count($userPayload),
                'table_counts' => $tableCounts,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Import a single-db (row-scoped) package on the target node.
     */
    private function importSingleDbPackageOnTarget(
        Gym $gym,
        ServerNode $targetNode,
        array $package,
        bool $requireSourceSnapshot = false
    ): array
    {
        if ((bool) $targetNode->is_admin_node) {
            return $this->importSingleDbPackageOnAdminNode($gym, $package, $requireSourceSnapshot);
        }

        try {
            $payload = [
                'gym' => $this->buildGymPayloadForTargetImport(
                    $gym,
                    is_array($package['gym'] ?? null) ? $package['gym'] : null,
                    $requireSourceSnapshot,
                ),
                'package_encoding' => (string) ($package['package_encoding'] ?? 'json'),
                'package_data' => (string) ($package['package_data'] ?? ''),
            ];

            $response = $this->connector
                ->toNode($targetNode)
                ->timeout(300)
                ->post('/api/internal/tenants/import-single-db-package', $payload);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'target_gym_id' => $response->json('target_gym_id'),
                    'migrated_users' => $response->json('migrated_users'),
                    'table_counts' => $response->json('table_counts', []),
                ];
            }

            $message = (string) ($response->json('message') ?? 'Import single-db API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * The admin node is the target: write the package into this database, as
     * the import endpoint would on a client node. The gym's own data (members,
     * memberships, payments, classes, till, Reach) comes from the node that
     * served it. The platform's own records about the gym stay as the admin
     * has them (SingleDbTenantPackageImporter::ADMIN_NODE_OWNED_TABLES), as do
     * the audit rows only the admin writes (ADMIN_NODE_OWNED_AUDIT_EVENTS), and
     * the admin-owned parts of the gym row (see keepAdminOwnedGymFields).
     *
     * @param array<string,mixed> $package
     * @return array{success: bool, message?: string, target_gym_id?: int, migrated_users?: int, table_counts?: array<string,int>, skipped_tables?: list<string>}
     */
    private function importSingleDbPackageOnAdminNode(Gym $gym, array $package, bool $requireSourceSnapshot): array
    {
        try {
            $sourceSnapshot = is_array($package['gym'] ?? null) ? $package['gym'] : null;
            if ($requireSourceSnapshot) {
                $snapshotValidation = $this->validateSourceGymSnapshot($sourceSnapshot);
                if (!($snapshotValidation['success'] ?? false)) {
                    return ['success' => false, 'message' => (string) ($snapshotValidation['message'] ?? 'Invalid source gym snapshot.')];
                }
            }

            $gymData = $this->keepAdminOwnedGymFields(
                $gym,
                $this->buildGymPayloadForTargetImport($gym),
                $sourceSnapshot,
            );

            $decoded = $this->packageImporter->decode(
                (string) ($package['package_encoding'] ?? 'json'),
                (string) ($package['package_data'] ?? '')
            );

            $result = $this->packageImporter->import(
                $gymData,
                $decoded,
                static fn (array $gymAttributes): array => $gymAttributes,
                SingleDbTenantPackageImporter::ADMIN_NODE_OWNED_TABLES,
                quietGymWrite: true,
                keptAuditEvents: SingleDbTenantPackageImporter::ADMIN_NODE_OWNED_AUDIT_EVENTS,
            );

            return [
                'success' => true,
                'target_gym_id' => (int) $result['target_gym_id'],
                'migrated_users' => (int) $result['migrated_users'],
                'table_counts' => $result['table_counts'],
                'skipped_tables' => $result['skipped_tables'],
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * The gym row to write on the admin node when a gym moves back onto it:
     * the admin's own row, with the owner-managed columns and settings taken
     * from the node that served the gym. The admin node decides billing,
     * package, hosting and routing, so those keep the admin's values. The
     * owner's kiosk and notification settings come from the gym's node whole.
     *
     * @param array<string,mixed> $adminPayload  buildGymPayloadForTargetImport() of the admin's row
     * @param array<string,mixed>|null $sourceSnapshot  the gym row as the source node sent it
     * @return array<string,mixed>
     */
    private function keepAdminOwnedGymFields(Gym $gym, array $adminPayload, ?array $sourceSnapshot): array
    {
        if ($sourceSnapshot === null) {
            return $adminPayload;
        }

        $payload = $adminPayload;
        foreach (self::OWNER_MANAGED_GYM_COLUMNS as $column) {
            if (array_key_exists($column, $sourceSnapshot)) {
                $payload[$column] = $sourceSnapshot[$column];
            }
        }

        $settings = is_array($sourceSnapshot['settings'] ?? null) ? $sourceSnapshot['settings'] : [];
        $adminSettings = is_array($gym->settings) ? $gym->settings : [];
        // The payload builder has already worked out package_assignment from the admin's row.
        $adminSettings['package_assignment'] = data_get($adminPayload, 'settings.package_assignment');

        $adminKeys = self::ADMIN_OWNED_SETTINGS_KEYS;
        // The admin only owns the biometric address and key while it manages the tunnel.
        if ((bool) data_get($adminSettings, 'biometric.tunnel.auto_managed', false)) {
            $adminKeys[] = 'biometric.url';
            $adminKeys[] = 'biometric.api_key';
        }

        foreach ($adminKeys as $key) {
            $value = data_get($adminSettings, $key);
            if ($value === null) {
                Arr::forget($settings, $key);
            } else {
                data_set($settings, $key, $value);
            }
        }
        $payload['settings'] = $settings;

        if (array_key_exists('kiosk_settings', $sourceSnapshot)) {
            $payload['kiosk_settings'] = is_array($sourceSnapshot['kiosk_settings']) ? $sourceSnapshot['kiosk_settings'] : null;
        }
        if (array_key_exists('notification_settings', $sourceSnapshot)) {
            $payload['notification_settings'] = is_array($sourceSnapshot['notification_settings']) ? $sourceSnapshot['notification_settings'] : null;
        }

        return $payload;
    }

    /**
     * Purge (deprovision) the source node copy after a successful single_db migration.
     */
    private function purgeSingleDbTenantOnSourceNode(Gym $gym, ServerNode $sourceNode, TenantMigration $migration): array
    {
        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/purge-single-db', [
                    'gym_uuid' => $gym->uuid,
                ]);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'details' => [
                        'purged_gym_id' => $response->json('purged_gym_id'),
                        'purged_users' => $response->json('purged_users'),
                        // The source keeps the gym's files; record which ones and where.
                        'files_kept' => $this->recordSourceFilesKept($migration, $sourceNode, $response->json('file_cleanup')),
                    ],
                ];
            }

            $message = (string) ($response->json('message') ?? 'Purge API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Purge (drop) the tenant database on the source node after a successful multi_db migration.
     *
     * Uses the existing export endpoint pattern to issue a DROP DATABASE via internal API.
     */
    private function purgeMultiDbTenantOnSourceNode(Gym $gym, ServerNode $sourceNode, ?string $oldTenantDb): array
    {
        if ($oldTenantDb === null || $oldTenantDb === '') {
            return ['success' => true, 'details' => ['skipped' => 'No old tenant database to drop.']];
        }

        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/purge-multi-db', [
                    'gym_uuid' => $gym->uuid,
                    'tenant_database' => $oldTenantDb,
                ]);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'details' => [
                        'dropped_database' => $oldTenantDb,
                        'purged_users' => $response->json('purged_users'),
                    ],
                ];
            }

            $message = (string) ($response->json('message') ?? 'Purge multi-db API failed.');
            if ($response->json('debug')) {
                $message .= ' | debug=' . json_encode($response->json('debug'));
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Transfer member photos and webcam captures from source to target node.
     *
     * Flow: export from source → import on target, then compare what the
     * target says it saved of each kind with what the source sent. A target
     * that does not say (an older node) is taken at its word.
     *
     * @return array{success: bool, message?: string, counts: array<string, array{sent: int, copied: int|null}>}
     */
    private function transferPhotos(Gym $gym, ?ServerNode $sourceNode, ServerNode $targetNode): array
    {
        // Step 1: Export photos from source.
        $export = $this->exportPhotosFromSource($gym, $sourceNode);
        if (!$export['success']) {
            return $export + ['counts' => []];
        }

        $photoEncoding = (string) ($export['encoding'] ?? 'json');
        $photoData = (string) ($export['data'] ?? '');

        $sent = [
            'member_photos' => (int) ($export['member_photo_count'] ?? 0),
            'webcam_photos' => (int) ($export['webcam_photo_count'] ?? 0),
            'gym_media' => (int) ($export['gym_media_count'] ?? 0),
        ];
        $counts = array_map(static fn (int $count): array => ['sent' => $count, 'copied' => null], $sent);

        // Skip the import only when there is nothing at all. A gym with no
        // member photos still has its logos and banner in the same package.
        if (array_sum($sent) === 0) {
            return ['success' => true, 'message' => 'No photos to transfer.', 'counts' => $counts];
        }

        // Step 2: Import photos on target.
        $importResult = $this->importPhotosOnTarget($gym, $targetNode, $photoEncoding, $photoData);
        if (!$importResult['success']) {
            return $importResult + ['counts' => $counts];
        }

        $short = [];
        foreach ($sent as $category => $count) {
            $copied = $importResult['imported'][$category . '_imported'] ?? null;
            $counts[$category]['copied'] = is_numeric($copied) ? (int) $copied : null;
            if ($counts[$category]['copied'] !== null && $counts[$category]['copied'] < $count) {
                $short[] = sprintf('%d of %d %s', $count - $counts[$category]['copied'], $count, self::PHOTO_LABELS[$category]);
            }
        }

        if ($short !== []) {
            return ['success' => false, 'message' => implode(', ', $short) . ' did not reach the target.', 'counts' => $counts];
        }

        return [
            'success' => true,
            'message' => "Photos transferred: {$sent['member_photos']} member photos, {$sent['webcam_photos']} webcam captures, {$sent['gym_media']} logos and banners.",
            'counts' => $counts,
        ];
    }

    /**
     * Export photos from the source node (or locally if source is admin).
     */
    private function exportPhotosFromSource(Gym $gym, ?ServerNode $sourceNode): array
    {
        if ($sourceNode === null) {
            return $this->exportPhotosLocal($gym);
        }

        try {
            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(600)
                ->post('/api/internal/tenants/export-photos', [
                    'gym_uuid' => $gym->uuid,
                ]);

            if ($response->successful() && $response->json('success')) {
                return [
                    'success' => true,
                    'encoding' => $response->json('encoding', 'json'),
                    'data' => $response->json('data', ''),
                    'member_photo_count' => $response->json('member_photo_count', 0),
                    'webcam_photo_count' => $response->json('webcam_photo_count', 0),
                    'gym_media_count' => $response->json('gym_media_count', 0),
                ];
            }

            $message = (string) ($response->json('message') ?? 'Export photos API failed.');
            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Export photos locally (admin node as source).
     */
    private function exportPhotosLocal(Gym $gym): array
    {
        try {
            $disk = Storage::disk('local');

            $memberPhotos = [];
            User::query()
                ->where('gym_id', $gym->id)
                ->whereNotNull('photo_path')
                ->where('photo_path', '!=', '')
                ->where('photo_path', '!=', MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN)
                ->orderBy('id')
                ->chunk(100, function ($users) use ($disk, &$memberPhotos) {
                    foreach ($users as $user) {
                        // Only a photo in this gym's own folder is copied, never
                        // another gym's file a CSV-imported path points at.
                        $path = (string) MemberFilePaths::memberPhoto($user->photo_path, $user->gym_id);
                        if ($path === '' || !$disk->exists($path)) {
                            continue;
                        }

                        $memberPhotos[] = [
                            'user_uuid' => $user->uuid,
                            'path' => $path,
                            'data' => base64_encode($disk->get($path)),
                        ];
                    }
                });

            $webcamPhotos = [];
            WebcamCapture::query()
                ->where('gym_id', $gym->id)
                ->whereNotNull('local_path')
                ->where('local_path', '!=', '')
                ->orderBy('id')
                ->chunk(100, function ($captures) use ($disk, &$webcamPhotos) {
                    foreach ($captures as $capture) {
                        $path = (string) $capture->local_path;
                        if ($path === '' || !$disk->exists($path)) {
                            continue;
                        }

                        $webcamPhotos[] = [
                            'capture_id' => $capture->id,
                            'path' => $path,
                            'data' => base64_encode($disk->get($path)),
                        ];
                    }
                });

            // Gym media (logos + banner).
            $gymMedia = [];
            foreach (['logo_path', 'logo_light_path', 'banner_path'] as $field) {
                $path = (string) ($gym->$field ?? '');
                if ($path !== '' && $disk->exists($path)) {
                    $gymMedia[] = [
                        'field' => $field,
                        'path' => $path,
                        'data' => base64_encode($disk->get($path)),
                    ];
                }
            }

            $payload = [
                'member_photos' => $memberPhotos,
                'webcam_photos' => $webcamPhotos,
                'gym_media' => $gymMedia,
            ];

            $encoding = 'json';
            $data = json_encode($payload, JSON_THROW_ON_ERROR);

            if (function_exists('gzencode')) {
                $gz = gzencode($data, 6);
                if ($gz !== false) {
                    $encoding = 'gzip+base64';
                    $data = base64_encode($gz);
                }
            }

            return [
                'success' => true,
                'encoding' => $encoding,
                'data' => $data,
                'member_photo_count' => count($memberPhotos),
                'webcam_photo_count' => count($webcamPhotos),
                'gym_media_count' => count($gymMedia),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Import photos on the target node via the internal API.
     */
    private function importPhotosOnTarget(Gym $gym, ServerNode $targetNode, string $encoding, string $data): array
    {
        try {
            if ((bool) $targetNode->is_admin_node) {
                return ['success' => true, 'imported' => $this->photoImporter->import($gym, $encoding, $data)];
            }

            $response = $this->connector
                ->toNode($targetNode)
                ->timeout(600)
                ->post('/api/internal/tenants/import-photos', [
                    'gym_uuid' => $gym->uuid,
                    'encoding' => $encoding,
                    'data' => $data,
                ]);

            if ($response->successful() && $response->json('success')) {
                // How many of each it saved; an older node does not say.
                return ['success' => true, 'imported' => (array) $response->json()];
            }

            $message = (string) ($response->json('message') ?? 'Import photos API failed.');
            return ['success' => false, 'message' => $message];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Copy the gym's files of every kind (see TenantFileTransferService::KINDS)
     * from the source to the target, a page at a time, and check that every
     * file the source has is in place on the target. Writing a file again is
     * harmless, so this is safe to repeat: a retried move runs it again, and
     * tenant:copy-moved-files and tenant:copy-gym-files run it for a move that
     * finished before a kind existed.
     *
     * A dry run reads the files from the source and asks the target what it
     * would do with them; nothing is written.
     *
     * @param list<string> $kinds
     * @return array{
     *   success: bool,
     *   message: string,
     *   counts: array<string, array{sent: int, copied: int, missing_on_source: int}>,
     *   failed: list<array{kind: string, path: string, reason: string}>,
     *   files: list<array{kind: string, path: string, destination: string, action: string}>,
     *   settings_changed: list<string>
     * }
     */
    public function copyGymFiles(
        Gym $gym,
        ?ServerNode $sourceNode,
        ServerNode $targetNode,
        array $kinds = TenantFileTransferService::KINDS,
        bool $dryRun = false,
    ): array {
        $counts = [];
        $failed = [];
        $placed = ['files' => [], 'settings_changed' => []];

        foreach ($kinds as $kind) {
            $label = TenantFileTransferService::LABELS[$kind];
            $count = ['sent' => 0, 'copied' => 0, 'missing_on_source' => 0];
            $afterId = 0;

            while (true) {
                $page = $this->exportGymFilesPage($gym, $sourceNode, $kind, $afterId);
                if (!$page['success']) {
                    $counts[$kind] = $count;

                    return $this->gymFilesResult(false, "Could not read the {$label} on the source: {$page['message']}", $counts, $failed, $placed);
                }

                $count['missing_on_source'] += $page['missing'];

                if ($page['files'] !== []) {
                    $import = $this->importGymFilesPage($gym, $targetNode, $kind, $page['files'], $dryRun);
                    if (!$import['success']) {
                        $counts[$kind] = $count;

                        return $this->gymFilesResult(false, "Could not save the {$label} on the target: {$import['message']}", $counts, $failed, $placed);
                    }

                    $count['sent'] += count($page['files']);
                    $count['copied'] += $import['copied'];
                    foreach ($import['failed'] as $failure) {
                        $failed[] = ['kind' => $kind] + $failure;
                    }
                    foreach ($import['files'] as $file) {
                        $placed['files'][] = ['kind' => $kind] + $file;
                    }
                    array_push($placed['settings_changed'], ...$import['settings_changed']);
                }

                $next = $page['next_after_id'];
                if ($next === null) {
                    break;
                }

                // Each page must start after the last one, or this would never end.
                if ($next <= $afterId) {
                    $counts[$kind] = $count;

                    return $this->gymFilesResult(false, "The source sent the same {$label} twice.", $counts, $failed, $placed);
                }

                $afterId = $next;
            }

            $counts[$kind] = $count;
        }

        $short = [];
        foreach ($counts as $kind => $count) {
            if ($count['copied'] !== $count['sent']) {
                $short[] = sprintf('%d of %d %s', max(0, $count['sent'] - $count['copied']), $count['sent'], TenantFileTransferService::LABELS[$kind]);
            }
        }

        if ($short !== []) {
            $reasons = array_values(array_unique(array_map(fn (array $failure): string => $failure['reason'], $failed)));
            $message = implode(', ', $short) . ($dryRun ? ' would not reach the target.' : ' did not reach the target.');
            if ($reasons !== []) {
                $message .= ' ' . implode(' ', array_slice($reasons, 0, 3));
            }

            return $this->gymFilesResult(false, $message, $counts, $failed, $placed);
        }

        $parts = [];
        $missing = 0;
        foreach ($counts as $kind => $count) {
            $parts[] = $count['copied'] . ' ' . TenantFileTransferService::LABELS[$kind];
            $missing += $count['missing_on_source'];
        }

        $message = ($dryRun ? 'Dry run, nothing written. Files that would be in place: ' : 'Files copied: ') . implode(', ', $parts) . '.';
        if ($missing > 0) {
            // Nothing to copy for these: the source had already lost them.
            $message .= " {$missing} files the rows point at were not on the source either.";
        }

        return $this->gymFilesResult(true, $message, $counts, $failed, $placed);
    }

    /**
     * @param array<string, array{sent: int, copied: int, missing_on_source: int}> $counts
     * @param list<array{kind: string, path: string, reason: string}> $failed
     * @param array{files: list<array{kind: string, path: string, destination: string, action: string}>, settings_changed: list<string>} $placed
     */
    private function gymFilesResult(bool $success, string $message, array $counts, array $failed, array $placed): array
    {
        return [
            'success' => $success,
            'message' => $message,
            'counts' => $counts,
            'failed' => $failed,
            'files' => $placed['files'],
            'settings_changed' => array_values(array_unique($placed['settings_changed'])),
        ];
    }

    /**
     * Why a file call to another node failed. A node that runs an older
     * version turns down a kind of file it does not know with a validation
     * error, which says nothing about what to do.
     */
    private function nodeFileCallError(\Illuminate\Http\Client\Response $response, string $side): string
    {
        if ($response->status() === 422 && $response->json('errors.kind') !== null) {
            return "The {$side} node runs an older version that cannot copy these files. Deploy the current version there, then try again.";
        }

        return (string) ($response->json('message') ?? ('HTTP ' . $response->status()));
    }

    /**
     * One page of files from the source, read here when the admin node is the source.
     *
     * @return array{success: bool, message?: string, files: list<array<string,mixed>>, missing: int, next_after_id: int|null}
     */
    private function exportGymFilesPage(Gym $gym, ?ServerNode $sourceNode, string $kind, int $afterId): array
    {
        try {
            if ($sourceNode === null) {
                return ['success' => true] + app(TenantFileTransferService::class)->exportPage($gym, $kind, $afterId);
            }

            $response = $this->connector
                ->toNode($sourceNode)
                ->timeout(300)
                ->post('/api/internal/tenants/export-files', [
                    'gym_uuid' => $gym->uuid,
                    'kind' => $kind,
                    'after_id' => $afterId,
                ]);

            if (!$response->successful() || !$response->json('success')) {
                return [
                    'success' => false,
                    'message' => $this->nodeFileCallError($response, 'source'),
                    'files' => [],
                    'missing' => 0,
                    'next_after_id' => null,
                ];
            }

            $files = $response->json('files');
            $next = $response->json('next_after_id');

            return [
                'success' => true,
                'files' => is_array($files) ? array_values(array_filter($files, 'is_array')) : [],
                'missing' => (int) ($response->json('missing') ?? 0),
                'next_after_id' => is_numeric($next) ? (int) $next : null,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'files' => [], 'missing' => 0, 'next_after_id' => null];
        }
    }

    /**
     * Send one page of files to the target, which says how many are in place
     * (or, in a dry run, would be) and, for website files, where each went and
     * which website settings now name the copies.
     *
     * @param list<array<string,mixed>> $files
     * @return array{
     *   success: bool,
     *   message?: string,
     *   copied: int,
     *   failed: list<array{path: string, reason: string}>,
     *   files: list<array{path: string, destination: string, action: string}>,
     *   settings_changed: list<string>
     * }
     */
    private function importGymFilesPage(Gym $gym, ServerNode $targetNode, string $kind, array $files, bool $dryRun = false): array
    {
        try {
            if ((bool) $targetNode->is_admin_node) {
                return ['success' => true] + $this->importedFilesPage($this->fileTransfer->importPage($gym, $kind, $files, $dryRun));
            }

            $request = [
                'gym_uuid' => $gym->uuid,
                'kind' => $kind,
                'entries' => $files,
            ];
            if ($dryRun) {
                $request['dry_run'] = true;
            }

            $response = $this->connector
                ->toNode($targetNode)
                ->timeout(300)
                ->post('/api/internal/tenants/import-files', $request);

            if (!$response->successful() || !$response->json('success')) {
                return [
                    'success' => false,
                    'message' => $this->nodeFileCallError($response, 'target'),
                    'copied' => 0,
                    'failed' => [],
                    'files' => [],
                    'settings_changed' => [],
                ];
            }

            return ['success' => true] + $this->importedFilesPage((array) $response->json());
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'copied' => 0, 'failed' => [], 'files' => [], 'settings_changed' => []];
        }
    }

    /**
     * The target's answer for one page, read the same way whether it came
     * over the wire or from this node.
     *
     * @param array<mixed> $result
     * @return array{copied: int, failed: list<array{path: string, reason: string}>, files: list<array{path: string, destination: string, action: string}>, settings_changed: list<string>}
     */
    private function importedFilesPage(array $result): array
    {
        $failed = [];
        foreach ((array) ($result['failed'] ?? []) as $failure) {
            if (is_array($failure)) {
                $failed[] = [
                    'path' => (string) ($failure['path'] ?? ''),
                    'reason' => (string) ($failure['reason'] ?? 'unknown'),
                ];
            }
        }

        $placed = [];
        foreach ((array) ($result['files'] ?? []) as $file) {
            if (is_array($file)) {
                $placed[] = [
                    'path' => (string) ($file['path'] ?? ''),
                    'destination' => (string) ($file['destination'] ?? ''),
                    'action' => (string) ($file['action'] ?? ''),
                ];
            }
        }

        return [
            'copied' => (int) ($result['copied'] ?? 0),
            'failed' => $failed,
            'files' => $placed,
            'settings_changed' => array_values(array_filter((array) ($result['settings_changed'] ?? []), 'is_string')),
        ];
    }

    /**
     * Format bytes into a human-readable size string.
     */
    private function humanFileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB'];
        $exp = min((int) floor(log($bytes, 1024)), count($units));
        $size = $bytes / pow(1024, $exp);

        return round($size, 2) . ' ' . $units[$exp - 1];
    }

    /**
     * Build the gym payload sent to target import endpoints.
     *
     * Includes package assignment metadata so plan checks remain consistent
     * immediately after migration on the target node.
     *
     * @return array<string,mixed>
     */
    private function buildGymPayloadForTargetImport(
        Gym $gym,
        ?array $sourceGymSnapshot = null,
        bool $requireSourceSnapshot = false
    ): array
    {
        if ($requireSourceSnapshot && !is_array($sourceGymSnapshot)) {
            throw new \RuntimeException(
                'Source node did not provide a gym snapshot. Migration aborted to avoid admin-node fallback data.'
            );
        }

        if (is_array($sourceGymSnapshot)) {
            $snapshotValidation = $this->validateSourceGymSnapshot($sourceGymSnapshot);
            if (!($snapshotValidation['success'] ?? false)) {
                throw new \RuntimeException((string) ($snapshotValidation['message'] ?? 'Invalid source gym snapshot.'));
            }
        }

        $networkPackageId = $gym->gymNetwork?->gym_package_id;
        $resolvedNetworkPackageId = is_numeric($networkPackageId) ? (int) $networkPackageId : null;
        $resolvedGymPackageId = is_numeric($gym->gym_package_id) ? (int) $gym->gym_package_id : null;
        $effectivePackageId = $resolvedNetworkPackageId ?? $resolvedGymPackageId;

        $settings = is_array($gym->settings) ? $gym->settings : [];
        if (is_array($sourceGymSnapshot)) {
            $settings = $sourceGymSnapshot['settings'];
        }
        data_set($settings, 'package_assignment.gym_package_id', $resolvedGymPackageId);
        data_set($settings, 'package_assignment.gym_network_package_id', $resolvedNetworkPackageId);
        data_set($settings, 'package_assignment.effective_package_id', $effectivePackageId);

        $payload = [
            'uuid' => $gym->uuid,
            'name' => $gym->name,
            'slug' => $gym->slug,
            'subdomain' => $gym->subdomain,
            'cloudflare_hostname_id' => $gym->cloudflare_hostname_id,
            'custom_domain' => $gym->custom_domain,
            'custom_domain_hostname_id' => $gym->custom_domain_hostname_id,
            'tenant_database' => $gym->tenant_database,
            'description' => $gym->description,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'locale' => $gym->locale,
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toIso8601String(),
            'subscription_ends_at' => $gym->subscription_ends_at?->toIso8601String(),
            'gym_package_id' => $resolvedGymPackageId,
            'stripe_customer_id' => $gym->stripe_customer_id,
            'stripe_subscription_id' => $gym->stripe_subscription_id,
            'settings' => $settings,
            'kiosk_settings' => is_array($gym->kiosk_settings) ? $gym->kiosk_settings : null,
            'notification_settings' => is_array($gym->notification_settings) ? $gym->notification_settings : null,
            'is_active' => $gym->is_active,
        ];

        if (is_array($sourceGymSnapshot)) {
            $payload = $this->applySourceGymSnapshotOverrides($payload, $sourceGymSnapshot);

            $settingsFromPayload = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
            data_set($settingsFromPayload, 'package_assignment.gym_package_id', $resolvedGymPackageId);
            data_set($settingsFromPayload, 'package_assignment.gym_network_package_id', $resolvedNetworkPackageId);
            data_set($settingsFromPayload, 'package_assignment.effective_package_id', $effectivePackageId);
            $payload['settings'] = $settingsFromPayload;
        }

        return $payload;
    }

    /**
     * Merge tenant-managed gym fields from a source-node snapshot into the target payload.
     *
     * Control-plane routing fields (subdomain/custom-domain host IDs, tenant DB name, etc.)
     * are intentionally left as admin-side values.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $sourceGymSnapshot
     * @return array<string,mixed>
     */
    private function applySourceGymSnapshotOverrides(array $payload, array $sourceGymSnapshot): array
    {
        $scalarFields = [
            'name',
            'slug',
            'description',
            'email',
            'phone',
            'website',
            'address_line_1',
            'address_line_2',
            'city',
            'county',
            'postcode',
            'country',
            'timezone',
            'currency',
            'locale',
            'subscription_status',
            'trial_ends_at',
            'subscription_ends_at',
            'stripe_customer_id',
            'stripe_subscription_id',
            'is_active',
        ];

        foreach ($scalarFields as $field) {
            if (array_key_exists($field, $sourceGymSnapshot)) {
                $payload[$field] = $sourceGymSnapshot[$field];
            }
        }

        if (array_key_exists('settings', $sourceGymSnapshot) && is_array($sourceGymSnapshot['settings'])) {
            $payload['settings'] = $sourceGymSnapshot['settings'];
        }

        if (array_key_exists('kiosk_settings', $sourceGymSnapshot)) {
            $payload['kiosk_settings'] = is_array($sourceGymSnapshot['kiosk_settings'])
                ? $sourceGymSnapshot['kiosk_settings']
                : null;
        }

        if (array_key_exists('notification_settings', $sourceGymSnapshot)) {
            $payload['notification_settings'] = is_array($sourceGymSnapshot['notification_settings'])
                ? $sourceGymSnapshot['notification_settings']
                : null;
        }

        return $payload;
    }

    /**
     * Validate source-node gym snapshot before target import.
     *
     * @param array<string,mixed>|null $sourceGymSnapshot
     * @return array{success: bool, message?: string}
     */
    private function validateSourceGymSnapshot(?array $sourceGymSnapshot): array
    {
        if (!is_array($sourceGymSnapshot)) {
            return [
                'success' => false,
                'message' => 'Source node did not provide a gym snapshot. Migration aborted to avoid admin-node fallback data.',
            ];
        }

        $requiredKeys = [
            'uuid',
            'name',
            'slug',
            'description',
            'email',
            'phone',
            'website',
            'address_line_1',
            'address_line_2',
            'city',
            'county',
            'postcode',
            'country',
            'timezone',
            'currency',
            'locale',
            'subscription_status',
            'trial_ends_at',
            'subscription_ends_at',
            'stripe_customer_id',
            'stripe_subscription_id',
            'settings',
            'kiosk_settings',
            'notification_settings',
            'is_active',
        ];

        $missingKeys = [];
        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $sourceGymSnapshot)) {
                $missingKeys[] = $key;
            }
        }

        if ($missingKeys !== []) {
            return [
                'success' => false,
                'message' => 'Source node gym snapshot is incomplete (missing keys: '
                    . implode(', ', $missingKeys)
                    . '). Migration aborted to avoid admin-node fallback data.',
            ];
        }

        if (!is_array($sourceGymSnapshot['settings'])) {
            return [
                'success' => false,
                'message' => 'Source node gym snapshot settings payload is invalid. Migration aborted to avoid admin-node fallback data.',
            ];
        }

        if (
            $sourceGymSnapshot['kiosk_settings'] !== null
            && !is_array($sourceGymSnapshot['kiosk_settings'])
        ) {
            return [
                'success' => false,
                'message' => 'Source node gym snapshot kiosk settings payload is invalid. Migration aborted to avoid admin-node fallback data.',
            ];
        }

        if (
            $sourceGymSnapshot['notification_settings'] !== null
            && !is_array($sourceGymSnapshot['notification_settings'])
        ) {
            return [
                'success' => false,
                'message' => 'Source node gym snapshot notification settings payload is invalid. Migration aborted to avoid admin-node fallback data.',
            ];
        }

        return ['success' => true];
    }

    /**
     * Update/create Cloudflare custom hostname so the gym subdomain points to target node.
     *
     * @return array{success: bool, message?: string}
     */
    private function syncGymCloudflareRouting(Gym $gym, ServerNode $targetNode): array
    {
        if (!$this->cloudflare->isEnabled()) {
            return ['success' => true];
        }

        try {
            $origin = $this->resolveCloudflareOriginForNode($targetNode);
        } catch (RuntimeException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        $platformResult = $this->syncPlatformSubdomainHostname($gym, $origin);
        if (!($platformResult['success'] ?? false)) {
            return $platformResult;
        }

        $customDomainResult = $this->syncCustomDomainHostname($gym, $origin);
        if (!($customDomainResult['success'] ?? false)) {
            return $customDomainResult;
        }

        $twinWarning = $this->syncCustomDomainTwin($gym, $origin);

        return $twinWarning !== null
            ? ['success' => true, 'warning' => $twinWarning]
            : ['success' => true];
    }

    /**
     * Keep the domain's other address, with or without www, on the same origin.
     */
    private function syncCustomDomainTwin(Gym $gym, ?string $origin): ?string
    {
        $customDomain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));

        return $customDomain !== null
            ? $this->customDomainHostnames()->syncTwin($gym, $customDomain, $origin)
            : null;
    }

    private function customDomainHostnames(): CustomDomainHostnames
    {
        return new CustomDomainHostnames($this->cloudflare);
    }

    /**
     * The origin the gym's hostnames get once this node serves it: the node's
     * own host for a client node, null for the admin node. Null is Cloudflare's
     * Default origin server, the zone's fallback origin, which is where the
     * admin node is reached. Its URL host is the platform site behind
     * Cloudflare, not an origin.
     */
    private function resolveCloudflareOriginForNode(ServerNode $node): ?string
    {
        if ((bool) $node->is_admin_node) {
            return null;
        }

        $candidate = trim((string) ($node->url ?? ''));
        if ($candidate === '') {
            throw new RuntimeException(sprintf(
                'Cloudflare routing update failed: target node URL is missing in server_nodes (node_uuid=%s).',
                (string) $node->uuid
            ));
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            $port = parse_url($candidate, PHP_URL_PORT);

            if (is_string($host) && $host !== '') {
                return is_int($port) && $port > 0 ? $host . ':' . $port : $host;
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        if ($candidate !== '') {
            return $candidate;
        }

        throw new RuntimeException(sprintf(
            'Cloudflare routing update failed: target node URL is invalid in server_nodes (node_uuid=%s).',
            (string) $node->uuid
        ));
    }

    /**
     * Preflight for a move onto the admin node. The gym's hostnames are put on
     * Cloudflare's Default origin server, so Cloudflare must have a fallback
     * origin for the zone and it must be active: otherwise the gym has
     * nowhere to go the moment it switches over. Read from Cloudflare, not
     * from the local setting, so what the zone really has is what counts.
     *
     * @return array{passed: bool, origin: ?string, reason?: string}
     */
    private function checkAdminNodeCloudflareOrigin(): array
    {
        $zone = $this->cloudflare->zoneFallbackOrigin();
        if (!($zone['success'] ?? false)) {
            return [
                'passed' => false,
                'origin' => null,
                'reason' => 'Could not read the fallback origin from Cloudflare: '
                    . (string) ($zone['message'] ?? 'unknown error') . ' Try again once Cloudflare answers.',
            ];
        }

        $origin = trim((string) ($zone['origin'] ?? ''));
        if ($origin === '') {
            return ['passed' => false, 'origin' => null, 'reason' => CloudflareSaasService::missingFallbackOriginMessage()];
        }

        $status = trim((string) ($zone['status'] ?? ''));
        if ($status !== '' && $status !== 'active') {
            $errors = array_values(array_filter(array_map('strval', (array) ($zone['errors'] ?? []))));

            return [
                'passed' => false,
                'origin' => $origin,
                'reason' => "Cloudflare's fallback origin {$origin} is {$status}, not active, so gyms on the admin node would not be reachable. "
                    . ($errors !== [] ? 'Cloudflare says: ' . implode(' ', $errors) . ' ' : '')
                    . 'Fix the record under SSL/TLS → Custom Hostnames → Fallback Origin, wait until it shows Active, then start the move again.',
            ];
        }

        return ['passed' => true, 'origin' => $origin];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function syncPlatformSubdomainHostname(Gym $gym, ?string $origin): array
    {
        $subdomain = trim((string) ($gym->subdomain ?? ''));
        $hostnameId = trim((string) ($gym->cloudflare_hostname_id ?? ''));

        if ($subdomain === '') {
            if ($hostnameId === '') {
                return ['success' => true];
            }

            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (!($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => 'Cloudflare hostname deletion failed: ' . (string) ($delete['message'] ?? 'unknown error'),
                ];
            }

            $gym->forceFill([
                'cloudflare_hostname_id' => null,
            ])->save();

            return ['success' => true];
        }

        if ($hostnameId !== '') {
            $update = $this->cloudflare->updateCustomHostname($hostnameId, $subdomain, $origin);
            if (!($update['success'] ?? false)) {
                $message = (string) ($update['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'cloudflare_hostname_id' => null,
                    ])->save();

                    return $this->syncPlatformSubdomainHostname($gym->fresh(), $origin);
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare hostname update failed: ' . $message,
                ];
            }

            return $this->syncPlatformSubdomainDnsRecord($subdomain, $origin);
        }

        $create = $this->cloudflare->createCustomHostname($subdomain, $origin);
        if (!($create['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare hostname creation failed: ' . (string) ($create['message'] ?? 'unknown error'),
            ];
        }

        $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
        if ($newHostnameId !== '') {
            $gym->forceFill([
                'cloudflare_hostname_id' => $newHostnameId,
            ])->save();
        }

        return $this->syncPlatformSubdomainDnsRecord($subdomain, $origin);
    }

    /**
     * Cutover has to move the tenant's DNS record too: the custom hostname on
     * its own leaves the name unresolvable, so nothing reaches the new node.
     *
     * @return array{success: bool, message?: string}
     */
    private function syncPlatformSubdomainDnsRecord(string $subdomain, ?string $origin): array
    {
        $hostname = $this->cloudflare->hostnameForSubdomain($subdomain);
        $dns = $this->cloudflare->ensureTenantHostnameDnsRecord($hostname, $origin);
        if (!($dns['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare tenant DNS routing failed: ' . (string) ($dns['message'] ?? 'unknown error'),
            ];
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function syncCustomDomainHostname(Gym $gym, ?string $origin): array
    {
        $rawCustomDomain = trim((string) ($gym->custom_domain ?? ''));
        $hostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));

        if ($rawCustomDomain === '') {
            if ($hostnameId === '') {
                return ['success' => true];
            }

            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (!($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => 'Cloudflare custom-domain deletion failed: ' . (string) ($delete['message'] ?? 'unknown error'),
                ];
            }

            $gym->forceFill([
                'custom_domain_hostname_id' => null,
            ])->save();

            return ['success' => true];
        }

        $customDomain = $this->normalizeCustomDomain($rawCustomDomain);
        if ($customDomain === null) {
            return [
                'success' => false,
                'message' => 'Cloudflare custom-domain sync failed: invalid domain format.',
            ];
        }

        if ($customDomain !== $rawCustomDomain) {
            $gym->forceFill(['custom_domain' => $customDomain])->save();
        }

        if ($hostnameId !== '') {
            $update = $this->cloudflare->updateCustomHostnameByHostname($hostnameId, $customDomain, $origin);
            if (!($update['success'] ?? false)) {
                $message = (string) ($update['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'custom_domain_hostname_id' => null,
                    ])->save();

                    return $this->syncCustomDomainHostname($gym->fresh(), $origin);
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare custom-domain update failed: ' . $message,
                ];
            }

            // Cloudflare does not rename a custom hostname: after a domain
            // change the saved id still answers with the old name. Let that one
            // go and give the new domain a hostname of its own.
            $kept = (string) ($update['hostname'] ?? '');
            if ($kept !== '' && $kept !== $customDomain) {
                $this->customDomainHostnames()->releaseReplaced($gym, $hostnameId, $kept, $customDomain);
                $gym->forceFill([
                    'custom_domain_hostname_id' => null,
                ])->save();

                return $this->syncCustomDomainHostname($gym->fresh(), $origin);
            }

            return ['success' => true];
        }

        $create = $this->cloudflare->createCustomHostnameForDomain($customDomain, $origin);
        if (!($create['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare custom-domain creation failed: ' . (string) ($create['message'] ?? 'unknown error'),
            ];
        }

        $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
        if ($newHostnameId !== '') {
            $gym->forceFill([
                'custom_domain_hostname_id' => $newHostnameId,
            ])->save();
        }

        return ['success' => true];
    }

    /**
     * Put the gym's custom domain, and its www twin, on the admin node's
     * NodePanel site: the site that has the admin node's own address. Returns
     * what is still missing, in words, or null. Never throws.
     */
    private function attachCustomDomainToAdminSite(Gym $gym, ServerNode $adminNode, TenantMigration $migration): ?string
    {
        $domain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === null) {
            return null;
        }

        // A domain saved as www.example.com is also opened as example.com, and
        // the other way round; CanonicalHostRedirect sends each visitor on.
        $bare = str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
        $hosts = array_values(array_unique([$domain, $bare, 'www.' . $bare]));

        $config = app(ServerNodeLaunchConfigService::class);
        $baseUrl = $config->nodePanelBaseUrl();
        $apiToken = $config->nodePanelApiToken();
        if ($baseUrl === '' || $apiToken === '') {
            // An admin node whose web server is set up by hand. The check
            // after the switch-over still says whether the domain works.
            $migration->addLogEntry('custom_domain_attach_skipped', 'NodePanel is not set up here, so the custom domain was not attached to a NodePanel site.', [
                'hosts' => $hosts,
            ]);

            return null;
        }

        $siteHosts = array_values(array_unique(array_filter([
            $this->extractHost((string) $adminNode->url),
            $this->extractHost((string) config('app.url')),
            $this->cloudflare->isEnabled() ? $this->extractHost($this->cloudflare->fallbackOrigin()) : null,
        ])));

        try {
            $result = app(NodePanelIngressService::class)->attachDomainsToSiteWith(
                baseUrl: $baseUrl,
                apiToken: $apiToken,
                siteHosts: $siteHosts,
                hosts: $hosts,
                idempotencyKeyPrefix: 'gym-move-' . $migration->id,
                timeoutSeconds: 120,
            );
        } catch (\Throwable $e) {
            $problem = "NodePanel could not attach {$domain} to the admin node's site: "
                . mb_substr($e->getMessage(), 0, 260) . ' Attach ' . implode(' and ', $hosts) . ' to that site in NodePanel.';
            $migration->addLogEntry('custom_domain_attach_warning', $problem, ['hosts' => $hosts]);

            return $problem;
        }

        if ($result['site_id'] === null) {
            $problem = 'No NodePanel site has the admin node\'s address (' . implode(', ', $siteHosts) . "), so {$domain} was not attached anywhere. "
                . 'Attach ' . implode(' and ', $hosts) . ' to the admin node\'s site in NodePanel.';
            $migration->addLogEntry('custom_domain_attach_warning', $problem, ['hosts' => $hosts]);

            return $problem;
        }

        $problem = null;
        if ($result['held_elsewhere'] !== []) {
            $held = [];
            foreach ($result['held_elsewhere'] as $host => $siteId) {
                $held[] = $siteId !== '' ? "{$host} (site {$siteId})" : $host;
            }
            $problem = 'NodePanel still has ' . implode(' and ', $held) . ' on another site, and its API cannot move a domain. '
                . "In NodePanel, remove it from that site and attach it to the admin node's site {$result['site_id']}.";
        }

        $migration->addLogEntry(
            $problem === null ? 'custom_domain_attached' : 'custom_domain_attach_warning',
            $problem ?? "The custom domain is on the admin node's NodePanel site {$result['site_id']}.",
            [
                'site_id' => $result['site_id'],
                'attached' => $result['attached'],
                'present' => $result['present'],
                'held_elsewhere' => $result['held_elsewhere'],
            ]
        );

        return $problem;
    }

    /**
     * Whether visitors on the gym's custom domain reach this node now. Only
     * the node that serves a page on the domain through Cloudflare records it
     * as live (CanonicalHostRedirect), so this node's record is cleared and
     * the domain opened the way a visitor would: if the record is back, this
     * node served the page. Cloudflare takes a few seconds to apply a new
     * origin, so it is tried a few times. The same record decides whether the
     * platform subdomain sends visitors on to the domain, so a domain that
     * still goes elsewhere stops taking them from here.
     *
     * Returns the warning, or null when the domain is served here.
     */
    private function confirmCustomDomainServedHere(Gym $gym, ?ServerNode $sourceNode, ?string $attachProblem, TenantMigration $migration): ?string
    {
        $domain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === null || !$this->cloudflare->isEnabled()) {
            return $attachProblem;
        }

        Gym::query()->whereKey($gym->getKey())->toBase()->update(['custom_domain_live_host' => null]);

        $answer = 'no answer';
        for ($attempt = 1; $attempt <= self::CUSTOM_DOMAIN_CHECK_ATTEMPTS; $attempt++) {
            try {
                $response = Http::timeout(10)
                    ->connectTimeout(5)
                    ->withoutRedirecting()
                    ->withHeaders(['User-Agent' => 'gym-software custom domain check'])
                    ->get('https://' . $domain . '/');
                $answer = 'HTTP ' . $response->status();
            } catch (\Throwable $e) {
                $answer = 'no answer (' . mb_substr($e->getMessage(), 0, 160) . ')';
            }

            $liveHost = strtolower(trim((string) Gym::query()->whereKey($gym->getKey())->value('custom_domain_live_host')));
            if ($liveHost === $domain) {
                $migration->addLogEntry('custom_domain_confirmed', "{$domain} is served by the admin node.", [
                    'attempt' => $attempt,
                ]);

                return $attachProblem;
            }

            if ($attempt < self::CUSTOM_DOMAIN_CHECK_ATTEMPTS) {
                Sleep::for(self::CUSTOM_DOMAIN_CHECK_PAUSE_SECONDS)->seconds();
            }
        }

        $warning = "{$domain} does not reach the admin node yet: opened through Cloudflare it got {$answer}, but the admin node did not serve the page."
            . ($attachProblem !== null ? ' ' . $attachProblem : '')
            . ' ' . $this->describeCustomDomainRouting($gym, $domain, $sourceNode);
        $migration->addLogEntry('custom_domain_warning', $warning, ['domain' => $domain, 'answer' => $answer]);

        return $warning;
    }

    /**
     * Where Cloudflare is set up to send the custom domain, and what to change
     * there, for the warning when the domain did not reach the admin node.
     */
    private function describeCustomDomainRouting(Gym $gym, string $domain, ?ServerNode $sourceNode): string
    {
        $fallback = $this->cloudflare->fallbackOrigin();
        $target = $fallback !== '' ? $fallback : "the zone's fallback origin";
        $parts = [];

        try {
            $hostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));
            $hostname = $hostnameId !== '' ? $this->cloudflare->getCustomHostname($hostnameId) : [];
            if (($hostname['success'] ?? false) && is_array($hostname['hostname'] ?? null)) {
                $status = trim((string) ($hostname['hostname']['status'] ?? '')) ?: 'unknown';
                $origin = trim((string) ($hostname['hostname']['custom_origin_server'] ?? ''));
                $parts[] = "Cloudflare's custom hostname {$domain} is {$status}, origin server " . ($origin !== '' ? $origin : 'Default') . '.';
                if ($status !== 'active') {
                    $parts[] = 'Cloudflare only routes a custom hostname once it is active: finish its validation under SSL/TLS → Custom Hostnames.';
                }
                if ($origin !== '') {
                    $parts[] = "Set its Origin server to Default there.";
                }
            } else {
                $parts[] = "Cloudflare has no custom hostname for {$domain} on record for this gym.";
            }

            $zone = $this->cloudflare->customDomainZoneRecords($domain);
            if ($zone === null) {
                $parts[] = "If {$domain} is a zone in Cloudflare, its own record for {$domain} can send visitors past the custom hostname: make it a proxied CNAME to {$target}.";
            } else {
                $wrong = array_values(array_filter(
                    $zone['records'],
                    fn (array $record): bool => !($record['type'] === 'CNAME' && $record['proxied'] && $record['content'] === strtolower($target)),
                ));
                if ($zone['records'] === []) {
                    $parts[] = "{$domain} is in the {$zone['zone']} zone of this Cloudflare account, which has no record for it: add a proxied CNAME {$domain} → {$target} there.";
                } elseif ($wrong !== []) {
                    $records = implode(', ', array_map(
                        fn (array $record): string => "{$record['type']} {$record['content']} (" . ($record['proxied'] ? 'proxied' : 'DNS only') . ')',
                        $wrong,
                    ));
                    $parts[] = "{$domain} is in the {$zone['zone']} zone of this Cloudflare account, and its record there is {$records}. "
                        . 'Between zones of one account Cloudflare does not hand the domain on to the custom hostname, so that record decides where visitors go. '
                        . "In the {$zone['zone']} zone, replace it with a proxied CNAME to {$target}.";
                }
            }
        } catch (\Throwable $e) {
            $parts[] = 'Could not read the Cloudflare setup: ' . mb_substr($e->getMessage(), 0, 160);
        }

        if ($sourceNode !== null) {
            $parts[] = "Until this is fixed, visitors on {$domain} may still be using the copy on {$sourceNode->name}.";
        }

        return implode(' ', $parts);
    }

    private function normalizeCustomDomain(string $domain): ?string
    {
        $candidate = trim($domain);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $parts = parse_url($candidate);
            if (!is_array($parts)) {
                return null;
            }

            $candidate = (string) ($parts['host'] ?? '');
            if ($candidate === '') {
                return null;
            }
        } else {
            $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
            $candidate = explode('/', $candidate, 2)[0];
            $candidate = explode('?', $candidate, 2)[0];
            $candidate = explode('#', $candidate, 2)[0];
        }

        $candidate = strtolower(trim($candidate, '.'));
        if ($candidate === '' || strlen($candidate) > 253) {
            return null;
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return null;
        }

        $labels = explode('.', $candidate);
        if (count($labels) < 2) {
            return null;
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }

            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return null;
            }
        }

        return $candidate;
    }

    /**
     * Push platform GoCardless partner settings from the admin node to the target node.
     *
     * This keeps node-local OAuth endpoints in sync after cutover so gym-level
     * GoCardless connection/test actions do not fail on freshly targeted nodes.
     *
     * @return array{success: bool, message?: string, skipped?: string}
     */
    private function syncPlatformGoCardlessSettingsToTargetNode(ServerNode $targetNode): array
    {
        if ((bool) $targetNode->is_admin_node) {
            return [
                'success' => true,
                'skipped' => 'The admin node holds the platform GoCardless partner settings.',
            ];
        }

        $settings = [
            'services.gocardless.partner_client_id' => trim((string) config('services.gocardless.partner_client_id', '')),
            'services.gocardless.partner_client_secret' => trim((string) config('services.gocardless.partner_client_secret', '')),
            'services.gocardless.partner_scope' => trim((string) config('services.gocardless.partner_scope', 'read_write')),
            'services.gocardless.webhook_secret' => trim((string) config('services.gocardless.webhook_secret', '')),
            'services.gocardless.webhook_secret_sandbox' => trim((string) config('services.gocardless.webhook_secret_sandbox', '')),
            'services.gocardless.webhook_secret_live' => trim((string) config('services.gocardless.webhook_secret_live', '')),
            'services.gocardless.authorize_base_sandbox' => trim((string) config('services.gocardless.authorize_base_sandbox', '')),
            'services.gocardless.authorize_base_live' => trim((string) config('services.gocardless.authorize_base_live', '')),
            'services.gocardless.access_token_url_sandbox' => trim((string) config('services.gocardless.access_token_url_sandbox', '')),
            'services.gocardless.access_token_url_live' => trim((string) config('services.gocardless.access_token_url_live', '')),
            'services.gocardless.app_fees_enabled' => trim((string) config('services.gocardless.app_fees_enabled', '0')),
            'services.gocardless.app_fee_percent' => trim((string) config('services.gocardless.app_fee_percent', '0')),
            'services.gocardless.app_fee_fixed_minor' => trim((string) config('services.gocardless.app_fee_fixed_minor', '0')),
            'services.gocardless.app_fee_max_minor' => trim((string) config('services.gocardless.app_fee_max_minor', '0')),
            'services.gocardless.success_plus_enabled' => trim((string) config('services.gocardless.success_plus_enabled', '0')),
            'services.gocardless.protect_plus_enabled' => trim((string) config('services.gocardless.protect_plus_enabled', '0')),
            'services.gocardless.protect_plus_mandate_verify' => trim((string) config('services.gocardless.protect_plus_mandate_verify', 'recommended')),
            'services.gocardless.outbound_payments_enabled' => trim((string) config('services.gocardless.outbound_payments_enabled', '0')),
        ];

        $hasAnyValue = collect($settings)->contains(
            fn (string $value): bool => $value !== ''
        );

        if (!$hasAnyValue) {
            return [
                'success' => true,
                'skipped' => 'No platform GoCardless partner settings configured on the admin node.',
            ];
        }

        try {
            $response = $this->connector
                ->toNode($targetNode)
                ->timeout(45)
                ->post('/api/internal/config/gocardless/sync', [
                    'settings' => $settings,
                ]);

            if ($response->successful() && $response->json('success')) {
                return ['success' => true];
            }

            return [
                'success' => false,
                'message' => (string) ($response->json('message') ?? 'GoCardless partner settings sync API failed.'),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    private function isStaleCloudflareHostnameIdError(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));

        return str_contains($normalized, 'not found')
            || str_contains($normalized, 'invalid hostname id');
    }

    /**
     * Merge metadata into an existing migration metadata payload.
     *
     * @param array<string,mixed> $attributes
     */
    private function mergeMigrationMetadata(TenantMigration $migration, array $attributes): void
    {
        $metadata = $migration->metadata;
        $metadata = is_array($metadata) ? $metadata : [];

        foreach ($attributes as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $metadata[$key] = $value;
        }

        $migration->update(['metadata' => $metadata]);
    }

    /**
     * Resolve the source tenant DB name to use when retrying cleanup.
     */
    private function resolveOldTenantDatabaseForCleanup(TenantMigration $migration, Gym $gym): ?string
    {
        $metadata = $migration->metadata;
        $metadata = is_array($metadata) ? $metadata : [];

        $old = $metadata['old_tenant_database'] ?? null;
        if (is_string($old) && $old !== '') {
            return $old;
        }

        $new = $metadata['new_tenant_database'] ?? null;
        if (is_string($new) && $new !== '') {
            return $new;
        }

        if (is_string($gym->tenant_database ?? null) && $gym->tenant_database !== '') {
            return (string) $gym->tenant_database;
        }

        return null;
    }

    /**
     * Check whether a migration log contains a specific step.
     */
    private function migrationLogHasStep(TenantMigration $migration, string $step): bool
    {
        $log = $migration->migration_log;
        if (!is_array($log)) {
            $metadata = is_array($migration->metadata) ? $migration->metadata : [];
            $log = is_array($metadata['migration_log'] ?? null) ? $metadata['migration_log'] : [];
        }

        foreach ($log as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            if ((string) ($entry['step'] ?? '') === $step) {
                return true;
            }
        }

        return false;
    }
}
