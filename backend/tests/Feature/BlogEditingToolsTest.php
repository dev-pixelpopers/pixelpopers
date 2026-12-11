<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\PostResource\Pages\ListPosts;
use App\Models\Post;
use App\Models\PostCategory;
use App\Models\User;
use App\Support\DocxImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

/** Rich text in posts, the Word import and the "Replace dashes" tool. */
class BlogEditingToolsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_rich_text_is_cleaned_and_served(): void
    {
        $post = Post::first();
        $post->update(['body' => [
            ['type' => 'p', 'text' => 'Read <a href="https://example.com" onclick="x()">this</a> <strong>now</strong><script>bad()</script>'],
            ['type' => 'rich', 'html' => '<h2 class="x">Part one</h2><p>Hello <span style="color:red">world</span></p><ul><li>One</li></ul>'],
            ['type' => 'list', 'items' => ['A <a href="javascript:alert(1)">link</a>']],
        ]]);

        $body = $this->getJson("/api/v1/posts/{$post->slug}")->assertOk()->json('data.body');
        $this->assertSame('Read <a href="https://example.com" target="_blank" rel="noopener noreferrer">this</a> <strong>now</strong>', $body[0]['text']);
        $this->assertSame('<h2>Part one</h2><p>Hello world</p><ul><li>One</li></ul>', $body[1]['html']);
        $this->assertSame('A link', $body[2]['items'][0]);
    }

    public function test_a_word_document_becomes_a_draft_post(): void
    {
        $this->actingAs(User::first());
        $path = $this->makeDocx();

        $parsed = (new DocxImporter)->import($path);
        $this->assertSame('Ten Mistakes To Avoid', $parsed['title']);
        $this->assertSame('Ten mistakes - meta', $parsed['seo_title']);
        $this->assertSame('A short description.', $parsed['description']);
        $this->assertSame([
            ['type' => 'p', 'text' => 'Intro with a <a href="https://pixelpopers.com">link</a> and <strong>bold</strong> text - plain dash.'],
            ['type' => 'h2', 'text' => '1. First mistake'],
            ['type' => 'list', 'items' => ['Point one', 'Point two']],
        ], $parsed['body']);

        $category = PostCategory::first();
        Livewire::test(ListPosts::class)
            ->callAction('importWord', data: [
                'file' => UploadedFile::fake()->createWithContent('mistakes.docx', file_get_contents($path)),
                'post_category_id' => $category->id,
                'plain_dashes' => true,
                'publish' => false,
            ])
            ->assertHasNoActionErrors();

        $post = Post::where('slug', 'ten-mistakes-to-avoid')->firstOrFail();
        $this->assertFalse($post->is_published);
        $this->assertSame('Ten mistakes - meta', $post->seo_title);
        $this->assertCount(3, $post->body);
    }

    public function test_replace_dashes_swaps_em_dashes_in_content_but_not_comments(): void
    {
        $this->actingAs(User::first());
        $post = Post::first();
        $post->update(['title' => 'Fast — and simple', 'body' => [['type' => 'p', 'text' => 'One — two']]]);
        $comment = $post->comments()->create(['name' => 'Sam', 'email' => 'sam@example.com', 'body' => 'Nice — thanks', 'is_approved' => true]);

        Livewire::test(SiteSettings::class)->callAction('replaceDashes', data: ['en' => false])->assertHasNoActionErrors();

        $post->refresh();
        $this->assertSame('Fast - and simple', $post->title);
        $this->assertSame('One - two', $post->body[0]['text']);
        $this->assertSame('Nice — thanks', $comment->fresh()->body);
    }

    public function test_a_post_is_written_in_one_simple_editor(): void
    {
        $this->actingAs(User::first());

        Livewire::test(\App\Filament\Resources\PostResource\Pages\CreatePost::class)
            ->fillForm([
                'title' => 'Why Speed Sells',
                'article' => '<p>Fast sites <strong>sell more</strong>. See <a href="https://web.dev">web.dev</a>.</p>'
                    .'<h2>Three quick wins</h2><ul><li><p>Compress images</p></li><li><p>Cache pages</p></li></ul>'
                    .'<blockquote><p>Every second counts.</p></blockquote><h3>A small note</h3><p>Plain closing line.</p>',
                'post_category_id' => PostCategory::first()->id,
                'is_published' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = Post::where('slug', 'why-speed-sells')->firstOrFail();
        $this->assertSame(['p', 'h2', 'list', 'quote', 'rich', 'p'], array_column($post->body, 'type'));
        $this->assertSame('Fast sites <strong>sell more</strong>. See <a href="https://web.dev" target="_blank" rel="noopener noreferrer">web.dev</a>.', $post->body[0]['text']);
        $this->assertSame(['Compress images', 'Cache pages'], $post->body[2]['items']);
        $this->assertSame('Plain closing line.', $post->body[5]['text']);
        $this->assertSame('Fast sites sell more. See web.dev.', $post->excerpt);
        $this->assertSame($post->excerpt, $post->description);
        $this->assertGreaterThanOrEqual(1, $post->read_time);

        // It opens again in the same simple editor.
        Livewire::test(\App\Filament\Resources\PostResource\Pages\EditPost::class, ['record' => $post->getRouteKey()])
            ->assertFormSet(['advanced' => false])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['p', 'h2', 'list', 'quote', 'rich', 'p'], array_column($post->fresh()->body, 'type'));
    }

    public function test_posts_with_stat_cards_open_in_the_block_layout(): void
    {
        $this->actingAs(User::first());
        $post = Post::all()->first(fn (Post $p) => collect($p->body)->contains('type', 'stats'));

        Livewire::test(\App\Filament\Resources\PostResource\Pages\EditPost::class, ['record' => $post->getRouteKey()])
            ->assertFormSet(['advanced' => true])
            // Switching back is refused while the post has stat cards.
            ->fillForm(['advanced' => false])
            ->assertFormSet(['advanced' => true]);
    }

    /** A tiny .docx: bold title line, meta lines, a paragraph with a link, a bold heading and a bulleted list. */
    private function makeDocx(): string
    {
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $bold = fn (string $t) => '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">'.$t.'</w:t></w:r></w:p>';
        $item = fn (string $t) => '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>'.$t.'</w:t></w:r></w:p>';
        $doc = '<?xml version="1.0" encoding="UTF-8"?><w:document '.$w.'><w:body>'
            .'<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">Meta Title: </w:t></w:r><w:r><w:t>Ten mistakes — meta</w:t></w:r></w:p>'
            .'<w:p><w:r><w:t>Meta Description: A short description.</w:t></w:r></w:p>'
            .$bold('Ten Mistakes To Avoid')
            .'<w:p><w:r><w:t xml:space="preserve">Intro with a </w:t></w:r><w:hyperlink r:id="rId9"><w:r><w:t>link</w:t></w:r></w:hyperlink><w:r><w:t xml:space="preserve"> and </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>bold</w:t></w:r><w:r><w:t xml:space="preserve"> text — plain dash.</w:t></w:r></w:p>'
            .$bold('1. First mistake')
            .$item('Point one').$item('Point two')
            .'</w:body></w:document>';
        $numbering = '<?xml version="1.0" encoding="UTF-8"?><w:numbering '.$w.'><w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="bullet"/></w:lvl></w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
        $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://pixelpopers.com" TargetMode="External"/></Relationships>';

        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $doc);
        $zip->addFromString('word/numbering.xml', $numbering);
        $zip->addFromString('word/_rels/document.xml.rels', $rels);
        $zip->close();

        return $path;
    }
}
