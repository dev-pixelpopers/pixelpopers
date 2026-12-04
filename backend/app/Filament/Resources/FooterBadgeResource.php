<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FooterBadgeResource\Pages;
use App\Filament\Support\Fields;
use App\Models\FooterBadge;
use App\Support\Media;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components as SchemaComponents;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

/** Review and award badges shown in the website footer, in this order. */
class FooterBadgeResource extends Resource
{
    protected static ?string $model = FooterBadge::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Footer badges';

    protected static ?string $modelLabel = 'footer badge';

    protected static ?int $navigationSort = 7;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            SchemaComponents\Section::make()->columns(2)->schema([
                Forms\Components\TextInput::make('name')->required()
                    ->helperText('E.g. “Reviewed on Clutch”. Used as the image’s description, and shown as a small pill until an image is uploaded.'),
                Forms\Components\Toggle::make('is_published')->label('Shown')->default(true)->inline(false),
                Fields::media('image', 'Badge image')->columnSpanFull()
                    ->helperText('The official badge from the review site (Clutch, Trustpilot, Google…). SVG or PNG with a transparent background reads best on the dark footer.'),
                Forms\Components\TextInput::make('url')->label('Link')->url()
                    ->helperText('Your profile or review page. Leave empty for a badge that isn’t a link.'),
                Forms\Components\TextInput::make('height')->label('Height on the website (px)')->numeric()->minValue(24)->maxValue(120)->default(56)
                    ->helperText('Width follows the image.'),
                Forms\Components\Toggle::make('new_tab')->label('Open the link in a new tab')->default(true),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image_url')->label('')
                    ->state(fn (FooterBadge $record) => $record->image ? Media::absolute($record->image) : null)
                    ->imageHeight(32)->extraImgAttributes(['class' => 'bg-gray-900 p-1 rounded']),
                Tables\Columns\TextColumn::make('name')->searchable()->weight('bold'),
                Tables\Columns\TextColumn::make('url')->label('Link')->limit(40)->placeholder('—'),
                Tables\Columns\ToggleColumn::make('is_published')->label('Shown'),
            ])
            ->recordActions([Actions\EditAction::make()])
            ->toolbarActions([Actions\BulkActionGroup::make([Actions\DeleteBulkAction::make()])])
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->paginated(false);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFooterBadges::route('/'),
            'create' => Pages\CreateFooterBadge::route('/create'),
            'edit' => Pages\EditFooterBadge::route('/{record}/edit'),
        ];
    }
}
