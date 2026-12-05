<?php

/**
 * One stored answer of a patient flag (a patient_flag_option row).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

final readonly class FlagOption
{
    public function __construct(
        public FlagOptionId $id,
        public FlagDefinitionId $definitionId,
        public string $title,
        public int $seq,
        public bool $isDefault,
        public bool $showsBadge,
        public ?BadgeStyle $badgeStyle,
        public string $actionText,
        public ?string $code,
        public bool $active,
    ) {
    }
}
