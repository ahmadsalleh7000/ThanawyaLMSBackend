<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signs API clients in and out.
 *
 * Requests from the SPA in cookie mode (SANCTUM_SPA_COOKIES=true and an origin listed
 * in SANCTUM_STATEFUL_DOMAINS) arrive with a session: they get an HTTP-only session
 * cookie and CSRF protection, and never see a token. Every other client, such as the
 * mobile app, gets a Sanctum personal access token as before.
 */
class ApiSessionService
{
    /** Returns a plain-text token for token clients, or null when a session was started. */
    public function start(Request $request, User $user): ?string
    {
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return null;
        }

        return $user->createToken($request->string('device_name', 'web')->toString())->plainTextToken;
    }

    public function end(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($request->hasSession()) {
            // No remember-me for the API; this ends the session without rewriting the user row.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /** After a password change: sign the user out everywhere except the current token or session. */
    public function endOthers(Request $request, User $user): void
    {
        $token = $request->user()?->currentAccessToken();
        $user->tokens()
            ->when($token instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($token->id))
            ->delete();

        $keep = null;
        if ($request->hasSession()) {
            $request->session()->regenerate(true);
            $keep = $request->session()->getId();
        }
        $this->deleteSessions($user, $keep);
    }

    /** Deactivation or password reset: sign the user out everywhere. */
    public function endAll(User $user): void
    {
        $user->tokens()->delete();
        $this->deleteSessions($user);
    }

    private function deleteSessions(User $user, ?string $except = null): void
    {
        // shortcut: only the database driver can find sessions by user. With other drivers a
        // deactivated account is still refused by the `active` middleware on every request.
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($except, fn ($query) => $query->where('id', '!=', $except))
            ->delete();
    }
}
