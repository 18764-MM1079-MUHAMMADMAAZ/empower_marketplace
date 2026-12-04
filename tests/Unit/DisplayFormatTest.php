<?php

namespace Tests\Unit;

use App\Support\DisplayFormat;
use PHPUnit\Framework\TestCase;

class DisplayFormatTest extends TestCase
{
    public function test_us_phone_numbers_show_with_the_country_code(): void
    {
        $this->assertSame('+1 (732) 555-0148', DisplayFormat::phone('7325550148'));
        $this->assertSame('+1 (732) 555-0148', DisplayFormat::phone('(732) 555-0148'));
        $this->assertSame('+1 (732) 555-0148', DisplayFormat::phone('+1 732.555.0148'));
        $this->assertSame('hotline@example.com', DisplayFormat::phone(' hotline@example.com '));
        $this->assertNull(DisplayFormat::phone(' '));
    }

    public function test_the_ein_shows_as_xx_xxxxxxx(): void
    {
        $this->assertSame('12-3456789', DisplayFormat::ein('123456789'));
        $this->assertSame('12-3456789', DisplayFormat::ein('12-3456789'));
        $this->assertSame('12345', DisplayFormat::ein('12345'));
        $this->assertNull(DisplayFormat::ein(null));
    }

    public function test_an_address_drops_empty_parts_and_stray_separators(): void
    {
        $this->assertSame('7 Clyde Road, Somerset, NJ 08873', DisplayFormat::address('7 Clyde Road,, Somerset , NJ 08873,'));
        $this->assertSame('7 Clyde Road, NJ 08873', DisplayFormat::address(', 7 Clyde Road, ,NJ 08873'));
        $this->assertNull(DisplayFormat::address(' , ,'));
    }
}
