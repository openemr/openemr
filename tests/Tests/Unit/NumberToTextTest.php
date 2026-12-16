<?php

/* Copyright © 2010 by Andrew Moore */
/* Licensing information appears at the end of this file. */
namespace OpenEMR\Tests\Unit;

use NumberToText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NumberToTextTest extends TestCase
{
    #[DataProvider('cases')]
    public function testConvert(int $numeral, string $text): void
    {
        $ntt = new NumberToText($numeral);
        $this->assertEquals($text, $ntt->convert(), "'$numeral' converts to '$text'");
    }
    /** @codeCoverageIgnore Data providers run before coverage instrumentation starts. */
    public static function cases(): array
    {
        return [ [ 0,     'zero'],
                  [ 1,     'one'],
                  [ 14000, 'fourteen thousand'],
                  [ 9,     'nine'],
                  [ 99,    'ninety-nine'],
                  [ 100,   'one hundred'],
                  [ 1000,  'one thousand'],
                  [ 1111,  'one thousand one hundred eleven'],
                  ];
    }
}
/*
This file is free software: you can redistribute it and/or modify it under the
terms of the GNU General Public License as publish by the Free Software
Foundation.
This file is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE.  See the GNU General Public License for more details.
You should have received a copy of the GNU General Public Licence along with
this file.  If not see <http://www.gnu.org/licenses/>.
*/
