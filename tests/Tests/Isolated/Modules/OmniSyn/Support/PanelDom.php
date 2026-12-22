<?php

/**
 * DOM and CSS helpers for the result panel and printout tests: parse the rendered HTML, query it by class,
 * read the visible text, and resolve a declaration of the module stylesheets (custom properties included).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

final class PanelDom
{
    public const MODULE_DIR = '/interface/modules/custom_modules/oe-module-omnisyn';

    public static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . self::MODULE_DIR;
    }

    public static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }

    public static function cls(string $name): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
    }

    /**
     * @return list<DOMElement>
     */
    public static function find(DOMXPath $xp, string $query, ?DOMNode $context = null): array
    {
        $list = $xp->query($query, $context);
        if ($list === false) {
            throw new \InvalidArgumentException('bad xpath: ' . $query);
        }
        $out = [];
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }
        return $out;
    }

    /**
     * @return list<DOMElement>
     */
    public static function byClass(string $html, string $class): array
    {
        return self::find(self::xpath($html), '//*[' . self::cls($class) . ']');
    }

    /**
     * Visible text with whitespace collapsed to single spaces.
     */
    public static function text(string $html): string
    {
        $doc = self::xpath($html)->document;
        $body = $doc->getElementsByTagName('body')->item(0);
        return self::collapse($body instanceof DOMNode ? $body->textContent : '');
    }

    public static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Text of an element; the cells of a table row are joined with a space.
     */
    public static function nodeText(DOMNode $node): string
    {
        if ($node instanceof DOMElement && $node->tagName === 'tr') {
            $cells = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->tagName, ['td', 'th'], true)) {
                    $cells[] = self::collapse($child->textContent);
                }
            }
            return implode(' ', $cells);
        }
        return self::collapse($node->textContent);
    }

    /**
     * The document text without the contents of script and style elements and without markup.
     */
    public static function plainText(string $html): string
    {
        $stripped = (string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html);
        $stripped = (string) preg_replace('/<[^>]*>/', ' ', $stripped);
        return self::collapse(html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Every `{prelude, body}` block of the stylesheet with comments removed. `@media` blocks are flattened to their
     * inner rules, tagged with the at-rule prelude in `at`. `@page` bodies are kept as rules with `at` set to `@page`.
     *
     * @return list<array{at: string, selector: string, body: string}>
     */
    public static function cssRules(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $rules = [];
        self::walk($css, '', $rules);
        return $rules;
    }

    /**
     * @param list<array{at: string, selector: string, body: string}> $rules
     */
    private static function walk(string $css, string $at, array &$rules): void
    {
        $length = strlen($css);
        $i = 0;
        while ($i < $length) {
            $open = strpos($css, '{', $i);
            if ($open === false) {
                break;
            }
            $prelude = trim(substr($css, $i, $open - $i));
            $depth = 1;
            $j = $open + 1;
            while ($j < $length && $depth > 0) {
                if ($css[$j] === '{') {
                    $depth++;
                } elseif ($css[$j] === '}') {
                    $depth--;
                }
                $j++;
            }
            $body = substr($css, $open + 1, $j - $open - 2);
            if (str_starts_with($prelude, '@media') || str_starts_with($prelude, '@supports')) {
                self::walk($body, $prelude, $rules);
            } elseif (str_starts_with($prelude, '@page')) {
                $rules[] = ['at' => '@page', 'selector' => $prelude, 'body' => $body];
            } else {
                $rules[] = ['at' => $at, 'selector' => $prelude, 'body' => $body];
            }
            $i = $j;
        }
    }

    /**
     * Value of a declaration, taking the last one in the rule bodies whose selector list contains $selector verbatim.
     *
     * @param list<array{at: string, selector: string, body: string}> $rules
     */
    public static function declaration(array $rules, string $selector, string $property, string $at = ''): ?string
    {
        $found = null;
        foreach ($rules as $rule) {
            if ($rule['at'] !== $at) {
                continue;
            }
            $selectors = array_map(trim(...), explode(',', $rule['selector']));
            if (!in_array($selector, $selectors, true)) {
                continue;
            }
            if (preg_match_all('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i', $rule['body'], $m) > 0) {
                $found = trim($m[1][count($m[1]) - 1]);
            }
        }
        return $found;
    }

    /**
     * Resolves `var(--name)` through custom properties declared anywhere in the stylesheet, and lower-cases the result.
     *
     * @param list<array{at: string, selector: string, body: string}> $rules
     */
    public static function resolve(array $rules, string $value): string
    {
        for ($depth = 0; $depth < 5; $depth++) {
            $next = preg_replace_callback('/var\(\s*(--[\w-]+)\s*(?:,\s*([^)]*))?\)/', static function (array $m) use ($rules): string {
                foreach (array_reverse($rules) as $rule) {
                    if (preg_match('/(?:^|[;\s])' . preg_quote($m[1], '/') . '\s*:\s*([^;]+)/', $rule['body'], $d) === 1) {
                        return trim($d[1]);
                    }
                }
                return $m[2] ?? '';
            }, $value);
            if ($next === null || $next === $value) {
                break;
            }
            $value = $next;
        }
        return strtolower(trim($value));
    }

    /**
     * Expands #rgb to #rrggbb, and `white` to #ffffff, so colours compare.
     */
    public static function hex(string $colour): string
    {
        $colour = strtolower(trim($colour));
        if ($colour === 'white') {
            return '#ffffff';
        }
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $colour, $m) === 1) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return $colour;
    }
}
