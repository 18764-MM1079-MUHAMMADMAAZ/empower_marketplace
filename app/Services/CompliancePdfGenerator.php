<?php

namespace App\Services;

class CompliancePdfGenerator
{
    /** The brand logo on every manual's cover (public/images). */
    public const BRAND_LOGO = 'Empower x CareCloud 2 1 logo updated 30-11-26.png';

    /** RGB colors lifted directly from the source Word templates. */
    private const COLOR_TEAL_BAR = [168, 217, 219]; // A8D9DB

    private const COLOR_NAVY = [28, 53, 87]; // 1C3557

    private const COLOR_GOLD_LINE = [231, 208, 141]; // E7D08D

    private const COLOR_ACCENT_BLUE = [70, 124, 157]; // 467C9D

    private const COLOR_GREY = [94, 94, 94]; // 5E5E5E

    /** Stands in for a Word page break while the manual HTML is laid out (see writeSection()). */
    private const PAGE_BREAK = '<!--manual-page-break-->';

    /** An empty paragraph as PhpWord's HTML writer emits it (nothing but blanks inside). */
    private const EMPTY_PARAGRAPH = '<p[^>]*>(?:\s|&nbsp;|&#160;|<br\s*/?>|<span[^>]*>(?:\s|&nbsp;|&#160;)*</span>)*</p>';

    /**
     * Renders HTML to an AES-256-protected, read-only PDF and returns the raw bytes.
     *
     * Passing $manual switches this from the generic single-shot renderer (used by
     * every other document type) to the questionnaire-linked manual layout: a cover
     * page redrawn to match the source Word template pixel-for-pixel (brand header,
     * side accent bar, centered practice logo, title, officer block), a running
     * header on every following page, and a generated Table of Contents.
     *
     * @param  array{title: string, logoPath: ?string, officerLabel: string, officerName: string, officerEmail: string, officerPhone: string, date: string, effectiveDate?: string}|null  $manual
     */
    public function generate(string $html, string $ownerPassword, ?array $manual = null): string
    {
        $html = $this->sanitizeForCoreFont($html);

        if ($manual !== null) {
            $manual = array_map(
                fn ($value) => is_string($value) ? $this->sanitizeForCoreFont($value) : $value,
                $manual,
            );
        }

        $pdf = new CompliancePdf('P', 'mm', $manual !== null ? 'LETTER' : 'A4', true, 'UTF-8');
        $pdf->setCreator(config('app.name'));
        $pdf->setPrintFooter(false);
        // 3 = AES-256; user password empty = opens without password; read-only (print only)
        $pdf->setProtection(['print'], '', $ownerPassword, 3);

        $pdf->setPrintHeader(false);
        $pdf->AddPage();

        if ($manual === null) {
            $pdf->writeHTML($html, true, false, true, false, '');

            return (string) $pdf->Output('', 'S');
        }

        $this->drawCoverPage($pdf, $manual);

        ['sections' => $sections] = $this->splitIntoHeadingSections($this->tidyManualHtml($html));

        $pdf->headerTitle = $manual['title'];
        $pdf->headerLogoPath = $manual['logoPath'];
        $pdf->setMargins(15, $manual['logoPath'] !== null ? 26 : 20, 15);
        $pdf->setHeaderMargin(8);
        $pdf->setPrintHeader(true);
        $pdf->AddPage();

        $pendingBreak = false;
        foreach ($sections as $section) {
            $this->writeSection($pdf, $section, $pendingBreak);
        }

        if ($sections !== []) {
            $pdf->addTOCPage();
            $pdf->writeHTML('<h1 style="color: #1C3557; font-weight: bold;">Table of Contents</h1>', true, false, true, false, '');
            $pdf->addTOC(2, '', '.', 'Table of Contents');
            $pdf->endTOCPage();
        }

        return (string) $pdf->Output('', 'S');
    }

