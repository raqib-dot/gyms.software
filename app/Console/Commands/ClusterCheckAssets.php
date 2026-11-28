<?php

namespace App\Console\Commands;

use App\Models\ServerNode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Every node builds its own copy of the frontend assets, and a build that dies
 * leaves that node serving 500s on every page until somebody notices. That has
 * happened three times, and each time it was spotted by a person rather than by
 * anything automatic. Run this after a deploy.
 */
class ClusterCheckAssets extends Command
{
    protected $signature = 'cluster:check-assets
        {--timeout=20 : Seconds to wait for each node}
        {--json : Output a JSON report}';

    protected $description = 'Check every node is serving its built frontend assets';

    public function handle(): int
    {
        $nodes = ServerNode::query()->orderByDesc('is_admin_node')->orderBy('id')->get();

        if ($nodes->isEmpty()) {
            $this->error('No server nodes registered.');

            return self::FAILURE;
        }

        $timeout = max(5, (int) $this->option('timeout'));
        $report = [];

        foreach ($nodes as $node) {
            $url = rtrim((string) $node->url, '/');
            if ($url === '') {
                continue;
            }

            $report[] = $this->checkNode($node, $url, $timeout);
        }

        $broken = array_values(array_filter($report, static fn (array $r): bool => ! $r['healthy']));

        if ($this->option('json')) {
            $this->line((string) json_encode(['nodes' => $report, 'broken' => count($broken)], JSON_PRETTY_PRINT));

            return $broken === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->table(
            ['Node', 'URL', 'Manifest', 'Entry asset', 'Verdict'],
            array_map(static fn (array $r): array => [
                $r['node'],
                $r['url'],
                $r['manifest'],
                $r['asset'],
                $r['healthy'] ? 'ok' : 'BROKEN',
            ], $report)
        );

        if ($broken === []) {
            $this->info('All '.count($report).' nodes are serving their assets.');

            return self::SUCCESS;
        }

        foreach ($broken as $r) {
            $this->error($r['node'].' ('.$r['url'].'): '.$r['reason']);
        }

        $this->newLine();
        $this->warn('Rebuild on the node, or copy public/build from a healthy one. A node');
        $this->warn('without public/build/manifest.json returns 500 on every page it serves.');

        return self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    protected function checkNode(ServerNode $node, string $url, int $timeout): array
    {
        $name = (string) ($node->name ?: $node->hostname ?: ('node '.$node->id));
        $result = [
            'node' => $name.($node->is_admin_node ? ' (admin)' : ''),
            'url' => $url,
            'manifest' => '-',
            'asset' => '-',
            'healthy' => false,
            'reason' => '',
        ];

        // The manifest is the file whose absence takes the whole node down, so
        // it is the one worth asking about directly.
        try {
            $manifest = Http::timeout($timeout)->get($url.'/build/manifest.json');
        } catch (\Throwable $e) {
            $result['manifest'] = 'unreachable';
            $result['reason'] = 'could not be reached: '.$e->getMessage();

            return $result;
        }

        $result['manifest'] = (string) $manifest->status();

        if (! $manifest->successful()) {
            $result['reason'] = 'build/manifest.json returned '.$manifest->status().' — this node has no built assets';

            return $result;
        }

        // A manifest can survive while the files it names do not, so follow it
        // to one real asset.
        $entry = null;
        foreach ((array) $manifest->json() as $item) {
            if (is_array($item) && isset($item['file'])) {
                $entry = (string) $item['file'];
                break;
            }
        }

        if ($entry === null) {
            $result['reason'] = 'build/manifest.json lists no files';

            return $result;
        }

        try {
            $asset = Http::timeout($timeout)->get($url.'/build/'.$entry);
        } catch (\Throwable $e) {
            $result['asset'] = 'unreachable';
            $result['reason'] = 'asset '.$entry.' could not be fetched: '.$e->getMessage();

            return $result;
        }

        $result['asset'] = (string) $asset->status();

        if (! $asset->successful()) {
            $result['reason'] = 'manifest lists '.$entry.' but it returns '.$asset->status();

            return $result;
        }

        $result['healthy'] = true;

        return $result;
    }
}
