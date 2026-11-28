<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\SmsAddonService;
use App\Services\TwilioService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TwilioWebhookController extends Controller
{
    public function __construct(
        protected TwilioService $twilioService,
        protected SmsAddonService $smsAddonService,
    ) {
    }

    public function inbound(Request $request): Response
    {
        if (!$this->twilioService->validateWebhookSignature($request)) {
            abort(403);
        }

        $to = trim((string) $request->input('To', ''));
        $from = trim((string) $request->input('From', ''));
        $body = trim((string) $request->input('Body', ''));
        $sid = trim((string) $request->input('MessageSid', ''));

        // A row also holds a number while its purchase is pending or after
        // Twilio refused it, and that number can belong to another gym here.
        $addon = GymSmsAddon::query()
            ->where('twilio_phone_number', $to)
            ->where('provisioning_status', 'complete')
            ->first();

        if (!$addon instanceof GymSmsAddon) {
            return response($this->emptyTwiml(), 200)->header('Content-Type', 'text/xml');
        }

        // Stored numbers keep the spaces and local format they were typed in.
        $member = $this->smsAddonService->findInboundMember($addon, $from);

        if ($member instanceof User) {
            $this->smsAddonService->handleInbound($addon, $member, $from, $body, $sid);
        }

        // Staff alerts go to staff numbers, so STOP and START from one of
        // them count too. A number can belong to a member and to staff.
        $staff = $this->smsAddonService->findInboundStaff($addon, $from);
        if ($staff->isNotEmpty()) {
            $this->smsAddonService->handleStaffReply($staff, $body);
        }

        return response($this->emptyTwiml(), 200)->header('Content-Type', 'text/xml');
    }

    public function status(Request $request): Response
    {
        if (!$this->twilioService->validateWebhookSignature($request)) {
            abort(403);
        }

        $sid = trim((string) $request->input('MessageSid', ''));
        $status = trim((string) $request->input('MessageStatus', ''));

        if ($sid !== '' && $status !== '') {
            $this->smsAddonService->handleStatusCallback($sid, $status);
        }

        return response('', 204);
    }

    private function emptyTwiml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';
    }
}
