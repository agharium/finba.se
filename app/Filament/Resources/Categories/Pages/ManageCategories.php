<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Concerns\ConfiguresMobileCreateFab;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Support\ActiveFinancialAccount;
use App\Models\Category;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCategories extends ManageRecords
{
    use ConfiguresMobileCreateFab;

    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->withMobileCreateFab(
                CreateAction::make()
                    ->color('info')
                    ->using(fn (array $data): Category => ActiveFinancialAccount::context()->createRecord(Category::class, $data)),
            ),
        ];
    }

    public function getExtraBodyAttributes(): array
    {
        return $this->mobileFabBodyAttributes('finba-categories-page');
    }
}
