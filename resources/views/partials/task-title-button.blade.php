{{-- Underlined task title that opens the task details dialog (partials/task-details-dialog, resources/js/task-details.js). Expects $task. --}}
@php
    $personName = fn ($user) => $user ? ($user->employee->full_name ?? $user->username) : null;
    $taskDetails = [
        'title' => $task->task_title,
        'description' => $task->task_description,
        'assignedBy' => $personName($task->assignedBy),
        'assignedTo' => $personName($task->assignedTo),
        'due' => $task->due_date?->format('F j, Y'),
        'status' => $task->status ?: 'Pending',
        'overdue' => $task->due_date && $task->due_date->isPast() && $task->status !== 'Completed',
        'locked' => $task->isSubmissionLocked(),
        'allowLate' => (bool) $task->allow_late_submission,
        'created' => $task->created_at?->format('F j, Y'),
        'attachments' => $task->attachments->map(fn ($a) => [
            'name' => $a->original_name,
            'url' => route('task-attachments.download', $a->task_attachment_id),
        ])->values(),
    ];
@endphp
<button type="button" class="task-title-link" data-task-details='@json($taskDetails)' aria-haspopup="dialog">{{ $task->task_title }}</button>
