<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PostResource\Pages;
use App\Filament\Resources\PostResource\RelationManagers\CommentsRelationManager;
use App\Filament\Support\Fields;
use App\Models\Post;
use App\Support\Media;
use App\Support\PostBody;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\Builder\Block;
use Filament\Resources\Resource;
use Filament\Schemas\Components as SchemaComponents;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Blog posts. The article body is a list of typed blocks edited with a block
 * builder. The site stores blocks flat ({type, text, …}); Filament's builder
 * keeps each block's fields under `data`, so the Create/Edit pages convert
 * with toBuilder() / fromBuilder().
 */
class PostResource extends Resource
{
    protected static ?string $model = Post::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-newspaper';

    protected static string|\UnitEnum|null $navigationGroup = 'Blog';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'title';

    /** @param  array<int, array<string, mixed>>|null  $blocks */
    public static function toBuilder(?array $blocks): array
    {
        return collect($blocks ?? [])
            ->map(fn (array $block) => ['type' => $block['type'] ?? 'p', 'data' => Arr::except($block, 'type')])
            ->all();
    }

    /** @param  array<int|string, array<string, mixed>>|null  $state */
    public static function fromBuilder(?array $state): array
    {
        return collect($state ?? [])
            ->values()
            ->map(fn (array $item) => ['type' => $item['type']] + ($item['data'] ?? []))
            // Paragraphs from the rich editor: plain text unless they carry formatting.
            ->map(fn (array $block) => $block['type'] === 'p' && isset($block['text']) ? ['text' => \App\Support\RichText::storedParagraph($block['text'])] + $block : $block)
            ->all();
    }

    private static function preview(string $label, ?array $state, string $field = 'text'): string
    {
        $text = is_string($state[$field] ?? null) ? Str::limit(strip_tags($state[$field]), 70) : '';

        return $text === '' ? $label : $label.' — '.$text;
    }

