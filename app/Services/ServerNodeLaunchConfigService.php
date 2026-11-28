<?php

namespace App\Services;

use App\Models\Setting;

class ServerNodeLaunchConfigService
{
    public const DEFAULT_AUTO_LAUNCH_PLAN = 'vc2-1c-1gb';

    public const DEFAULT_AUTO_LAUNCH_OS_ID = '2284';

    /**
     * @return array<int, array{
     *   id: string,
     *   label: string,
     *   token: string,
     *   default_region?: string|null,
     *   default_plan?: string|null,
     *   default_os_id?: string|int|null,
     *   ssh_key_id?: string|int|null
     * }>
     */
    public function vultrAccounts(): array
    {
        $raw = Setting::get('cluster.launch.vultr.accounts', '');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $accounts = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = trim((string) ($row['id'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            $token = trim((string) ($row['token'] ?? ''));

            if ($id === '' || $label === '' || $token === '') {
                continue;
            }

            $accounts[] = [
                'id' => $id,
                'label' => $label,
                'token' => $token,
                'default_region' => $this->normalizeOptionalString($row['default_region'] ?? null),
                'default_plan' => $this->normalizeOptionalString($row['default_plan'] ?? null),
                'default_os_id' => $row['default_os_id'] ?? null,
                'ssh_key_id' => $row['ssh_key_id'] ?? null,
            ];
        }

        return $accounts;
    }

    /**
     * @return array<int, array{id: string, label: string, has_token: bool, default_region: string|null, default_plan: string|null, default_os_id: string|null, ssh_key_id: string|null}>
     */
    public function maskedVultrAccounts(): array
    {
        return array_map(function (array $account): array {
            return [
                'id' => (string) ($account['id'] ?? ''),
                'label' => (string) ($account['label'] ?? ''),
                'has_token' => trim((string) ($account['token'] ?? '')) !== '',
                'default_region' => $this->normalizeOptionalString($account['default_region'] ?? null),
                'default_plan' => $this->normalizeOptionalString($account['default_plan'] ?? null),
                'default_os_id' => $this->normalizeOptionalString($account['default_os_id'] ?? null),
                'ssh_key_id' => $this->normalizeOptionalString($account['ssh_key_id'] ?? null),
            ];
        }, $this->vultrAccounts());
    }

    /**
     * @return array{id: string, label: string, token: string, default_region: string|null, default_plan: string|null, default_os_id: string|int|null, ssh_key_id: string|int|null}|null
     */
    public function vultrAccountById(string $accountId): ?array
    {
        $needle = trim($accountId);
        if ($needle === '') {
            return null;
        }

        foreach ($this->vultrAccounts() as $account) {
            if (trim((string) ($account['id'] ?? '')) === $needle) {
                return $account;
            }
        }

        return null;
    }

    /**
     * Whether a paid signup should get its own node launched automatically
     * once the owner picks a server location during onboarding.
     */
    public function autoLaunchEnabled(): bool
    {
        return filter_var(Setting::get('cluster.launch.auto.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The Vultr account auto-launches bill to: the configured one, or the
     * first account when none is picked.
     *
     * @return array{id: string, label: string, token: string, default_region: string|null, default_plan: string|null, default_os_id: string|int|null, ssh_key_id: string|int|null}|null
     */
    public function autoLaunchVultrAccount(): ?array
    {
        $configuredId = trim((string) (Setting::get('cluster.launch.auto.vultr_account_id', '') ?? ''));
        if ($configuredId !== '') {
            $account = $this->vultrAccountById($configuredId);
            if ($account !== null) {
                return $account;
            }
        }

        return $this->vultrAccounts()[0] ?? null;
    }

    public function autoLaunchVultrAccountId(): string
    {
        return trim((string) (Setting::get('cluster.launch.auto.vultr_account_id', '') ?? ''));
    }

    /**
     * The Vultr plan for auto-launched gym nodes; defaults to the $5 vc2-1c-1gb.
     */
    public function autoLaunchPlan(): string
    {
        $plan = trim((string) (Setting::get('cluster.launch.auto.plan', self::DEFAULT_AUTO_LAUNCH_PLAN) ?? ''));

        return $plan !== '' ? $plan : self::DEFAULT_AUTO_LAUNCH_PLAN;
    }

    /**
     * The OS for auto-launched nodes: the explicit setting, else the account's
     * default, else the launch form's Ubuntu default.
     */
    public function autoLaunchOsId(?array $account = null): string
    {
        $configured = trim((string) (Setting::get('cluster.launch.auto.os_id', '') ?? ''));
        if ($configured !== '') {
            return $configured;
        }

        $accountDefault = trim((string) ($account['default_os_id'] ?? ''));

        return $accountDefault !== '' ? $accountDefault : self::DEFAULT_AUTO_LAUNCH_OS_ID;
    }

    public function autoLaunchOsIdSetting(): string
    {
        return trim((string) (Setting::get('cluster.launch.auto.os_id', '') ?? ''));
    }

    public function nodePanelBaseUrl(): string
    {
        return trim((string) (Setting::get('cluster.launch.nodepanel.base_url', '') ?? ''));
    }

    public function nodePanelApiToken(): string
    {
        return trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? ''));
    }

    public function githubApiToken(): string
    {
        return trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? ''));
    }

    /**
     * @return array{owner: string, name: string, branch: string}
     */
    public function githubDefaultRepo(): array
    {
        $raw = Setting::get('cluster.launch.github.default_repo', []);
        $decoded = is_array($raw) ? $raw : [];

        $owner = trim((string) ($decoded['owner'] ?? ''));
        $name = trim((string) ($decoded['name'] ?? ''));
        $branch = trim((string) ($decoded['branch'] ?? 'main'));

        return [
            'owner' => $owner,
            'name' => $name,
            'branch' => $branch !== '' ? $branch : 'main',
        ];
    }

    /**
     * @return array{siteType: string, phpVersion: string, databaseEngine: string}
     */
    public function nodePanelDefaults(): array
    {
        $raw = Setting::get('cluster.launch.nodepanel.defaults', []);
        $decoded = is_array($raw) ? $raw : [];

        $siteType = strtolower(trim((string) ($decoded['siteType'] ?? 'laravel')));
        if (!in_array($siteType, ['php', 'laravel', 'symfony', 'static'], true)) {
            $siteType = 'laravel';
        }

        $databaseEngine = strtolower(trim((string) ($decoded['databaseEngine'] ?? 'mariadb')));
        if (!in_array($databaseEngine, ['mysql', 'mariadb'], true)) {
            $databaseEngine = 'mariadb';
        }

        return [
            'siteType' => $siteType,
            'phpVersion' => $this->normalizeNodePanelPhpVersion((string) ($decoded['phpVersion'] ?? '8.4')),
            'databaseEngine' => $databaseEngine,
        ];
    }

    public function bootstrapSshPrivateKey(): string
    {
        return trim((string) (Setting::get('cluster.launch.bootstrap_ssh.private_key', '') ?? ''));
    }

    public function bootstrapSshUsername(): string
    {
        $username = trim((string) (Setting::get('cluster.launch.bootstrap_ssh.username', 'root') ?? 'root'));
        return $username !== '' ? $username : 'root';
    }

    /**
     * @param array<int, mixed>|string $accountsInput
     * @return array<int, array{id: string, label: string, token: string, default_region: string|null, default_plan: string|null, default_os_id: string|null, ssh_key_id: string|null}>
     */
    public function parseVultrAccountsInput(array|string $accountsInput): array
    {
        $decoded = is_string($accountsInput) ? json_decode($accountsInput, true) : $accountsInput;
        if (!is_array($decoded)) {
            return [];
        }

        $accounts = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = trim((string) ($row['id'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            $token = trim((string) ($row['token'] ?? ''));

            if ($id === '' || $label === '' || $token === '') {
                continue;
            }

            $accounts[] = [
                'id' => $id,
                'label' => $label,
                'token' => $token,
                'default_region' => $this->normalizeOptionalString($row['default_region'] ?? null),
                'default_plan' => $this->normalizeOptionalString($row['default_plan'] ?? null),
                'default_os_id' => $this->normalizeOptionalString($row['default_os_id'] ?? null),
                'ssh_key_id' => $this->normalizeOptionalString($row['ssh_key_id'] ?? null),
            ];
        }

        return $accounts;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        $resolved = trim((string) ($value ?? ''));
        return $resolved === '' ? null : $resolved;
    }

    /**
     * NodePanel accepts dotted PHP versions (8.3 / 8.4 / 8.5); coerce legacy
     * RunCloud-style values like "php84" and fall back to 8.4.
     */
    public function normalizeNodePanelPhpVersion(string $value): string
    {
        $compact = preg_replace('/[^0-9]/', '', strtolower(trim($value))) ?? '';

        if (preg_match('/^(\d)(\d)$/', $compact, $matches) === 1) {
            $candidate = $matches[1] . '.' . $matches[2];
            if (in_array($candidate, ['8.3', '8.4', '8.5'], true)) {
                return $candidate;
            }
        }

        return '8.4';
    }
}
