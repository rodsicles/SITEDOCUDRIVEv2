{{-- Dashboard reminder to link a confirmed email. Hidden once confirmed; "Remind me later" snoozes it for 7 days. --}}
@php
    $bannerUser = auth()->user();
    $showEmailBanner = $bannerUser && app(\App\Services\EmailBindingService::class)->shouldPrompt($bannerUser);
    $bannerPending = $bannerUser && $bannerUser->emailStatus() === 'pending';
@endphp
@if($showEmailBanner)
<section class="email-link-banner" role="region" aria-label="Link your email" data-email-link-banner>
    <i class="fas fa-envelope email-link-banner__icon" aria-hidden="true"></i>
    <div class="email-link-banner__text">
        @if($bannerPending)
            <strong>Confirm your email to start receiving notifications.</strong>
            <span>We sent a confirmation link to {{ \App\Services\EmailBindingService::mask($bannerUser->email) }}. Until you open it, you won't get document requests, due dates, or announcements by email.</span>
        @else
            <strong>Link your email so you don't miss anything.</strong>
            <span>Get document requests, due-date reminders, submission updates, and announcements in your Gmail, and reset your own password if you forget it.</span>
        @endif
    </div>
    <div class="email-link-banner__actions">
        @if($bannerPending)
            <form method="POST" action="{{ route('profile.email.resend') }}">
                @csrf
                <button type="submit" class="btn btn-primary btn-sm">Resend link</button>
            </form>
        @else
            <a href="{{ route('profile.edit') }}#profileEmail" class="btn btn-primary btn-sm">Link email now</a>
        @endif
        <form method="POST" action="{{ route('profile.email.snooze') }}" data-email-snooze>
            @csrf
            <button type="submit" class="btn btn-secondary btn-sm">Remind me later</button>
        </form>
    </div>
</section>
<script>
    document.querySelector('[data-email-snooze]')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.currentTarget;
        try {
            await fetch(form.action, {method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name=_token]').value}});
        } catch (_) { /* hide anyway; it reappears next visit if the snooze was not saved */ }
        form.closest('[data-email-link-banner]')?.remove();
    });
</script>
@endif