    /**
     * Writes one heading section (bookmarked for the Table of Contents), honouring the Word
     * template's page breaks only where they do any good:
     *
     * - A break is held until there is actually something to put on the next page, so a break
     *   at the very end of the document never adds a trailing blank page. The bookmark is placed
     *   after that, so the Table of Contents points at the page the heading really starts on.
     * - A break is skipped when the page is still empty: a section that ended at the very bottom
     *   of a page has already moved TCPDF onto a fresh page, and breaking again there is what left
     *   whole blank pages in the manuals.
     *
     * @param  array{level: int, title: string, html: string}  $section
     */
    private function writeSection(CompliancePdf $pdf, array $section, bool &$pendingBreak): void
    {
        $chunks = explode(self::PAGE_BREAK, $section['html']);
        $bookmarked = $section['title'] === '';

        foreach ($chunks as $index => $chunk) {
            if ($index > 0) {
                $pendingBreak = true;
            }

            // Spacer lines just before a page break only push content onto an extra page.
            if ($index < count($chunks) - 1) {
                $chunk = preg_replace('~(?:\s*'.self::EMPTY_PARAGRAPH.')+\s*$~i', '', $chunk);
            }

            if (trim($chunk) === '') {
                continue;
            }

            if ($pendingBreak && $pdf->GetY() > $pdf->getMargins()['top'] + 1) {
                $pdf->AddPage();
            }
            $pendingBreak = false;

            if (! $bookmarked) {
                $pdf->Bookmark($section['title'], $section['level'], -1);
                $bookmarked = true;
            }

            $pdf->writeHTML($chunk, true, false, true, false, '');
        }
    }

