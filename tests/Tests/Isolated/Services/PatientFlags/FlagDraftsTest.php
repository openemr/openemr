<?php

/**
 * Isolated tests for the rules a flag definition and a flag answer must meet before they reach
 * the database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\PatientFlags;

use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeRefusal;
use OpenEMR\Services\PatientFlags\FlagChangeRefusedException;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class FlagDraftsTest extends TestCase
{
    #[Test]
    public function aDefinitionIsTrimmedAndBlankCodesBecomeNull(): void
    {
        $draft = self::definition(title: '  Controlled substance ', abbreviation: ' CS ', codeSystem: ' ', code: '');

        $this->assertSame('Controlled substance', $draft->title);
        $this->assertSame('CS', $draft->abbreviation);
        $this->assertNull($draft->codeSystem);
        $this->assertNull($draft->code);
    }

    #[Test]
    public function aDefinitionKeepsACompleteCodeAndAnAccessControlObject(): void
    {
        $draft = self::definition(codeSystem: 'urn:example:flags', code: 'controlled-substance', acoSpec: 'patients|med', validForDays: 365);

        $this->assertSame('urn:example:flags', $draft->codeSystem);
        $this->assertSame('controlled-substance', $draft->code);
        $this->assertSame('patients|med', $draft->acoSpec);
        $this->assertSame(365, $draft->validForDays);
    }

    /**
     * @param array{title?: string, abbreviation?: string, codeSystem?: ?string, code?: ?string, acoSpec?: string, validForDays?: ?int, seq?: int} $values
     */
    #[Test]
    #[DataProvider('brokenDefinitions')]
    public function aDefinitionThatBreaksARuleIsRefusedWithTheReason(array $values, FlagChangeRefusal $expected): void
    {
        $refusal = null;
        try {
            self::definition(...$values);
        } catch (FlagChangeRefusedException $e) {
            $refusal = $e->refusal;
        }

        $this->assertSame($expected, $refusal);
    }

    /**
     * @return array<string, array{array{title?: string, abbreviation?: string, codeSystem?: ?string, code?: ?string, acoSpec?: string, validForDays?: ?int, seq?: int}, FlagChangeRefusal}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function brokenDefinitions(): array
    {
        return [
            'blank title' => [['title' => '   '], FlagChangeRefusal::TitleRequired],
            'title too long' => [['title' => str_repeat('a', 256)], FlagChangeRefusal::TitleTooLong],
            'blank badge label' => [['abbreviation' => ''], FlagChangeRefusal::AbbreviationRequired],
            'badge label too long' => [['abbreviation' => 'ABCDEFGHIJK'], FlagChangeRefusal::AbbreviationTooLong],
            'code without system' => [['code' => 'x'], FlagChangeRefusal::CodeIncomplete],
            'system without code' => [['codeSystem' => 'urn:x'], FlagChangeRefusal::CodeIncomplete],
            'code too long' => [['codeSystem' => 'urn:x', 'code' => str_repeat('c', 65)], FlagChangeRefusal::CodeTooLong],
            'access control not section|value' => [['acoSpec' => 'patients'], FlagChangeRefusal::AccessControlInvalid],
            'zero days' => [['validForDays' => 0], FlagChangeRefusal::ValidForDaysInvalid],
            'over a century' => [['validForDays' => 36501], FlagChangeRefusal::ValidForDaysInvalid],
            'access control longer than its column' => [['acoSpec' => 'patients|' . str_repeat('a', 55)], FlagChangeRefusal::AccessControlInvalid],
            'order above the int column' => [['seq' => 2147483648], FlagChangeRefusal::SeqInvalid],
            'order below the int column' => [['seq' => -2147483649], FlagChangeRefusal::SeqInvalid],
        ];
    }

    #[Test]
    public function anAnswerIsTrimmedAndABlankCodeBecomesNull(): void
    {
        $draft = new FlagOptionDraft(' Yes ', null, false, true, BadgeStyle::Danger, ' Check the PDMP ', ' ');

        $this->assertSame('Yes', $draft->title);
        $this->assertSame('Check the PDMP', $draft->actionText);
        $this->assertNull($draft->code);
        $this->assertNull($draft->seq);
    }

    #[Test]
    public function anAnswerWithoutABadgeNeedsNoColor(): void
    {
        $draft = new FlagOptionDraft('No', 20, false, false, null, '', null);

        $this->assertFalse($draft->showsBadge);
        $this->assertNull($draft->badgeStyle);
    }

    /**
     * @param array{string, ?int, bool, bool, ?BadgeStyle, string, ?string} $values
     */
    #[Test]
    #[DataProvider('brokenAnswers')]
    public function anAnswerThatBreaksARuleIsRefusedWithTheReason(array $values, FlagChangeRefusal $expected): void
    {
        $refusal = null;
        try {
            new FlagOptionDraft(...$values);
        } catch (FlagChangeRefusedException $e) {
            $refusal = $e->refusal;
        }

        $this->assertSame($expected, $refusal);
    }

    /**
     * @return array<string, array{array{string, ?int, bool, bool, ?BadgeStyle, string, ?string}, FlagChangeRefusal}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function brokenAnswers(): array
    {
        return [
            'blank title' => [[' ', null, false, false, null, '', null], FlagChangeRefusal::TitleRequired],
            'title too long' => [[str_repeat('a', 256), null, false, false, null, '', null], FlagChangeRefusal::TitleTooLong],
            'instruction too long' => [['Yes', null, false, false, null, str_repeat('a', 256), null], FlagChangeRefusal::ActionTextTooLong],
            'code too long' => [['Yes', null, false, false, null, '', str_repeat('c', 65)], FlagChangeRefusal::CodeTooLong],
            'badge without color' => [['Yes', null, false, true, null, '', null], FlagChangeRefusal::BadgeStyleRequired],
            'order above the int column' => [['Yes', 2147483648, false, false, null, '', null], FlagChangeRefusal::SeqInvalid],
            'order below the int column' => [['Yes', -2147483649, false, false, null, '', null], FlagChangeRefusal::SeqInvalid],
        ];
    }

    #[Test]
    public function idsMustBePositive(): void
    {
        $this->assertSame(3, (new FlagDefinitionId(3))->value);
        $this->assertSame(4, (new FlagOptionId(4))->value);

        $this->expectException(\DomainException::class);
        new FlagDefinitionId(0);
    }

    private static function definition(
        string $title = 'Controlled substance',
        string $abbreviation = 'CS',
        ?string $codeSystem = null,
        ?string $code = null,
        string $acoSpec = '',
        ?int $validForDays = null,
        int $seq = 0,
    ): FlagDefinitionDraft {
        return new FlagDefinitionDraft(
            title: $title,
            description: '',
            abbreviation: $abbreviation,
            codeSystem: $codeSystem,
            code: $code,
            acoSpec: $acoSpec,
            requiresReason: false,
            validForDays: $validForDays,
            showInHeader: true,
            seq: $seq,
        );
    }
}
