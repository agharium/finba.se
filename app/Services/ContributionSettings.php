<?php

namespace App\Services;

use App\Models\User;

class ContributionSettings
{
    public static function for(User $user): array
    {
        $legacy = (bool) ($user->settings['tither'] ?? false);

        return array_replace([
            'enabled' => $legacy,
            'tithes' => $legacy,
            'offerings' => $legacy,
            'firstfruits' => $legacy,
            'offering_goal' => $legacy,
        ], $user->settings['contributions'] ?? []);
    }

    public static function tracksBase(User $user): bool
    {
        $settings = self::for($user);

        return $settings['enabled'] && ($settings['tithes'] || $settings['firstfruits']
            || ($settings['offerings'] && $settings['offering_goal']));
    }

    public static function merge(User $user, array $input): array
    {
        $settings = self::for($user);
        $keys = ['enabled'];

        if ($input['enabled'] ?? $settings['enabled']) {
            array_push($keys, 'tithes', 'offerings', 'firstfruits');

            if ($input['offerings'] ?? $settings['offerings']) {
                $keys[] = 'offering_goal';
            }
        }

        foreach ($keys as $key) {
            if (array_key_exists($key, $input)) {
                $settings[$key] = validator([$key => $input[$key]], [$key => 'boolean'])->validate()[$key];
                $settings[$key] = (bool) $settings[$key];
            }
        }

        return $settings;
    }
}
