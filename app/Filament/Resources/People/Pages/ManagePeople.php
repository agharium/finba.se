<?php

namespace App\Filament\Resources\People\Pages;

use App\Filament\Concerns\ConfiguresMobileCreateFab;
use App\Filament\Resources\People\PersonResource;
use App\Models\Person;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePeople extends ManageRecords
{
    use ConfiguresMobileCreateFab;

    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->withMobileCreateFab(
                CreateAction::make()
                    ->color('info')
                    ->using(fn (array $data): Person => PersonResource::createPerson($data)),
            ),
        ];
    }

    public function getExtraBodyAttributes(): array
    {
        return $this->mobileFabBodyAttributes('finba-people-page');
    }
}
