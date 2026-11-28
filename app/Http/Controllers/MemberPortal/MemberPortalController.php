<?php

namespace App\Http\Controllers\MemberPortal;

use App\Http\Controllers\Controller;
use App\Services\MemberBookingsPayload;
use App\Services\MemberCardPayload;
use App\Services\MemberDashboardPayload;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberPortalController extends Controller
{
    public function dashboard(Request $request, MemberDashboardPayload $payload): View
    {
        return view('member-portal.dashboard', [
            'dashboardPayload' => $payload->build($request->user()),
        ]);
    }

    public function card(Request $request, MemberCardPayload $payload): View
    {
        return view('member-portal.card', [
            'cardPayload' => $payload->build($request->user()),
        ]);
    }

    public function bookings(Request $request, MemberBookingsPayload $payload): View
    {
        abort_unless((bool) ($request->user()?->gym?->hasFeature('classes') ?? false), 404);

        return view('member-portal.bookings', [
            'bookingsPayload' => $payload->build($request->user()),
        ]);
    }
}
