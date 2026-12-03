<?php

namespace App\Services;

use App\Models\FinancialAccount;

class ContributionSettings
{
    public static function for(FinancialAccount $owner): array
    {
        return array_replace([
            'enabled' => false,
            'tithes' => false,
            'offerings' => false,
            'firstfruits' => false,
            'offering_goal' => false,
        ], $owner->settings['contributions'] ?? []);
    }

    public static function save(FinancialAccountContext $context, array $input): void
    {
        $context->write(function () use ($context, $input): void {
            $account = $context->account->fresh();
            $settings = $account->settings ?? [];
            $settings['contributions'] = self::merge($account, $input);
            $account->update(['settings' => $settings]);
        }, master: true);
    }

    public static function tracksBase(FinancialAccount $owner): bool
    {
        $settings = self::effectiveFor($owner);

        return $settings['tithes'] || $settings['offering_goal'];
    }

    public static function effectiveFor(FinancialAccount $owner): array
    {
        $settings = self::for($owner);
        $settings['tithes'] = $settings['enabled'] && $settings['tithes'];
        $settings['offerings'] = $settings['enabled'] && $settings['offerings'];
        $settings['firstfruits'] = $settings['tithes'] && $settings['firstfruits'];
        $settings['offering_goal'] = $settings['offerings'] && $settings['offering_goal'];

        return $settings;
    }

    public static function merge(FinancialAccount $owner, array $input): array
    {
        $settings = self::for($owner);
        $keys = ['enabled'];

        if ($input['enabled'] ?? $settings['enabled']) {
            array_push($keys, 'tithes', 'offerings');

            if ($input['tithes'] ?? $settings['tithes']) {
                $keys[] = 'firstfruits';
            }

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
