<?php

namespace App\Services;

class TemplateSanitizer
{
    /**
     * Sanitize voucher HTML template content against Stored XSS while preserving
     * safe Mikhmon layout markup (table, div, span, img, inline styles, {{tokens}}).
     */
    public static function sanitizeHtml(string $html): string
    {
        $clean = str_replace("\0", '', $html);

        // 1. Remove dangerous executable / embed tags along with their inner content
        $clean = (string) preg_replace(
            '#<\s*(script|iframe|object|embed|applet|svg|math|form|textarea|title|noscript)\b[^>]*>[\s\S]*?<\s*/\s*\1\s*>#i',
            '',
            $clean
        );

        // 2. Remove self-closing or unclosed dangerous tags
        $clean = (string) preg_replace(
            '#<\s*/?\s*(script|iframe|object|embed|applet|svg|math|base|meta|link|form)\b[^>]*>#i',
            '',
            $clean
        );

        // 3. Remove inline JavaScript event handler attributes (onerror=, onload=, onclick=, etc.)
        $clean = (string) preg_replace(
            '#\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i',
            '',
            $clean
        );

        // 4. Neutralize javascript:, vbscript:, and data:text/html URLs inside attributes
        $clean = (string) preg_replace(
            '#(\b(?:href|src|action|formaction|xlink:href)\s*=\s*["\']?\s*)(?:javascript|vbscript|data\s*:\s*text/html)\s*:#i',
            '$1#blocked:',
            $clean
        );

        // 5. Neutralize CSS expression() / javascript: inside inline style attributes
        $clean = (string) preg_replace('#expression\s*\(#i', 'blocked(', $clean);
        $clean = (string) preg_replace('#url\s*\(\s*["\']?\s*(?:javascript|vbscript)\s*:#i', 'url(#blocked:', $clean);

        return $clean;
    }

    /**
     * Sanitize voucher CSS content against </style> breakout and legacy script-in-CSS vectors.
     */
    public static function sanitizeCss(?string $css): string
    {
        if ($css === null || $css === '') {
            return '';
        }

        $clean = str_replace("\0", '', $css);

        // Prevent breaking out of <style> tag in Blade view
        $clean = (string) preg_replace('#<\s*/?\s*style\b[^>]*>#i', '', $clean);
        $clean = (string) preg_replace('#<\s*/?\s*script\b[^>]*>#i', '', $clean);

        // Strip CSS-based script/import vectors
        $clean = (string) preg_replace('#@import\b[^;]*;?#i', '', $clean);
        $clean = (string) preg_replace('#expression\s*\(#i', 'blocked(', $clean);
        $clean = (string) preg_replace('#-moz-binding\s*:#i', 'blocked:', $clean);
        $clean = (string) preg_replace('#behavior\s*:#i', 'blocked:', $clean);
        $clean = (string) preg_replace('#url\s*\(\s*["\']?\s*(?:javascript|vbscript|data\s*:\s*text/html)\s*:#i', 'url(#blocked:', $clean);

        return $clean;
    }
}
