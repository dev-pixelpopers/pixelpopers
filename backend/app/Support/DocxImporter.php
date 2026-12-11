<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Turns a Word document (.docx) into a blog post: title, meta title and
 * description, and the article body as the site's blocks — headings,
 * paragraphs (bold, italic and links kept), bulleted lists, numbered steps
 * and images (saved to the uploads folder).
 *
 * Headings are taken from Word's Heading / Title styles, or — for documents
 * written with plain bold lines, as most briefs are — from a short paragraph
 * that is bold all the way through. Lines starting "Meta Title:",
 * "Meta Description:" or "Slug:" fill those fields instead of the body.
 */
class DocxImporter
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private ZipArchive $zip;

    private DOMXPath $xp;

    /** @var array<string, string> relationship id → target */
    private array $rels = [];

    /** @var array<string, string> style id → lower-case style name */
    private array $styles = [];

    /** @var array<string, bool> "numId:level" → is a numbered (not bulleted) list */
    private array $numbered = [];

    private bool $plainDashes = true;

    /**
     * @return array{title: ?string, seo_title: ?string, description: ?string, slug: ?string, excerpt: ?string, read_time: int, body: list<array<string, mixed>>}
     */
    public function import(string $path, bool $plainDashes = true): array
    {
        $this->plainDashes = $plainDashes;
        $this->zip = new ZipArchive;
        if ($this->zip->open($path) !== true || ($xml = $this->zip->getFromName('word/document.xml')) === false) {
            throw new RuntimeException('This doesn’t look like a Word (.docx) file.');
        }
        $this->loadRelationships();
        $this->loadStyles();
        $this->loadNumbering();

        $doc = $this->dom($xml);
        $this->xp = new DOMXPath($doc);
        $this->xp->registerNamespace('w', self::W);

        $meta = ['title' => null, 'seo_title' => null, 'description' => null, 'slug' => null];
        $body = [];
        /** @var array{type: string, items: list<string>}|null $list */
        $list = null;
        $flushList = function () use (&$list, &$body) {
            if ($list && $list['items']) {
                $body[] = $list;
            }
            $list = null;
        };

        $bodyNode = $this->xp->query('/w:document/w:body')->item(0);
        foreach ($bodyNode ? $bodyNode->childNodes : [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $paragraphs = match ($node->localName) {
                'p' => [$node],
                // Tables: each cell's paragraphs, in reading order.
                'tbl' => iterator_to_array($this->xp->query('.//w:tc/w:p', $node)),
                default => [],
            };
            foreach ($paragraphs as $p) {
                foreach ($this->images($p) as $image) {
                    $flushList();
                    $body[] = $image;
                }
                [$html, $plain, $allBold] = $this->runs($p);
                if ($plain === '') {
                    continue;
                }

                // "Meta Title: …" lines fill the post's fields.
                if (preg_match('/^(meta\s*title|seo\s*title|title\s*tag)\s*:\s*(.+)$/i', $plain, $m)) {
                    $meta['seo_title'] = trim($m[2]);

                    continue;
                }
                if (preg_match('/^meta\s*description\s*:\s*(.+)$/i', $plain, $m)) {
                    $meta['description'] = trim($m[1]);

                    continue;
                }
                if (preg_match('/^(url\s*)?slug\s*:\s*(.+)$/i', $plain, $m)) {
                    $meta['slug'] = Str::slug(trim($m[2], " /\t"));

                    continue;
                }

                $style = $this->styles[$this->attr($p, 'w:pPr/w:pStyle', 'val')] ?? '';
                $numId = $this->attr($p, 'w:pPr/w:numPr/w:numId', 'val');
                $level = $this->attr($p, 'w:pPr/w:numPr/w:ilvl', 'val') ?? '0';

                $isTitle = $style === 'title' || ($meta['title'] === null && $body === [] && $allBold && mb_strlen($plain) <= 140);
                $isHeading = ! $isTitle && (str_starts_with($style, 'heading') || ($allBold && mb_strlen($plain) <= 120 && ! str_ends_with($plain, ':') && $numId === null));

                if ($isTitle && $meta['title'] === null) {
                    $meta['title'] = $plain;

                    continue;
                }
                if ($numId !== null && $numId !== '0') {
                    $type = ($this->numbered["$numId:$level"] ?? false) ? 'steps' : 'list';
                    if (! $list || $list['type'] !== $type) {
                        $flushList();
                        $list = ['type' => $type, 'items' => []];
                    }
                    $list['items'][] = $html;

                    continue;
                }
                $flushList();
                if ($isHeading) {
                    $body[] = ['type' => 'h2', 'text' => $plain];

                    continue;
                }
                $body[] = ['type' => 'p', 'text' => $html];
            }
        }
        $flushList();
        $this->zip->close();

        $firstParagraph = collect($body)->firstWhere('type', 'p');
        $words = str_word_count(strip_tags(collect($body)->map(fn ($b) => $b['text'] ?? implode(' ', $b['items'] ?? []))->implode(' ')));

        return $meta + [
            'excerpt' => $firstParagraph ? Str::limit(strip_tags($firstParagraph['text']), 220) : $meta['description'],
            'read_time' => max(1, (int) round($words / 220)),
            'body' => $body,
        ];
    }

    /**
     * A paragraph's text as inline HTML (bold, italic, underline, links),
     * its plain text, and whether every visible character is bold.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function runs(DOMElement $p): array
    {
        $html = '';
        $plain = '';
        $boldChars = 0;
        $chars = 0;
        foreach ($this->xp->query('./w:r | ./w:hyperlink | ./w:ins/w:r | ./w:smartTag/w:r | ./w:sdt/w:sdtContent/w:r', $p) as $node) {
            if ($node->localName === 'hyperlink') {
                $href = $this->linkTarget($node);
                $inner = '';
                foreach ($this->xp->query('.//w:r', $node) as $r) {
                    [$h, $t, $b] = $this->run($r);
                    $inner .= $h;
                    $plain .= $t;
                    $chars += mb_strlen(trim($t));
                    $boldChars += $b ? mb_strlen(trim($t)) : 0;
                }
                $html .= $href ? '<a href="'.e($href).'">'.$inner.'</a>' : $inner;

                continue;
            }
            [$h, $t, $b] = $this->run($node);
            $html .= $h;
            $plain .= $t;
            $chars += mb_strlen(trim($t));
            $boldChars += $b ? mb_strlen(trim($t)) : 0;
        }
        // Old-style field hyperlinks: HYPERLINK "url" … the display text follows.
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
        $html = trim(preg_replace('#</(strong|em|u)><\1>#', '', $html) ?? $html);

        return [$html, $plain, $chars > 0 && $boldChars === $chars];
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private function run(DOMElement $r): array
    {
        $text = '';
        foreach ($r->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $text .= match ($child->localName) {
                't' => $child->textContent,
                'tab' => ' ',
                'br', 'cr' => "\n",
                'noBreakHyphen' => '-',
                default => '',
            };
        }
        if ($this->plainDashes) {
            $text = strtr($text, ['—' => '-', '–' => '-']);
        }
        $on = fn (string $tag) => ($el = $this->xp->query("./w:rPr/w:$tag", $r)->item(0)) instanceof DOMElement
            && ! in_array($el->getAttributeNS(self::W, 'val'), ['0', 'false', 'none'], true);
        $bold = $on('b');
        $html = nl2br(e($text), false);
        $html = str_replace("\n", '', $html);
        if ($html !== '' && trim($text) !== '') {
            if ($on('u')) {
                $html = "<u>$html</u>";
            }
            if ($on('i')) {
                $html = "<em>$html</em>";
            }
            if ($bold) {
                $html = "<strong>$html</strong>";
            }
        }

        return [$html, $text, $bold];
    }

    /** @return list<array<string, mixed>> image blocks for the pictures in a paragraph */
    private function images(DOMElement $p): array
    {
        $blocks = [];
        $this->xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $this->xp->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        foreach ($this->xp->query('.//w:drawing', $p) as $drawing) {
            $blip = $this->xp->query('.//a:blip', $drawing)->item(0);
            $id = $blip instanceof DOMElement ? $blip->getAttributeNS(self::R, 'embed') : '';
            $target = $this->rels[$id] ?? null;
            if (! $target) {
                continue;
            }
            $bytes = $this->zip->getFromName('word/'.ltrim($target, '/'));
            if ($bytes === false) {
                continue;
            }
            $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION)) ?: 'png';
            if (! in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                continue;
            }
            $file = 'uploads/images/'.Str::random(10).'.'.$ext;
            Storage::disk('public')->put($file, $bytes);
            $size = @getimagesizefromstring($bytes) ?: [1600, 900];
            $alt = '';
            $docPr = $this->xp->query('.//wp:docPr', $drawing)->item(0);
            if ($docPr instanceof DOMElement) {
                $alt = trim($docPr->getAttribute('descr') ?: $docPr->getAttribute('title'));
            }
            $blocks[] = ['type' => 'image', 'src' => Storage::disk('public')->url($file), 'alt' => $alt, 'width' => $size[0], 'height' => $size[1]];
        }

        return $blocks;
    }

    private function linkTarget(DOMElement $link): ?string
    {
        $id = $link->getAttributeNS(self::R, 'id');
        if ($id !== '' && isset($this->rels[$id])) {
            return $this->rels[$id];
        }
        $anchor = $link->getAttributeNS(self::W, 'anchor');

        return $anchor !== '' ? '#'.$anchor : null;
    }

    private function attr(DOMElement $context, string $path, string $name): ?string
    {
        $el = $this->xp->query($path, $context)->item(0);

        return $el instanceof DOMElement ? $el->getAttributeNS(self::W, $name) : null;
    }

    private function loadRelationships(): void
    {
        $xml = $this->zip->getFromName('word/_rels/document.xml.rels');
        if ($xml === false) {
            return;
        }
        foreach ($this->dom($xml)->getElementsByTagName('Relationship') as $rel) {
            $this->rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }
    }

    private function loadStyles(): void
    {
        $xml = $this->zip->getFromName('word/styles.xml');
        if ($xml === false) {
            return;
        }
        $xp = new DOMXPath($this->dom($xml));
        $xp->registerNamespace('w', self::W);
        foreach ($xp->query('//w:style[@w:type="paragraph"]') as $style) {
            $name = $xp->query('./w:name', $style)->item(0);
            $this->styles[$style->getAttributeNS(self::W, 'styleId')] = strtolower($name instanceof DOMElement ? $name->getAttributeNS(self::W, 'val') : '');
        }
    }

    private function loadNumbering(): void
    {
        $xml = $this->zip->getFromName('word/numbering.xml');
        if ($xml === false) {
            return;
        }
        $xp = new DOMXPath($this->dom($xml));
        $xp->registerNamespace('w', self::W);
        $abstract = [];
        foreach ($xp->query('//w:abstractNum') as $an) {
            foreach ($xp->query('./w:lvl', $an) as $lvl) {
                $fmt = $xp->query('./w:numFmt', $lvl)->item(0);
                $abstract[$an->getAttributeNS(self::W, 'abstractNumId')][$lvl->getAttributeNS(self::W, 'ilvl')] =
                    $fmt instanceof DOMElement && ! in_array($fmt->getAttributeNS(self::W, 'val'), ['bullet', 'none', ''], true);
            }
        }
        foreach ($xp->query('//w:num') as $num) {
            $ref = $xp->query('./w:abstractNumId', $num)->item(0);
            $levels = $abstract[$ref instanceof DOMElement ? $ref->getAttributeNS(self::W, 'val') : ''] ?? [];
            foreach ($levels as $level => $isNumbered) {
                $this->numbered[$num->getAttributeNS(self::W, 'numId').":$level"] = $isNumbered;
            }
        }
    }

    private function dom(string $xml): DOMDocument
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);

        return $doc;
    }
}
