<?php

namespace App\Filament\Support;

use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;

abstract class SessionResource extends Resource
{
    public static function getUrl(?string $name = null, array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        unset($parameters['tenant']);

        return parent::getUrl($name, $parameters, $isAbsolute, $panel ?? 'admin', null, $shouldGuessMissingParameters, $configuration);
    }
}
