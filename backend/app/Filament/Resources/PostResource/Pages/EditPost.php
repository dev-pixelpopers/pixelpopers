<?php

namespace App\Filament\Resources\PostResource\Pages;

use App\Filament\Resources\PostResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPost extends EditRecord
{
    protected static string $resource = PostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('view')->label('View on website')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')
                ->url(fn () => rtrim((string) config('app.frontend_url'), '/').'/blog/'.$this->record->slug, shouldOpenInNewTab: true)
                ->visible(fn () => $this->record->is_published),
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return PostResource::fillData($data);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PostResource::completeData($data);
    }
}
