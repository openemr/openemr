<?php

/**
 * Layout field rules reject a value that does not match, and the names
 * pattern no longer treats the characters between Z and a as letters.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\LayoutFieldConstraint;
use PHPUnit\Framework\TestCase;

final class LayoutFieldConstraintTest extends TestCase
{
    public function testNamesPatternDropsTheExtraCharacters(): void
    {
        $pattern = LayoutFieldConstraint::repairPattern("[a-zA-z]+([ '-\\s][a-zA-Z]+)*");

        $this->assertSame("[A-Za-z]+(?:[ '\\s-][A-Za-z]+)*", $pattern);
        $this->assertNull(LayoutFieldConstraint::rejects('Ada Lovelace', ['format' => ['pattern' => $pattern]]));
        $this->assertNull(LayoutFieldConstraint::rejects("Mary-Jane O'Brien", ['format' => ['pattern' => $pattern]]));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('Ada_Lovelace', ['format' => ['pattern' => $pattern]]));
    }

    public function testACustomPatternIsNotReplaced(): void
    {
        $custom = "[A-Za-z0-9]+(?:[ '-][A-Za-z0-9]+)*";

        $this->assertSame($custom, LayoutFieldConstraint::repairPattern($custom));
        $this->assertSame('^(?:foo|bar)$', LayoutFieldConstraint::anchored('foo|bar'));
    }

    public function testEmailRule(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('', ['email' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('ada@example.com', ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects('not-an-email', ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects('a@b..c', ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects("ada@example.com\n", ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects('a..b@example.com', ['email' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('a.b@example.com', ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects("a\u{00A0}b@example.com", ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects("\xFF@example.com", ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects('"a b"@example.com', ['email' => true]));
        $this->assertSame('email', LayoutFieldConstraint::rejects('ada@exam/ple.com', ['email' => true]));
    }

    public function testEncounterScriptContainsTheEmailCheck(): void
    {
        $script = LayoutFieldConstraint::javascript(
            ['form_note' => ['email' => true]],
            'The value does not match the rule for this field',
        );

        $this->assertStringContainsString('form_note', $script);
        $this->assertStringContainsString('[A-Za-z]{2,}', $script);
        $this->assertStringContainsString('The value does not match the rule for this field', $script);
        $this->assertStringContainsString('return false', $script);
    }

    public function testADateRuleRejectsTextThatIsNotADay(): void
    {
        $this->assertSame('past', LayoutFieldConstraint::rejects('not-a-date', ['pastDate' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('01/02/2020', ['pastDate' => true]));
        $this->assertSame('integer', LayoutFieldConstraint::rejects('abc', ['numericality' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('ada@example.com', ['email' => ['message' => 'no']]));
    }

    public function testADateMustBeTheWholeValue(): void
    {
        $this->assertSame('past', LayoutFieldConstraint::rejects('1990-01-01 trailing', ['pastDate' => true]));
        $this->assertSame('past', LayoutFieldConstraint::rejects('02/31/1999', ['pastDate' => true]));
        $this->assertSame('past', LayoutFieldConstraint::rejects('1990-01-01 99:99', ['pastDate' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('1990-01-01 10:15:00', ['pastDate' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('01/02/1990 23:59', ['pastDate' => true]));

        $script = LayoutFieldConstraint::javascript(['form_when' => ['pastDate' => true]], 'Check the date');
        $this->assertStringContainsString('setUTCFullYear', $script);
    }

    public function testADisabledDateRuleDoesNotReject(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('2099-01-01', ['pastDate' => false]));
        $this->assertSame('', LayoutFieldConstraint::javascript(['form_when' => ['pastDate' => false]], 'bad'));
    }

    public function testAnIntegerRuleRejectsATrailingNewline(): void
    {
        $this->assertSame('integer', LayoutFieldConstraint::rejects("42\n", ['numericality' => ['onlyInteger' => true]]));
    }

    public function testAUrlRuleRejectsAScriptAddress(): void
    {
        $this->assertSame('url', LayoutFieldConstraint::rejects('javascript:alert(1)', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects("https://example.com/\u{00A0}a", ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://example.com/a', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://example.com/chart', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('HTTPS://example.com/a', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://?', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('http://host:abc', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://example.com:99999', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://example.com:080/a', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://example.com:80/a', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://example..com', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://a-.b', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://[:::]', ['url' => true]));
        $this->assertSame('url', LayoutFieldConstraint::rejects('https://[a]', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://[::1]/a', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://[a::]/a', ['url' => true]));
        $this->assertStringContainsString('match[2] === String(port)', LayoutFieldConstraint::checkerSource());
    }

    public function testNumericalityHonorsTheFourOperators(): void
    {
        $this->assertSame('range', LayoutFieldConstraint::rejects('-1', ['numericality' => ['greaterThan' => 0]]));
        $this->assertNull(LayoutFieldConstraint::rejects('1', ['numericality' => ['greaterThan' => 0]]));
        $this->assertSame('range', LayoutFieldConstraint::rejects('5', ['numericality' => ['lessThan' => 5]]));
        $this->assertSame('range', LayoutFieldConstraint::rejects('4', ['numericality' => ['equalTo' => 5]]));
        $this->assertSame('range', LayoutFieldConstraint::rejects('5', ['numericality' => ['divisibleBy' => 2]]));
        $this->assertNull(LayoutFieldConstraint::rejects('4', ['numericality' => ['divisibleBy' => 2]]));
        $this->assertNull(LayoutFieldConstraint::rejects('5', ['numericality' => ['divisibleBy' => 0]]));
    }

    public function testAPatternMayContainASlash(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('01/02/2020', ['format' => ['pattern' => '\d{2}\/\d{2}\/\d{4}']]));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects("Ada Lovelace\n", ['format' => ['pattern' => "[A-Za-z]+(?:[ '-][A-Za-z]+)*"]]));
    }

    public function testAnEscapedDollarIsNotAnEndAnchor(): void
    {
        $this->assertSame('^(?:\d+\$)$', LayoutFieldConstraint::anchored('\d+\$'));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('100$ trailing', ['format' => ['pattern' => '\d+\$']]));
        $this->assertNull(LayoutFieldConstraint::rejects('100$', ['format' => ['pattern' => '\d+\$']]));
    }

    public function testAnAlternationIsAnchoredOnBothSides(): void
    {
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('fooXYZ', ['format' => ['pattern' => '^foo|bar']]));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('XYZbar', ['format' => ['pattern' => 'foo|bar$']]));
        $this->assertNull(LayoutFieldConstraint::rejects('foo', ['format' => ['pattern' => '^foo|bar']]));
        $this->assertNull(LayoutFieldConstraint::rejects('bar', ['format' => ['pattern' => 'foo|bar$']]));
    }

    public function testLuhnRejectsLetters(): void
    {
        $this->assertSame('luhn', LayoutFieldConstraint::rejects('abc0def', ['luhn' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('79927398713', ['luhn' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('7992-7398-713', ['luhn' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects("7992\u{00A0}7398\u{00A0}713", ['luhn' => true]));
        $script = LayoutFieldConstraint::javascript(['form_card' => ['luhn' => true]], 'Check the number');
        $this->assertStringContainsString('/^[\\d\\s-]+$/', $script);
    }

    public function testADateRuleRequiresACalendarDay(): void
    {
        $this->assertSame('date', LayoutFieldConstraint::rejects('not-a-date', ['date' => ['dateOnly' => true]]));
        $this->assertNull(LayoutFieldConstraint::rejects('2020-01-02', ['date' => ['dateOnly' => true]]));
        $script = LayoutFieldConstraint::javascript(['form_when' => ['date' => ['dateOnly' => true]]], 'Check the date');
        $this->assertStringContainsString('setUTCFullYear', $script);
        $this->assertStringNotContainsString('"futureDate"', $script);
        $this->assertStringNotContainsString('"pastDate"', $script);
    }

    public function testAFutureYearRuleRejectsThisYear(): void
    {
        $rule = ['futureDate' => ['onlyYear' => true]];
        $this->assertSame('future', LayoutFieldConstraint::rejects(date('Y') . '-12-31', $rule));
        $this->assertNull(LayoutFieldConstraint::rejects(((int) date('Y') + 1) . '-01-01', $rule));
        $script = LayoutFieldConstraint::javascript(['form_when' => $rule], 'Check the date');
        $this->assertStringContainsString('day.slice(0, 4) <= today.slice(0, 4)', $script);
    }

    public function testADateOnlyRuleRejectsATime(): void
    {
        $rule = ["date" => ["dateOnly" => true]];
        $this->assertSame("date", LayoutFieldConstraint::rejects("2020-01-02 10:15:00", $rule));
        $this->assertNull(LayoutFieldConstraint::rejects("2020-01-02", $rule));
        $script = LayoutFieldConstraint::javascript(["form_when" => $rule], "Check the date");
        $this->assertStringContainsString('"dateOnly":true', $script);
    }

    public function testAPatternMayContainTheMatchDelimiter(): void
    {
        $pattern = "a\x1fb";
        $this->assertNull(LayoutFieldConstraint::rejects($pattern, ["format" => ["pattern" => $pattern]]));
        $this->assertSame("pattern", LayoutFieldConstraint::rejects("axb", ["format" => ["pattern" => $pattern]]));
    }

    public function testADateOnlyPastYearRejectsATimeInTheBrowserCheck(): void
    {
        $rule = ['date' => ['dateOnly' => true], 'pastDate' => ['onlyYear' => true]];
        $this->assertSame('date', LayoutFieldConstraint::rejects('2020-01-02 10:15:00', $rule));
        $script = LayoutFieldConstraint::javascript(['form_when' => $rule], 'Check the date');
        $this->assertStringContainsString('"dateOnly":true', $script);
        $this->assertStringContainsString('"onlyYear":true', $script);
    }

    public function testAPatternMayContainEveryUsualDelimiter(): void
    {
        $pattern = "a\x1fb\x1ec~d";
        $this->assertNull(LayoutFieldConstraint::rejects($pattern, ['format' => ['pattern' => $pattern]]));
    }

    public function testWhitespaceIsNotAnEmail(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('   ', ['email' => true]));
    }

    public function testADayFirstDateIsAPastDay(): void
    {
        $rule = ['pastDate' => true];

        $this->assertNull(LayoutFieldConstraint::rejects('31/01/2020', $rule, 2));
        $this->assertSame('past', LayoutFieldConstraint::rejects('31/01/2020', $rule, 1));
    }

    public function testAUrlSchemeIgnoresCase(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('HTTPS://example.com/a', ['url' => true]));
    }

    public function testAPatternFlagIgnoresCase(): void
    {
        $rule = ['format' => ['pattern' => 'abc', 'flags' => 'i']];

        $this->assertNull(LayoutFieldConstraint::rejects('ABC', $rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('ABC', ['format' => ['pattern' => 'abc']]));
    }

    public function testAMultilineFlagDoesNotOpenThePattern(): void
    {
        $rule = ['format' => ['pattern' => 'abc', 'flags' => 'm']];

        $this->assertSame('pattern', LayoutFieldConstraint::rejects("abc\nnot-abc", $rule));
    }

    public function testARepeatedFlagStaysCaseInsensitive(): void
    {
        $rule = ['format' => ['pattern' => 'abc', 'flags' => 'ii']];

        $this->assertNull(LayoutFieldConstraint::rejects('ABC', $rule));
    }
    public function testATwelveHourTimeIsADay(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('01/02/2020 2:30 pm', ['date' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('2020-01-02 14:05', ['date' => true]));
        $this->assertSame('date', LayoutFieldConstraint::rejects('01/02/2020 2:30', ['date' => true]));
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString('[AaPp][Mm]', $source);
        $this->assertStringContainsString(':[0-9A-Fa-f:.]*', $source);
    }

    public function testRepairedNamesPatternRejectsBracketCharactersBetweenZAndA(): void
    {
        $rule = ['format' => ['pattern' => "[A-Za-z]+(?:[ '-][A-Za-z]+)*"]];

        $this->assertNull(LayoutFieldConstraint::rejects("O'Connor-Smith", $rule));
        $this->assertNull(LayoutFieldConstraint::rejects('Mary Jane', $rule));
        foreach (['A[B', 'A\\B', 'A]B', 'A^B', 'A_B'] as $bad) {
            $this->assertSame('pattern', LayoutFieldConstraint::rejects($bad, $rule));
        }
    }

    public function testInvalidStoredPcreDoesNotEmitWarning(): void
    {
        $rule = ['format' => ['pattern' => '[unclosed']];

        $this->assertSame('pattern', LayoutFieldConstraint::rejects('Alice', $rule));
    }

    public function testSingleDigitDisplayDateIsAPastDay(): void
    {
        $this->assertNull(LayoutFieldConstraint::rejects('1/2/2020', ['pastDate' => true], 1));
        $this->assertSame('past', LayoutFieldConstraint::rejects('2020-1-2', ['pastDate' => true], 1));

        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString('$checkedValue = trim($postedDate);', $save);
        $this->assertStringContainsString("rejects(\$checkedEntry, \$storedRule, \$dateFormat)", $save);
    }

    public function testTextInputSetChecksEachPostedEntry(): void
    {
        $rule = ['numericality' => ['onlyInteger' => true]];
        foreach (['42'] as $entry) {
            $this->assertNull(LayoutFieldConstraint::rejects($entry, $rule));
        }
        $this->assertSame('integer', LayoutFieldConstraint::rejects('one:42|two:', $rule));
        $this->assertSame('integer', LayoutFieldConstraint::rejects('abc', $rule));

        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString("if (is_array(\$postedGroup))", $save);

        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString("groupPrefix = name + '['", $source);
        $this->assertStringContainsString('groupEl.name.indexOf(groupPrefix) === 0', $source);
    }

    public function testRepairedNamesRuleTreatsUnicodeWhitespaceAsASpace(): void
    {
        $rule = ['format' => ['pattern' => "[A-Za-z]+(?:[ '\\s-][A-Za-z]+)*"]];
        $old = ['format' => ['pattern' => "[a-zA-z]+([ '-\\s][a-zA-Z]+)*"]];

        $this->assertNull(LayoutFieldConstraint::rejects("Ada\u{00A0}Lovelace", $rule));
        $this->assertNull(LayoutFieldConstraint::rejects("Ada\tLovelace", $rule));
        $this->assertNull(LayoutFieldConstraint::rejects("Ada\u{00A0}Lovelace", $old));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('A[B', $rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects("Ada\u{00A0}Lovelace1", $rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects("Ada\u{00A0}Lovelace", ['format' => ['pattern' => '[A-Za-z]+ [A-Za-z]+']]));

        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString("v = v.replace(/\\s/g, ' ');", $source);
    }

    public function testBrowserDateCutoffUsesTheSiteDate(): void
    {
        $script = LayoutFieldConstraint::javascript(['form_when' => ['pastDate' => true]], 'Check the date');
        $this->assertStringContainsString('"today":"' . date('Y-m-d') . '"', $script);
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString('payload.today', $source);
        $this->assertStringContainsString('payload.timeZone', $source);
        $this->assertStringContainsString('Intl.DateTimeFormat', $source);

        $page = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString("'today' => date('Y-m-d'),", $page);
        $this->assertStringContainsString("'timeZone' => date_default_timezone_get(),", $page);
    }

    public function testRefusedPortalSaveGivesTheParentTheFormId(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString('(!$alertmsg || $formid || ($layoutRuleRejected ?? false) === true)', $page);
        $this->assertStringContainsString('(($layoutRuleRejected ?? false) === true ? ', $page);
        $this->assertStringContainsString(', lbfRefused: true', $page);

        $portal = (string) file_get_contents(dirname(__DIR__, 5) . '/portal/patient/scripts/app/onsitedocuments.js');
        $this->assertSame(5, substr_count($portal, "page.onsiteDocument.set('encounter', refusedFormId);"));
    }

    public function testRefusedClinicalFieldRedisplaysThePostedFeeSheetLines(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString('$keepPostedFeeSheet = ($layoutRuleRejected ?? false) === true', $page);
        $this->assertStringContainsString("\$postedRequest['form_fs_bill'] ?? null", $page);
        $this->assertStringContainsString("\$postedRequest['form_fs_prod'] ?? null", $page);
        $this->assertStringContainsString('if (!$keepPostedFeeSheet) {', $page);
        $this->assertSame(2, substr_count($page, 'if (!$keepPostedFeeSheet) {'));
    }

    public function testNormalizeDatePadsSingleDigitUsDatesToIso(): void
    {
        $this->assertSame('2020-01-02', LayoutFieldConstraint::normalizeDate('1/2/2020', 1));
        $this->assertSame('2020-02-01', LayoutFieldConstraint::normalizeDate('1/2/2020', 2));
        $this->assertSame('2020-01-02', LayoutFieldConstraint::normalizeDate('2020-01-02', 0));
        $this->assertNull(LayoutFieldConstraint::normalizeDate('not-a-date', 1));
    }

    public function testCheckerSourcePassesTodayToLbfConstraintBad(): void
    {
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString('function lbfConstraintBad(v, rule, dateFormat, today)', $source);
        $this->assertStringContainsString('lbfConstraintBad(v, rule, dateFormat, today)', $source);
        $this->assertStringNotContainsString('typeof payload.today === \'string\' ? payload.today : \'\';\n            if (rule.pastDate)', $source);
    }
    public function testACustomPatternUsesAsciiWhitespaceOnBothSides(): void
    {
        $this->assertSame('pattern', LayoutFieldConstraint::rejects("A\u{00A0}B", ['format' => 'A\sB']));
        $this->assertNull(LayoutFieldConstraint::rejects('A B', ['format' => 'A\sB']));
        $this->assertNull(LayoutFieldConstraint::rejects("A\u{00A0}B", ['format' => '\S+']));
        $this->assertStringContainsString('body = lbfAsciiSpace(body);', LayoutFieldConstraint::checkerSource());
    }

    public function testStringFormatRulesAreEnforced(): void
    {
        $rules = ['format' => '[A-Z]+'];
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('abc', $rules));
        $this->assertNull(LayoutFieldConstraint::rejects('ABC', $rules));
        $script = LayoutFieldConstraint::javascript(['form_code' => $rules], 'Check the code');
        $this->assertStringContainsString('[A-Z]+', $script);
    }

    public function testEmailLocalPartRejectsAComma(): void
    {
        $this->assertSame('email', LayoutFieldConstraint::rejects('a,b@example.com', ['email' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('ada.lovelace+notes@example.com', ['email' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects("jos\u{00E9}@example.com", ['email' => true]));
    }

    public function testSavedUrlSchemesAreEnforced(): void
    {
        $https = ['url' => ['schemes' => ['https']]];
        $this->assertSame('url', LayoutFieldConstraint::rejects('http://example.com', $https));
        $this->assertNull(LayoutFieldConstraint::rejects('https://example.com', $https));
        $this->assertNull(LayoutFieldConstraint::rejects('http://example.com', ['url' => true]));
        $this->assertNull(LayoutFieldConstraint::rejects('https://example.com', ['url' => true]));
    }

    public function testSavedDateBoundsAreInclusive(): void
    {
        $rule = ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']];
        $this->assertSame('date', LayoutFieldConstraint::rejects('2020-01-02', $rule));
        $this->assertSame('date', LayoutFieldConstraint::rejects('2026-01-01', $rule));
        $this->assertNull(LayoutFieldConstraint::rejects('2025-01-01', $rule));
        $this->assertNull(LayoutFieldConstraint::rejects('2025-12-31', $rule));
        $this->assertNull(LayoutFieldConstraint::rejects('2020-01-02', ['date' => ['dateOnly' => true]]));
    }

    public function testCustomPatternCountsUnicodeCodePoints(): void
    {
        $rule = ['format' => ['pattern' => '.{1,10}']];
        $this->assertNull(LayoutFieldConstraint::rejects('漢字漢字', $rule));
        $this->assertNull(LayoutFieldConstraint::rejects("\u{1F600}\u{1F600}", $rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('abcdefghijk', $rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects("A\u{00A0}B", ['format' => 'A\\sB']));
    }

    public function testBrowserCheckerMatchesTheServerOnSavedOptions(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $cases = [
            ['a,b@example.com', ['email' => true], 1],
            ['ada@example.com', ['email' => true], 0],
            ['http://example.com', ['url' => ['schemes' => ['https']]], 1],
            ['https://example.com', ['url' => ['schemes' => ['https']]], 0],
            ['http://example.com', ['url' => true], 0],
            ['2020-01-02', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], 1],
            ['2025-01-01', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], 0],
            ['2025-12-31', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], 0],
            ['漢字漢字', ['format' => ['pattern' => '.{1,10}']], 0],
            ["\u{1F600}\u{1F600}", ['format' => ['pattern' => '.{1,10}']], 0],
        ];
        $payload = [];
        foreach ($cases as $case) {
            $payload[] = ['value' => $case[0], 'rule' => $case[1], 'bad' => $case[2]];
            $server = LayoutFieldConstraint::rejects($case[0], $case[1]);
            $this->assertSame($case[2] === 1, $server !== null, 'server ' . $case[0]);
        }
        $dir = sys_get_temp_dir() . '/lbf-constraint-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/checker.js', LayoutFieldConstraint::checkerSource());
        file_put_contents($dir . '/cases.json', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $js = <<<'JS'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2] + '/checker.js', 'utf8');
const cases = JSON.parse(fs.readFileSync(process.argv[2] + '/cases.json', 'utf8'));
eval(src);
let failed = 0;
for (const c of cases) {
  const bad = lbfConstraintBad(c.value, c.rule, 1, '2026-12-29') ? 1 : 0;
  if (bad !== c.bad) {
    failed++;
    console.log('MISMATCH ' + JSON.stringify(c.value) + ' got ' + bad + ' want ' + c.bad);
  }
}
process.exit(failed === 0 ? 0 : 1);
JS;
        file_put_contents($dir . '/run.js', $js);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($dir . '/run.js') . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
        foreach (['checker.js', 'cases.json', 'run.js'] as $file) {
            unlink($dir . '/' . $file);
        }
        rmdir($dir);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function testRejectedNewFormInputIsKeptForRedisplayOnly(): void
    {
        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertSame(3, substr_count($save, '$rememberRejected();'));
        $this->assertStringContainsString('array_key_exists($field_id, $redisplayOnlyValues)', $save);
        $this->assertStringNotContainsString('$postedNewFormValues[$fieldKey] = $redisplayOnlyValues', $save);
    }

    public function testExtraFieldPanelStaysInsideTheViewport(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $panel = dirname(__DIR__, 5) . '/library/js/layout_ext_panel.js';
        $js = <<<'JS'
const fs = require('fs');
eval(fs.readFileSync(process.argv[2], 'utf8'));
function place(viewportWidth, viewH, barBottom) {
  global.window = {innerHeight: viewH, pageXOffset: 0, pageYOffset: 0};
  global.document = {
    documentElement: {scrollLeft: 0, scrollTop: 0},
    querySelector: () => barBottom === null ? null : {getBoundingClientRect: () => ({bottom: barBottom})},
  };
  const panel = {style: {}, offsetWidth: 0, offsetHeight: 200};
  const anchor = {offsetHeight: 10};
  const placed = oeLayoutExtPlace(panel, anchor, viewportWidth, () => 0);
  return {width: panel.style.width, maxWidth: panel.style.maxWidth, maxHeight: panel.style.maxHeight, y: placed.y};
}
const narrow = place(200, 800, null);
const wide = place(900, 800, null);
const short = place(600, 180, 80);
const tall = place(600, 800, null);
const result = {narrow, wide, short, tall};
console.log(JSON.stringify(result));
JS;
        $file = tempnam(sys_get_temp_dir(), 'panel');
        file_put_contents($file, $js);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($panel) . ' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode("\n", $out), true);
        $this->assertIsArray($result);
        $this->assertSame('200px', $result['narrow']['width']);
        $this->assertSame('200px', $result['narrow']['maxWidth']);
        $this->assertSame('750px', $result['wide']['width']);
        $this->assertSame('84px', $result['short']['maxHeight']);
        $this->assertSame('784px', $result['tall']['maxHeight']);
    }
}
