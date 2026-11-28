<?php

use App\Http\Controllers\Api\ClassApiController;
use App\Http\Controllers\Api\FeedbackApiController;
use App\Http\Controllers\Api\MemberApiController;
use App\Http\Controllers\Api\MembershipPlanApiController;
use App\Http\Controllers\Api\PassApiController;
use App\Http\Controllers\Api\TransactionApiController;
use App\Services\ReportingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Anyone signed in: a member's own account, their feedback, and booking
| classes for themselves.
*/
// Only what the signed-in person may know about themselves. This used to
// return the whole user and gym models, and the gym's settings column holds
// payment, tunnel and integration configuration: any signed-in member could
// read it. Nothing in the front end calls this route.
Route::get('/user', function (Request $request) {
    $user = $request->user();
    $gym = $user->gym;
    $membership = $user->activeMembership()->with('membershipPlan:id,name')->first();

    return response()->json([
        'id' => $user->id,
        'uuid' => $user->uuid,
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'name' => $user->name,
        'email' => $user->email,
        'role' => $user->role,
        'gym' => $gym ? [
            'id' => $gym->id,
            'name' => $gym->name,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
        ] : null,
        'active_membership' => $membership ? [
            'id' => $membership->id,
            'status' => $membership->status,
            'start_date' => optional($membership->start_date)->toDateString(),
            'end_date' => optional($membership->end_date)->toDateString(),
            'plan' => $membership->membershipPlan ? [
                'id' => $membership->membershipPlan->id,
                'name' => $membership->membershipPlan->name,
            ] : null,
        ] : null,
    ]);
});

Route::prefix('classes')->group(function (): void {
    Route::get('/', [ClassApiController::class, 'index']);
    Route::get('/schedules', [ClassApiController::class, 'schedules']);
    Route::post('/schedules/{schedule}/book', [ClassApiController::class, 'book']);
    Route::delete('/bookings/{booking}', [ClassApiController::class, 'cancelBooking']);
    Route::get('/my-bookings', [ClassApiController::class, 'myBookings']);
});

Route::post('/feedback', [FeedbackApiController::class, 'store']);

/*
| Staff only. These list and change other people's records, the till and the
| gym's figures. They sat behind "signed in" alone, so any member could pull
| every member's name, email, phone, address, date of birth and medical
| notes, and the gym's revenue. staff.portal answers a member with 403.
*/
Route::middleware('staff.portal')->group(function (): void {
    Route::prefix('members')->group(function (): void {
        Route::get('/', [MemberApiController::class, 'index']);
        Route::post('/', [MemberApiController::class, 'store']);
        Route::get('/{member}', [MemberApiController::class, 'show']);
        Route::put('/{member}', [MemberApiController::class, 'update']);
        Route::delete('/{member}', [MemberApiController::class, 'destroy']);
        Route::post('/{member}/check-in', [MemberApiController::class, 'checkIn']);
        Route::get('/{member}/check-ins', [MemberApiController::class, 'checkInHistory']);
        Route::get('/{member}/passes', [PassApiController::class, 'memberPasses']);
    });

    // The till's sales, with each customer's name and email and what they
    // paid, are for staff who see the money (finance.view), the same as the
    // Payments pages. Coaches do not have it. POST / and /{transaction}/pay
    // called service methods that never existed and answered 500 every time;
    // sales are rung up on the till at /pos.
    Route::prefix('transactions')->middleware('can:view-finance')->group(function (): void {
        Route::get('/', [TransactionApiController::class, 'index']);
        Route::get('/{transaction}', [TransactionApiController::class, 'show']);
    });

    // Products carry cost prices, so they take the same ability as the till's
    // own product screens.
    Route::prefix('products')->middleware('can:process-epos')->group(function (): void {
        Route::get('/', [TransactionApiController::class, 'products']);
        Route::get('/barcode/{barcode}', [TransactionApiController::class, 'findByBarcode']);
    });

    Route::get('/dashboard/stats', function (Request $request) {
        $stats = app(ReportingService::class)->getDashboardStats($request->user()->gym_id);

        // Coaches have no finance.view: the dashboard page and the payments
        // pages keep the gym's takings from them, so this must too. The
        // check-in and member counts stay; only the money is blanked.
        if ($request->user()->cannot('view-finance')) {
            foreach (['revenue_today', 'revenue_yesterday', 'revenue_this_month', 'revenue_change'] as $key) {
                $stats[$key] = null;
            }
        }

        return response()->json($stats);
    });

    Route::prefix('feedback')->group(function (): void {
        Route::get('/', [FeedbackApiController::class, 'index']);
        Route::get('/{feedback}', [FeedbackApiController::class, 'show']);
        Route::post('/{feedback}/respond', [FeedbackApiController::class, 'respond']);
    });

    Route::prefix('membership-plans')->group(function (): void {
        Route::get('/', [MembershipPlanApiController::class, 'index']);
        Route::post('/', [MembershipPlanApiController::class, 'store']);
        Route::get('/{plan}', [MembershipPlanApiController::class, 'show']);
        Route::put('/{plan}', [MembershipPlanApiController::class, 'update']);
        Route::delete('/{plan}', [MembershipPlanApiController::class, 'destroy']);
    });

    // expiring-soon, low-quantity, statistics, check-validity, use-entry,
    // use-class and {pass}/usage pointed at methods PassApiController never
    // had, so every one answered 500. Removed rather than left to fail.
    Route::prefix('passes')->group(function (): void {
        Route::get('/', [PassApiController::class, 'index']);
        Route::post('/', [PassApiController::class, 'store']);
        Route::get('/{pass}', [PassApiController::class, 'show']);
        Route::put('/{pass}', [PassApiController::class, 'update']);
        Route::post('/{pass}/cancel', [PassApiController::class, 'cancel']);
    });
});
