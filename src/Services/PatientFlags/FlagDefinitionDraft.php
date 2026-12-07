<?php

/**
 * What an administrator entered for a flag definition, checked against the rules a definition
 * must meet. Building one either succeeds with clean values or throws the reason it can't.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class FlagDefinitionDraft
{
    public const TITLE_MAX = 255;
    public const ABBREVIATION_MAX = 10;
    public const CODE_MAX = 64;
    public const VALID_FOR_DAYS_MAX = 36500;
    /** Display order bounds: seq is a signed int(11) column. */
    public const SEQ_MIN = -2147483648;
    public const SEQ_MAX = 2147483647;
    /** Length of the aco_spec column, varchar(63) as in core's other aco_spec columns. */
    public const ACO_SPEC_MAX = 63;

    /** section|value of an access control object, as issue_types.aco_spec stores it. */
    private const ACO_SPEC_PATTERN = '/^[a-z0-9_]+\|[a-z0-9_]+$/i';

    public string $title;
    public string $description;
    public string $abbreviation;
    public ?string $codeSystem;
    public ?string $code;
    public string $acoSpec;

    /**
     * @param ?int $validForDays days an answer lasts; null never lapses
     * @throws FlagChangeRefusedException when a value breaks a rule
     */
    public function __construct(
        string $title,
        string $description,
        string $abbreviation,
        ?string $codeSystem,
        ?string $code,
        string $acoSpec,
        public bool $requiresReason,
        public ?int $validForDays,
        public bool $showInHeader,
        public int $seq,
    ) {
        $this->title = trim($title);
        $this->description = trim($description);
        $this->abbreviation = trim($abbreviation);
        $this->codeSystem = self::blankToNull($codeSystem);
        $this->code = self::blankToNull($code);
        $this->acoSpec = trim($acoSpec);

        if ($this->title === '') {
            throw new FlagChangeRefusedException(FlagChangeRefusal::TitleRequired);
        }
        if (mb_strlen($this->title) > self::TITLE_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::TitleTooLong);
        }
        if ($this->abbreviation === '') {
            throw new FlagChangeRefusedException(FlagChangeRefusal::AbbreviationRequired);
        }
        if (mb_strlen($this->abbreviation) > self::ABBREVIATION_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::AbbreviationTooLong);
        }
        if (($this->codeSystem === null) !== ($this->code === null)) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::CodeIncomplete);
        }
        if (mb_strlen($this->codeSystem ?? '') > self::CODE_MAX || mb_strlen($this->code ?? '') > self::CODE_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::CodeTooLong);
        }
        if ($this->acoSpec !== '' && !self::isValidAcoSpec($this->acoSpec)) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::AccessControlInvalid);
        }
        if ($validForDays !== null && ($validForDays < 1 || $validForDays > self::VALID_FOR_DAYS_MAX)) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::ValidForDaysInvalid);
        }
        if (!self::isValidSeq($seq)) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::SeqInvalid);
        }
    }

    /**
     * Whether a display order fits the seq column.
     */
    public static function isValidSeq(int $seq): bool
    {
        return $seq >= self::SEQ_MIN && $seq <= self::SEQ_MAX;
    }

    /**
     * Whether an access control object can limit a flag: "section|value", letters, digits and
     * underscores only, short enough for the aco_spec column.
     */
    public static function isValidAcoSpec(string $acoSpec): bool
    {
        return strlen($acoSpec) <= self::ACO_SPEC_MAX && preg_match(self::ACO_SPEC_PATTERN, $acoSpec) === 1;
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = trim($value ?? '');

        return $value === '' ? null : $value;
    }
}
