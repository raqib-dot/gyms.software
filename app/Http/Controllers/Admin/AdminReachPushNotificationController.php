<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReachEmailCampaign;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminReachPushNotificationController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        return view('admin.reach.push.index');
    }
}
