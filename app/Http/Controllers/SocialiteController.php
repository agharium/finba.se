<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;

class SocialiteController extends Controller
{
    public function redirect(string $provider)
    {
        abort_unless($provider === 'google', 404);

        return Socialite::driver($provider)->redirect();
    }

    public function callback(string $provider)
    {
        abort_unless($provider === 'google', 404);

        $socialUser = Socialite::driver($provider)->user();
        abort_unless($socialUser->getEmail() && ($socialUser->user['verified_email'] ?? false) === true, 403);

        $user = User::firstWhere('email', $socialUser->getEmail());

        if ($user) {
            $existingProvider = $user->providers()
                ->where('provider', $provider)
                ->where('provider_id', $socialUser->getId())
                ->first();

            if (! $existingProvider) {
                $user->providers()->create([
                    'provider' => $provider,
                    'provider_id' => $socialUser->getId(),
                ]);

                // if (! $user->avatar) {
                $user->update([
                    'avatar' => $socialUser->getAvatar(),
                ]);
                // }
            }
        } else {
            $user = User::create([
                'name' => $socialUser->getName(),
                'email' => $socialUser->getEmail(),
                'avatar' => $socialUser->getAvatar(),
                'email_verified_at' => now(),
            ]);

            $user->providers()->create([
                'provider' => $provider,
                'provider_id' => $socialUser->getId(),
            ]);
        }

        Auth::login($user, true);

        return redirect()->intended('/');
    }
}
