<?php

/**
 * How a statement run hands the statements over.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

enum StatementDelivery
{
    case Print;
    case Download;
    case Pdf;
    case Email;
    case Portal;

    /**
     * patient_statements.method: printed, downloaded and PDF statements are mailed.
     */
    public function logMethod(): string
    {
        return match ($this) {
            self::Print, self::Download, self::Pdf => 'mail',
            self::Email => 'email',
            self::Portal => 'portal',
        };
    }
}
