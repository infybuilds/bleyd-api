<?php

namespace App\Services\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

class RichTextSanitizer
{
    /**
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_TAGS = [
        'a' => ['href', 'target', 'rel'],
        'blockquote' => [],
        'br' => [],
        'em' => [],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'li' => [],
        'mark' => [],
        'ol' => [],
        'p' => [],
        'strong' => [],
        'u' => [],
        'ul' => [],
    ];

    /**
     * @var array<string, string>
     */
    private const NORMALIZED_TAGS = [
        'b' => 'strong',
        'div' => 'p',
        'i' => 'em',
    ];

    /**
     * @var array<int, string>
     */
    private const DROP_WITH_CONTENT = [
        'audio',
        'button',
        'canvas',
        'embed',
        'form',
        'iframe',
        'img',
        'input',
        'math',
        'object',
        'option',
        'picture',
        'script',
        'select',
        'source',
        'style',
        'svg',
        'textarea',
        'video',
    ];

    public function sanitize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (! $this->looksLikeHtml($trimmed)) {
            return $this->formatPlainText($trimmed);
        }

        $source = new DOMDocument('1.0', 'UTF-8');
        $sanitized = new DOMDocument('1.0', 'UTF-8');
        $targetRoot = $sanitized->createElement('div');
        $sanitized->appendChild($targetRoot);

        $previousUseInternalErrors = libxml_use_internal_errors(true);

        $source->loadHTML(
            sprintf('<?xml encoding="utf-8" ?><div>%s</div>', $trimmed),
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);

        $sourceRoot = $source->documentElement;

        if (! $sourceRoot instanceof DOMElement) {
            return $this->formatPlainText(strip_tags($trimmed));
        }

        foreach ($sourceRoot->childNodes as $childNode) {
            $this->appendSanitizedNode(
                sourceNode: $childNode,
                targetParent: $targetRoot,
                targetDocument: $sanitized,
                wrapTopLevelText: true,
            );
        }

        $html = trim($this->getInnerHtml($targetRoot));

        return $html !== '' ? $html : null;
    }

    private function looksLikeHtml(string $value): bool
    {
        return (bool) preg_match('/<\/?[a-z][^>]*>/i', $value);
    }

    private function formatPlainText(string $value): string
    {
        $paragraphs = preg_split('/(?:\r\n|\r|\n){2,}/', trim($value)) ?: [];
        $formattedParagraphs = [];

        foreach ($paragraphs as $paragraph) {
            $trimmedParagraph = trim($paragraph);

            if ($trimmedParagraph === '') {
                continue;
            }

            $escapedParagraph = htmlspecialchars(
                $trimmedParagraph,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );

            $formattedParagraphs[] = sprintf(
                '<p>%s</p>',
                preg_replace('/\r\n|\r|\n/', '<br>', $escapedParagraph) ?? $escapedParagraph
            );
        }

        return implode('', $formattedParagraphs);
    }

    private function appendSanitizedNode(
        DOMNode $sourceNode,
        DOMNode $targetParent,
        DOMDocument $targetDocument,
        bool $wrapTopLevelText = false
    ): void {
        if ($sourceNode instanceof DOMText) {
            $textContent = $sourceNode->wholeText;

            if ($textContent === '') {
                return;
            }

            $targetTextNode = $targetDocument->createTextNode($textContent);

            if ($wrapTopLevelText && trim($textContent) !== '') {
                $paragraph = $targetDocument->createElement('p');
                $paragraph->appendChild($targetTextNode);
                $targetParent->appendChild($paragraph);

                return;
            }

            $targetParent->appendChild($targetTextNode);

            return;
        }

        if (! $sourceNode instanceof DOMElement) {
            return;
        }

        $tagName = $this->resolveTagName($sourceNode);

        if (in_array($tagName, self::DROP_WITH_CONTENT, true)) {
            return;
        }

        if ($tagName === null) {
            foreach ($sourceNode->childNodes as $childNode) {
                $this->appendSanitizedNode(
                    sourceNode: $childNode,
                    targetParent: $targetParent,
                    targetDocument: $targetDocument,
                    wrapTopLevelText: $wrapTopLevelText,
                );
            }

            return;
        }

        if (! array_key_exists($tagName, self::ALLOWED_TAGS)) {
            foreach ($sourceNode->childNodes as $childNode) {
                $this->appendSanitizedNode(
                    sourceNode: $childNode,
                    targetParent: $targetParent,
                    targetDocument: $targetDocument,
                    wrapTopLevelText: $wrapTopLevelText,
                );
            }

            return;
        }

        if ($tagName === 'a') {
            $href = $this->sanitizeHref($sourceNode->getAttribute('href'));

            if ($href === null) {
                foreach ($sourceNode->childNodes as $childNode) {
                    $this->appendSanitizedNode(
                        sourceNode: $childNode,
                        targetParent: $targetParent,
                        targetDocument: $targetDocument,
                        wrapTopLevelText: false,
                    );
                }

                return;
            }
        }

        $targetElement = $targetDocument->createElement($tagName);
        $this->copyAllowedAttributes(
            sourceElement: $sourceNode,
            targetElement: $targetElement,
            normalizedTagName: $tagName,
        );

        foreach ($sourceNode->childNodes as $childNode) {
            $this->appendSanitizedNode(
                sourceNode: $childNode,
                targetParent: $targetElement,
                targetDocument: $targetDocument,
                wrapTopLevelText: false,
            );
        }

        if ($tagName !== 'br' && trim($targetElement->textContent) === '' && ! $targetElement->hasChildNodes()) {
            return;
        }

        $targetParent->appendChild($targetElement);
    }

    private function resolveTagName(DOMElement $element): ?string
    {
        $tagName = strtolower($element->tagName);

        if (array_key_exists($tagName, self::NORMALIZED_TAGS)) {
            return self::NORMALIZED_TAGS[$tagName];
        }

        if (in_array($tagName, ['font', 'span'], true) && $this->hasHighlightStyle($element)) {
            return 'mark';
        }

        if (in_array($tagName, ['font', 'span'], true)) {
            return null;
        }

        return $tagName;
    }

    private function hasHighlightStyle(DOMElement $element): bool
    {
        $style = strtolower($element->getAttribute('style'));

        if ($style === '') {
            return false;
        }

        return str_contains($style, 'background:') || str_contains($style, 'background-color:');
    }

    private function sanitizeHref(string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (
            str_starts_with($trimmed, '#')
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '?')
        ) {
            return $trimmed;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));

        if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
            return $trimmed;
        }

        return null;
    }

    private function copyAllowedAttributes(
        DOMElement $sourceElement,
        DOMElement $targetElement,
        string $normalizedTagName
    ): void {
        if ($normalizedTagName !== 'a') {
            return;
        }

        $href = $this->sanitizeHref($sourceElement->getAttribute('href'));

        if ($href === null) {
            return;
        }

        $targetElement->setAttribute('href', $href);

        $target = strtolower(trim($sourceElement->getAttribute('target')));

        if ($target === '_blank') {
            $targetElement->setAttribute('target', '_blank');
            $targetElement->setAttribute('rel', 'noopener noreferrer nofollow');
        }
    }

    private function getInnerHtml(DOMElement $element): string
    {
        $html = '';

        foreach ($element->childNodes as $childNode) {
            $html .= $element->ownerDocument?->saveHTML($childNode) ?? '';
        }

        return $html;
    }
}
