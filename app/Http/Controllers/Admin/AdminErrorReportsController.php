<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ServerNode;
use App\Services\ServerConnector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Error Reports (/admin/reports/errors).
 *
 * Three-column log browser served as a React shell: cluster nodes (with
 * parsed error counts), the selected node's log files, and a raw file
 * viewer. File lists and contents come from the real log directories —
 * local reads on the admin node, signed cluster API reads for client nodes.
 */
class AdminErrorReportsController extends Controller
{
    use ReadsScalarQueryInput;

    /** Most recent .log files parsed per node for the sidebar error counts. */
    private const MAX_COUNT_FILES_PER_NODE = 8;

    /** Cache TTLs: the node being viewed refreshes fast, the rest lazily. */
    private const SELECTED_NODE_TTL = 10;
    private const OTHER_NODE_TTL = 120;

    /** Raw viewer read caps (local reads; remote nodes cap on their side). */
    private const MAX_CONTENT_BYTES = 1024 * 1024;
    private const MAX_CONTENT_LINES = 4000;

    private const ERROR_LEVELS = ['error', 'critical', 'alert', 'emergency'];

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.errors', [
            'errorReportsPayload' => $this->buildPayload($request),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildPayload($request));
    }

    /** Raw tail content of one log file, as lines for the viewer. */
    public function file(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        [$node, $file, $error] = $this->resolveNodeAndFile($request);
        if ($error !== null) {
            return response()->json(['success' => false, 'message' => $error], 400);
        }
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Node not found.'], 404);
        }

        try {
            $result = $this->readLogFile($node, $file);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Could not read the log: ' . $e->getMessage()], 502);
        }

        return response()->json([
            'success' => true,
            'file' => $file,
            'content' => $result['content'],
            'truncated' => $result['truncated'],
        ]);
    }

    /** Download the selected log file (full file locally, fetched tail for remote nodes). */
    public function export(Request $request): BaseResponse
    {
        $this->authorizeAdmin($request);

        [$node, $file, $error] = $this->resolveNodeAndFile($request);
        abort_if($error !== null, 400, $error ?? '');
        abort_if(! $node, 404, 'Node not found.');

        if ($this->isLocalNode($node)) {
            $path = storage_path('logs' . DIRECTORY_SEPARATOR . $file);
            abort_unless(is_file($path), 404, 'File not found.');

            return Response::download($path, $file, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        try {
            $result = $this->readLogFile($node, $file);
        } catch (\Throwable $e) {
            abort(502, 'Could not read the log: ' . $e->getMessage());
        }

        return Response::streamDownload(function () use ($result): void {
            echo $result['content'];
        }, $node->name . '-' . $file, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    // ------------------------------------------------------------------
    // Payload assembly
    // ------------------------------------------------------------------

    private function buildPayload(Request $request): array
    {
        $nodes = ServerNode::orderByDesc('is_admin_node')->orderBy('name')->get();

        $requested = $this->scalarInput($request, 'node', '');
        $selectedNode = $requested !== '' ? $nodes->firstWhere('uuid', $requested) : null;
        $selectedNode ??= $nodes->firstWhere('is_admin_node', true) ?? $nodes->first();

        $files = [];
        $filesError = null;
        if ($selectedNode) {
            try {
                $files = $this->listLogFiles($selectedNode);
            } catch (\Throwable $e) {
                $filesError = 'Could not fetch the log list: ' . $e->getMessage();
            }
        }

        return [
            'nodes' => $this->nodesPayload($nodes, $selectedNode),
            'selectedNode' => $selectedNode?->uuid,
            'files' => $files,
            'filesError' => $filesError,
            'generatedAt' => now()->toIso8601String(),
            'urls' => [
                'data' => route('admin.reports.errors.data'),
                'file' => route('admin.reports.errors.file'),
                'export' => route('admin.reports.errors.export'),
            ],
        ];
    }

    private function nodesPayload($nodes, ?ServerNode $selectedNode): array
    {
        return $nodes->map(function (ServerNode $node) use ($selectedNode): array {
            $isSelected = $selectedNode && $node->uuid === $selectedNode->uuid;

            return [
                'uuid' => $node->uuid,
                'name' => $node->name,
                'isAdminNode' => (bool) $node->is_admin_node,
                'isThisNode' => $this->isLocalNode($node),
                'online' => (bool) $node->is_online,
                'health' => (string) ($node->health_status ?? 'unknown'),
                'errorCount' => $this->nodeErrorCount($node, $isSelected ? self::SELECTED_NODE_TTL : self::OTHER_NODE_TTL),
            ];
        })->values()->all();
    }

    /**
     * Count error-level entries across the node's recent log files (cached).
     * Returns null when the node is unreachable and nothing is cached.
     */
    private function nodeErrorCount(ServerNode $node, int $ttl): ?int
    {
        $cacheKey = 'admin-error-reports:count:' . $node->uuid;

        if (! $node->is_admin_node && ! $node->is_online) {
            return Cache::get($cacheKey);
        }

        return Cache::remember($cacheKey, $ttl, function () use ($node): ?int {
            try {
                $files = $this->listLogFiles($node);
            } catch (\Throwable) {
                return null;
            }

            $pattern = '/^\[\d{4}-\d{2}-\d{2}[T ][\d:.+]+\]\s+[\w-]+\.(' . implode('|', array_map('strtoupper', self::ERROR_LEVELS)) . '):/mi';

            $count = 0;
            foreach (array_slice($files, 0, self::MAX_COUNT_FILES_PER_NODE) as $fileInfo) {
                try {
                    $content = $this->readLogFile($node, $fileInfo['name'])['content'];
                } catch (\Throwable) {
                    continue;
                }
                $count += (int) preg_match_all($pattern, $content);
            }

            return $count;
        });
    }

    // ------------------------------------------------------------------
    // Log file access
    // ------------------------------------------------------------------

    /** @return array{0: ?ServerNode, 1: string, 2: ?string} [node, file, error] */
    private function resolveNodeAndFile(Request $request): array
    {
        $nodeUuid = $this->scalarInput($request, 'node', '');
        $file = $this->scalarInput($request, 'file', '');

        if ($nodeUuid === '' || $file === '') {
            return [null, $file, 'Missing parameters.'];
        }
        if (str_contains($file, '/') || str_contains($file, '\\') || str_contains($file, '..') || ! str_ends_with($file, '.log')) {
            return [null, $file, 'Invalid filename.'];
        }

        return [ServerNode::where('uuid', $nodeUuid)->first(), $file, null];
    }

    /**
     * @return array<int, array{name: string, size: ?int, mtime: ?string}> — newest first.
     */
    private function listLogFiles(ServerNode $node): array
    {
        if ($this->isLocalNode($node)) {
            $logDir = storage_path('logs');
            $files = [];
            if (is_dir($logDir)) {
                foreach (scandir($logDir) ?: [] as $item) {
                    $path = $logDir . DIRECTORY_SEPARATOR . $item;
                    if (str_ends_with($item, '.log') && is_file($path)) {
                        $files[] = [
                            'name' => $item,
                            'size' => (int) @filesize($path),
                            'mtime' => date('c', (int) @filemtime($path)),
                        ];
                    }
                }
                usort($files, fn (array $a, array $b) => strcmp($b['mtime'], $a['mtime']));
            }

            return $files;
        }

        $response = app(ServerConnector::class)->getFromNode($node, '/api/internal/logs');
        if (! $response->successful()) {
            throw new \RuntimeException((string) ($response->json('message') ?? 'HTTP ' . $response->status()));
        }

        // Newer nodes return files_meta; older ones only bare names.
        $meta = $response->json('files_meta');
        if (is_array($meta) && $meta !== []) {
            $files = array_values(array_filter(array_map(function ($entry): ?array {
                $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
                if ($name === '' || ! str_ends_with($name, '.log')) {
                    return null;
                }

                return [
                    'name' => $name,
                    'size' => isset($entry['size']) ? (int) $entry['size'] : null,
                    'mtime' => isset($entry['mtime']) ? (string) $entry['mtime'] : null,
                ];
            }, $meta)));
            usort($files, fn (array $a, array $b) => strcmp((string) $b['mtime'], (string) $a['mtime']));

            return $files;
        }

        $names = array_values(array_filter(
            (array) ($response->json('files') ?? []),
            fn ($file) => is_string($file) && str_ends_with($file, '.log')
        ));

        // Bare names only — rank by the date embedded in the filename.
        usort($names, function (string $a, string $b): int {
            $dateOf = fn (string $file): string => preg_match('/(\d{4}-\d{2}-\d{2})/', $file, $m) ? $m[1] : '9999-99-99';

            return [$dateOf($b), $a] <=> [$dateOf($a), $b];
        });

        return array_map(fn (string $name) => ['name' => $name, 'size' => null, 'mtime' => null], $names);
    }

    /** @return array{content: string, truncated: bool} */
    private function readLogFile(ServerNode $node, string $file): array
    {
        if ($this->isLocalNode($node)) {
            $path = storage_path('logs' . DIRECTORY_SEPARATOR . $file);
            $content = is_file($path) ? @file_get_contents($path) : false;
            if ($content === false) {
                throw new \RuntimeException('File not found.');
            }

            $truncated = false;
            if (strlen($content) > self::MAX_CONTENT_BYTES) {
                $content = substr($content, -self::MAX_CONTENT_BYTES);
                $truncated = true;
            }
            $lines = explode("\n", $content);
            if (count($lines) > self::MAX_CONTENT_LINES) {
                $lines = array_slice($lines, -self::MAX_CONTENT_LINES);
                $truncated = true;
                $content = implode("\n", $lines);
            }

            return ['content' => $content, 'truncated' => $truncated];
        }

        $response = app(ServerConnector::class)->getFromNode($node, '/api/internal/logs/read', ['file' => $file]);
        if (! $response->successful()) {
            throw new \RuntimeException((string) ($response->json('message') ?? 'HTTP ' . $response->status()));
        }

        $content = (string) ($response->json('content') ?? '');
        $truncated = str_starts_with($content, '[... truncated');

        return ['content' => $content, 'truncated' => $truncated];
    }

    private function isLocalNode(ServerNode $node): bool
    {
        return $node->is_admin_node && config('cluster.node_role') === 'admin';
    }
}
