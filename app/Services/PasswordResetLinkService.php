<?php

namespace App\Services;

use App\Mail\PasswordResetLinkMail;
use App\Models\DashboardLog;
use App\Models\Notification;
use App\Models\PasswordResetLink;
use App\Models\PasswordResetRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Self-service password reset for accounts with a confirmed email. Accounts without
 * one (or when the email cannot be sent) keep using the Dean/Admin request queue.
 */
class PasswordResetLinkService
{
    public const MINUTES = 60;

    public function canUseEmail(?User $user): bool
    {
        return $user && $user->status === 'Active' && $user->hasConfirmedEmail() && Schema::hasTable('password_reset_links');
    }

    /** Creates a fresh link and emails it now. False when sending failed (caller falls back). */
    public function sendLink(User $user, ?string $ip = null): bool
    {
        $token = Str::random(64);
        PasswordResetLink::where('user_id', $user->id)->whereNull('used_at')->delete();
        $link = PasswordResetLink::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::MINUTES),
            'requested_ip' => $ip,
        ]);

        try {
            Mail::to($user->email)->send(new PasswordResetLinkMail(
                route('password.email-reset.show', $token),
                EmailNotificationService::displayName($user),
                self::MINUTES,
            ));
        } catch (\Throwable $e) {
            $link->delete();
            Log::warning('Password reset email could not be sent', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }

        DashboardLog::create([
            'user_id' => $user->id,
            'activity' => 'Password reset link emailed to '.$user->username,
            'activity_type' => 'password_reset_link_sent',
            'visibility' => 'dean',
            'ip_address' => $ip,
        ]);

        return true;
    }

    public function findValid(string $token): ?PasswordResetLink
    {
        if (!Schema::hasTable('password_reset_links')) {
            return null;
        }

        $link = PasswordResetLink::with('user')->where('token_hash', hash('sha256', $token))->first();

        return $link && $link->used_at === null && $link->expires_at->isFuture() && $link->user?->status === 'Active'
            ? $link
            : null;
    }

    public function reset(PasswordResetLink $link, string $password, ?string $ip = null): void
    {
        $user = $link->user;

        DB::transaction(function () use ($link, $user, $password, $ip) {
            $user->update([
                'password' => $password,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]);
            $link->update(['used_at' => now()]);
            PasswordResetLink::where('user_id', $user->id)->whereNull('used_at')->delete();
            // A self-service reset settles any pending Dean/Admin request.
            PasswordResetRequest::where('user_id', $user->id)->pending()
                ->update(['status' => PasswordResetRequest::STATUS_EXPIRED]);

            DashboardLog::create([
                'user_id' => $user->id,
                'activity' => 'Password reset by email link: '.$user->username,
                'activity_type' => 'password_reset_by_email',
                'visibility' => 'dean',
                'ip_address' => $ip,
            ]);

            app(EmailNotificationService::class)->mirror(Notification::create([
                'user_id' => $user->id,
                'message' => 'Your password was changed using an email reset link. If this was not you, contact the Dean or Admin right away.',
                'tone' => Notification::TONE_DANGER,
            ]), 'Your password was changed', EmailNotificationService::lines(
                'The password of your SITE DocuDrive account was changed on '.EmailNotificationService::when(now()).' using an email reset link.',
                'If you made this change, no further action is needed.',
                'If you did not make this change, please contact the Dean or the Admin right away.',
            ));
        });
    }
}
