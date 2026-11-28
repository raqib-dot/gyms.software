<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Services\FeedbackService;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class FeedbackController extends Controller
{
    /**
     * Statuses a feedback item can hold while the gym still has to deal with it.
     * New feedback is saved as "new" and a staff reply moves it to
     * "in_progress". "read" and "pending" come from older rows.
     */
    private const OPEN_STATUSES = ['new', 'read', 'pending', 'in_progress'];

    public function __construct(
        protected FeedbackService $feedbackService
    ) {}

    /**
     * Display a listing of feedback.
     */
    public function index(Request $request): View
    {
        $gymId = $request->user()->gym_id;
        
        $query = Feedback::where('gym_id', $gymId)
            ->with(['user:id,first_name,last_name,email'])
            ->orderBy('created_at', 'desc');

        // Filter by status
        if ($request->filled('status')) {
            $this->applyStatusFilter($query, (string) $request->input('status'));
        }

        // Filter by category. Kiosk and app feedback is saved as
        // "facilities", but the page's filter sends "facility", which
        // matched nothing and hid every facilities complaint.
        if ($request->filled('category')) {
            $category = (string) $request->input('category');
            $query->where('category', $category === 'facility' ? 'facilities' : $category);
        }

        // Filter by rating
        if ($request->filled('rating')) {
            $query->where('rating', $request->input('rating'));
        }

        // Date range
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }

        $feedback = $query->paginate(20)->withQueryString();

        // Calculate stats
        $pending = Feedback::where('gym_id', $gymId);
        $this->applyStatusFilter($pending, 'pending');

        $stats = [
            'total' => Feedback::where('gym_id', $gymId)->count(),
            'pending' => $pending->count(),
            'avg_rating' => Feedback::where('gym_id', $gymId)->whereNotNull('rating')->avg('rating'),
            // This calendar month only. Matching on the month number alone
            // added the same month from every earlier year.
            'this_month' => Feedback::where('gym_id', $gymId)
                ->where('created_at', '>=', now()->startOfMonth())
                ->where('created_at', '<', now()->startOfMonth()->addMonth())
                ->count(),
        ];

        // Category breakdown
        $categories = Feedback::where('gym_id', $gymId)
            ->selectRaw('category, COUNT(*) as count')
            ->groupBy('category')
            ->pluck('count', 'category')
            ->toArray();

        return view('feedback.index', compact('feedback', 'stats', 'categories'));
    }

    /**
     * Apply the page's status filter.
     *
     * The page offers Pending and Responded, but nothing ever saves either
     * word as a status, so both filters and the Pending Review card always
     * came back empty. Pending means open with no reply yet; Responded means
     * open and answered.
     */
    private function applyStatusFilter(Builder $query, string $status): void
    {
        if ($status === 'pending') {
            $query->whereIn('status', self::OPEN_STATUSES)->whereNull('responded_at');

            return;
        }

        if ($status === 'responded') {
            $query->where(function ($query): void {
                $query->where('status', 'responded')
                    ->orWhere(function ($query): void {
                        $query->whereIn('status', self::OPEN_STATUSES)->whereNotNull('responded_at');
                    });
            });

            return;
        }

        if ($status === 'resolved') {
            // Feedback::close() saves "closed"; it is finished too.
            $query->whereIn('status', ['resolved', 'closed']);

            return;
        }

        $query->where('status', $status);
    }

    /**
     * Display feedback details.
     */
    public function show(Request $request, Feedback $feedback): View
    {
        // Verify belongs to user's gym
        if ($feedback->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $feedback->load(['user:id,first_name,last_name,email', 'responder:id,first_name,last_name']);

        return view('feedback.show', compact('feedback'));
    }

    /**
     * Respond to feedback.
     */
    public function respond(Request $request, Feedback $feedback): RedirectResponse
    {
        if ($feedback->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'response' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->feedbackService->respond(
                feedback: $feedback,
                responderId: $request->user()->id,
                response: $validated['response']
            );

            return back()->with('success', 'Response submitted successfully.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Mark feedback as resolved.
     */
    public function resolve(Request $request, Feedback $feedback): RedirectResponse
    {
        if ($feedback->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $feedback->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'resolved_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Feedback marked as resolved.');
    }

    /**
     * Mark feedback as archived.
     */
    public function archive(Request $request, Feedback $feedback): RedirectResponse
    {
        if ($feedback->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $feedback->update(['status' => 'archived']);

        return back()->with('success', 'Feedback archived.');
    }

    /**
     * Delete feedback.
     */
    public function destroy(Request $request, Feedback $feedback): RedirectResponse
    {
        if ($feedback->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $this->authorize('delete', $feedback);

        $feedback->delete();

        return redirect()
            ->route('feedback.index')
            ->with('success', 'Feedback deleted.');
    }

    /**
     * Export feedback as CSV.
     */
    public function export(Request $request)
    {
        $gymId = $request->user()->gym_id;
        
        $feedback = Feedback::where('gym_id', $gymId)
            ->with(['user:id,first_name,last_name,email'])
            ->orderBy('created_at', 'desc')
            ->get();

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="feedback-export-' . now()->format('Y-m-d') . '.csv"',
        ];

        $callback = function () use ($feedback) {
            $file = fopen('php://output', 'w');
            
            // Header row
            fputcsv($file, ['Date', 'Category', 'Rating', 'Member', 'Comment', 'Status', 'Response']);
            
            foreach ($feedback as $item) {
                // Comments are written by members, so neutralise formulas.
                fputcsv($file, CsvCell::row([
                    $item->created_at->format('Y-m-d H:i'),
                    $item->category,
                    $item->rating,
                    $item->user ? $item->user->full_name : ($item->anonymous ? 'Anonymous' : 'Guest'),
                    $item->comment,
                    $item->status,
                    $item->response,
                ]));
            }
            
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}