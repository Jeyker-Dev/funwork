<?php

namespace App\Support;

use DOMDocument;
use DOMNode;
use DOMText;
use Illuminate\Support\HtmlString;

/**
 * Formats assistant markdown replies safely and promotes inline source
 * references (ADR codes, task IDs, and quoted notebook page titles) into pills.
 */
class AiReplyFormatter
{
    private const string CHIP_CLASSES = 'inline-flex items-center px-2 py-0.5 mx-0.5 rounded-full text-xs font-medium bg-brand-tint text-brand-deep dark:text-accent-content border border-brand/20 align-baseline';

    private const string REFERENCE_PATTERN = '/(\bADR-\d{1,5}\b|\bTask\s+#\d{1,6}\b|(?<![\w#&])#\d{1,6}\b|"[^"\r\n<>]{2,80}"|“[^”\r\n<>]{2,80}”)/u';

    /**
     * @var list<string>
     */
    private const array SKIPPED_TAGS = ['code', 'pre', 'a', 'script', 'style'];

    /**
     * Agent messages link files with local file:// URLs that are useless in the browser; keep the link text only.
     */
    public static function stripLocalFileLinks(string $text): string
    {
        return (string) preg_replace('/\[([^\]]+)\]\(file:\/\/[^)]*\)/', '$1', $text);
    }

    public static function toHtml(?string $markdown): HtmlString
    {
        $html = (string) Markdown::toHtml($markdown);

        if ($html === '') {
            return new HtmlString('');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previousErrorHandling = libxml_use_internal_errors(true);

        try {
            $dom->loadHTML(
                '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="ai-reply-root">'.$html.'</div></body></html>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorHandling);
        }

        $root = $dom->getElementById('ai-reply-root');

        if ($root === null) {
            return new HtmlString($html);
        }

        self::transformNode($dom, $root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return new HtmlString($output);
    }

    private static function transformNode(DOMDocument $dom, DOMNode $node): void
    {
        if (in_array(strtolower($node->nodeName), self::SKIPPED_TAGS, true)) {
            return;
        }

        // Snapshot children before mutating the DOM tree during iteration.
        $children = [];

        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMText) {
                self::replaceReferencesInTextNode($dom, $child);

                continue;
            }

            self::transformNode($dom, $child);
        }
    }

    private static function replaceReferencesInTextNode(DOMDocument $dom, DOMText $textNode): void
    {
        $text = $textNode->wholeText;
        $parts = preg_split(self::REFERENCE_PATTERN, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if (! is_array($parts) || count($parts) <= 1 && preg_match(self::REFERENCE_PATTERN, $text) !== 1) {
            return;
        }

        $parent = $textNode->parentNode;

        if ($parent === null) {
            return;
        }

        foreach ($parts as $part) {
            if (preg_match(self::REFERENCE_PATTERN, $part) === 1) {
                $chip = $dom->createElement('span');
                $chip->setAttribute('data-source-chip', '');
                $chip->setAttribute('class', self::CHIP_CLASSES);
                $chip->appendChild($dom->createTextNode($part));
                $parent->insertBefore($chip, $textNode);

                continue;
            }

            $parent->insertBefore($dom->createTextNode($part), $textNode);
        }

        $parent->removeChild($textNode);
    }
}
