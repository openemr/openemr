<?php

/**
 * The level of a patient's insurance policy, as stored in insurance_data.type.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Insurance;

/**
 * The order staff gave a policy. OpenEMR doesn't compute coordination of
 * benefits: the stored level is the order.
 */
enum InsuranceLevel: string
{
    case Primary = 'primary';
    case Secondary = 'secondary';
    case Tertiary = 'tertiary';

    /**
     * The level a payment or adjustment came from, as ar_activity.payer_type
     * stores it: 1, 2 or 3. Null for 0, the patient, and for anything else.
     */
    public static function fromPayerType(int $payerType): ?self
    {
        return match ($payerType) {
            1 => self::Primary,
            2 => self::Secondary,
            3 => self::Tertiary,
            default => null,
        };
    }
}
