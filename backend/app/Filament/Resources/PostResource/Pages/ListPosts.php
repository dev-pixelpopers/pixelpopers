<?php

namespace App\Filament\Resources\PostResource\Pages;

use App\Filament\Resources\PostResource;
use App\Models\Post;
use App\Models\PostCategory;
use App\Models\TeamMember;
use App\Support\DocxImporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ListPosts extends ListRecords
{
    protected static string $resource = PostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('importWord')
                ->label('Import from Word')
                ->icon('heroicon-o-document-arrow-up')
                ->color('gray')
                ->modalHeading('Import a post from a Word document')
                ->modalDescription('Upload a .docx and it becomes a draft post: the first bold line or Title becomes the post title, bold lines and Word headings become section headings, bullet and numbered lists, links, bold and italic text and pictures come across. Lines starting “Meta Title:”, “Meta Description:” or “Slug:” fill those fields. You can check everything before publishing.')
                ->schema([
                    Forms\Components\FileUpload::make('file')
                        ->label('Word document (.docx)')
                        ->disk('local')
                        ->directory('imports')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                        ->maxSize(20480)
                        ->required(),
                    Forms\Components\Select::make('post_category_id')->label('Category')
                        ->options(fn () => PostCategory::orderBy('name')->pluck('name', 'id'))->required()->native(false),
                    Forms\Components\Select::make('author_id')->label('Author')
                        ->options(fn () => TeamMember::orderBy('name')->pluck('name', 'id'))->native(false),
                    Forms\Components\Toggle::make('plain_dashes')->label('Replace long dashes (— –) with a simple hyphen (-)')->default(true),
                    Forms\Components\Toggle::make('publish')->label('Publish straight away')->helperText('Off: saved as a draft so you can review it first.')->default(false),
                ])
                ->modalSubmitActionLabel('Import')
                ->action(function (array $data) {
                    $path = Storage::disk('local')->path($data['file']);
                    try {
                        $post = (new DocxImporter)->import($path, (bool) $data['plain_dashes']);
                    } catch (Throwable $e) {
                        Notification::make()->title('Couldn’t read that document')->body($e->getMessage())->danger()->send();

                        return null;
                    } finally {
                        Storage::disk('local')->delete($data['file']);
                    }

                    $title = $post['title'] ?: Str::of(pathinfo($data['file'], PATHINFO_FILENAME))->replace(['-', '_'], ' ')->title()->toString();
                    $slug = $base = $post['slug'] ?: Str::slug($title);
                    for ($i = 2; Post::where('slug', $slug)->exists(); $i++) {
                        $slug = "$base-$i";
                    }

                    $record = Post::create([
                        'title' => $title,
                        'slug' => $slug,
                        'post_category_id' => $data['post_category_id'],
                        'author_id' => $data['author_id'] ?? null,
                        'published_at' => now(),
                        'read_time' => $post['read_time'],
                        'excerpt' => $post['excerpt'],
                        'description' => $post['description'] ?? $post['excerpt'],
                        'seo_title' => $post['seo_title'],
                        'tags' => [],
                        'body' => $post['body'],
                        'is_published' => (bool) $data['publish'],
                    ]);

                    Notification::make()
                        ->title('Post imported')
                        ->body(count($post['body']).' blocks from the document. Add a cover image, check it over, then publish.')
                        ->success()
                        ->send();

                    return redirect(PostResource::getUrl('edit', ['record' => $record]));
                }),
            Actions\CreateAction::make(),
        ];
    }
}
