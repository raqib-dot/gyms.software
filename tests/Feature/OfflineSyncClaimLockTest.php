<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\Product;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A retried push that arrives while the first attempt is still running.
 *
 * The hub gives up on a push after 30 seconds and sends the batch again, so
 * the retry can reach the server while the first request is still inside its
 * transaction. The retry must wait for that attempt and then answer
 * 'duplicate'. That only happens if the claim row is read under a lock: a
 * plain read sees the first attempt's uncommitted claim as 'pending' and does
 * the work a second time.
 *
 * That needs two connections really open at once, which one PHP process
 * cannot do, so a second PHP process plays the first attempt. Its writes have
 * to be visible to it, so this class commits its rows instead of wrapping the
 * test in a transaction, and deletes every row it added afterwards.
 */
class OfflineSyncClaimLockTest extends TestCase
{
    use RefreshDatabase;

    /** Commit for real: the other process has to see these rows. */
    protected array $connectionsToTransact = [];

    /** @var array<string, int> table => highest id before the test */
    private array $highestIds = [];

    private ?string $childScript = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('proc_open')) {
            $this->markTestSkipped('Needs MySQL and a second PHP process.');
        }

        foreach ($this->tablesWithNumericIds() as $table) {
            $this->highestIds[$table] = (int) DB::table($table)->max('id');
        }
    }

    protected function tearDown(): void
    {
        if ($this->highestIds !== []) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');

            try {
                foreach ($this->highestIds as $table => $highest) {
                    DB::table($table)->where('id', '>', $highest)->delete();
                }
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        if ($this->childScript !== null && is_file($this->childScript)) {
            @unlink($this->childScript);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_retry_waits_for_the_first_attempt_and_then_answers_duplicate(): void
    {
        $gym = Gym::factory()->create();
        $hub = OfflineHub::query()->create([
            'gym_id' => $gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => Hash::make('a-token'),
            'label' => 'Front desk PC',
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);
        $product = Product::factory()->create([
            'gym_id' => $gym->id,
            'stock_quantity' => 10,
        ]);

        $eventId = (string) Str::uuid();
        $claim = OfflineHubEvent::query()->create([
            'gym_id' => $gym->id,
            'offline_hub_id' => $hub->id,
            'event_id' => $eventId,
            'sequence_no' => 1,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'status' => OfflineHubEvent::STATUS_PENDING,
        ]);

        // The first attempt runs in another process. It has claimed the
        // event, but only takes the claim's lock once the retry has had its
        // first look and seen 'pending'. That is the gap the lock exists for:
        // the retry's claim insert fails at once, it reads 'pending', and
        // only then does the first attempt lock the claim, take one off the
        // shelf and carry on without committing.
        $process = null;
        $pipes = [];
        $started = '';
        DB::listen(function (QueryExecuted $query) use (&$process, &$pipes, &$started, $claim, $product): void {
            if ($process !== null
                || ! str_contains($query->sql, 'offline_hub_events')
                || str_contains(strtolower($query->sql), 'for update')
                || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                return;
            }

            [$process, $pipes] = $this->startFirstAttempt((int) $claim->id, (int) $product->id, 1500);
            $started = trim((string) fgets($pipes[1]));
        });

        try {
            $acks = app(OfflineSyncService::class)->push($hub, [[
                'event_id' => $eventId,
                'event_type' => OfflineHubEvent::TYPE_SALE,
                'sequence_no' => 1,
                'ops' => [[
                    'op' => OfflineSyncService::OP_ADJUST,
                    'table' => 'products',
                    'uuid' => $product->uuid,
                    'column' => 'stock_quantity',
                    'by' => -1,
                ]],
            ]]);

        } finally {
            $childOutput = isset($pipes[1]) ? (string) stream_get_contents($pipes[1]) : '';
            $childErrors = isset($pipes[2]) ? (string) stream_get_contents($pipes[2]) : '';

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $exit = $process !== null ? proc_close($process) : null;
        }

        $this->assertNotNull($exit, 'The retry never read the claim, so the first attempt was never started.');
        $this->assertSame('locked', $started, 'The first attempt did not take the lock: '.$childErrors);
        $this->assertSame(0, $exit, 'The first attempt failed: '.$childErrors);
        $this->assertStringContainsString('committed', $childOutput);

        $this->assertSame(9, (int) DB::table('products')->where('id', $product->id)->value('stock_quantity'), 'The sale came off the shelf twice.');
        $this->assertSame(OfflineHubEvent::STATUS_DUPLICATE, $acks[$eventId]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, DB::table('offline_hub_events')->where('id', $claim->id)->value('status'));
    }

    /**
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startFirstAttempt(int $claimId, int $productId, int $holdMs): array
    {
        $config = DB::connection()->getConfig();

        $this->childScript = tempnam(sys_get_temp_dir(), 'offline-claim-lock-').'.php';
        file_put_contents($this->childScript, <<<'PHP'
<?php
$args = json_decode($argv[1], true);
$pdo = new PDO($args['dsn'], $args['username'], $args['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM offline_hub_events WHERE id = ? FOR UPDATE')->execute([$args['claim']]);
$pdo->prepare('UPDATE products SET stock_quantity = stock_quantity - 1 WHERE id = ?')->execute([$args['product']]);
fwrite(STDOUT, "locked\n");
fflush(STDOUT);
usleep($args['hold_ms'] * 1000);
$pdo->prepare("UPDATE offline_hub_events SET status = 'applied' WHERE id = ?")->execute([$args['claim']]);
$pdo->commit();
fwrite(STDOUT, "committed\n");
PHP);

        $args = json_encode([
            'dsn' => sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $config['host'] ?? '127.0.0.1',
                $config['port'] ?? '3306',
                $config['database'],
            ),
            'username' => $config['username'] ?? 'root',
            'password' => $config['password'] ?? '',
            'claim' => $claimId,
            'product' => $productId,
            'hold_ms' => $holdMs,
        ]);

        $process = proc_open(
            [PHP_BINARY, $this->childScript, $args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $this->assertIsResource($process, 'Could not start the second PHP process.');

        return [$process, $pipes];
    }

    /** @return array<int, string> */
    private function tablesWithNumericIds(): array
    {
        return DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('COLUMN_NAME', 'id')
            ->whereIn('DATA_TYPE', ['bigint', 'int', 'mediumint', 'smallint', 'tinyint'])
            ->pluck('TABLE_NAME')
            ->map(fn ($name) => (string) $name)
            ->all();
    }
}
