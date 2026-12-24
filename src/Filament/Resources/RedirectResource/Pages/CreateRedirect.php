<?php

namespace VanOns\FilamentRedirects\Filament\Resources\RedirectResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use VanOns\FilamentRedirects\Filament\Resources\RedirectResource;
use VanOns\FilamentRedirects\Helpers\RedirectHelper;

class CreateRedirect extends CreateRecord
{
    protected static string $resource = RedirectResource::class;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (!RedirectHelper::scopesEnabled()) {
            return $data;
        }

        return [...$data, 'scope' => RedirectHelper::currentScope()];
    }
}
