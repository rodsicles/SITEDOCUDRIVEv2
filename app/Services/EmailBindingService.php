<?php

namespace App\Services;

use App\Mail\EmailConfirmationMail;
use App\Models\DashboardLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/** Binds an account to an email the owner confirmed through an HMAC-protected link. */
class EmailBindingService
{
    public const LINK_HOURS = 24;

    public const SNOOZE_DAYS = 7;

    /**
     * Link carries the account, expiry, and an HMAC (APP_KEY) over account + expiry + email.
     * Verified in the controller, so it does not depend on the scheme/host/query string the
     * app sees behind Laravel Cloud's proxy (URL-signature checks returned 403 there).
     */
    public function confirmationUrl(User $user): string
    {
        $expires = now()->addHours(self::LINK_HOURS)->getTimestamp();

        return url(route('email-binding.verify', [
            'user' => $user->id,
            'expires' => $expires,
            'hash' => $this->codeFor($user->id, $expires, (string) $user->email),
        ], false));
    }

    /** Sends the confirmation link now; false when there is no email or the mailer failed. */
    public function sendConfirmation(User $user): bool
    {
        if (blank($user->email) || $user->hasConfirmedEmail()) {
            return false;
        }

        try {
            Mail::to($user->email)->send(new EmailConfirmationMail($this->confirmationUrl($user), EmailNotificationService::displayName($user)));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Email confirmation could not be sent', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public const CONFIRMED = 'confirmed';

    public const EXPIRED = 'expired';

    public const INVALID = 'invalid';

    /** Confirms the email when the link is unexpired and still matches the account's current email. */
    public function confirm(User $user, int $expires, string $hash): string
    {
        if (blank($user->email) || !hash_equals($this->codeFor($user->id, $expires, (string) $user->email), $hash)) {
            return self::INVALID;
        }
        if ($expires < now()->getTimestamp()) {
            return self::EXPIRED;
        }

        if (!$user->hasConfirmedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
            DashboardLog::create([
                'user_id' => $user->id,
                'activity' => 'Confirmed account email for notifications',
                'activity_type' => 'email_confirmed',
                'visibility' => 'own',
            ]);
        }

        return self::CONFIRMED;
    }

    /** Dashboard banner: show until the email is confirmed, unless snoozed. */
    public function shouldPrompt(User $user): bool
    {
        if ($user->hasConfirmedEmail()) {
            return false;
        }

        $until = $user->email_prompt_snoozed_until;

        return !$until || $until->isPast();
    }

    public function snooze(User $user): void
    {
        if (Schema::hasColumn('users', 'email_prompt_snoozed_until')) {
            $user->forceFill(['email_prompt_snoozed_until' => now()->addDays(self::SNOOZE_DAYS)])->save();
        }
    }

    public const STATUSES = ['linked', 'pending', 'none'];

    /** Constrain a users query to one binding status (matches User::emailStatus()). */
    public static function filterUsers($query, string $status)
    {
        return match ($status) {
            'linked' => $query->whereNotNull('email')->where('email', '!=', '')->whereNotNull('email_verified_at'),
            'pending' => $query->whereNotNull('email')->where('email', '!=', '')->whereNull('email_verified_at'),
            'none' => $query->where(fn ($q) => $q->whereNull('email')->orWhere('email', '')),
            default => $query,
        };
    }

    /**
     * Counts per status for an Employee query (already scoped by the caller).
     * @return array{linked: int, pending: int, none: int, total: int}
     */
    public static function employeeCounts($employeeQuery): array
    {
        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = (clone $employeeQuery)->whereHas('user', fn ($q) => self::filterUsers($q, $status))->count();
        }

        return $counts + ['total' => array_sum($counts)];
    }

    /** Same as employeeCounts() for a User query. */
    public static function userCounts($userQuery): array
    {
        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = self::filterUsers(clone $userQuery, $status)->count();
        }

        return $counts + ['total' => array_sum($counts)];
    }

    /** e.g. j***n@gmail.com — shown on Forgot Password without exposing the address. */
    public static function mask(?string $email): string
    {
        if (blank($email) || !str_contains($email, '@')) {
            return 'your email';
        }
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_strlen($local) <= 2 ? mb_substr($local, 0, 1) : mb_substr($local, 0, 1).'***'.mb_substr($local, -1);

        return $visible.(mb_strlen($local) <= 2 ? '***' : '').'@'.$domain;
    }

    /** HMAC so the link cannot be forged or reused for a different email or expiry. */
    public function codeFor(int $userId, int $expires, string $email): string
    {
        return hash_hmac('sha256', $userId.'|'.$expires.'|'.mb_strtolower(trim($email)), (string) config('app.key'));
    }
}
