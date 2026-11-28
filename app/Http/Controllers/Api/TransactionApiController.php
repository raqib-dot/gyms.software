<?php

namespace App\Http\Controllers\Api;

use App\Models\Transaction;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only views of the till for staff tools.
 *
 * This also had store() and processPayment(). They called
 * TransactionService::create() and PaymentService::processTransactionPayment(),
 * neither of which exists, so every sale or payment sent to them answered
 * 500. Sales are rung up on the till at /pos. They were removed rather than
 * wired up: a card payment here would charge a member's saved card with
 * nothing to stop a retried request charging them twice.
 */
class TransactionApiController extends BaseApiController
{
    /**
     * List all transactions for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Transaction::where('gym_id', $user->gym_id)
            ->with(['user:id,first_name,last_name', 'items.product', 'payment'])
            ->orderBy('created_at', 'desc');

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by payment status
        if ($request->has('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        // Date range
        if ($request->has('from_date')) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }
        if ($request->has('to_date')) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }

        // Filter by user
        if ($request->has('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        // At most 100 rows a page, so one request cannot pull the whole ledger.
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $transactions = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $transactions,
        ]);
    }

    /**
     * Get transaction details.
     */
    public function show(Request $request, Transaction $transaction): JsonResponse
    {
        $user = $request->user();

        // Ensure transaction belongs to user's gym
        if ($transaction->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found.',
            ], 404);
        }

        $transaction->load([
            'user:id,first_name,last_name,email',
            'staff:id,first_name,last_name',
            'items.product',
            'payment',
        ]);

        return response()->json([
            'success' => true,
            'data' => $transaction,
        ]);
    }

    /**
     * List all products for EPOS.
     */
    public function products(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Product::where('gym_id', $user->gym_id)
            ->where('is_active', true)
            ->with('category')
            ->orderBy('name');

        // Filter by category
        if ($request->has('category_id')) {
            $query->where('product_category_id', $request->input('category_id'));
        }

        // Search
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        $products = $query->get();

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    /**
     * Find product by barcode.
     */
    public function findByBarcode(Request $request, string $barcode): JsonResponse
    {
        $user = $request->user();

        $product = Product::where('gym_id', $user->gym_id)
            ->where('barcode', $barcode)
            ->where('is_active', true)
            ->with('category')
            ->first();

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $product,
        ]);
    }
}
