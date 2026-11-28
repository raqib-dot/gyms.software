<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payment;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

echo 'laravel=' . app()->version() . PHP_EOL;

echo 'payments_total=' . Payment::count() . PHP_EOL;
echo 'transactions_total=' . Transaction::count() . PHP_EOL;

$statusCounts = Payment::select('status', DB::raw('count(*) as c'))
    ->groupBy('status')
    ->orderByDesc('c')
    ->pluck('c', 'status')
    ->toArray();

echo 'payment_status_counts=' . json_encode($statusCounts, JSON_UNESCAPED_SLASHES) . PHP_EOL;

$nullProcessed = Payment::where('status', 'succeeded')->whereNull('processed_at')->count();
$nonNullProcessed = Payment::where('status', 'succeeded')->whereNotNull('processed_at')->count();
echo 'succeeded_processed_at_null=' . $nullProcessed . ' succeeded_processed_at_nonnull=' . $nonNullProcessed . PHP_EOL;

$recentPayments = Payment::orderByDesc('created_at')
    ->limit(5)
    ->get(['id', 'gym_id', 'membership_id', 'transaction_id', 'amount', 'status', 'created_at', 'processed_at'])
    ->toArray();

echo 'recent_payments=' . json_encode($recentPayments, JSON_UNESCAPED_SLASHES) . PHP_EOL;
