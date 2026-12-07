<?php

/**
 * What an administrator entered for one answer of a flag, checked against the rules an answer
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

final readonly class FlagOptionDraft
{
    public const TITLE_MAX = 255;
    public const ACTION_TEXT_MAX = 255;
    public const CODE_MAX = 64;

    public string $title;
    public string $actionText;
    public ?string $code;

    /**
     * @param ?int $seq position among the flag's answers; null puts it after the last one
     * @param ?BadgeStyle $badgeStyle badge color; required when the answer shows a badge
     * @throws FlagChangeRefusedException when a value breaks a rule
     */
    public function __construct(
        string $title,
        public ?int $seq,
        public bool $isDefault,
        public bool $showsBadge,
        public ?BadgeStyle $badgeStyle,
        string $actionText,
        ?string $code,
    ) {
        $this->title = trim($title);
        $this->actionText = trim($actionText);
        $code = trim($code ?? '');
        $this->code = $code === '' ? null : $code;

        if ($this->title === '') {
            throw new FlagChangeRefusedException(FlagChangeRefusal::TitleRequired);
        }
        if (mb_strlen($this->title) > self::TITLE_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::TitleTooLong);
        }
        if (mb_strlen($this->actionText) > self::ACTION_TEXT_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::ActionTextTooLong);
        }
        if (mb_strlen($this->code ?? '') > self::CODE_MAX) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::CodeTooLong);
        }
        if ($seq !== null && !FlagDefinitionDraft::isValidSeq($seq)) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::SeqInvalid);
        }
        if ($showsBadge && $badgeStyle === null) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::BadgeStyleRequired);
        }
    }
}
