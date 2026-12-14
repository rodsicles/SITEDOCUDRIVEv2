<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\EventAttendee;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    // View calendar
    public function index()
    {
        $user = auth()->user();

        // Clamp initial load to a 90-day window centred on today so the
        // events query never scans the entire table even on large datasets.
        $rangeStart = now()->subDays(45)->toDateTimeString();
        $rangeEnd   = now()->addDays(45)->toDateTimeString();
        $events = CalendarEvent::getEventsForUser($user->id, $rangeStart, $rangeEnd);
        
        // Format for FullCalendar
        $formattedEvents = $events->map(function($event) {
            $color = match($event->event_type) {
                'Meeting' => '#007bff',
                'Deadline' => '#dc3545',
                'Training' => '#28a745',
                'Conference' => '#6f42c1',
                'Holiday' => '#ffc107',
                'Seminar' => '#17a2b8',
                default => '#6c757d',
            };

            return [
                'id' => $event->event_id,
                'title' => $event->title,
                'start' => $event->start_datetime->format('Y-m-d\TH:i:s'),
                'end' => $event->end_datetime->format('Y-m-d\TH:i:s'),
                'color' => $color,
                'allDay' => $event->all_day,
                'description' => $event->description,
                'location' => $event->location,
                'type' => $event->event_type,
            ];
        });

        return view('calendar.index', compact('formattedEvents'));
    }

    // Create event form
    public function create()
    {
        // Only Dean and Coordinator can create events
        if (!auth()->user()->isProgramCoordinator() && !auth()->user()->isDean()) {
            return back()->with('error', 'Only Program Coordinators and Deans can create events.');
        }

        $users = User::with('employee')->where('status', 'Active')->get();
        return view('calendar.create', compact('users'));
    }

    // Store event
    public function store(Request $request)
    {
        // Only Dean and Coordinator can create events
        if (!auth()->user()->isProgramCoordinator() && !auth()->user()->isDean()) {
            return back()->with('error', 'Only Program Coordinators and Deans can create events.');
        }
        $validated = $request->validate([
            'title' => 'required|string|max:30',
            'description' => 'nullable|string|max:150',
            'event_type' => 'required|in:Meeting,Deadline,Training,Conference,Holiday,Seminar,Other',
            'start_datetime' => 'required|date',
            'end_datetime' => 'required|date|after:start_datetime',
            'location' => 'nullable|string|max:50',
            'all_day' => 'boolean',
            'visibility' => 'required|in:Public,Department,Private',
            'send_reminder' => 'boolean',
            'reminder_minutes' => 'nullable|integer|min:5',
            'attendees' => 'nullable|array',
            'attendees.*' => 'exists:users,id',
        ]);

        $event = CalendarEvent::create([
            'created_by' => auth()->id(),
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'event_type' => $validated['event_type'],
            'start_datetime' => $validated['start_datetime'],
            'end_datetime' => $validated['end_datetime'],
            'location' => $validated['location'] ?? null,
            'all_day' => $validated['all_day'] ?? false,
            'visibility' => $validated['visibility'],
            'send_reminder' => $validated['send_reminder'] ?? true,
            'reminder_minutes' => $validated['reminder_minutes'] ?? 30,
        ]);

        // Add attendees
        if (!empty($validated['attendees'])) {
            foreach ($validated['attendees'] as $userId) {
                EventAttendee::create([
                    'event_id' => $event->event_id,
                    'user_id' => $userId,
                    'response_status' => 'Pending',
                ]);

                // Notify attendee
                app(\App\Services\EmailNotificationService::class)->mirror(Notification::create([
                    'user_id' => $userId,
                    'message' => 'You have been invited to: ' . $event->title . ' on ' . $event->start_datetime->format('M j, Y g:i A'),
                    'action_url' => \Illuminate\Support\Facades\Route::has('calendar.index') ? route('calendar.index') : null,
                ]), 'Invitation: ' . $event->title);
            }
        }

        return redirect()->route('calendar.index')->with('success', 'Event created successfully.');
    }

    // View event details
    public function show($id)
    {
        $event = CalendarEvent::with(['creator.employee', 'attendees.user.employee'])->findOrFail($id);
        
        // Check if user has permission to view
        $user = auth()->user();
        if ($event->visibility === 'Private' && $event->created_by !== $user->id && !$event->hasAttendee($user->id)) {
            abort(403, 'Unauthorized');
        }

        if ($event->visibility === 'Department' && $event->created_by !== $user->id && !$event->hasAttendee($user->id)) {
            $creatorDept = optional($event->creator->employee)->program;
            if (!$creatorDept || !in_array($creatorDept, $user->handledPrograms(), true)) {
                abort(403, 'Unauthorized');
            }
        }

        return view('calendar.show', compact('event'));
    }

    // Update event
    public function update(Request $request, $id)
    {
        $event = CalendarEvent::findOrFail($id);

        // Only creator can update, and only if they are Dean/Coordinator
        if ($event->created_by !== auth()->id()) {
            return back()->with('error', 'You can only edit your own events.');
        }

        if (!auth()->user()->isProgramCoordinator() && !auth()->user()->isDean()) {
            return back()->with('error', 'Only Program Coordinators and Deans can update events.');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:30',
            'description' => 'nullable|string|max:150',
            'event_type' => 'required|in:Meeting,Deadline,Training,Conference,Holiday,Seminar,Other',
            'start_datetime' => 'required|date',
            'end_datetime' => 'required|date|after:start_datetime',
            'location' => 'nullable|string|max:50',
            'all_day' => 'boolean',
            'visibility' => 'required|in:Public,Department,Private',
        ]);

        $event->update($validated);

        return redirect()->route('calendar.show', $event->event_id)->with('success', 'Event updated successfully.');
    }

    // Delete event
    public function destroy($id)
    {
        $event = CalendarEvent::findOrFail($id);

        // Only creator (if Dean/Coordinator) or Dean can delete
        $user = auth()->user();
        if ($event->created_by !== $user->id && !$user->isDean()) {
            return back()->with('error', 'Unauthorized action.');
        }

        // If user is the creator, they must be Dean or Coordinator
        if ($event->created_by === $user->id && !$user->isProgramCoordinator() && !$user->isDean()) {
            return back()->with('error', 'Only Program Coordinators and Deans can delete events.');
        }

        // Notify attendees
        foreach ($event->attendees as $attendee) {
            app(\App\Services\EmailNotificationService::class)->mirror(Notification::create([
                'user_id' => $attendee->user_id,
                'message' => 'Event cancelled: ' . $event->title . ' (scheduled for ' . $event->start_datetime->format('M j, Y') . ')',
            ]), 'Event cancelled: ' . $event->title);
        }

        $event->delete();

        return redirect()->route('calendar.index')->with('success', 'Event deleted successfully.');
    }

    // Respond to event invitation
    public function respond(Request $request, $id)
    {
        $validated = $request->validate([
            'response' => 'required|in:Accepted,Declined,Maybe',
        ]);

        $attendee = EventAttendee::where('event_id', $id)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $attendee->updateResponse($validated['response']);

        // Notify creator
        Notification::create([
            'user_id' => $attendee->event->created_by,
            'message' => auth()->user()->username . ' ' . strtolower($validated['response']) . ' the event: ' . $attendee->event->title,
        ]);

        return back()->with('success', 'Response updated.');
    }

    // Get events as JSON (for AJAX calendar)
    public function getEvents(Request $request)
    {
        $request->validate([
            'start' => 'nullable|date',
            'end'   => 'nullable|date|after_or_equal:start',
        ]);

        // Default to a 30-day window centred on today if no range supplied.
        try {
            $start = $request->filled('start')
                ? \Illuminate\Support\Carbon::parse($request->input('start'))
                : now()->subDays(15);
            $end = $request->filled('end')
                ? \Illuminate\Support\Carbon::parse($request->input('end'))
                : now()->addDays(15);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Invalid date range.'], 422);
        }

        // Cap the window to 90 days to prevent expensive full-table scans.
        $maxDays = 90;
        if ($start->diffInDays($end) > $maxDays) {
            $end = (clone $start)->addDays($maxDays);
        }

        $events = CalendarEvent::getEventsForUser(auth()->id(), $start->toDateTimeString(), $end->toDateTimeString());
        
        return response()->json($events->map(function($event) {
            return [
                'id' => $event->event_id,
                'title' => $event->title,
                'start' => $event->start_datetime->toIso8601String(),
                'end' => $event->end_datetime->toIso8601String(),
                'allDay' => $event->all_day,
                'url' => route('calendar.show', $event->event_id),
            ];
        }));
    }
}
