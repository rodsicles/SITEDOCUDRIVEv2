<?php

namespace Tests\Feature;

use App\Mail\EmailConfirmationMail;
use App\Mail\PasswordResetLinkMail;
use App\Mail\SystemNotificationMail;
use App\Models\DashboardLog;
use App\Models\Notification;
use App\Models\PasswordResetRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\DueReminderService;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $username): User
    {
        return User::where('username', $username)->with('employee', 'role')->firstOrFail();
    }

    private function confirm(User $user, string $email): User
    {
        $user->forceFill(['email' => $email])->save();
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->fresh();
    }

    public function test_changing_email_unconfirms_it_and_sends_a_confirmation_link(): void
    {
        Mail::fake();
        $faculty = $this->confirm($this->fixture('faculty'), 'old@example.com');

        $this->actingAs($faculty)->post(route('profile.update'), ['email' => 'new@example.com'])->assertSessionHas('success');

        $faculty->refresh();
        $this->assertSame('pending', $faculty->emailStatus());
        Mail::assertSent(EmailConfirmationMail::class, fn ($mail) => $mail->hasTo('new@example.com'));
    }

    public function test_confirmation_link_confirms_only_the_current_email(): void
    {
        $binding = app(\App\Services\EmailBindingService::class);
        $faculty = $this->fixture('faculty');
        $faculty->forceFill(['email' => 'me@example.com'])->save();
        $future = now()->addHour()->getTimestamp();
        $forOther = route('email-binding.verify', ['user' => $faculty->id, 'expires' => $future, 'hash' => $binding->codeFor($faculty->id, $future, 'other@example.com')]);
        $past = now()->subMinute()->getTimestamp();
        $expired = route('email-binding.verify', ['user' => $faculty->id, 'expires' => $past, 'hash' => $binding->codeFor($faculty->id, $past, 'me@example.com')]);
        $tampered = route('email-binding.verify', ['user' => $faculty->id, 'expires' => $future + 999, 'hash' => $binding->codeFor($faculty->id, $future, 'me@example.com')]);

        foreach ([$forOther, $expired, $tampered, url('/email/confirm/'.$faculty->id.'/oldformat?expires=1&signature=x')] as $bad) {
            $this->get($bad)->assertRedirect(route('login'))->assertSessionHasErrors('email');
        }
        $this->assertSame('pending', $faculty->fresh()->emailStatus());

        // Works over https regardless of what scheme generated it (Cloud proxy), signed in or out.
        $url = $binding->confirmationUrl($faculty);
        $this->actingAs($faculty)->get(str_replace('http://', 'https://', $url))->assertRedirect(route('profile.edit'));
        $this->assertSame('linked', $faculty->fresh()->emailStatus());
    }

    public function test_notifications_are_emailed_only_to_confirmed_active_addresses(): void
    {
        Mail::fake();
        $linked = $this->confirm($this->fixture('faculty'), 'linked@example.com');
        $pending = $this->fixture('coordinator');
        $pending->forceFill(['email' => 'pending@example.com'])->save();

        $queued = app(EmailNotificationService::class)->send([$linked->id, $pending->id], 'Document requested: Syllabus', 'Please submit.', '/document-requests');

        $this->assertSame(1, $queued);
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('linked@example.com') && str_starts_with($mail->actionUrl, 'http'));
        Mail::assertNotQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('pending@example.com'));
    }

    public function test_forgot_password_emails_a_one_time_link_to_confirmed_accounts(): void
    {
        Mail::fake();
        $faculty = $this->confirm($this->fixture('faculty'), 'reset@example.com');
        $token = null;

        $this->post(route('password.forgot.submit'), ['username' => $faculty->username])->assertSessionHas('success');
        Mail::assertSent(PasswordResetLinkMail::class, function ($mail) use (&$token) {
            $token = basename(parse_url($mail->resetUrl, PHP_URL_PATH));

            return $mail->hasTo('reset@example.com');
        });
        $this->assertSame(0, PasswordResetRequest::where('user_id', $faculty->id)->count());

        $this->get(route('password.email-reset.show', $token))->assertOk();
        $this->post(route('password.email-reset.update', $token), ['password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertRedirect(route('login'));

        $faculty->refresh();
        $this->assertTrue(Hash::check('brand-new-pass', $faculty->password));
        $this->assertFalse($faculty->must_change_password);
        $this->assertTrue(DashboardLog::where('activity_type', 'password_reset_by_email')->where('user_id', $faculty->id)->exists());
        // The link works once.
        $this->get(route('password.email-reset.show', $token))->assertRedirect(route('password.forgot.show'));
    }

    public function test_forgot_password_without_confirmed_email_uses_the_dean_admin_queue(): void
    {
        Mail::fake();
        $faculty = $this->fixture('faculty');

        $this->post(route('password.forgot.submit'), ['username' => $faculty->username])->assertSessionHas('success');

        Mail::assertNotSent(PasswordResetLinkMail::class);
        $this->assertTrue(PasswordResetRequest::where('user_id', $faculty->id)->pending()->exists());
    }

    public function test_due_reminders_go_out_three_days_and_one_day_before_only_once(): void
    {
        Mail::fake();
        $faculty = $this->confirm($this->fixture('faculty'), 'due@example.com');
        $dean = $this->fixture('dean');
        $base = ['assigned_by' => $dean->id, 'assigned_to' => $faculty->id, 'status' => 'Pending'];
        Task::create($base + ['task_title' => 'Due in three', 'due_date' => now()->addDays(3)->toDateString()]);
        Task::create($base + ['task_title' => 'Due in two', 'due_date' => now()->addDays(2)->toDateString()]);
        Task::create(['status' => 'Completed'] + $base + ['task_title' => 'Already done', 'due_date' => now()->addDay()->toDateString()]);

        $service = app(DueReminderService::class);
        $this->assertSame(1, $service->sendDue()['tasks']);
        $this->assertSame(0, $service->sendDue()['tasks']);

        $this->assertTrue(Notification::where('user_id', $faculty->id)->where('message', 'like', '%Due in three%')->exists());
        $this->assertFalse(Notification::where('user_id', $faculty->id)->where('message', 'like', '%Already done%')->exists());
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('due@example.com'));
    }

    public function test_dashboard_banner_and_dean_email_status_filter(): void
    {
        $faculty = $this->fixture('faculty');
        $this->actingAs($faculty)->get(route('faculty.dashboard'))->assertSee('Link your email');

        $this->post(route('profile.email.snooze'))->assertRedirect();
        $this->get(route('faculty.dashboard'))->assertDontSee('Link your email');

        $this->confirm($faculty, 'listed@example.com');
        $this->actingAs($this->fixture('dean'))->get(route('dean.employees', ['email' => 'linked']))
            ->assertOk()->assertSee('Email linked')->assertDontSee('listed@example.com');
    }
}