    /**
     * Cleans up PhpWord's Word-to-HTML output for the manual layout:
     *
     * - Word page breaks become PAGE_BREAK markers, applied by writeSection().
     * - Runs of identically styled spans are merged. Word often stores a sentence one word per
     *   run, and TCPDF wraps lines badly at span boundaries (a line could end after "who is"
     *   with half the width still free).
     * - The template's one- or two-line spacer paragraphs are dropped: every paragraph already
     *   gets its own spacing in the PDF, so they only showed up as large gaps. Longer runs are
     *   deliberate layout (signature space, appendix title pages) and stay, as does anything
     *   inside a table, where an empty paragraph is what gives a blank form row its height.
     * - Body paragraphs stay together across page breaks so a final line is not stranded alone.
     * - Headings lose the stray line break PhpWord puts at their start.
     */
    private function tidyManualHtml(string $html): string
    {
        $html = preg_replace('#<div style="page-break-before:\s*always;[^"]*">.*?</div>#is', self::PAGE_BREAK, $html);

        do {
            $html = preg_replace('#(<span style="([^"]*)">)((?:(?!</?span\b).)*)</span><span style="\2">#s', '$1$3', $html, -1, $merged);
        } while ($merged > 0);

        $html = preg_replace('#(<h[1-6][^>]*>)\s*(?:<br\s*/?>\s*)+#i', '$1', $html);

        $parts = preg_split('#(<table\b.*?</table>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue; // a table
            }

            // A long run right before a top-level heading is what drops an appendix title down
            // its divider page: kept. Any other run shrinks to a single blank line, or to nothing
            // when it's only a one/two-line spacer.
            $parts[$i] = preg_replace_callback(
                '~((?:\s*'.self::EMPTY_PARAGRAPH.')+)(\s*<h1\b)?~i',
                function ($m) {
                    $count = preg_match_all('~'.self::EMPTY_PARAGRAPH.'~i', $m[1]);
                    $beforeHeading = ($m[2] ?? '') !== '';

                    return match (true) {
                        $count <= 2 => "\n",
                        $beforeHeading => $m[1],
                        default => "\n<p>&nbsp;</p>\n",
                    }.($m[2] ?? '');
                },
                $part,
            );

            $parts[$i] = preg_replace_callback(
                '#<p\b([^>]*)>(.*?)</p>#is',
                static function ($m) {
                    $text = html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5);
                    if (trim(str_replace("\u{00A0}", ' ', $text)) === '') {
                        return $m[0];
                    }

                    $attributes = $m[1];
                    $styleCount = 0;
                    $attributes = preg_replace_callback(
                        '/\sstyle=(["\'])(.*?)\1/i',
                        static function ($style) {
                            $value = preg_replace('/(?:^|;)\s*page-break-inside\s*:[^;]*/i', '', $style[2]);
                            $value = trim($value, " \t\n\r\0\x0B;");
                            $value = $value === '' ? 'page-break-inside: avoid' : $value.'; page-break-inside: avoid';

                            return ' style='.$style[1].$value.$style[1];
                        },
                        $attributes,
                        1,
                        $styleCount,
                    );

                    if ($styleCount === 0) {
                        $attributes .= ' style="page-break-inside: avoid"';
                    }

                    return '<p'.$attributes.'>'.$m[2].'</p>';
                },
                $parts[$i],
            );
        }

        return implode('', $parts);
    }

    /**
     * TCPDF's core "helvetica" font (used for every generated manual — nothing here embeds a
     * TrueType font) silently fails to render a handful of "smart" typographic characters that
     * Word freely inserts into typed text: an en dash in particular comes out as an invisible
     * soft-hyphen byte rather than a dash, which is what made the templates' "– Reference bullet"
     * lines look like their bullet marker had vanished. Swapping these for their plain-ASCII
     * equivalents keeps every character on the page actually visible.
     */
    private function sanitizeForCoreFont(string $text): string
    {
        return strtr($text, [
            "\u{2013}" => '-',  // en dash
            "\u{2018}" => "'",  // left single quote
            "\u{2019}" => "'",  // right single quote / apostrophe
            "\u{201C}" => '"',  // left double quote
            "\u{201D}" => '"',  // right double quote
            "\u{2026}" => '...', // ellipsis
            "\u{00A0}" => ' ',  // non-breaking space
            "\u{25BA}" => '>',  // ► pointer (CMS No Surprises notice)
            "\u{2610}" => '[  ]', // ☐ ballot box (CMS No Surprises consent check boxes)
        ]);
    }

    /**
     * Recreates the manual's cover page from scratch using the exact colors and
     * positions measured from the source Word templates (all 4 share identical
     * branding), rather than relying on PhpWord's lossy conversion of Word's
     * floating logo/text boxes — which is what drifted from the original design.
     *
     * @param  array{title: string, logoPath: ?string, officerLabel: string, officerName: string, officerEmail: string, officerPhone: string, date: string, effectiveDate?: string}  $manual
     */
    private function drawCoverPage(CompliancePdf $pdf, array $manual): void
    {
        $pageWidth = $pdf->getPageWidth();

        // Side accent bar + its small navy foot, anchored to the page exactly as
        // in the template (both are absolutely positioned, independent of margins).
        $pdf->setFillColorArray(self::COLOR_TEAL_BAR);
        $pdf->Rect(10.97, 35.61, 2.17, 222.95, 'F');
        $pdf->setFillColorArray(self::COLOR_NAVY);
        $pdf->Rect(10.94, 261.55, 2.23, 5.12, 'F');

        // Brand header: Empower x CareCloud logo + manual title + gold rule (cover-only "first
        // page" header). Fit into the band the old eHCP logo used (13.05–30.34mm), keeping the
        // image's own proportions so a wider logo isn't stretched.
        $brandLogo = public_path('images/'.self::BRAND_LOGO);
        $dimensions = file_exists($brandLogo) ? @getimagesize($brandLogo) : false;
        if ($dimensions !== false && $dimensions[0] > 0 && $dimensions[1] > 0) {
            [$logoWidth, $logoHeight] = [60.0, 60.0 * $dimensions[1] / $dimensions[0]];
            if ($logoHeight > 17.29) {
                [$logoWidth, $logoHeight] = [17.29 * $dimensions[0] / $dimensions[1], 17.29];
            }
            $pdf->Image($brandLogo, 13.41, 13.05 + ((17.29 - $logoHeight) / 2), $logoWidth, $logoHeight);
        }
        $pdf->setTextColorArray(self::COLOR_ACCENT_BLUE);
        $pdf->setFont('helvetica', 'B', 13);
        $pdf->setXY(125.65, 17);
        $pdf->Cell($pageWidth - 125.65 - 10.75, 8, $manual['title'], 0, 0, 'L');

        $pdf->setDrawColorArray(self::COLOR_GOLD_LINE);
        $pdf->setLineWidth(0.8);
        $pdf->Line(10.75, 31.41, 204.81, 31.41);
        $pdf->setLineWidth(0.2);

        // Centered practice logo.
        if ($manual['logoPath'] !== null && file_exists($manual['logoPath'])) {
            $this->drawFittedImage($pdf, $manual['logoPath'], $pageWidth / 2, 85, 65);
        }

        // Title, date, officer block — each its own centered line, matching the layout.
        $pdf->setTextColorArray(self::COLOR_NAVY);
        $pdf->setFont('helvetica', 'BI', 22);
        $pdf->setXY(0, 168);
        $pdf->Cell($pageWidth, 10, $manual['title'], 0, 0, 'C');

        $pdf->setTextColorArray(self::COLOR_ACCENT_BLUE);
        $pdf->setFont('helvetica', 'B', 11);
        $pdf->setXY(0, 182);
        $pdf->Cell($pageWidth, 7, 'Effective Date:  '.($manual['effectiveDate'] ?? config('documents.effective_date')), 0, 0, 'C');
        $pdf->setXY(0, 189);
        $pdf->Cell($pageWidth, 7, 'Date Created:  '.$manual['date'], 0, 0, 'C');

        $pdf->setTextColorArray(self::COLOR_GREY);
        $pdf->setFont('helvetica', '', 10);
        $pdf->setXY(0, 243);
        $pdf->Cell($pageWidth, 6, "{$manual['officerLabel']}:  {$manual['officerName']}", 0, 0, 'C');
        $pdf->setXY(0, 250);
        $pdf->Cell($pageWidth, 6, "Email:  {$manual['officerEmail']}     Telephone:  {$manual['officerPhone']}", 0, 0, 'C');

        $pdf->setTextColorArray([0, 0, 0]);
    }

    /** Draws an image no larger than $maxSize×$maxSize (mm), preserving its aspect ratio, centered on $centerX. */
    private function drawFittedImage(CompliancePdf $pdf, string $path, float $centerX, float $topY, float $maxSize): void
    {
        $dimensions = @getimagesize($path);
        if ($dimensions === false || $dimensions[0] <= 0 || $dimensions[1] <= 0) {
            return;
        }

        $ratio = $dimensions[0] / $dimensions[1];
        [$width, $height] = $ratio >= 1
            ? [$maxSize, $maxSize / $ratio]
            : [$maxSize * $ratio, $maxSize];

        $pdf->Image($path, $centerX - ($width / 2), $topY, $width, $height);
    }

    /**
     * Splits the converted manual HTML into its cover-page content and one
     * entry per top-level <h1>/<h2> heading, each paired with the HTML that
     * follows it up to the next heading. Bookmarking each section exactly
     * where it starts is what powers the generated Table of Contents. The
     * cover-page content itself is discarded — drawCoverPage() replaces it.
     *
     * @return array{cover: string, sections: array<int, array{level: int, title: string, html: string}>}
     */
    private function splitIntoHeadingSections(string $html): array
    {
        $parts = preg_split('/(<h[12][^>]*>.*?<\/h[12]>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false || count($parts) < 3) {
            return ['cover' => $html, 'sections' => []];
        }

        $sections = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $tag = $parts[$i];
            $body = $parts[$i + 1] ?? '';
            $level = stripos($tag, '<h1') === 0 ? 0 : 1;
            $title = trim(html_entity_decode(strip_tags($tag), ENT_QUOTES));

            // PhpWord's HTML writer drops a heading paragraph's own run color/bold
            // (unlike regular paragraphs, where it's preserved) — so headings need
            // their source template's colors reapplied here: navy for <h1>, teal
            // for <h2>, matching DarkBlueHeading1 / BlueHeading2 in the Word styles.
            $headingColor = $level === 0 ? '#1C3557' : '#467C9D';
            $tag = preg_replace(
                '/^(<h[12])(>)/i',
                '$1 style="color: '.$headingColor.'; font-weight: bold;"$2',
                $tag,
            );

            $sections[] = ['level' => $level, 'title' => $title, 'html' => $tag.$body];
        }

        return ['cover' => $parts[0], 'sections' => $sections];
    }
}
