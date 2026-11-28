<?php

namespace App\Http\Controllers\Reach;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SmsController extends Controller
{
    public function index(Request $request): View
    {
        return view('reach.sms.index');
    }
}
