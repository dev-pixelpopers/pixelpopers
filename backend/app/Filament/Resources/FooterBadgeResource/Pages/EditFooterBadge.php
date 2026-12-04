<?php

namespace App\Filament\Resources\FooterBadgeResource\Pages;

use App\Filament\Resources\FooterBadgeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditFooterBadge extends EditRecord
{
    protected static string $resource = FooterBadgeResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
