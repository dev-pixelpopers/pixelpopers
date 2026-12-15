<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Cleans the HTML that comes out of the blog's rich-text editor (and the
 * Word import) before the website renders it: only simple formatting tags
 * survive, links keep just a safe href, and everything else — scripts,
 * styles, classes, Word's own markup — is dropped, keeping its text.
 */
class RichText
{
    /** Tags allowed inside a paragraph or list item. */
    private const INLINE = ['a', 'strong', 'b', 'em', 'i', 'u', 's', 'br', 'code', 'sup', 'sub', 'mark'];

    /** Extra tags allowed in a full rich-text block. */
    private const BLOCK = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption'];

    /** Table-cell attributes worth keeping (whole numbers only). */
    private const CELL_SPANS = ['colspan', 'rowspan'];

    /** Whether a string holds any markup at all (plain text is returned as is). */
    public static function isHtml(?string $text): bool
    {
        return is_string($text) && preg_match('/<[a-z][^>]*>/i', $text) === 1;
    }

    /** A paragraph or list item: inline formatting only, no wrapping <p>. */
    public static function inline(?string $html): string
    {
        if (! self::isHtml($html)) {
            return (string) $html;
        }
        $clean = self::clean((string) $html, [...self::INLINE, 'p']);
        // One paragraph's worth: unwrap <p>…</p>, and join several with line breaks.
        $clean = preg_replace('#^\s*<p>(.*)</p>\s*$#s', '$1', $clean) ?? $clean;

        return trim((string) preg_replace('#</p>\s*<p>#', '<br><br>', $clean));
    }

    /**
     * How a paragraph from the editor is stored: plain text when it has no
     * formatting (so existing posts stay exactly as they were), otherwise its
     * inline HTML without the editor's wrapping <p>.
     */
    public static function storedParagraph(mixed $html): mixed
    {
        if (! is_string($html) || ! self::isHtml($html)) {
            return $html;
        }
        $inline = self::inline($html);
        if (! self::isHtml($inline)) {
            return html_entity_decode($inline, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $inline;
    }

    /** A rich-text block: headings, lists, quotes and inline formatting. */
    public static function block(?string $html): string
    {
        if (! self::isHtml($html)) {
            $text = trim((string) $html);

            return $text === '' ? '' : '<p>' . e($text) . '</p>';
        }

        return self::clean((string) $html, [...self::INLINE, ...self::BLOCK]);
    }

    /** @param  list<string>  $allowed */
    private static function clean(string $html, array $allowed): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="rt-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('rt-root') ?? $doc->documentElement;
        if (! $root) {
            return e(strip_tags($html));
        }
        self::walk($root, $allowed);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        // Empty paragraphs left behind by editors.
        $out = preg_replace('#<p>(\s|&nbsp;|<br>)*</p>#u', '', $out) ?? $out;

        return trim(str_replace("\u{00a0}", ' ', $out));
    }

    /** @param  list<string>  $allowed */
    private static function walk(DOMNode $node, array $allowed): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template', 'head', 'meta', 'link', 'img', 'svg'], true)) {
                $node->removeChild($child);

                continue;
            }
            self::walk($child, $allowed);
            if (! in_array($tag, $allowed, true)) {
                // Unknown wrapper (span, div, font…): keep its contents.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            $href = $tag === 'a' ? self::safeHref($child->getAttribute('href')) : null;
            $spans = [];
            if ($tag === 'th' || $tag === 'td') {
                foreach (self::CELL_SPANS as $name) {
                    $value = (int) $child->getAttribute($name);
                    if ($value > 1 && $value <= 50) {
                        $spans[$name] = (string) $value;
                    }
                }
            }
            foreach (iterator_to_array($child->attributes) as $attribute) {
                $child->removeAttribute($attribute->nodeName);
            }
            foreach ($spans as $name => $value) {
                $child->setAttribute($name, $value);
            }
            if ($tag === 'a') {
                if ($href === null) {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);

                    continue;
                }
                $child->setAttribute('href', $href);
                if (preg_match('#^https?://#i', $href)) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
            }
        }
    }

    private static function safeHref(string $href): ?string
    {
        $href = trim($href);
        if ($href === '') {
            return null;
        }
        if (preg_match('#^(https?:|mailto:|tel:)#i', $href) || preg_match('#^[/\#?]#', $href)) {
            return $href;
        }
        // "www.example.com" → https://…
        if (preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/|$)#i', $href)) {
            return 'https://' . $href;
        }

        return null;
    }
}
