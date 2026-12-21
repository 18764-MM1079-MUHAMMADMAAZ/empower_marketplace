<?php

namespace App\Services;

/**
 * Makes HTML safe to hand to TCPDF's writeHTML().
 *
 * TCPDF fetches any image or stylesheet the HTML points to. Every PDF in this application is
 * built from our own templates and local image files, so a remote address can only arrive
 * inside client-entered text or an uploaded Word document. Removing it here means the server
 * never makes a request chosen by a client.
 */
class PdfHtml
{
    public static function withoutRemoteResources(string $html): string
    {
        // Images, stylesheets and embedded objects whose address is not a local file path.
        $html = preg_replace(
            '~<(?:img|link|iframe|object|embed|image)\b[^>]*?\b(?:src|href|data|xlink:href)\s*=\s*(["\']?)\s*(?:[a-z][a-z0-9+.\-]*:)?//[^>]*>~i',
            '',
            $html,
        ) ?? $html;

        // PHP stream wrappers and other schemes TCPDF would open as a file.
        $html = preg_replace(
            '~<(?:img|link|iframe|object|embed|image)\b[^>]*?\b(?:src|href|data|xlink:href)\s*=\s*(["\']?)\s*(?:php|phar|ftp|ftps|gopher|expect|glob|zip|compress\.[a-z0-9]+|ssh2\.[a-z]+):[^>]*>~i',
            '',
            $html,
        ) ?? $html;

        // CSS url(...) and @import pointing away from this server.
        $html = preg_replace('~url\(\s*(["\']?)\s*(?:[a-z][a-z0-9+.\-]*:)?//[^)]*\)~i', 'none', $html) ?? $html;

        return preg_replace('~@import\b[^;]*;?~i', '', $html) ?? $html;
    }
}
