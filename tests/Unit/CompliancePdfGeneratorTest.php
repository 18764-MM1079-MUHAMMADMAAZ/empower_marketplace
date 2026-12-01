<?php

namespace Tests\Unit;

use App\Services\CompliancePdfGenerator;
use PHPUnit\Framework\TestCase;

class CompliancePdfGeneratorTest extends TestCase
{
    private function sanitize(string $text): string
    {
        $generator = new CompliancePdfGenerator;
        $method = new \ReflectionMethod($generator, 'sanitizeForCoreFont');
        $method->setAccessible(true);

        return $method->invoke($generator, $text);
    }

    /**
     * TCPDF's core "helvetica" font can't render an en dash — Word's own bullet-style reference
     * text in the manual templates uses "– " as a plain-text marker, so without this the entire
     * line renders with an invisible glyph in place of its bullet.
     */
    public function test_en_dash_is_replaced_with_a_plain_hyphen(): void
    {
        $this->assertSame(
            '- Name the board members.',
            $this->sanitize("\u{2013} Name the board members.")
        );
    }

    public function test_smart_quotes_are_replaced_with_straight_quotes(): void
    {
        $this->assertSame(
            '"quoted" and it\'s fine',
            $this->sanitize("\u{201C}quoted\u{201D} and it\u{2019}s fine")
        );
    }

    public function test_ellipsis_and_non_breaking_space_are_replaced(): void
    {
        $this->assertSame(
            'wait for it... then go',
            $this->sanitize("wait for it\u{2026} then\u{00A0}go")
        );
    }

    /** The CMS No Surprises notice (Appendix B) uses ► pointers and ☐ consent check boxes. */
    public function test_notice_pointers_and_check_boxes_stay_visible(): void
    {
        $this->assertSame(
            '>Review your detailed estimate. [  ] [facility name]',
            $this->sanitize("\u{25BA}Review your detailed estimate. \u{2610} [facility name]")
        );
    }

    private function tidy(string $html): string
    {
        $generator = new CompliancePdfGenerator;
        $method = new \ReflectionMethod($generator, 'tidyManualHtml');

        return $method->invoke($generator, $html);
    }

    public function test_word_by_word_spans_are_merged_so_lines_wrap_normally(): void
    {
        $html = '<p><span style="color: #5E5E5E;">who is enrolled</span><span style="color: #5E5E5E;"> </span><span style="color: #5E5E5E;">in the program</span><span style="font-weight: bold;">Bold</span></p>';

        $this->assertSame(
            '<p style="page-break-inside: avoid"><span style="color: #5E5E5E;">who is enrolled in the program</span><span style="font-weight: bold;">Bold</span></p>',
            $this->tidy($html)
        );
    }

    public function test_manual_body_paragraphs_are_kept_together_without_losing_existing_styles(): void
    {
        $this->assertSame(
            '<p class="body" style="color: #5E5E5E; page-break-inside: avoid">Keep this paragraph together.</p>',
            $this->tidy('<p class="body" style="color: #5E5E5E">Keep this paragraph together.</p>')
        );
    }

    public function test_spacer_paragraphs_are_dropped_but_layout_runs_and_tables_are_kept(): void
    {
        $empty = '<p>&nbsp;</p>';
        $html = '<p>A</p>'.$empty.'<p>B</p>'                       // spacer: gone
            .str_repeat($empty, 5).'<p>C</p>'                       // long gap: one blank line
            .str_repeat($empty, 20).'<h1>Appendix B</h1>'           // divider page layout: kept
            .'<table><tr><td>'.$empty.'</td></tr></table>';         // blank form row: kept

        $tidy = $this->tidy($html);

        $this->assertStringContainsString(
            '<p style="page-break-inside: avoid">A</p>'."\n".'<p style="page-break-inside: avoid">B</p>',
            $tidy
        );
        $b = '<p style="page-break-inside: avoid">B</p>';
        $c = '<p style="page-break-inside: avoid">C</p>';
        $this->assertSame(1, substr_count(substr($tidy, strpos($tidy, $b), strpos($tidy, $c) - strpos($tidy, $b)), $empty));
        $this->assertStringContainsString(str_repeat($empty, 20).'<h1>Appendix B</h1>', $tidy);
        $this->assertStringContainsString('<td>'.$empty.'</td>', $tidy);
    }

    public function test_page_breaks_become_markers_and_headings_lose_their_leading_line_break(): void
    {
        $tidy = $this->tidy('<p>End</p><div style="page-break-before: always; height: 0; margin: 0; padding: 0; overflow: hidden;">&#160;</div><h1><br />'."\n".'<span>Next</span></h1>');

        $this->assertSame(
            '<p style="page-break-inside: avoid">End</p><!--manual-page-break--><h1><span>Next</span></h1>',
            $tidy
        );
    }

    public function test_plain_ascii_text_is_left_unchanged(): void
    {
        $text = 'Compliance & Ethics Program - Section 1.';

        $this->assertSame($text, $this->sanitize($text));
    }
}
