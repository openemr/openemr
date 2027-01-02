<?php

/**
 * Isolated tests for LayoutsUtils::isOption()
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Layouts;

use OpenEMR\Common\Layouts\LayoutsUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LayoutsUtilsTest extends TestCase
{
    #[DataProvider('isOptionProvider')]
    public function testIsOption(?string $options, string $test, bool $expected): void
    {
        self::assertSame($expected, LayoutsUtils::isOption($options, $test));
    }

    /**
     * @return array<string, array{?string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function isOptionProvider(): array
    {
        return [
            'JSON list, present'              => ['["G","P","T"]', 'P', true],
            'JSON list, absent'               => ['["G","P","T"]', 'E', false],
            'JSON single modifier'            => ['["RO"]', 'RO', true],
            'JSON multi-letter is not a letter' => ['["EP"]', 'E', false],
            'JSON non-string entries ignored' => ['[2,"T"]', '2', false],
            'legacy letters'                  => ['GPT', 'P', true],
            'legacy letters, trimmed'         => [' GP ', 'P', true],
            'legacy digits with a letter'     => ['2E', '2', true],
            'legacy with a leading zero'      => ['012', '1', true],
            // These legacy strings are valid JSON numbers, so they have never matched.
            'legacy all-digit string'         => ['2', '2', false],
            'legacy "0"'                      => ['0', '0', false],
            'legacy JSON exponent number'     => ['2E0', 'E', false],
            'comma but not JSON'              => ['G,P', 'P', false],
            'non-ASCII legacy string'         => ['é0', '0', false],
            'JSON scalar'                     => ['"T"', 'T', false],
            'string null'                     => ['null', 'n', false],
            'empty string'                    => ['', 'E', false],
            'null'                            => [null, 'E', false],
        ];
    }
    public function testMultiselectPresentMarkerName(): void
    {
        self::assertSame('layout_present_city', LayoutsUtils::multiselectPresentMarkerName('city'));
        self::assertSame('layout_present_em_industry', LayoutsUtils::multiselectPresentMarkerName('em_industry'));
    }

    public function testMultiselectPresentMarkerHtml(): void
    {
        self::assertSame(
            "<input type='hidden' name='layout_present_city' value='1' />",
            LayoutsUtils::multiselectPresentMarkerHtml('city')
        );
        self::assertSame('', LayoutsUtils::multiselectPresentMarkerHtml('city', 'disabled'));
        self::assertSame('', LayoutsUtils::multiselectPresentMarkerHtml(''));
        self::assertSame(
            "<input type='hidden' name='layout_present_a&#039;b' value='1' />",
            LayoutsUtils::multiselectPresentMarkerHtml("a'b")
        );
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('isSubmittedFieldProvider')]
    public function testIsSubmittedField(int $dataType, string $fieldId, array $post, bool $expected): void
    {
        self::assertSame($expected, LayoutsUtils::isSubmittedField($dataType, $fieldId, $post));
    }

    /**
     * @return array<string, array{int, string, array<string, mixed>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function isSubmittedFieldProvider(): array
    {
        return [
            'regular text field present'              => [2, 'city', ['form_city' => 'Madison'], true],
            'regular text field omitted'              => [2, 'city', [], false],
            'regular text field marker only ignored'  => [2, 'city', ['layout_present_city' => '1'], false],
            'checkboxes (type 21) omitted still save' => [21, 'flags', [], true],
            'type 36 multi-select with selections'    => [36, 'city', ['form_city' => ['a', 'b'], 'layout_present_city' => '1'], true],
            'type 36 multi-select without marker'     => [36, 'city', ['form_city' => ['a']], true],
            'type 36 multi-select cleared with marker' => [36, 'city', ['layout_present_city' => '1'], true],
            'type 36 multi-select disabled/omitted'   => [36, 'city', [], false],
            'type 36 employer multi-select cleared'   => [36, 'em_city', ['layout_present_em_city' => '1'], true],
            'type 33 multi-select cleared with marker' => [33, 'tags', ['layout_present_tags' => '1'], true],
            'type 33 multi-select disabled/omitted'   => [33, 'tags', [], false],
            'type 44 facility multi-select cleared'   => [44, 'fac', ['layout_present_fac' => '1'], true],
            'type 44 facility multi-select omitted'   => [44, 'fac', [], false],
            'type 45 provider multi-select cleared'   => [45, 'prov', ['layout_present_prov' => '1'], true],
            'type 45 provider multi-select omitted'   => [45, 'prov', [], false],
            'other field marker does not trigger'     => [36, 'city', ['layout_present_state' => '1'], false],
            'empty field id returns false'            => [36, '', ['layout_present_' => '1'], false],
        ];
    }

    /**
     * @param list<string> $knownIds
     * @param list<string> $expected
     */
    #[DataProvider('unmatchedStoredIdsProvider')]
    public function testUnmatchedStoredIds(string $stored, array $knownIds, array $expected): void
    {
        $this->assertSame($expected, LayoutsUtils::unmatchedStoredIds($stored, $knownIds));
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function unmatchedStoredIdsProvider(): array
    {
        return [
            'empty value'                  => ['', ['3', '4'], []],
            'all ids known'                => ['3|4', ['3', '4'], []],
            'deleted facility kept'        => ['3|9', ['3', '4'], ['9']],
            'only an unknown id'           => ['9', ['3', '4'], ['9']],
            'unspecified zero ignored'     => ['0|3', ['3'], []],
            'empty segments ignored'       => ['|9||', ['3'], ['9']],
            'duplicates reported once'     => ['9|9', ['3'], ['9']],
            'no facilities at all'         => ['5|6', [], ['5', '6']],
        ];
    }
}
