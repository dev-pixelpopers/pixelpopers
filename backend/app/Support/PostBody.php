<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The blog's simple editor writes one flowing document (HTML); the website
 * stores and renders an article as blocks (p, h2, list, steps, quote, image…)
 * so each keeps its designed look. This converts between the two.
 *
 * Stat cards and call-out boxes have no equivalent in a text document, so a
 * post using them stays in the block layout (see isSimple()).
 */
class PostBody
{
    /** Block types the simple editor can show and save without losing anything. */
    private const SIMPLE = ['p', 'h2', 'list', 'steps', 'quote', 'image', 'rich'];

    /** @param  array<int, array<string, mixed>>|null  $blocks */
    public static function isSimple(?array $blocks): bool
    {
        foreach ($blocks ?? [] as $block) {
            if (! in_array($block['type'] ?? 'p', self::SIMPLE, true)) {
                return false;
            }
            // A picture caption has no place in a text document.
            if (($block['type'] ?? '') === 'image' && filled($block['caption'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<int, array<string, mixed>>|null  $blocks */
    public static function toHtml(?array $blocks): string
    {
        $text = fn ($value) => RichText::isHtml((string) $value) ? (string) $value : e((string) $value);
        $html = '';
        foreach ($blocks ?? [] as $block) {
            $html .= match ($block['type'] ?? 'p') {
                'p' => '<p>'.$text($block['text'] ?? '').'</p>',
                'h2' => '<h2>'.e(strip_tags((string) ($block['text'] ?? ''))).'</h2>',
                'list' => '<ul>'.collect($block['items'] ?? [])->map(fn ($i) => '<li><p>'.$text(is_array($i) ? ($i['value'] ?? '') : $i).'</p></li>')->implode('').'</ul>',
                'steps' => '<ol>'.collect($block['items'] ?? [])->map(fn ($i) => '<li><p>'.$text(is_array($i) ? ($i['value'] ?? '') : $i).'</p></li>')->implode('').'</ol>',
                'quote' => '<blockquote><p>'.e(strip_tags((string) ($block['text'] ?? ''))).'</p></blockquote>',
                'image' => '<img src="'.e((string) ($block['src'] ?? '')).'" alt="'.e((string) ($block['alt'] ?? '')).'">',
                'rich' => (string) ($block['html'] ?? ''),
                default => '',
            };
        }

        return $html;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function fromHtml(?string $html): array
    {
        $html = trim((string) $html);
        if ($html === '') {
            return [];
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="pb-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('pb-root');
        if (! $root) {
            return [['type' => 'p', 'text' => strip_tags($html)]];
        }

        $blocks = [];
        $rich = '';
        $flushRich = function () use (&$rich, &$blocks) {
            if (trim(strip_tags($rich)) !== '') {
                $blocks[] = ['type' => 'rich', 'html' => $rich];
            }
            $rich = '';
        };
        $inner = function (DOMNode $node) use ($doc): string {
            $out = '';
            foreach ($node->childNodes as $child) {
                $out .= $doc->saveHTML($child);
            }

            return trim($out);
        };

        foreach (iterator_to_array($root->childNodes) as $node) {
            if (! $node instanceof DOMElement) {
                $text = trim($node->textContent);
                if ($text !== '') {
                    $flushRich();
                    $blocks[] = ['type' => 'p', 'text' => $text];
                }

                continue;
            }
            // Images, on their own or inside a paragraph.
            $images = $node->tagName === 'img' ? [$node] : iterator_to_array($node->getElementsByTagName('img'));
            foreach ($images as $img) {
                $flushRich();
                $blocks[] = self::imageBlock($img);
                $img->parentNode?->removeChild($img);
            }
            $plain = trim(str_replace("\u{00a0}", ' ', $node->textContent));

            switch ($node->tagName) {
                case 'img':
                    break;
                case 'p':
                    if ($plain !== '') {
                        $flushRich();
                        $blocks[] = ['type' => 'p', 'text' => RichText::storedParagraph('<p>'.$inner($node).'</p>')];
                    }
                    break;
                case 'h1':
                case 'h2':
                    if ($plain !== '') {
                        $flushRich();
                        $blocks[] = ['type' => 'h2', 'text' => $plain];
                    }
                    break;
                case 'ul':
                case 'ol':
                    $items = [];
                    foreach ($node->childNodes as $li) {
                        if ($li instanceof DOMElement && $li->tagName === 'li') {
                            $item = RichText::storedParagraph('<p>'.preg_replace('#</?p>#', '', $inner($li)).'</p>');
                            if (trim(strip_tags((string) $item)) !== '') {
                                $items[] = $item;
                            }
                        }
                    }
                    if ($items) {
                        $flushRich();
                        $blocks[] = ['type' => $node->tagName === 'ol' ? 'steps' : 'list', 'items' => $items];
                    }
                    break;
                case 'blockquote':
                    if ($plain !== '') {
                        $flushRich();
                        $blocks[] = ['type' => 'quote', 'text' => $plain];
                    }
                    break;
                default:
                    // h3/h4, tables, horizontal rules…: kept as a small rich-text run.
                    if ($plain !== '' || $node->tagName === 'hr') {
                        $rich .= $doc->saveHTML($node);
                    }
            }
        }
        $flushRich();

        return $blocks;
    }

    /** Words in an article, for the read time. */
    public static function words(?array $blocks): int
    {
        return str_word_count(strip_tags(str_replace('<', ' <', self::toHtml($blocks))));
    }

    /** The first paragraph's text, for the excerpt. */
    public static function firstParagraph(?array $blocks): ?string
    {
        foreach ($blocks ?? [] as $block) {
            if (($block['type'] ?? '') === 'p' && trim(strip_tags((string) ($block['text'] ?? ''))) !== '') {
                return Str::limit(html_entity_decode(strip_tags((string) $block['text']), ENT_QUOTES | ENT_HTML5), 220);
            }
        }

        return null;
    }

    /** @return array{type: string, src: string, alt: string, width: int, height: int} */
    private static function imageBlock(DOMElement $img): array
    {
        $src = $img->getAttribute('src');
        [$width, $height] = self::size($src, $img->getAttribute('data-id')) ?? [1600, 900];

        return ['type' => 'image', 'src' => $src, 'alt' => trim($img->getAttribute('alt')), 'width' => $width, 'height' => $height];
    }

    /**
     * An uploaded image's real size (read from the public disk), so the
     * website can lay it out without guessing.
     *
     * Null when it can't be read (e.g. a file that ships with the website).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function size(?string $src, ?string $path = null): ?array
    {
        $disk = Storage::disk('public');
        $path = $path ?: (preg_match('#/storage/(.+)$#', (string) $src, $m) ? urldecode($m[1]) : null);
        if ($path && $disk->exists($path) && ($size = @getimagesize($disk->path($path)))) {
            return [$size[0], $size[1]];
        }
        $local = public_path(ltrim((string) parse_url((string) $src, PHP_URL_PATH), '/'));
        if (is_file($local) && ($size = @getimagesize($local))) {
            return [$size[0], $size[1]];
        }

        return null;
    }
}
