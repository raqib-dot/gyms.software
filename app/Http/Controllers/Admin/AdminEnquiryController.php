<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\EnquiryReplyMail;
use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use App\Notifications\EnquiryReceivedNotification;
use App\Services\EnquiriesPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The software-admin Enquiries queue.
 *
 * Same shape as the admin support centre: a Blade host with a React island, a
 * /data endpoint returning the identical payload as JSON, and small JSON
 * endpoints for the actions the page performs.
 */
class AdminEnquiryController extends Controller
{
    public function index(Request $request, EnquiriesPayload $payload): View
    {
        $this->authorize('viewAdminQueue', Enquiry::class);

        return view('admin.enquiries.index', [
            'enquiriesPayload' => $payload->build($request->query()),
        ]);
    }

    public function data(Request $request, EnquiriesPayload $payload): JsonResponse
    {
        $this->authorize('viewAdminQueue', Enquiry::class);

        return response()->json($payload->build($request->query()));
    }

    /**
     * Opening an enquiry counts as picking it up, so a brand new one stops
     * being new. That is what clears the sidebar badge.
     */
    public function show(Request $request, Enquiry $enquiry, EnquiriesPayload $payload): JsonResponse
    {
        $this->authorize('view', $enquiry);

        if ($enquiry->status === Enquiry::STATUS_NEW) {
            $enquiry->forceFill(['status' => Enquiry::STATUS_OPEN])->save();
        }

        $this->markRelatedNotificationsRead($request, $enquiry);

        return response()->json($payload->detail($enquiry->refresh()));
    }

    public function reply(Request $request, Enquiry $enquiry, EnquiriesPayload $payload): JsonResponse
    {
        $this->authorize('reply', $enquiry);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:5000'],
            'internal' => ['nullable', 'boolean'],
        ]);

        $isInternalNote = (bool) ($validated['internal'] ?? false);

        $message = $enquiry->messages()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['message'],
            'is_staff_reply' => ! $isInternalNote,
            'is_internal_note' => $isInternalNote,
        ]);

        if ($isInternalNote) {
            return response()->json([
                'message' => 'Note saved. Only admins can see it.',
                'emailed' => false,
                'payload' => $payload->detail($enquiry->refresh()),
            ]);
        }

        $enquiry->forceFill([
            'status' => Enquiry::STATUS_ANSWERED,
            'last_reply_at' => now(),
            'first_replied_at' => $enquiry->first_replied_at ?? now(),
            // Answered, so it drops out of the sidebar badge until they write
            // back — an inbound reply sets this again.
            'awaiting_reply_at' => null,
            'closed_at' => null,
            'closed_by' => null,
        ])->save();

        $delivered = $this->emailReplyToSender($enquiry, $message);

        return response()->json([
            'message' => $delivered
                ? 'Reply sent to ' . $enquiry->email . '.'
                : 'Reply saved, but the email could not be sent. Check the mail settings.',
            'emailed' => $delivered,
            'payload' => $payload->detail($enquiry->refresh()),
        ], $delivered ? 200 : 202);
    }

    public function update(Request $request, Enquiry $enquiry, EnquiriesPayload $payload): JsonResponse
    {
        $this->authorize('update', $enquiry);

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(Enquiry::STATUSES)],
            'priority' => ['nullable', 'string', Rule::in(Enquiry::PRIORITIES)],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $changes = [];

        if (! empty($validated['status'])) {
            $changes['status'] = $validated['status'];
            $changes['closed_at'] = $validated['status'] === Enquiry::STATUS_CLOSED ? now() : null;
            $changes['closed_by'] = $validated['status'] === Enquiry::STATUS_CLOSED ? $request->user()->id : null;
        }

        if (! empty($validated['priority'])) {
            $changes['priority'] = $validated['priority'];
        }

        if ($request->has('assigned_user_id')) {
            $changes['assigned_user_id'] = $validated['assigned_user_id'] ?? null;
        }

        if ($changes === []) {
            return response()->json([
                'message' => 'Nothing to change.',
                'payload' => $payload->detail($enquiry),
            ]);
        }

        $enquiry->forceFill($changes)->save();

        return response()->json([
            'message' => 'Enquiry updated.',
            'payload' => $payload->detail($enquiry->refresh()),
        ]);
    }

    public function bulk(Request $request): JsonResponse
    {
        $this->authorize('viewAdminQueue', Enquiry::class);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
            'status' => ['nullable', 'string', Rule::in(Enquiry::STATUSES)],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $changes = [];

        if (! empty($validated['status'])) {
            $changes['status'] = $validated['status'];
            $changes['closed_at'] = $validated['status'] === Enquiry::STATUS_CLOSED ? now() : null;
            $changes['closed_by'] = $validated['status'] === Enquiry::STATUS_CLOSED ? $request->user()->id : null;
        }

        if ($request->has('assigned_user_id')) {
            $changes['assigned_user_id'] = $validated['assigned_user_id'] ?? null;
        }

        if ($changes === []) {
            return response()->json(['updated' => 0, 'message' => 'Nothing to change.']);
        }

        $changes['updated_at'] = now();

        $updated = Enquiry::query()
            ->whereIn('id', $validated['ids'])
            ->update($changes);

        return response()->json([
            'updated' => $updated,
            'message' => $updated === 1 ? '1 enquiry updated.' : $updated . ' enquiries updated.',
        ]);
    }

    public function export(Request $request, EnquiriesPayload $payload): StreamedResponse
    {
        $this->authorize('viewAdminQueue', Enquiry::class);

        $rows = $payload->exportRows($request->query());
        $filename = 'enquiries-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'wb');

            // Excel reads a UTF-8 CSV as Latin-1 without this marker.
            fwrite($handle, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The sender has no account, so a reply only reaches them by email. A
     * broken transport must not throw away the reply we just recorded.
     */
    private function emailReplyToSender(Enquiry $enquiry, EnquiryMessage $message): bool
    {
        try {
            Mail::to($enquiry->email)->send(new EnquiryReplyMail($enquiry, $message));

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Enquiry reply email failed to send.', [
                'enquiry_id' => $enquiry->id,
                'message_id' => $message->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function markRelatedNotificationsRead(Request $request, Enquiry $enquiry): void
    {
        $admin = $request->user();

        if ($admin === null) {
            return;
        }

        $admin->unreadNotifications()
            ->where('type', EnquiryReceivedNotification::class)
            ->where('data->enquiry_id', $enquiry->id)
            ->update(['read_at' => now()]);
    }
}
