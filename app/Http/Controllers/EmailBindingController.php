<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailBindingService;
use Illuminate\Http\Request;

/** Confirm, resend, and snooze the account-email binding. */
class EmailBindingController extends Controller
{
    public function __construct(private readonly EmailBindingService $binding) {}

    /** Signed link from the confirmation email; works whether or not the user is signed in. */
    public function verify(Request $request, User $user, string $hash)
    {
        $confirmed = $user->status === 'Active' && $this->binding->confirm($user, $hash);
        $signedIn = auth()->check();
        $target = $signedIn ? redirect()->route('profile.edit') : redirect()->route('login');
        if ($confirmed) {
            return $target->with('success', 'Email confirmed. You will now receive SITE DocuDrive notifications at this address.');
        }

        $message = 'This confirmation link no longer matches the email on the account. Request a new link from your profile.';

        return $signedIn ? $target->with('error', $message) : $target->withErrors(['email' => $message]);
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
}
