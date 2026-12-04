<?php

namespace App\Filament\Resources\FooterBadgeResource\Pages;

use App\Filament\Resources\FooterBadgeResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListFooterBadges extends ListRecords
{
    protected static string $resource = FooterBadgeResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
