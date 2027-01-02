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
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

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
        $cases = [
            ['a,b@example.com', ['email' => true], true],
            ['ada@example.com', ['email' => true], false],
            ['http://example.com', ['url' => ['schemes' => ['https']]], true],
            ['https://example.com', ['url' => ['schemes' => ['https']]], false],
            ['http://example.com', ['url' => true], false],
            ['ftp://example.com', ['url' => ['schemes' => ['ftp']]], false],
            ['2020-01-02', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], true],
            ['2025-01-01', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], false],
            ['2025-12-31', ['date' => ['dateOnly' => true, 'earliest' => '2025-01-01', 'latest' => '2025-12-31']], false],
            ['漢字漢字', ['format' => ['pattern' => '.{1,10}']], false],
            ["\u{1F600}\u{1F600}", ['format' => ['pattern' => '.{1,10}']], false],
            ['123-45-6789', ['format' => ['pattern' => '\\d{3}\\-\\d{2}\\-\\d{4}']], false],
        ];
        foreach ($cases as $case) {
            $server = LayoutFieldConstraint::rejects($case[0], $case[1]);
            $this->assertSame($case[2], $server !== null, 'server ' . $case[0]);
        }
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString("flags += 'u';", $source);
        $this->assertStringContainsString('body = lbfUnicodeEscapes(body);', $source);
        $this->assertStringContainsString('lbfSchemeAllowed(value, rule)', $source);
        $this->assertStringContainsString('rule.date.earliest', $source);
    }

    public function testRejectedNewFormInputIsKeptForRedisplayOnly(): void
    {
        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertSame(3, substr_count($save, '$rememberRejected();'));
        $this->assertStringContainsString('array_key_exists($field_id, $redisplayOnlyValues)', $save);
        $this->assertStringNotContainsString('$postedNewFormValues[$fieldKey] = $redisplayOnlyValues', $save);
    }

    /**
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function literalBraceCases(): array
    {
        return [
            ['foo{bar}', 'foo{bar}', false],
            ['foo{bar}', 'foobar', true],
            ['foo]bar', 'foo]bar', false],
            ['a}b', 'a}b', false],
            ['[]a]+', ']a]', false],
            ['[^]a]', 'b', false],
            ['[^]a]', ']', true],
            ['\\d{1, 3}', '12', false],
            ['\\d{1, 3}', '1234', true],
            ['\\d{,2}', '12', false],
            ['\\d{,2}', '123', true],
            ['x{2}}', 'xx}', false],
            ['\\x{41}', 'A', false],
            ['\\Q{a}\\E', '{a}', false],
            ['[[:digit:]]+', '42', false],
            ['[[:digit:]]+', 'ab', true],
            ['\\u{1F600}+', "\u{1F600}\u{1F600}", false],
            ['\\u{1F600}+', 'x', true],
            ['[\\u{1F600}-\\u{1F64F}]{2}', "\u{1F600}\u{1F601}", false],
            ['\\u{41}{2}', 'AA', false],
            ['\\u{41}{2}', 'A', true],
            ['a\\\\u{2}', 'a\\uu', false],
            ['a\\\\u{2}', 'a\\u', true],
        ];
    }

    public function testLiteralBracesAndBracketsInACustomPatternAreKept(): void
    {
        foreach (self::literalBraceCases() as [$pattern, $value, $rejected]) {
            $server = LayoutFieldConstraint::rejects($value, ['format' => ['pattern' => $pattern]]);
            $this->assertSame($rejected, $server !== null, 'server ' . $pattern . ' on ' . $value);
        }
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString('body = lbfLiteralBraces(body);', $source);
    }

    public function testBrowserCheckerReadsLiteralBracesLikeTheServer(): void
    {
        // These cases do not use the POSIX or \x{} forms, which the browser does not support.
        $cases = array_values(array_filter(
            self::literalBraceCases(),
            static fn (array $case): bool => !str_contains($case[0], '[:') && !str_contains($case[0], '\\x') && !str_contains($case[0], '\\Q')
        ));
        $rules = array_map(static fn (array $case): array => ['format' => ['pattern' => $case[0]]], $cases);
        $script = LayoutFieldConstraint::checkerSource() . "\nvar cases = " . Json::encode(array_map(
            static fn (array $case, array $rule): array => [$case[1], $rule],
            $cases,
            $rules
        )) . ";\nprocess.stdout.write(JSON.stringify(cases.map(function (c) { return lbfConstraintBad(c[0], c[1], 1, '2026-12-30'); })));\n";
        $browser = self::runNode($script);
        if ($browser === null) {
            $this->markTestSkipped('node is not installed');
        }
        $results = Json::decode($browser);
        $this->assertIsArray($results);
        foreach ($cases as $index => $case) {
            $server = LayoutFieldConstraint::rejects($case[1], $rules[$index]);
            $this->assertSame($server !== null, $results[$index] ?? null, 'browser ' . $case[0] . ' on ' . $case[1]);
        }
    }

    public function testCompoundFieldsCheckThePostedPrimaryControl(): void
    {
        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString("in_array((int) \$data_type, [28, 32, 46], true)", $save);
        $this->assertStringContainsString("\$checkedValue = is_scalar(\$postedPrimary) ? trim((string) \$postedPrimary) : '';", $save);
        // The serialized value a type-28 field stores would never pass an integer rule.
        $this->assertSame('integer', LayoutFieldConstraint::rejects('42|0|', ['numericality' => ['onlyInteger' => true]]));
        $this->assertNull(LayoutFieldConstraint::rejects('42', ['numericality' => ['onlyInteger' => true]]));
    }

    public function testRefusedMultiSelectAndCompoundValuesAreRebuilt(): void
    {
        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString('in_array($type, [28, 32, 33, 36, 44, 45, 46, 52], true)', $save);
        $this->assertStringContainsString('$rebuilt = get_layout_form_value($frow);', $save);
        $this->assertStringContainsString('$redisplayOnlyValues[$fieldKey] = $rebuilt;', $save);
    }

    public function testRefusedDateTextIsRedisplayedAsTyped(): void
    {
        $save = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/forms/LBF/new.php');
        $this->assertStringContainsString('$retainedDateText = $currvalue;', $save);
        $this->assertStringContainsString('generate_form_field($frow, \'\');', $save);
        $this->assertStringContainsString("\"' value='\" . attr(\$dateText) . \"'\"", $save);
        $this->assertStringContainsString('ob_start(static function (string $dateField) use ($dateFieldId, $dateText): string {', $save);
    }

    public function testExtraFieldPanelStaysUsableWithLittleRoomBelowTheToolbar(): void
    {
        $panel = (string) file_get_contents(dirname(__DIR__, 5) . '/library/js/layout_ext_panel.js');
        $script = <<<'JS'
var bottom = 160;
var window = {innerHeight: 180, pageXOffset: 0, pageYOffset: 0};
var document = {
    documentElement: {scrollLeft: 0, scrollTop: 0},
    body: {clientHeight: 180},
    querySelector: function () { return {getBoundingClientRect: function () { return {bottom: bottom}; }}; }
};
function makePanel() {
    var attrs = {};
    return {
        style: {zIndex: '1000'},
        offsetWidth: 300,
        offsetHeight: 400,
        getAttribute: function (name) { return Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null; },
        setAttribute: function (name, value) { attrs[name] = String(value); }
    };
}
var anchor = {offsetHeight: 20};
var topOf = function () { return 100; };
var tight = makePanel();
var tightAt = oeLayoutExtPlace(tight, anchor, 800, topOf);
bottom = 40;
window.innerHeight = 800;
var roomy = makePanel();
var roomyAt = oeLayoutExtPlace(roomy, anchor, 800, topOf);
process.stdout.write(JSON.stringify({
    tightHeight: tight.style.maxHeight, tightZ: tight.style.zIndex, tightY: tightAt.y,
    roomyHeight: roomy.style.maxHeight, roomyZ: roomy.style.zIndex, roomyY: roomyAt.y
}));
JS;
        $out = self::runNode($panel . "\n" . $script);
        if ($out === null) {
            $this->markTestSkipped('node is not installed');
        }
        $placed = Json::decode($out);
        $this->assertIsArray($placed);
        // 180px viewport, toolbar ends at 160px: the panel lays over the toolbar with usable height.
        $this->assertSame('164px', $placed['tightHeight'] ?? null);
        $this->assertSame('1040', $placed['tightZ'] ?? null);
        $this->assertSame(8, $placed['tightY'] ?? null);
        // With room below the toolbar the panel keeps its own stacking order and stays below it.
        $this->assertSame('744px', $placed['roomyHeight'] ?? null);
        $this->assertSame('1000', $placed['roomyZ'] ?? null);
        $this->assertSame(120, $placed['roomyY'] ?? null);
    }

    private static function runNode(string $script): ?string
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) {
            return null;
        }
        $process = new Process([$node, '-']);
        $process->setInput($script);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('node failed: ' . $process->getErrorOutput());
        }

        return $process->getOutput();
    }

    public function testExtraFieldPanelStaysInsideTheViewport(): void
    {
        $panel = (string) file_get_contents(dirname(__DIR__, 5) . '/library/js/layout_ext_panel.js');
        $this->assertStringContainsString('var width = viewportWidth;', $panel);
        $this->assertStringNotContainsString('viewportWidth < 240 ? 240 : viewportWidth', $panel);
        $this->assertStringContainsString('var available = Math.max(0, viewH - clearance - 8);', $panel);
        $this->assertStringNotContainsString('Math.max(120, viewH - clearance - 8)', $panel);
    }

    public function testAsciiSpacePreservesLeadingBracketPosixClassAndLiteralQuotes(): void
    {
        $leading = ['format' => ['pattern' => '[]\s]+']];
        $this->assertNull(LayoutFieldConstraint::rejects(']', $leading));
        $this->assertNull(LayoutFieldConstraint::rejects(' ', $leading));
        $this->assertNull(LayoutFieldConstraint::rejects('] ', $leading));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('[]', $leading));

        $negated = ['format' => ['pattern' => '[^]\s]+']];
        $this->assertNull(LayoutFieldConstraint::rejects('a', $negated));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('a]', $negated));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('a ', $negated));

        $posix = ['format' => ['pattern' => '[[:digit:]\s]+']];
        $this->assertNull(LayoutFieldConstraint::rejects('42', $posix));
        $this->assertNull(LayoutFieldConstraint::rejects('4 2', $posix));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('4]', $posix));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('[]', $posix));

        $quoted = ['format' => ['pattern' => 'a\Q\s\Eb']];
        $this->assertNull(LayoutFieldConstraint::rejects('a\sb', $quoted));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('a b', $quoted));

        $quotedBracket = ['format' => ['pattern' => '\Q[\E\sa']];
        $this->assertNull(LayoutFieldConstraint::rejects('[ a', $quotedBracket));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('[\sa', $quotedBracket));
    }

    public function testBrowserCheckerHandlesMultiSelectAndExactNamesWhitespace(): void
    {
        $source = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString("el.tagName.toUpperCase() === 'SELECT' && el.multiple && el.options", $source);
        $this->assertStringContainsString("else if (body !== \"[A-Za-z]+(?:[ '-][A-Za-z]+)*\")", $source);
        $this->assertStringContainsString("if (ch === ']' && i !== classStart)", $source);
    }

    public function testYearOnlyPastDateAcceptsFourDigitYear(): void
    {
        $rule = ['pastDate' => ['onlyYear' => true]];
        $this->assertNull(LayoutFieldConstraint::rejects('1999', $rule, 1));
        $this->assertSame('past', LayoutFieldConstraint::rejects(date('Y'), $rule, 1));
    }

    public function testPastDateAcceptsTodayToMatchDatePicker(): void
    {
        $rule = ['pastDate' => true];
        $this->assertNull(LayoutFieldConstraint::rejects(date('Y-m-d'), $rule, 0));
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $this->assertSame('past', LayoutFieldConstraint::rejects($tomorrow, $rule, 0));
    }

    public function testARadioGroupIsCheckedByItsMembers(): void
    {
        $payload = Json::encode(['message' => 'bad', 'dateFormat' => 1, 'today' => '2026-12-30', 'rules' => ['form_grp' => ['numericality' => ['onlyInteger' => true, 'lessThanOrEqualTo' => 100]]]]);
        $script = "var window = {lbfConstraintPayload: " . $payload . "};\nvar alerts = 0;\nfunction alert() { alerts++; }\n"
            . LayoutFieldConstraint::checkerSource() . "\n"
            . <<<'JS'
function radio(value, checked, disabled, display) {
    var parent = {nodeType: 1, style: {display: display}, parentNode: null};
    return {type: 'radio', value: value, checked: checked, disabled: disabled, nodeType: 1, style: {}, parentNode: parent, focused: false, focus: function () { this.focused = true; }};
}
function group(members) {
    var list = {length: members.length, value: ''};
    members.forEach(function (m, i) { list[i] = m; if (m.checked) { list.value = m.value; } });
    return list;
}
var disabled = group([radio('150', true, true, ''), radio('50', false, true, '')]);
var hidden = group([radio('150', true, false, 'none'), radio('50', false, false, 'none')]);
var shown = group([radio('150', true, false, ''), radio('50', false, false, '')]);
var results = [
    lbfApplyLayoutConstraints({form_grp: disabled, elements: []}),
    lbfApplyLayoutConstraints({form_grp: hidden, elements: []}),
    lbfApplyLayoutConstraints({form_grp: shown, elements: []}),
    shown[0].focused,
    alerts,
];
process.stdout.write(JSON.stringify(results));
JS;
        $browser = self::runNode($script);
        if ($browser === null) {
            $this->markTestSkipped('node is not installed');
        }
        $this->assertSame([true, true, false, true, 1], Json::decode($browser));
    }

    public function testATextareaIsCheckedWithTheBrowsersLineBreaks(): void
    {
        $rule = ['format' => ['pattern' => '.{1,10}', 'flags' => 's']];
        $posted = "1234\r\n56789";
        $this->assertNotNull(LayoutFieldConstraint::rejects($posted, $rule));
        $this->assertNull(LayoutFieldConstraint::rejects(LayoutFieldConstraint::submittedText($posted, 3), $rule));
        $this->assertNull(LayoutFieldConstraint::rejects(LayoutFieldConstraint::submittedText($posted, '3'), $rule));
        $this->assertSame($posted, LayoutFieldConstraint::submittedText($posted, 2));
    }

    public function testADotStopsAtTheSameLineBreaksAsTheBrowser(): void
    {
        $dot = ['format' => ['pattern' => '.+']];
        $dotAll = ['format' => ['pattern' => '.+', 'flags' => 's']];
        $classDot = ['format' => ['pattern' => '[.]+']];
        $values = ["A\u{2028}B", "A\u{2029}B", "A\rB", "A\nB", "A\u{0085}B", 'A.B'];
        foreach ($values as $value) {
            $this->assertNull(LayoutFieldConstraint::rejects($value, $dotAll), 'dotAll ' . json_encode($value));
        }
        foreach (array_slice($values, 0, 4) as $value) {
            $this->assertNotNull(LayoutFieldConstraint::rejects($value, $dot), 'dot ' . json_encode($value));
        }
        $this->assertNull(LayoutFieldConstraint::rejects("A\u{0085}B", $dot));
        $this->assertNull(LayoutFieldConstraint::rejects('...', $classDot));
        $this->assertNotNull(LayoutFieldConstraint::rejects('A', $classDot));
        $this->assertNull(LayoutFieldConstraint::rejects('A.B', ['format' => ['pattern' => 'A\\.B']]));
        $this->assertNotNull(LayoutFieldConstraint::rejects('AxB', ['format' => ['pattern' => 'A\\.B']]));

        $rules = [$dot, $dotAll];
        $script = LayoutFieldConstraint::checkerSource() . "\nvar values = " . Json::encode($values) . ";\nvar rules = " . Json::encode($rules)
            . ";\nprocess.stdout.write(JSON.stringify(rules.map(function (r) { return values.map(function (v) { return lbfConstraintBad(v, r, 1, '2026-12-30'); }); })));\n";
        $browser = self::runNode($script);
        if ($browser === null) {
            $this->markTestSkipped('node is not installed');
        }
        $expected = array_map(
            static fn (array $rule): array => array_map(static fn (string $value): bool => LayoutFieldConstraint::rejects($value, $rule) !== null, $values),
            $rules
        );
        $this->assertSame($expected, Json::decode($browser));
    }

    public function testEmailAndUrlRefuseTheSameHiddenSpacesAsTheBrowser(): void
    {
        $values = [
            "a\u{FEFF}b@example.com",
            "a\u{0085}b@example.com",
            "a\u{00A0}b@example.com",
            'ab@example.com',
            "https://example.com/a\u{FEFF}b",
            "https://example.com/a\u{0085}b",
            'https://example.com/ab',
        ];
        $rules = [['email' => true], ['email' => true], ['email' => true], ['email' => true], ['url' => true], ['url' => true], ['url' => true]];
        $server = [];
        foreach ($values as $index => $value) {
            $server[] = LayoutFieldConstraint::rejects($value, $rules[$index]) !== null;
        }
        $this->assertSame([true, true, true, false, true, true, false], $server);

        $script = LayoutFieldConstraint::checkerSource() . "\nvar values = " . Json::encode($values) . ";\nvar rules = " . Json::encode($rules)
            . ";\nprocess.stdout.write(JSON.stringify(values.map(function (v, i) { return lbfConstraintBad(v, rules[i], 1, '2026-12-30'); })));\n";
        $browser = self::runNode($script);
        if ($browser === null) {
            $this->markTestSkipped('node is not installed');
        }
        $this->assertSame($server, Json::decode($browser));
    }

    public function testBrowserScriptSkipsUncheckedScalarCheckboxesAndHiddenInputs(): void
    {
        $js = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString("member.type === 'checkbox' || member.type === 'radio'", $js);
        $this->assertStringContainsString('function lbfIsHidden(el)', $js);
        $this->assertStringContainsString('if (lbfIsHidden(el))', $js);
    }

    public function testLiteralHyphenBesideCharacterClassEscapes(): void
    {
        $wordHyphen = ['format' => ['pattern' => '[\\w' . '-.]+']];
        $this->assertNull(LayoutFieldConstraint::rejects('abc-def', $wordHyphen));
        $this->assertNull(LayoutFieldConstraint::rejects('abc.def', $wordHyphen));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('abc!def', $wordHyphen));

        $spaceHyphen = ['format' => ['pattern' => '[\\s' . '-.]+']];
        $this->assertNull(LayoutFieldConstraint::rejects(' -.', $spaceHyphen));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('!', $spaceHyphen));

        $beforeEscape = ['format' => ['pattern' => '[a-\\d]+']];
        $this->assertNull(LayoutFieldConstraint::rejects('a-5', $beforeEscape));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('b', $beforeEscape));
    }

    public function testNumericalityStrictAndNonStrictModes(): void
    {
        $strict = ['numericality' => ['strict' => true]];
        $this->assertSame('integer', LayoutFieldConstraint::rejects('01', $strict));
        $this->assertSame('integer', LayoutFieldConstraint::rejects('1e3', $strict));
        $this->assertNull(LayoutFieldConstraint::rejects('0', $strict));
        $this->assertNull(LayoutFieldConstraint::rejects('12.5', $strict));

        $strictInt = ['numericality' => ['strict' => true, 'onlyInteger' => true]];
        $this->assertSame('integer', LayoutFieldConstraint::rejects('12.0', $strictInt));
        $this->assertNull(LayoutFieldConstraint::rejects('12', $strictInt));

        $nonStrict = ['numericality' => true];
        $this->assertNull(LayoutFieldConstraint::rejects('1e3', $nonStrict));
        $this->assertNull(LayoutFieldConstraint::rejects('01', $nonStrict));
        $this->assertSame('integer', LayoutFieldConstraint::rejects('1e999', $nonStrict));

        $nonStrictInt = ['numericality' => ['onlyInteger' => true]];
        $this->assertNull(LayoutFieldConstraint::rejects('1e3', $nonStrictInt));
        $this->assertSame('integer', LayoutFieldConstraint::rejects('1.5', $nonStrictInt));
    }

    public function testNumericalityOddAndEvenConstraints(): void
    {
        $even = ['numericality' => ['even' => true]];
        $this->assertNull(LayoutFieldConstraint::rejects('2', $even));
        $this->assertNull(LayoutFieldConstraint::rejects('0', $even));
        $this->assertSame('range', LayoutFieldConstraint::rejects('1', $even));

        $odd = ['numericality' => ['odd' => true]];
        $this->assertNull(LayoutFieldConstraint::rejects('1', $odd));
        $this->assertNull(LayoutFieldConstraint::rejects('3', $odd));
        $this->assertSame('range', LayoutFieldConstraint::rejects('2', $odd));
    }

    public function testJsUnicodeEscapesTranslateForPcre(): void
    {
        $accentRule = ['format' => ['pattern' => '\\u00E9+']];
        $this->assertNull(LayoutFieldConstraint::rejects('éé', $accentRule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('ee', $accentRule));

        $rangeRule = ['format' => ['pattern' => '[\\u00C0-\\u017F]+']];
        $this->assertNull(LayoutFieldConstraint::rejects('Éàü', $rangeRule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('abc', $rangeRule));

        $es6Rule = ['format' => ['pattern' => '\\u{1F600}+']];
        $this->assertNull(LayoutFieldConstraint::rejects('😀', $es6Rule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('x', $es6Rule));

        $surrogateRule = ['format' => ['pattern' => '\\uD83D\\uDE00+']];
        $this->assertNull(LayoutFieldConstraint::rejects('😀', $surrogateRule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('x', $surrogateRule));

        // Escaped backslash before u00E9 must stay a literal backslash followed by u00E9.
        $escapedBackslashRule = ['format' => ['pattern' => '\\\\u00E9']];
        $this->assertNull(LayoutFieldConstraint::rejects('\\u00E9', $escapedBackslashRule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('é', $escapedBackslashRule));

        // Quoted literal \Q...\E must not be translated.
        $quotedRule = ['format' => ['pattern' => '\\Q\\u00E9\\E']];
        $this->assertNull(LayoutFieldConstraint::rejects('\\u00E9', $quotedRule));
        $this->assertSame('pattern', LayoutFieldConstraint::rejects('é', $quotedRule));
    }

    public function testWriteOnceUnchangedExemptionAndBrowserReadOnlySkip(): void
    {
        // Unchanged stored Write Once value is exempted.
        $this->assertTrue(LayoutFieldConstraint::isUnchangedWriteOnce('["1"]', '150', '150'));
        $this->assertTrue(LayoutFieldConstraint::isUnchangedWriteOnce('["1","N"]', ' 150 ', '150'));

        // Tampered / changed Write Once value is still rejected (not exempted).
        $this->assertFalse(LayoutFieldConstraint::isUnchangedWriteOnce('["1"]', '150', '151'));
        $this->assertFalse(LayoutFieldConstraint::isUnchangedWriteOnce('1N', '150', '999'));

        // Empty stored value (first write) or missing '1' option is not exempted.
        $this->assertFalse(LayoutFieldConstraint::isUnchangedWriteOnce('["1"]', '', '150'));
        $this->assertFalse(LayoutFieldConstraint::isUnchangedWriteOnce('["1"]', '*?*', '*?*'));
        $this->assertFalse(LayoutFieldConstraint::isUnchangedWriteOnce('N', '150', '150'));

        // Browser checker skips readOnly controls so an unchangeable Write Once value does not block the form.
        $src = LayoutFieldConstraint::checkerSource();
        $this->assertStringContainsString('groupEl.readOnly', $src);
        $this->assertStringContainsString('member.readOnly', $src);
    }
}
