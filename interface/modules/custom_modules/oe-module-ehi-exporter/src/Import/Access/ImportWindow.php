<?php

/**
 * When import was turned on, by whom, and when it turns itself off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Access;

final readonly class ImportWindow
{
    public function __construct(
        public \DateTimeImmutable $enabledAt,
        public \DateTimeImmutable $enabledUntil,
        public int $enabledBy,
    ) {
    }

    public function isOpenAt(\DateTimeImmutable $now): bool
    {
        return $now < $this->enabledUntil;
    }
}
