<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailBindingService;
use Illuminate\Http\Request;

/** Confirm, resend, and snooze the account-email binding. */
class EmailBindingController extends Controller
{
    public function __construct(private readonly EmailBindingService $binding) {}

    /** Link from the confirmation email; works whether or not the user is signed in. */
    public function verify(Request $request, int $user, int $expires, string $hash)
    {
        $account = User::find($user);
        $result = $account && $account->status === 'Active'
            ? $this->binding->confirm($account, $expires, $hash)
            : EmailBindingService::INVALID;

        return match ($result) {
            EmailBindingService::CONFIRMED => $this->finish(true, 'Email confirmed. You will now receive SITE DocuDrive notifications at this address.'),
            EmailBindingService::EXPIRED => $this->finish(false, 'This confirmation link has expired. Use "Resend confirmation link" on your profile to get a new one.'),
            default => $this->finish(false, 'This confirmation link is not valid for the email currently on the account. Use "Resend confirmation link" on your profile to get a new one.'),
        };
    }

    /** Old-format links (before the fix) cannot be verified any more. */
    public function outdated()
    {
        return $this->finish(false, 'This confirmation link is out of date. Use "Resend confirmation link" on your profile and open the newest email.');
    }

    public function resend(Request $request)
    {
        $user = $request->user();
        if ($user->hasConfirmedEmail()) {
            return back()->with('success', 'Your email is already confirmed.');
        }
        if (blank($user->email)) {
            return redirect()->route('profile.edit')->with('error', 'Add an email address to your profile first.');
        }

        return $this->binding->sendConfirmation($user)
            ? back()->with('success', 'Confirmation link sent. Check your inbox (and spam folder).')
            : back()->with('error', 'The confirmation email could not be sent right now. Please try again later.');
    }

    public function snooze(Request $request)
    {
        $this->binding->snooze($request->user());

        return $request->expectsJson() ? response()->json(['ok' => true]) : back();
    }

    /** Signed in → profile (shows the badge). Signed out → login with the message. */
    private function finish(bool $ok, string $message)
    {
        if (auth()->check()) {
            return redirect()->route('profile.edit')->with($ok ? 'success' : 'error', $message);
        }

        return $ok
            ? redirect()->route('login')->with('success', $message)
            : redirect()->route('login')->withErrors(['email' => $message]);
    }
}
