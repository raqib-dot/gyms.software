<?php

namespace App\Http\Controllers\MemberPortal;

use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Services\MemberVisitsPayload;
use App\Support\WebcamCaptureStream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class MemberVisitsController extends Controller
{
    public function show(Request $request, MemberVisitsPayload $payload): View
    {
        return view('member-portal.visits', [
            'visitsPayload' => $payload->build($request->user()),
        ]);
    }

    public function data(Request $request, MemberVisitsPayload $payload): JsonResponse
    {
        return response()->json(
            $payload->visitsPage($request->user(), (int) $request->query('page', 1))
        );
    }

    public function photo(Request $request, CheckIn $checkIn): Response
    {
        $member = $request->user();

        abort_unless(
            (int) $checkIn->user_id === (int) $member->id
                && (int) $checkIn->gym_id === (int) $member->gym_id,
            404
        );

        $capture = $checkIn->webcamCapture;

        abort_if($capture === null || (int) $capture->gym_id !== (int) $member->gym_id, 404);

        return WebcamCaptureStream::response($capture);
    }
}