    private static function blocks(): array
    {
        $tone = Fields::tone('tone', 'Colour');

        return [
            Block::make('p')->label(fn (?array $state) => self::preview('Paragraph', $state))->icon('heroicon-o-bars-3-bottom-left')
                ->schema([
                    // Bold, italic and links inside a paragraph. Select text, then use the toolbar
                    // (or Ctrl/Cmd + K for a link).
                    Forms\Components\RichEditor::make('text')->hiddenLabel()->required()
                        ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['undo', 'redo']])
                        ->fileAttachments(false),
                ]),
            Block::make('rich')->label(fn (?array $state) => self::preview('Rich text', $state, 'html'))->icon('heroicon-o-document-text')
                ->schema([
                    // A free-form run of text — paste straight from Word or Google Docs and the
                    // headings, lists, bold text and links come with it.
                    Forms\Components\RichEditor::make('html')->hiddenLabel()->required()
                        ->helperText('Paste from Word or Google Docs: headings, lists, bold and links are kept. Use the Image block for pictures.')
                        ->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList', 'blockquote'], ['undo', 'redo']])
                        ->fileAttachments(false),
                ]),
            Block::make('h2')->label(fn (?array $state) => self::preview('Heading', $state))->icon('heroicon-o-h2')
                ->schema([Forms\Components\TextInput::make('text')->hiddenLabel()->required()]),
            Block::make('list')->label('Bulleted list')->icon('heroicon-o-list-bullet')
                ->schema([Forms\Components\Repeater::make('items')->hiddenLabel()
                    ->simple(Forms\Components\Textarea::make('value')->rows(2)->autosize()->required())
                    ->reorderable()->addActionLabel('Add point')]),
            Block::make('steps')->label('Numbered steps')->icon('heroicon-o-numbered-list')
                ->schema([Forms\Components\Repeater::make('items')->hiddenLabel()
                    ->simple(Forms\Components\Textarea::make('value')->rows(2)->autosize()->required())
                    ->reorderable()->addActionLabel('Add step')]),
            Block::make('quote')->label(fn (?array $state) => self::preview('Pull quote', $state))->icon('heroicon-o-chat-bubble-bottom-center-text')
                ->schema([Forms\Components\Textarea::make('text')->hiddenLabel()->rows(2)->required()]),
            Block::make('stats')->label('Stat cards')->icon('heroicon-o-chart-bar')
                ->schema([Forms\Components\Repeater::make('items')->hiddenLabel()
                    ->schema([
                        Forms\Components\TextInput::make('value')->required()->placeholder('2.4×'),
                        Forms\Components\TextInput::make('label')->required(),
                        $tone,
                    ])->columns(3)->reorderable()->addActionLabel('Add stat')]),
            Block::make('image')->label(fn (?array $state) => self::preview('Image', $state, 'alt'))->icon('heroicon-o-photo')
                ->schema([
                    Fields::media('src', 'Image')->required()->columnSpanFull(),
                    Forms\Components\TextInput::make('alt')->label('Alt text')->required()->columnSpanFull(),
                    Forms\Components\TextInput::make('width')->label('Width (px)')->numeric()->required(),
                    Forms\Components\TextInput::make('height')->label('Height (px)')->numeric()->required(),
                    Forms\Components\TextInput::make('caption')->columnSpanFull(),
                ])->columns(2),
            Block::make('callout')->label(fn (?array $state) => self::preview('Call-out box', $state, 'title'))->icon('heroicon-o-megaphone')
                ->schema([
                    Forms\Components\TextInput::make('eyebrow')->required(),
                    Forms\Components\TextInput::make('title')->required(),
                    Forms\Components\TextInput::make('label')->label('Button label')->required(),
                    Forms\Components\TextInput::make('href')->label('Button link')->required()->placeholder('/contact'),
                ])->columns(2),
        ];
    }

    /**
     * One page, no tabs: write on the left, a few settings on the right.
     *
     *   - The article is a single document editor (paste from Word or Google
     *     Docs). It's saved as the site's blocks, so posts look the same as
     *     before. Posts using stat cards or call-out boxes open in the block
     *     layout instead (switch under "More options").
     *   - Slug, read time, excerpt, picture sizes and alt text fill themselves
     *     in when left empty (see PostResource::completeData()).
     */
    public static function form(Schema $schema): Schema
    {
        $simple = fn (Get $get) => ! $get('advanced');

        return $schema->components([
            SchemaComponents\Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                // ── Writing ──────────────────────────────────────────────
                SchemaComponents\Group::make()->columnSpan(['lg' => 2])->schema([
                    Forms\Components\TextInput::make('title')->hiddenLabel()->placeholder('Post title')->required()
                        ->extraInputAttributes(['style' => 'font-size: 1.5rem; font-weight: 600; line-height: 1.3'])
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Set $set, Get $get, ?string $state, string $operation) => $operation === 'create' || blank($get('slug')) ? $set('slug', Str::slug((string) $state)) : null),

                    Forms\Components\RichEditor::make('article')->hiddenLabel()
                        ->placeholder('Start writing, or paste your article from Word or Google Docs…')
                        ->helperText('Headings, bold, links, lists and quotes are kept when you paste. Add pictures with the image button.')
                        ->toolbarButtons([
                            ['bold', 'italic', 'underline', 'link'],
                            ['h2', 'h3'],
                            ['bulletList', 'orderedList', 'blockquote'],
                            ['attachFiles'],
                            ['undo', 'redo'],
                        ])
                        ->fileAttachmentsDisk('public')
                        ->fileAttachmentsDirectory('uploads/images')
                        ->fileAttachmentsVisibility('public')
                        ->extraInputAttributes(['style' => 'min-height: 32rem'])
                        ->visible($simple)
                        ->dehydrated($simple),

                    Forms\Components\Builder::make('body')->label('Article (block layout)')
                        ->blocks(self::blocks())
                        ->blockNumbers(false)
                        ->collapsible()
                        ->cloneable()
                        ->reorderableWithButtons()
                        ->addActionLabel('Add block')
                        ->visible(fn (Get $get) => (bool) $get('advanced'))
                        ->dehydrated(fn (Get $get) => (bool) $get('advanced')),
                ]),

                // ── Settings ─────────────────────────────────────────────
                SchemaComponents\Group::make()->columnSpan(['lg' => 1])->schema([
                    SchemaComponents\Section::make('Publish')->compact()->schema([
                        Forms\Components\Toggle::make('is_published')->label('Published')->default(false)
                            ->helperText('Off = saved as a draft, not on the website.'),
                        Forms\Components\DatePicker::make('published_at')->label('Date')->default(now())->native(false)->required(),
                        Forms\Components\Toggle::make('featured')->label('Feature on the blog page')
                            ->helperText('Shown as the big card at the top of /blog.'),
                    ]),

                    SchemaComponents\Section::make('Cover image')->compact()->schema([
                        Forms\Components\Placeholder::make('cover_preview')->hiddenLabel()
                            ->content(fn (Get $get) => filled($get('cover.src'))
                                ? new HtmlString('<img src="'.e(Media::absolute($get('cover.src'))).'" alt="" style="width:100%;border-radius:0.75rem;aspect-ratio:16/10;object-fit:cover">')
                                : new HtmlString('<p style="font-size:0.875rem;opacity:0.6">No cover yet. Upload one below.</p>')),
                        Fields::media('cover.src', 'Image')->hiddenLabel()->live(onBlur: true)
                            ->helperText('Use the upload button. Size is detected for you.'),
                        Forms\Components\TextInput::make('cover.alt')->label('Describe the image')->placeholder('Defaults to the post title'),
                        // Kept for covers whose size can't be read here (files that ship with the website).
                        Forms\Components\Hidden::make('cover.width'),
                        Forms\Components\Hidden::make('cover.height'),
                    ]),

                    SchemaComponents\Section::make('Details')->compact()->schema([
                        Forms\Components\Select::make('post_category_id')->label('Category')->relationship('category', 'name')->required()->native(false)
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')->required(),
                                Forms\Components\TextInput::make('slug')->required(),
                                Fields::tone('tone'),
                            ]),
                        Forms\Components\Select::make('author_id')->label('Author')->relationship('author', 'name')->native(false),
                        Forms\Components\TagsInput::make('tags')->placeholder('Add a tag')->reorderable(),
                    ]),

                    SchemaComponents\Section::make('More options')->compact()->collapsed()
                        ->description('All optional: filled in for you when left empty.')
                        ->schema([
                            Forms\Components\TextInput::make('slug')->label('Web address')->prefix('/blog/')
                                ->unique(ignoreRecord: true)->alphaDash()->helperText('Made from the title.'),
                            Forms\Components\Textarea::make('excerpt')->rows(2)->helperText('Short line for post cards. Default: the first paragraph.'),
                            Forms\Components\Textarea::make('description')->label('Search description')->rows(3)->maxLength(500)
                                ->helperText('Shown by Google. Default: the excerpt.'),
                            Forms\Components\TextInput::make('seo_title')->label('Search title')->maxLength(150)->helperText('Default: the post title.'),
                            Fields::media('og_image', 'Share image (1200 × 630)')->helperText('Default: the cover.'),
                            Forms\Components\TextInput::make('read_time')->label('Read time (minutes)')->numeric()->minValue(1)->helperText('Default: worked out from the length.'),
                            Fields::tone('cover.bg', 'Colour behind cut-out cover art')->placeholder('None')->default(null),
                            Forms\Components\Toggle::make('advanced')->label('Block layout')->live()
                                ->helperText('For stat cards and call-out boxes. Switching back keeps your text.')
                                ->afterStateUpdated(function (Set $set, Get $get, bool $state): void {
                                    if ($state) {
                                        $set('body', self::toBuilder(PostBody::fromHtml($get('article'))));

                                        return;
                                    }
                                    $blocks = self::fromBuilder($get('body'));
                                    if (! PostBody::isSimple($blocks)) {
                                        $set('advanced', true);
                                        Notification::make()->title('This post uses stat cards, call-out boxes or picture captions')
                                            ->body('Those only exist in the block layout, so it stays on. Remove them first to switch back.')
                                            ->warning()->send();

                                        return;
                                    }
                                    $set('article', PostBody::toHtml($blocks));
                                }),
                        ]),
                ]),
            ]),
        ]);
    }

    /** Loads a post into the form: the simple editor unless it needs the block layout. */
    public static function fillData(array $data): array
    {
        $blocks = $data['body'] ?? [];
        $data['advanced'] = ! PostBody::isSimple($blocks);
        $data['article'] = $data['advanced'] ? null : PostBody::toHtml($blocks);
        $data['body'] = self::toBuilder($blocks);

        return $data;
    }

    /** Saves the form: article → blocks, and fills in whatever was left empty. */
    public static function completeData(array $data): array
    {
        $blocks = ($data['advanced'] ?? false) ? self::fromBuilder($data['body'] ?? []) : PostBody::fromHtml($data['article'] ?? '');
        unset($data['article'], $data['advanced']);
        $data['body'] = $blocks;

        $data['slug'] = filled($data['slug'] ?? null) ? $data['slug'] : Str::slug((string) $data['title']);
        $data['read_time'] = filled($data['read_time'] ?? null) ? $data['read_time'] : max(1, (int) round(PostBody::words($blocks) / 220));
        $data['excerpt'] = filled($data['excerpt'] ?? null) ? $data['excerpt'] : PostBody::firstParagraph($blocks);
        $data['description'] = filled($data['description'] ?? null) ? $data['description'] : $data['excerpt'];
        $data['tags'] ??= [];

        $cover = is_array($data['cover'] ?? null) ? $data['cover'] : [];
        if (filled($cover['src'] ?? null)) {
            [$cover['width'], $cover['height']] = PostBody::size($cover['src'])
                ?? [(int) ($cover['width'] ?? 0) ?: 1600, (int) ($cover['height'] ?? 0) ?: 900];
            $cover['alt'] = filled($cover['alt'] ?? null) ? $cover['alt'] : $data['title'];
            $data['cover'] = $cover;
        } else {
            $data['cover'] = null;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('cover_url')->label('')
                    ->state(fn (Post $record) => Media::absolute($record->cover['src'] ?? null))
                    ->imageHeight(40)->extraImgAttributes(['class' => 'rounded-md object-cover']),
                Tables\Columns\TextColumn::make('title')->searchable()->weight('bold')->wrap()
                    ->description(fn (Post $record) => $record->author?->name),
                Tables\Columns\TextColumn::make('category.name')->badge(),
                Tables\Columns\TextColumn::make('published_at')->date()->sortable()->label('Date'),
                Tables\Columns\TextColumn::make('comments_count')->counts('comments')->label('Comments'),
                Tables\Columns\IconColumn::make('featured')->boolean(),
                Tables\Columns\ToggleColumn::make('is_published')->label('Published'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')->relationship('category', 'name'),
                Tables\Filters\SelectFilter::make('author')->relationship('author', 'name'),
                Tables\Filters\TernaryFilter::make('is_published')->label('Published'),
            ])
            ->recordActions([Actions\EditAction::make()])
            ->toolbarActions([Actions\BulkActionGroup::make([Actions\DeleteBulkAction::make()])])
            ->defaultSort('published_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [CommentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosts::route('/'),
            'create' => Pages\CreatePost::route('/create'),
            'edit' => Pages\EditPost::route('/{record}/edit'),
        ];
    }
}
