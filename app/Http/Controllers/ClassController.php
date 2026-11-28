<?php

namespace App\Http\Controllers;

use App\Models\GymClass;
use App\Models\ClassSchedule;
use App\Models\ClassBooking;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use App\Services\ClassBookingService;
use App\Services\ClassEditPayload;
use App\Services\ClassScheduleShowPayload;
use App\Services\ClassesIndexPayload;
use App\Services\ClassSchedulePayload;
use App\Services\ClassShowPayload;
use App\Services\TenantContext;
use App\Services\TrainerDirectoryPayload;
use App\Exceptions\BookingException;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class ClassController extends Controller
{
    /**
     * Staff booking a drop-in say whether they took the money, and how.
     * Left out, the member is booked with the drop-in unpaid.
     */
    private const DROP_IN_PAYMENT_RULES = [
        'drop_in_paid' => ['sometimes', 'boolean'],
        'drop_in_payment_method' => ['nullable', 'in:cash,card'],
    ];

    /**
     * A session left over from a deleted class type has no booking rules
     * or prices to book against.
     */
    private const DELETED_CLASS_TYPE_MESSAGE = 'This class type has been deleted, so nobody new can be booked in.';

    public function __construct(
        protected ClassBookingService $bookingService
    ) {}

    /**
     * Display the class schedule calendar.
     */
    public function schedule(Request $request, ClassSchedulePayload $payload): View
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $schedulePayload = $payload->build($viewer, $request->query());

        return view('classes.schedule', compact('schedulePayload'));
    }

    /**
     * JSON slice behind the arrows, the filters and the week/day/month switch.
     */
    public function scheduleData(Request $request, ClassSchedulePayload $payload): JsonResponse
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->board($viewer, $request->query()));
    }

    /**
     * Display the weekly timetable and the class types behind it.
     */
    public function index(Request $request, ClassesIndexPayload $payload): View
    {
        $this->authorize('viewAny', GymClass::class);

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $classesPayload = $payload->build($viewer, $request->query());

        return view('classes.index', compact('classesPayload'));
    }

    /**
     * JSON slice behind the week arrows, the filters and the view toggle.
     */
    public function data(Request $request, ClassesIndexPayload $payload): JsonResponse
    {
        $this->authorize('viewAny', GymClass::class);

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->board($viewer, $request->query()));
    }

    /**
     * Display the list of trainers for this gym.
     */
    public function trainers(Request $request, TrainerDirectoryPayload $payload): View
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $trainersPayload = $payload->build($viewer, $request->query());

        return view('classes.trainers', compact('trainersPayload'));
    }

    /**
     * JSON slice behind the trainer search, filters and sort dropdown.
     */
    public function trainersData(Request $request, TrainerDirectoryPayload $payload): JsonResponse
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->board($viewer, $request->query()));
    }

    /**
     * Show the form to create a new class type.
     */
    public function create(Request $request): View
    {
        $this->authorize('create', GymClass::class);

        $gymId = (int) $request->user()->gym_id;

        $trainers = User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (User $trainer) => [
                'id' => $trainer->id,
                'name' => trim($trainer->first_name.' '.$trainer->last_name),
            ])
            ->values();

        // Tags already used on this gym's class types, offered as suggestions.
        $existingTags = GymClass::where('gym_id', $gymId)
            ->whereNotNull('tags')
            ->pluck('tags')
            ->flatten()
            ->filter(fn ($tag) => is_string($tag) && $tag !== '')
            ->unique()
            ->sort()
            ->values();

        $classCreatePayload = [
            'urls' => [
                'store' => route('classes.store'),
                'index' => route('classes.index'),
            ],
            'trainers' => $trainers,
            'categories' => collect(['cardio', 'strength', 'yoga', 'pilates', 'hiit', 'spinning', 'other'])
                ->map(fn (string $category) => [
                    'value' => $category,
                    'label' => $category === 'hiit' ? 'HIIT' : ucfirst($category),
                ])
                ->values(),
            'difficulties' => [
                ['value' => 'all', 'label' => 'All levels'],
                ['value' => 'beginner', 'label' => 'Beginner'],
                ['value' => 'intermediate', 'label' => 'Intermediate'],
                ['value' => 'advanced', 'label' => 'Advanced'],
            ],
            'tagSuggestions' => $existingTags,
            'defaults' => [
                'color' => '#2563EB',
                'duration' => 60,
                'capacity' => 20,
            ],
        ];

        return view('classes.create', compact('classCreatePayload'));
    }

    /**
     * Store a new class type.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorize('create', GymClass::class);

        $gymId = $request->user()->gym_id;

        $maxClasses = \App\Models\Gym::query()->findOrFail((int) $gymId)->packageLimit('max_classes');
        if ($maxClasses !== null) {
            $classCount = GymClass::query()->where('gym_id', $gymId)->count();
            if ($classCount >= $maxClasses) {
                $limitMessage = "This gym has reached its limit of {$maxClasses} classes. Please upgrade your plan.";
                if ($request->wantsJson()) {
                    return response()->json([
                        'message' => $limitMessage,
                        'errors' => ['package' => [$limitMessage]],
                    ], 422);
                }

                return back()->withInput()->with('error', $limitMessage);
            }
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                // A deleted class type no longer shows anywhere, so its name
                // is free to use again. Counting it said "already taken" for
                // a class the owner could not see.
                Rule::unique('gym_classes', 'name')
                    ->where(fn($q) => $q->where('gym_id', $gymId))
                    ->withoutTrashed(),
            ],
            'category' => ['nullable', 'string', 'max:50'],
            'default_trainer_id' => [
                'nullable',
                'integer',
                $this->trainerRule((int) $gymId),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:240'],
            'max_capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'location' => ['nullable', 'string', 'max:100'],
            'difficulty_level' => ['nullable', Rule::in(['all', 'beginner', 'intermediate', 'advanced'])],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:30'],
            'color' => ['nullable', 'string', 'max:20'],
            'requires_booking' => ['nullable', 'boolean'],
            'allows_waitlist' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $tags = collect($validated['tags'] ?? [])
            ->map(fn ($tag) => trim((string) $tag))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $gymClass = GymClass::create([
            'gym_id' => $gymId,
            'name' => $validated['name'],
            'slug' => $this->uniqueClassSlug((int) $gymId, $validated['name']),
            'category' => $validated['category'] ?? null,
            'default_trainer_id' => $validated['default_trainer_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'duration_minutes' => $validated['duration_minutes'] ?? null,
            'max_capacity' => $validated['max_capacity'] ?? null,
            'location' => $validated['location'] ?? null,
            'difficulty_level' => $validated['difficulty_level'] ?? 'all',
            'tags' => $tags !== [] ? $tags : null,
            'color' => $validated['color'] ?? null,
            'requires_booking' => (bool) ($validated['requires_booking'] ?? false),
            'allows_waitlist' => (bool) ($validated['allows_waitlist'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? false),
        ]);

        if ($request->wantsJson()) {
            session()->flash('success', 'Class type created successfully.');

            return response()->json([
                'message' => 'Class type created successfully.',
                'redirect' => route('classes.show', $gymClass),
            ], 201);
        }

        return redirect()
            ->route('classes.show', $gymClass)
            ->with('success', 'Class type created successfully.');
    }

    /**
     * Display a class type.
     */
    public function show(Request $request, GymClass $class, ClassShowPayload $payload): View
    {
        $this->authorize('view', $class);
        if ($class->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $classShowPayload = $payload->build($viewer, $class);

        return view('classes.show', compact('classShowPayload'));
    }

    /**
     * Show the form to edit a class type.
     */
    public function edit(Request $request, GymClass $class, ClassEditPayload $payload): View
    {
        $this->authorize('update', $class);
        if ($class->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $classEditPayload = $payload->build($viewer, $class);

        return view('classes.edit', compact('classEditPayload'));
    }

    /**
     * Update a class type.
     */
    public function update(Request $request, GymClass $class): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $class);
        if ($class->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $gymId = $request->user()->gym_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                // Deleted class types do not hold on to their names; see store().
                Rule::unique('gym_classes', 'name')
                    ->ignore($class->id)
                    ->where(fn($q) => $q->where('gym_id', $gymId))
                    ->withoutTrashed(),
            ],
            'category' => ['nullable', 'string', 'max:50'],
            'default_trainer_id' => [
                'nullable',
                'integer',
                // The class type's current instructor may stay after a role change.
                $this->trainerRule((int) $gymId, $class->default_trainer_id ? (int) $class->default_trainer_id : null),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:240'],
            'max_capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'location' => ['nullable', 'string', 'max:100'],
            'difficulty_level' => ['nullable', Rule::in(['all', 'beginner', 'intermediate', 'advanced'])],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:30'],
            'color' => ['nullable', 'string', 'max:20'],
            'requires_booking' => ['nullable', 'boolean'],
            'allows_waitlist' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'is_visible' => ['nullable', 'boolean'],
            'cancellation_hours' => ['nullable', 'integer', 'min:0', 'max:336'],
            'booking_closes_hours' => ['nullable', 'integer', 'min:0', 'max:336'],
        ]);

        $tags = collect($validated['tags'] ?? [])
            ->map(fn ($tag) => trim((string) $tag))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $class->update([
            'name' => $validated['name'],
            'category' => $validated['category'] ?? null,
            'description' => $validated['description'] ?? null,
            'duration_minutes' => $validated['duration_minutes'] ?? null,
            'max_capacity' => $validated['max_capacity'] ?? null,
            'color' => $validated['color'] ?? null,
            'requires_booking' => (bool) ($validated['requires_booking'] ?? false),
            'allows_waitlist' => (bool) ($validated['allows_waitlist'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? false),
            // Fields the older blade form never sent keep their saved value.
            'default_trainer_id' => array_key_exists('default_trainer_id', $validated)
                ? $validated['default_trainer_id']
                : $class->default_trainer_id,
            'location' => array_key_exists('location', $validated) ? $validated['location'] : $class->location,
            // Clearing the difficulty means all levels, as it does on create.
            // It used to keep the old level, which members still saw.
            'difficulty_level' => array_key_exists('difficulty_level', $validated)
                ? ($validated['difficulty_level'] ?? 'all')
                : $class->difficulty_level,
            'tags' => array_key_exists('tags', $validated) ? ($tags !== [] ? $tags : null) : $class->tags,
            'is_visible' => (bool) ($validated['is_visible'] ?? $class->is_visible),
            'cancellation_hours' => (int) ($validated['cancellation_hours'] ?? $class->cancellation_hours),
            'booking_closes_hours' => (int) ($validated['booking_closes_hours'] ?? $class->booking_closes_hours),
        ]);

        if ($request->wantsJson()) {
            session()->flash('success', 'Class type updated successfully.');

            return response()->json([
                'message' => 'Class type updated successfully.',
                'redirect' => route('classes.show', $class),
            ]);
        }

        return redirect()
            ->route('classes.show', $class)
            ->with('success', 'Class type updated successfully.');
    }

    /**
     * Delete a class type.
     */
    public function destroy(Request $request, GymClass $class): RedirectResponse|JsonResponse
    {
        $this->authorize('delete', $class);
        if ($class->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        // Session times are the gym's wall-clock time. In the server's zone
        // (UTC) "upcoming" was out by hours for any gym away from UTC.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        // If a class type is deleted, we also remove its upcoming sessions from the timetable.
        // Otherwise schedules would remain visible (and potentially bookable) for a deleted type.
        $upcomingSchedules = $class->schedules()
            ->where('starts_at', '>=', now())
            ->get();

        $toNotify = [];

        foreach ($upcomingSchedules as $schedule) {
            // Read who is booked before cancel() marks every booking cancelled.
            // notification_preferences comes too: the email reads it when it
            // is sent. Left out, it read as empty, and members who had turned
            // off email notifications in the portal were emailed anyway.
            // A member checked in early is on the list too: the session has
            // not started, so that booking is cancelled like the others.
            $members = $schedule->bookings()
                ->whereIn('status', $schedule->bookingStatusesCancelledWithSession())
                ->with('user:id,first_name,last_name,email,notification_preferences')
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id')
                ->values();

            $schedule->cancel(
                cancelledBy: $request->user()->id,
                reason: 'Class type deleted'
            );
            $schedule->delete();

            if ($members->isNotEmpty()) {
                $toNotify[] = [$schedule, $members];
            }
        }

        $class->delete();

        // Staff are told that everyone booked in hears about it. Before,
        // cancel() only marked the bookings, nobody was told, and members
        // turned up for sessions that no longer existed. Sent after the
        // delete, so a mail problem cannot leave the class half removed.
        foreach ($toNotify as [$schedule, $members]) {
            foreach ($members as $member) {
                try {
                    $member->notify(new ClassSessionCancelledNotification(
                        schedule: $schedule,
                        reason: 'This class is no longer running.'
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Could not tell a member their class was cancelled after its class type was deleted.', [
                        'class_schedule_id' => $schedule->id,
                        'user_id' => $member->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Class type deleted.',
                'redirect' => route('classes.index'),
            ]);
        }

        return redirect()
            ->route('classes.index')
            ->with('success', 'Class type deleted.');
    }

    /**
     * Show class schedule details with bookings.
     */
    public function showSchedule(Request $request, ClassSchedule $schedule, ClassScheduleShowPayload $payload): View
    {
        Gate::authorize('manage-classes');

        // Verify belongs to user's gym
        if ($schedule->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $scheduleShowPayload = $payload->build($viewer, $schedule);

        return view('classes.show-schedule', compact('scheduleShowPayload'));
    }

    /**
     * Update a scheduled class session (time, trainer, room, capacity, notes).
     */
    public function updateSchedule(Request $request, ClassSchedule $schedule, ClassScheduleShowPayload $payload): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if ($schedule->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $viewer = $request->user();
        $gymId = (int) $viewer->gym_id;
        TenantContext::applyGymTimezoneByGymId($gymId);

        if ($schedule->status === 'cancelled') {
            $message = 'A cancelled session cannot be edited.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'trainer_id' => [
                'nullable',
                'integer',
                // The session's current trainer may stay after a role change.
                $this->trainerRule($gymId, $schedule->trainer_id ? (int) $schedule->trainer_id : null),
            ],
            'location' => ['nullable', 'string', 'max:100'],
            'max_capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $startsAt = Carbon::parse($validated['date'].' '.$validated['start_time']);

        // A new session has to start in the future (storeSchedule checks
        // after:now), so moving one must not put it in the past either: it
        // would stay "scheduled" for a time that has gone. A session that has
        // already happened can still be saved at its own time, for example to
        // fix its notes.
        $timeChanged = ! $schedule->starts_at || ! $startsAt->equalTo($schedule->starts_at->copy()->startOfMinute());
        if ($timeChanged && $startsAt->lte(now())) {
            throw ValidationException::withMessages([
                'date' => 'Choose a date and time that has not passed yet.',
            ]);
        }

        // Locked the way a booking locks it, so a member booking at the same
        // moment cannot slip into a place this edit opens before the people
        // already waiting get it.
        $promoted = DB::transaction(function () use ($schedule, $validated, $startsAt) {
            $locked = ClassSchedule::query()->with('gymClass')->lockForUpdate()->findOrFail($schedule->id);

            // A no-show still holds its place: booked_count keeps it until
            // the booking is cancelled. Left out here, staff could set the
            // capacity below the places already taken.
            $booked = $locked->bookings()
                ->whereIn('status', ['confirmed', 'attended', 'no_show'])
                ->count();

            if ((int) $validated['max_capacity'] < $booked) {
                throw ValidationException::withMessages([
                    'max_capacity' => 'Capacity cannot be lower than the '.$booked.' spots already booked.',
                ]);
            }

            $locked->update([
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addMinutes((int) $validated['duration_minutes']),
                'duration_minutes' => (int) $validated['duration_minutes'],
                'trainer_id' => $validated['trainer_id'] ?? null,
                'location' => ($validated['location'] ?? '') !== '' ? $validated['location'] : null,
                'max_capacity' => (int) $validated['max_capacity'],
                'notes' => ($validated['notes'] ?? '') !== '' ? $validated['notes'] : null,
            ]);

            // Places this edit opened go to the waitlist now, in queue order.
            // Left to the 15-minute job, the next member to book took them
            // ahead of people who had been waiting.
            return $this->bookingService->promoteWhileSpaceAllows($locked);
        });

        foreach ($promoted as $booking) {
            Log::info('Class waitlist: member given a place after a capacity change', [
                'booking_id' => $booking->id,
                'user_id' => $booking->user_id,
                'schedule_id' => $schedule->id,
            ]);
        }

        $message = match (count($promoted)) {
            0 => 'Session updated.',
            1 => 'Session updated. 1 person from the waitlist now has a place.',
            default => 'Session updated. '.count($promoted).' people from the waitlist now have a place.',
        };

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'payload' => $payload->build($viewer, $schedule->fresh()),
            ]);
        }

        return redirect()
            ->route('classes.show-schedule', $schedule)
            ->with('success', $message);
    }

    /**
     * Delete a scheduled class session.
     */
    public function destroySchedule(Request $request, ClassSchedule $schedule): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if ($schedule->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(['single', 'future'])],
        ]);

        $scope = $validated['scope'] ?? 'single';
        $deletedCount = 0;
        $toNotify = [];

        // Session times are the gym's wall-clock time. Read on the server's
        // clock (UTC), "not started yet" below was out by hours for any gym
        // away from UTC.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);
        $gymNow = now()->format('Y-m-d H:i:s');

        // Who is booked on a session, read before cancel() marks every
        // booking cancelled. Only for sessions still to come: members of a
        // class that already took place are not told it was cancelled.
        // notification_preferences comes too, so a member who turned off
        // email notifications in the portal is told in the portal only.
        $membersToTell = function (ClassSchedule $session) use ($gymNow) {
            if ($session->starts_at === null || $session->starts_at->format('Y-m-d H:i:s') <= $gymNow) {
                return collect();
            }

            return $session->bookings()
                ->whereIn('status', $session->bookingStatusesCancelledWithSession())
                ->with('user:id,first_name,last_name,email,notification_preferences')
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id')
                ->values();
        };

        DB::transaction(function () use ($request, $schedule, $scope, &$deletedCount, &$toNotify, $membersToTell, $gymNow) {
            if ($scope === 'future') {
                $seriesRoot = $this->resolveSeriesRoot($schedule);

                $futureSeries = ClassSchedule::query()
                    ->where(function ($query) use ($seriesRoot) {
                        $query->where('id', $seriesRoot->id)
                            ->orWhere('parent_schedule_id', $seriesRoot->id);
                    })
                    ->where('starts_at', '>=', $schedule->starts_at)
                    // Opened from a past session, "this + future" used to
                    // take every later session too, including the ones that
                    // had already run. Those stay: only the opened session
                    // and the ones still to come are deleted.
                    ->where(function ($query) use ($schedule, $gymNow) {
                        $query->where('id', $schedule->id)
                            ->orWhere('starts_at', '>', $gymNow);
                    })
                    ->orderBy('starts_at')
                    ->get();

                foreach ($futureSeries as $seriesSchedule) {
                    $members = $membersToTell($seriesSchedule);

                    $seriesSchedule->cancel(
                        cancelledBy: $request->user()->id,
                        reason: 'Deleted by staff'
                    );
                    $seriesSchedule->delete();

                    if ($members->isNotEmpty()) {
                        $toNotify[] = [$seriesSchedule, $members];
                    }
                }

                $deletedCount = $futureSeries->count();

                return;
            }

            $members = $membersToTell($schedule);

            // Cancel bookings + mark schedule cancelled.
            $schedule->cancel(
                cancelledBy: $request->user()->id,
                reason: 'Deleted by staff'
            );

            // Soft-delete to hide from timetable.
            $schedule->delete();
            $deletedCount = 1;

            if ($members->isNotEmpty()) {
                $toNotify[] = [$schedule, $members];
            }
        });

        // Everyone booked or waiting hears the session is off. Before,
        // deleting only marked the bookings cancelled, nobody was told, and
        // members (across a whole series with "this + future") turned up for
        // classes that no longer existed. Sent after the transaction, so a
        // mail problem cannot leave the sessions half removed.
        foreach ($toNotify as [$cancelledSession, $members]) {
            foreach ($members as $member) {
                try {
                    $member->notify(new ClassSessionCancelledNotification(
                        schedule: $cancelledSession,
                        reason: 'The gym has taken this session off the timetable.'
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Could not tell a member their class was cancelled after the session was deleted.', [
                        'class_schedule_id' => $cancelledSession->id,
                        'user_id' => $member->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $message = $deletedCount > 1
            ? $deletedCount . ' scheduled sessions deleted from this point onward.'
            : 'Scheduled session deleted.';

        $redirect = route('classes.schedule', ['week' => $schedule->starts_at->startOfWeek()->format('Y-m-d')]);

        if ($request->wantsJson()) {
            session()->flash('success', $message);

            return response()->json([
                'message' => $message,
                'redirect' => $redirect,
            ]);
        }

        return redirect($redirect)->with('success', $message);
    }

    /**
     * Show the form to create a new scheduled class.
     */
    public function createSchedule(Request $request): View
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        $gymId = (int) $viewer->gym_id;
        $timezone = TenantContext::applyGymTimezoneByGymId($gymId);

        $classTypes = GymClass::where('gym_id', $gymId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'color', 'duration_minutes', 'max_capacity', 'location', 'default_trainer_id', 'allows_waitlist'])
            ->map(fn (GymClass $classType) => [
                'id' => $classType->id,
                'name' => $classType->name,
                'color' => $classType->color,
                'durationMinutes' => $classType->duration_minutes,
                'capacity' => $classType->max_capacity,
                'location' => $classType->location,
                'defaultTrainerId' => $classType->default_trainer_id,
                'allowsWaitlist' => (bool) $classType->allows_waitlist,
            ])
            ->values();

        $trainers = User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (User $trainer) => [
                'id' => $trainer->id,
                'name' => trim($trainer->first_name.' '.$trainer->last_name),
            ])
            ->values();

        // Studios/rooms already used on sessions or class types, offered as options.
        $locations = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('location')
            ->distinct()
            ->pluck('location')
            ->merge(GymClass::where('gym_id', $gymId)->whereNotNull('location')->pluck('location'))
            ->map(fn ($location) => trim((string) $location))
            ->filter()
            ->unique(fn ($location) => mb_strtolower($location))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $abbreviation = now($timezone)->format('T');

        $scheduleCreatePayload = [
            'urls' => [
                'store' => route('classes.store-schedule'),
                'index' => route('classes.schedule'),
                'availability' => route('classes.schedule.availability'),
            ],
            'classTypes' => $classTypes,
            'trainers' => $trainers,
            'locations' => $locations,
            'timezone' => [
                'name' => $timezone,
                'label' => preg_match('/^[A-Za-z]+$/', $abbreviation)
                    ? $timezone.' ('.$abbreviation.')'
                    : $timezone,
            ],
            'viewer' => [
                'id' => $viewer->id,
                'isTrainer' => $viewer->isTrainer(),
            ],
            'defaults' => [
                'duration' => 60,
                'capacity' => 20,
                'checkinOpensMinutes' => 15,
                'bookingClosesMinutes' => 120,
            ],
            'today' => now()->format('Y-m-d'),
            'draftKey' => 'gs-schedule-create-draft-'.$gymId,
        ];

        return view('classes.create-schedule', compact('scheduleCreatePayload'));
    }

    /**
     * Store a new scheduled class.
     */
    public function storeSchedule(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        $user = $request->user();
        $gymId = $user->gym_id;
        TenantContext::applyGymTimezoneByGymId((int) $gymId);

        $validated = $request->validate([
            'gym_class_id' => [
                'required',
                'integer',
                Rule::exists('gym_classes', 'id')->where(fn ($q) => $q->where('gym_id', $gymId)),
            ],
            'trainer_id' => [
                'nullable',
                'integer',
                $this->trainerRule((int) $gymId),
            ],
            'start_time' => ['required', 'date', 'after:now'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'location' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'checkin_opens_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'booking_closes_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'allows_waitlist' => ['nullable', 'boolean'],
            'recurring' => ['nullable', 'boolean'],
            // Weekly repeats on specific days (React form). When absent, the
            // legacy cadence fields below drive the repeat.
            'repeat_days' => ['nullable', 'array', 'max:7'],
            'repeat_days.*' => [Rule::in(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])],
            'ends_mode' => ['nullable', Rule::in(['on_date', 'after_sessions'])],
            'session_count' => ['nullable', 'integer', 'min:2', 'max:120', 'required_if:ends_mode,after_sessions'],
            'recurring_until' => ['nullable', 'date', 'after:start_time'],
            'recurrence_cadence' => ['nullable', Rule::in(['weekly', 'biweekly', 'monthly'])],
        ]);

        // If trainer_id is omitted from the request, Laravel may omit the key from the validated payload.
        // Normalize it so downstream code can rely on it existing.
        $validated['trainer_id'] = $validated['trainer_id'] ?? null;

        // If a trainer is creating the session, always assign it to them.
        if ($user->isTrainer()) {
            $validated['trainer_id'] = $user->id;
        }

        // Laravel validation does not cast types; Carbon is strict about int/float for units.
        $durationMinutes = (int) $validated['duration_minutes'];
        $capacity = (int) $validated['capacity'];

        $startTime = Carbon::parse($validated['start_time']);

        $repeatDays = array_values(array_unique($validated['repeat_days'] ?? []));
        $endsMode = $validated['ends_mode'] ?? 'on_date';
        $recurringRequested = !empty($validated['recurring']);

        if ($recurringRequested && $endsMode === 'on_date' && empty($validated['recurring_until'])) {
            throw ValidationException::withMessages([
                'recurring_until' => 'Choose an end date for the repeat.',
            ]);
        }

        $maxSessions = 120;

        if ($recurringRequested && $repeatDays !== []) {
            // Weekly repeat on specific days: sessions land on every selected
            // weekday from the start date until the end date (or count).
            $isRecurring = true;
            $dayNumbers = array_map(
                fn (string $day) => ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7][$day],
                $repeatDays
            );

            $limitDate = $endsMode === 'on_date'
                ? Carbon::parse($validated['recurring_until'])->endOfDay()
                : $startTime->copy()->addYears(2);
            $targetCount = $endsMode === 'after_sessions'
                ? (int) $validated['session_count']
                : $maxSessions + 1;

            $dates = [];
            $cursor = $startTime->copy();
            while ($cursor->lte($limitDate) && count($dates) < $targetCount) {
                if (in_array($cursor->dayOfWeekIso, $dayNumbers, true)) {
                    $dates[] = $cursor->copy();
                }
                $cursor->addDay();
            }

            if ($dates === []) {
                throw ValidationException::withMessages([
                    'recurring_until' => 'No sessions fall between the start date and the end date on the days you picked.',
                ]);
            }

            $byDay = implode(',', array_map(
                fn (string $day) => strtoupper(substr($day, 0, 2)),
                array_values(array_intersect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], $repeatDays))
            ));
            $recurrenceRule = 'FREQ=WEEKLY;BYDAY='.$byDay;
        } else {
            // Legacy cadence repeat (weekly/biweekly/monthly from the start date).
            $isRecurring = $recurringRequested && !empty($validated['recurring_until']);
            $recurrenceCadence = $validated['recurrence_cadence'] ?? 'weekly';
            $recurrenceRule = $isRecurring ? $this->buildRecurrenceRule($recurrenceCadence) : null;

            $dates = [$startTime->copy()];
            if ($isRecurring) {
                $recurringUntil = Carbon::parse($validated['recurring_until'])->endOfDay();
                $current = $startTime->copy();

                while (count($dates) <= $maxSessions) {
                    $next = $this->advanceRecurringDate($current->copy(), $recurrenceCadence);
                    if ($next->gt($recurringUntil)) {
                        break;
                    }

                    $dates[] = $next->copy();
                    $current = $next;
                }
            }
        }

        if (count($dates) > $maxSessions) {
            throw ValidationException::withMessages([
                'recurring_until' => 'This repeat would create more than '.$maxSessions.' sessions. Pick a closer end date.',
            ]);
        }

        $rootSchedule = null;

        foreach ($dates as $index => $date) {
            $created = ClassSchedule::create([
                'gym_id' => $gymId,
                'gym_class_id' => $validated['gym_class_id'],
                'trainer_id' => $validated['trainer_id'],
                'starts_at' => $date,
                'ends_at' => $date->copy()->addMinutes($durationMinutes),
                'duration_minutes' => $durationMinutes,
                'max_capacity' => $capacity,
                'location' => $validated['location'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'checkin_opens_minutes' => $validated['checkin_opens_minutes'] ?? null,
                'booking_closes_minutes' => $validated['booking_closes_minutes'] ?? null,
                'allows_waitlist' => array_key_exists('allows_waitlist', $validated) && $validated['allows_waitlist'] !== null
                    ? (bool) $validated['allows_waitlist']
                    : null,
                'is_recurring' => $isRecurring,
                'recurrence_rule' => $recurrenceRule,
                'parent_schedule_id' => ($isRecurring && $index > 0) ? $rootSchedule?->id : null,
                'status' => 'scheduled',
            ]);

            if ($index === 0) {
                $rootSchedule = $created;
            }
        }

        $firstDate = $dates[0];
        $redirect = route('classes.schedule', ['week' => $firstDate->copy()->startOfWeek()->format('Y-m-d')]);
        $message = count($dates) === 1
            ? 'Class session scheduled.'
            : count($dates).' class sessions scheduled.';

        if ($request->wantsJson()) {
            session()->flash('success', $message);

            return response()->json([
                'message' => $message,
                'created' => count($dates),
                'redirect' => $redirect,
            ], 201);
        }

        return redirect($redirect)->with('success', $message);
    }

    /**
     * Report trainer/studio clashes for the sessions the schedule form is
     * about to create. Read-only helper behind the Availability summary row.
     */
    public function scheduleAvailability(Request $request): JsonResponse
    {
        Gate::authorize('manage-classes');

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $validated = $request->validate([
            'trainer_id' => ['nullable', 'integer'],
            'location' => ['nullable', 'string', 'max:100'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:240'],
            'dates' => ['required', 'array', 'min:1', 'max:120'],
            'dates.*' => ['date'],
        ]);

        $trainerId = $validated['trainer_id'] ?? null;
        $location = trim((string) ($validated['location'] ?? ''));
        $duration = (int) $validated['duration_minutes'];

        if (!$trainerId && $location === '') {
            return response()->json(['conflicts' => [], 'checked' => count($validated['dates'])]);
        }

        $starts = collect($validated['dates'])
            ->map(fn ($date) => Carbon::parse($date))
            ->sortBy(fn (Carbon $date) => $date->getTimestamp())
            ->values();

        $existing = ClassSchedule::query()
            ->where('gym_id', $viewer->gym_id)
            ->where('status', 'scheduled')
            ->where('starts_at', '<', $starts->last()->copy()->addMinutes($duration))
            ->where('ends_at', '>', $starts->first())
            ->where(function ($query) use ($trainerId, $location) {
                if ($trainerId) {
                    $query->orWhere('trainer_id', $trainerId);
                }
                if ($location !== '') {
                    $query->orWhereRaw('LOWER(location) = ?', [mb_strtolower($location)]);
                }
            })
            ->with(['gymClass:id,name', 'trainer:id,first_name,last_name'])
            ->orderBy('starts_at')
            ->limit(500)
            ->get();

        $conflicts = [];
        foreach ($starts as $start) {
            $end = $start->copy()->addMinutes($duration);

            foreach ($existing as $schedule) {
                if ($schedule->starts_at->gte($end) || $schedule->ends_at->lte($start)) {
                    continue;
                }

                $trainerClash = $trainerId && (int) $schedule->trainer_id === (int) $trainerId;
                $locationClash = $location !== ''
                    && mb_strtolower(trim((string) $schedule->location)) === mb_strtolower($location);
                if (!$trainerClash && !$locationClash) {
                    continue;
                }

                // Today's sessions of a deleted class type stay on the
                // timetable, with no class type to name.
                $className = $schedule->gymClass?->name ?? 'a class';

                $conflicts[] = [
                    'date' => $start->format('Y-m-d H:i'),
                    'type' => $trainerClash ? 'trainer' : 'location',
                    'label' => $trainerClash
                        ? ($schedule->trainer
                            ? trim($schedule->trainer->first_name.' '.$schedule->trainer->last_name).' already has '.$className.' at '.$schedule->starts_at->format('g:i A').' on '.$schedule->starts_at->format('D, j M')
                            : ($schedule->gymClass?->name ?? 'A class').' clashes at '.$schedule->starts_at->format('g:i A').' on '.$schedule->starts_at->format('D, j M'))
                        : $schedule->location.' is booked for '.$className.' at '.$schedule->starts_at->format('g:i A').' on '.$schedule->starts_at->format('D, j M'),
                ];

                if (count($conflicts) >= 20) {
                    break 2;
                }
            }
        }

        return response()->json([
            'conflicts' => $conflicts,
            'checked' => $starts->count(),
        ]);
    }

    /**
     * Book a member into a class.
     */
    public function book(Request $request, ClassSchedule $schedule): RedirectResponse
    {
        Gate::authorize('manage-classes');

        // Verify belongs to user's gym
        if ((int) $schedule->gym_id !== (int) $request->user()->gym_id) {
            abort(404);
        }

        if ($schedule->gymClass === null) {
            return back()->with('error', self::DELETED_CLASS_TYPE_MESSAGE);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            ...self::DROP_IN_PAYMENT_RULES,
        ]);

        // The booking window, "has it started" and the waitlist promotion
        // inside book() compare session times (gym wall-clock) with now.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            $booking = $this->bookingService->book(
                scheduleId: $schedule->id,
                userId: $validated['user_id'],
                // Staff at the desk can sell a drop-in; the service refuses
                // one to a member booking online with no payment step.
                options: $this->staffBookingOptions($request, $validated)
            );

            $message = $booking->status === 'waitlisted'
                ? 'Member added to waitlist.'
                : $this->bookedMessage($booking);

            return back()->with('success', $message);
        } catch (BookingException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Cancel a booking.
     */
    public function cancelBooking(Request $request, ClassBooking $booking): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if (!$this->bookingIsInViewersGym($request, $booking)) {
            abort(404);
        }

        // Session times are the gym's wall-clock time, and the booking checks
        // compare them with now. In the server's zone (UTC) they came out
        // hours wrong for any gym away from UTC.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            $this->bookingService->cancel($booking->id, 'Cancelled by staff');

            return $this->bookingActionResponse($request, $booking, 'Booking cancelled successfully.');
        } catch (BookingException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Mark a booking as attended.
     */
    public function markAttended(Request $request, ClassBooking $booking): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if (!$this->bookingIsInViewersGym($request, $booking)) {
            abort(404);
        }

        // Session times are the gym's wall-clock time, and the booking checks
        // compare them with now. In the server's zone (UTC) they came out
        // hours wrong for any gym away from UTC.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            // Who marked it, so a coach marking their own class is not sent
            // an alert about it.
            $this->bookingService->markAttended($booking->id, (int) $request->user()->id);

            return $this->bookingActionResponse($request, $booking, 'Attendance recorded.');
        } catch (BookingException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Mark a booking as no-show.
     */
    public function markNoShow(Request $request, ClassBooking $booking): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if (!$this->bookingIsInViewersGym($request, $booking)) {
            abort(404);
        }

        // Session times are the gym's wall-clock time, and the booking checks
        // compare them with now. In the server's zone (UTC) they came out
        // hours wrong for any gym away from UTC.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            $this->bookingService->markNoShow($booking->id, (int) $request->user()->id);

            return $this->bookingActionResponse($request, $booking, 'No-show recorded.');
        } catch (BookingException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Staff took the money for an unpaid drop-in: record the sale.
     *
     * Before this there was no way to do it from the session page, so a
     * drop-in booked unpaid or moved off the waitlist stayed "not paid yet"
     * even after the member paid at the desk.
     */
    public function recordDropInPayment(Request $request, ClassBooking $booking): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');
        // It writes a completed sale and payment into the gym's books, so it
        // needs the till permission too, as recording a membership payment
        // does. A coach manages classes but does not take money.
        Gate::authorize('process-epos');

        if (!$this->bookingIsInViewersGym($request, $booking)) {
            abort(404);
        }

        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,card'],
        ]);

        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            $this->bookingService->recordDropInPayment($booking->id, (int) $request->user()->id, $validated['payment_method']);

            return $this->bookingActionResponse($request, $booking, 'Drop-in payment recorded.');
        } catch (BookingException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Whether the booking's session belongs to the viewer's gym.
     *
     * Read from the session's own gym_id. Going through the class type broke
     * once that type was deleted: the relation came back empty, so check-in,
     * no-show and cancel on that morning's session were a server error.
     * A session that was itself deleted counts as not found.
     */
    private function bookingIsInViewersGym(Request $request, ClassBooking $booking): bool
    {
        $schedule = $booking->classSchedule;

        return $schedule !== null
            && (int) $schedule->gym_id === (int) $request->user()->gym_id;
    }

    /**
     * The rule for the trainer picked on a class type or session form.
     *
     * A new pick must be a coach at this gym who has not been removed from
     * the staff. The person already on it may stay: a coach the owner made a
     * manager or front desk still teaches their classes, and the form sends
     * their id back on every save. Checking them as a coach failed every edit
     * of the time, capacity or notes until staff picked someone else.
     */
    private function trainerRule(int $gymId, ?int $currentTrainerId = null): Exists
    {
        return Rule::exists('users', 'id')->where(function ($query) use ($gymId, $currentTrainerId): void {
            $query->where('gym_id', $gymId)
                ->where(function ($query) use ($currentTrainerId): void {
                    $query->where(function ($query): void {
                        $query->where('role', 'gym_trainer')->whereNull('deleted_at');
                    });

                    if ($currentTrainerId) {
                        $query->orWhere('id', $currentTrainerId);
                    }
                });
        });
    }

    /**
     * Shared tail for staff booking actions: JSON callers get a fresh session
     * page payload, everyone else gets the usual redirect back.
     */
    protected function bookingActionResponse(Request $request, ClassBooking $booking, string $message): RedirectResponse|JsonResponse
    {
        if (!$request->wantsJson()) {
            return back()->with('success', $message);
        }

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json([
            'message' => $message,
            'payload' => app(ClassScheduleShowPayload::class)->build($viewer, $booking->classSchedule()->first()),
        ]);
    }

    /**
     * Cancel a scheduled class.
     */
    public function cancelSchedule(Request $request, ClassSchedule $schedule): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-classes');

        if ($schedule->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'notify_members' => ['nullable', 'boolean'],
        ]);

        // Session times are the gym's wall-clock time. cancel() keeps
        // attendance only on a session that has started, so the gym's clock
        // has to be in place before it runs.
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        $subscribedMembers = collect();
        if (!empty($validated['notify_members'])) {
            // With notification_preferences, so a member who turned off email
            // notifications in the portal is told in the portal only.
            // Before the start this includes a member checked in early.
            $subscribedMembers = $schedule->bookings()
                ->whereIn('status', $schedule->bookingStatusesCancelledWithSession())
                ->with('user:id,first_name,last_name,email,notification_preferences')
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id')
                ->values();
        }

        $schedule->cancel(
            cancelledBy: $request->user()->id,
            reason: $validated['reason'] ?? 'Cancelled by staff'
        );

        if (!empty($validated['notify_members']) && $subscribedMembers->isNotEmpty()) {
            $schedule->loadMissing([
                'gymClass:id,name,duration_minutes',
                'trainer:id,first_name,last_name',
                'gym:id,name',
            ]);

            foreach ($subscribedMembers as $member) {
                $member->notify(new ClassSessionCancelledNotification(
                    schedule: $schedule,
                    reason: $validated['reason'] ?? 'Cancelled by staff'
                ));
            }
        }

        $message = 'Class cancelled successfully.';
        if (!empty($validated['notify_members'])) {
            $message = $subscribedMembers->isNotEmpty()
                ? 'Class cancelled successfully. ' . $subscribedMembers->count() . ' member(s) notified.'
                : 'Class cancelled successfully. No subscribed members to notify.';
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'payload' => app(ClassScheduleShowPayload::class)->build($request->user(), $schedule->fresh()),
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Get schedule data for API/AJAX.
     */
    public function scheduleApi(Request $request): JsonResponse
    {
        Gate::authorize('manage-classes');

        $gymId = $request->user()->gym_id;
        
        $startDate = $request->input('start', now()->startOfWeek());
        $endDate = $request->input('end', now()->endOfWeek());

        $schedules = ClassSchedule::whereHas('gymClass', fn($q) => $q->where('gym_id', $gymId))
            ->with(['gymClass:id,name,color', 'trainer:id,first_name,last_name'])
            ->withCount(['bookings as booked_count' => fn($q) => $q->whereIn('status', ['confirmed', 'attended'])])
            ->whereBetween('starts_at', [$startDate, $endDate])
            ->get()
            ->map(function ($schedule) {
                $capacity = $schedule->getEffectiveCapacity();

                return [
                    'id' => $schedule->id,
                    'title' => $schedule->gymClass->name,
                    'start' => $schedule->starts_at->toIso8601String(),
                    'end' => $schedule->ends_at->toIso8601String(),
                    'color' => $schedule->gymClass->color ?? '#6366f1',
                    'extendedProps' => [
                        'trainer' => $schedule->trainer?->full_name,
                        'location' => $schedule->location,
                        'capacity' => $capacity,
                        'booked' => $schedule->booked_count,
                        'status' => $schedule->status,
                    ],
                ];
            });

        return response()->json($schedules);
    }

    /**
     * List bookings for a schedule.
     *
     * The staff UI uses the schedule details page; keep this route functional by redirecting.
     */
    public function bookings(Request $request, ClassSchedule $schedule): RedirectResponse
    {
        if ($schedule->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        return redirect()->route('classes.show-schedule', $schedule);
    }

    /**
     * Book a member into a class schedule (staff action).
     *
     * Feature tests expect: POST /gym/classes/bookings { schedule_id, user_id }
     */
    public function storeBooking(Request $request): RedirectResponse
    {
        Gate::authorize('manage-classes');

        $validated = $request->validate([
            'schedule_id' => ['required', 'integer'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            ...self::DROP_IN_PAYMENT_RULES,
        ]);

        $scheduleId = (int) $validated['schedule_id'];

        /** @var ClassSchedule|null $schedule */
        $schedule = ClassSchedule::with('gymClass')->find($scheduleId);
        if (!$schedule) {
            return back()->with('error', 'Invalid schedule.');
        }

        if ((int) $schedule->gym_id !== (int) $request->user()->gym_id) {
            abort(404);
        }

        if ($schedule->gymClass === null) {
            return back()->with('error', self::DELETED_CLASS_TYPE_MESSAGE);
        }

        // Session times are the gym's wall-clock time; see book().
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        try {
            $booking = $this->bookingService->book(
                scheduleId: $schedule->id,
                userId: (int) $validated['user_id'],
                options: $this->staffBookingOptions($request, $validated)
            );

            if ($booking->status === 'waitlisted') {
                // Some parts of the UI/tests treat "full class" as an error state even though
                // we successfully place the member onto the waitlist.
                return back()
                    ->with('success', 'Member added to waitlist.')
                    ->with('error', 'Class is full.');
            }

            return back()->with('success', $this->bookedMessage($booking));
        } catch (BookingException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Mark a booking as attended (alias for older route naming).
     */
    public function checkInBooking(Request $request, ClassBooking $booking): RedirectResponse|JsonResponse
    {
        return $this->markAttended($request, $booking);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function staffBookingOptions(Request $request, array $validated): array
    {
        // Saying the drop-in is paid writes a sale into the gym's books, which
        // needs the till permission (see recordDropInPayment()). A coach can
        // still book the member in unpaid.
        if ((bool) ($validated['drop_in_paid'] ?? false)) {
            Gate::authorize('process-epos');
        }

        return [
            'staff_id' => $request->user()->id,
            'drop_in_paid' => (bool) ($validated['drop_in_paid'] ?? false),
            'drop_in_payment_method' => $validated['drop_in_payment_method'] ?? null,
        ];
    }

    /**
     * Tell staff when a drop-in went through without the money, so they
     * take it at the till rather than assume it was paid.
     */
    private function bookedMessage(ClassBooking $booking): string
    {
        return ClassBookingService::isUnpaidDropIn($booking)
            ? 'Member booked. The drop-in has not been paid yet.'
            : 'Member booked successfully.';
    }

    protected function advanceRecurringDate(Carbon $current, string $cadence): Carbon
    {
        return match ($cadence) {
            'biweekly' => $current->addWeeks(2),
            'monthly' => $current->addMonthNoOverflow(),
            default => $current->addWeek(),
        };
    }

    protected function buildRecurrenceRule(string $cadence): string
    {
        return match ($cadence) {
            'biweekly' => 'FREQ=WEEKLY;INTERVAL=2',
            'monthly' => 'FREQ=MONTHLY;INTERVAL=1',
            default => 'FREQ=WEEKLY;INTERVAL=1',
        };
    }

    /**
     * A slug no other class type in the gym has, deleted ones included.
     *
     * The table allows each slug once per gym, and the slug is set only when
     * a class type is made. Renaming "Yoga" to "Yoga Flow" and then adding a
     * new "Yoga", adding "Yoga!" next to "Yoga", or re-adding a deleted
     * "Yoga" all passed the name check and then failed with a server error.
     */
    private function uniqueClassSlug(int $gymId, string $name): string
    {
        // Room for a "-2" style ending inside the 255 character column.
        $base = trim(mb_substr(Str::slug($name), 0, 240), '-');
        if ($base === '') {
            // A name of only symbols or non-Latin letters slugs to nothing.
            $base = 'class';
        }

        $taken = GymClass::withTrashed()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where(fn ($query) => $query->where('slug', $base)->orWhere('slug', 'like', $base.'-%'))
            ->pluck('slug')
            ->all();

        $slug = $base;
        for ($suffix = 2; in_array($slug, $taken, true); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }

    protected function resolveSeriesRoot(ClassSchedule $schedule): ClassSchedule
    {
        $root = $schedule;
        $visited = [];

        while ($root->parent_schedule_id !== null) {
            if (in_array($root->parent_schedule_id, $visited, true)) {
                break;
            }

            $visited[] = $root->parent_schedule_id;

            $parent = ClassSchedule::withTrashed()->find($root->parent_schedule_id);
            if (!$parent) {
                break;
            }

            $root = $parent;
        }

        return $root;
    }
}
