<?php

namespace App\Filament\Support;

use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;

trait GeneratesSessionPageUrls
{
    #[Unexposed]
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        unset($parameters['tenant']);

        return parent::getUrl($parameters, $isAbsolute, $panel ?? 'admin', null, $shouldGuessMissingParameters, $configuration);
    }
}
