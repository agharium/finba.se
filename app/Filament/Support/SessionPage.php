<?php

namespace App\Filament\Support;

use Filament\Pages\Page;

abstract class SessionPage extends Page
{
    use GeneratesSessionPageUrls;
}
