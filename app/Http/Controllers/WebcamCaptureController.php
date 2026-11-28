<?php

namespace App\Http\Controllers;

use App\Models\WebcamCapture;
use App\Support\WebcamCaptureStream;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WebcamCaptureController extends Controller
{
    public function image(Request $request, WebcamCapture $webcamCapture): Response
    {
        $user = $request->user();

        if (!$user) {
            abort(403);
        }

        $canView = $user->isSoftwareAdmin()
            || ($user->canManageGym() && (int) $user->gym_id === (int) $webcamCapture->gym_id);

        if (!$canView) {
            abort(403);
        }

        return WebcamCaptureStream::response($webcamCapture);
    }
}
