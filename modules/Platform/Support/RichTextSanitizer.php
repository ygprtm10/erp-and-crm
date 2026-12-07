<?php

declare(strict_types=1);

namespace Modules\Platform\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Sanitizes RichEditor HTML output to block scripts, unsafe URLs, and inline JS event handlers before Blade rendering.
 */
final class RichTextSanitizer
{
    /**
     * HTML tags permitted inside sanitized blog posts and help center tutorials.
     *
     * @var list<string>
     */
    private const ALLOWED_TAGS = [
        'p', 'br', 'hr',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'u', 's', 'del', 'mark', 'small', 'sub', 'sup',
        'ul', 'ol', 'li',
        'blockquote', 'pre', 'code',
        'a', 'img', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'div', 'span',
    ];

    /**
     * Tags whose entire inner content must be removed rather than unwrapped.
     *
     * @var list<string>
     */
    private const DROP_CONTENT_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'input', 'textarea', 'button', 'select', 'svg',
    ];

    /**
     * Allowed attributes per tag.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
    ];

    /**
     * Sanitize an HTML fragment and return clean, safe HTML ready for rendering.
     */
    public static function sanitize(?string $html): string
    {
        if (! is_string($html) || trim($html) === '') {
            return '';
        }

        $previousUseErrors = libxml_use_internal_errors(true);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><body><div id="__sanitizer_root">'.$html.'</div></body></html>';
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        $root = $dom->getElementById('__sanitizer_root');

        if (! $root instanceof DOMElement) {
            return e(strip_tags($html));
        }

        self::sanitizeChildren($root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    /**
     * Recursively walk and clean all descendant nodes under the given parent element.
     */
    private static function sanitizeChildren(DOMNode $parent): void
    {
        $children = [];

        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);

                if (in_array($tag, self::DROP_CONTENT_TAGS, true)) {
                    $parent->removeChild($child);

                    continue;
                }

                if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                    self::sanitizeChildren($child);
                    self::unwrapElement($child);

                    continue;
                }

                self::sanitizeAttributes($child, $tag);
                self::sanitizeChildren($child);
            }
        }
    }

    /**
     * Strip disallowed attributes, inline event handlers, and unsafe URI protocols from an element.
     */
    private static function sanitizeAttributes(DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED_ATTRIBUTES[$tag] ?? [];
        $attributeNames = [];

        foreach ($element->attributes as $attribute) {
            $attributeNames[] = $attribute->name;
        }

        foreach ($attributeNames as $name) {
            $lowerName = strtolower($name);

            if (str_starts_with($lowerName, 'on') || ! in_array($lowerName, $allowed, true)) {
                $element->removeAttribute($name);

                continue;
            }

            if (in_array($lowerName, ['href', 'src'], true)) {
                $value = trim($element->getAttribute($name));

                if (! self::isSafeUrl($value, $lowerName === 'src')) {
                    $element->removeAttribute($name);
                }
            }
        }

        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    /**
     * Validate that a link or image URL uses only safe web protocols or relative paths.
     */
    private static function isSafeUrl(string $url, bool $isImageSrc): bool
    {
        if ($url === '') {
            return false;
        }

        $normalized = strtolower(preg_replace('/[\x00-\x20]+/', '', $url) ?? '');

        if (str_starts_with($normalized, '/') || str_starts_with($normalized, '#')) {
            return true;
        }

        if (str_starts_with($normalized, 'http://') || str_starts_with($normalized, 'https://')) {
            return true;
        }

        if (! $isImageSrc && (str_starts_with($normalized, 'mailto:') || str_starts_with($normalized, 'tel:'))) {
            return true;
        }

        return false;
    }

    /**
     * Replace an unsupported element with its sanitized child nodes.
     */
    private static function unwrapElement(DOMElement $element): void
    {
        $parent = $element->parentNode;

        if (! $parent instanceof DOMNode) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }
}

