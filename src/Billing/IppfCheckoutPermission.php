<?php

/**
 * Decides what the session user may do at the IPPF point of sale.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

/**
 * pos_checkout_ippf.php enforces both rules, and the fee sheet offers
 * "Save and Checkout" only to users who pass canCheckout(), so the button
 * never sends a user to a form that will refuse them.
 */
final readonly class IppfCheckoutPermission
{
    /**
     * Any one of these ACO section/value pairs lets a user view a receipt.
     *
     * @var list<array{string, string}>
     */
    private const array RECEIPT_ACOS = [
        ['admin', 'super'],
        ['acct', 'bill'],
        ['acct', 'disc'],
    ];

    /**
     * Any one of these ACO section/value pairs lets a user check out a visit.
     *
     * @var list<array{string, string}>
     */
    private const array CHECKOUT_ACOS = [
        ['admin', 'super'],
        ['acct', 'bill'],
    ];

    /**
     * @param \Closure(string, string): bool $aclCheck takes an ACO section and value, such as AclMain::aclCheckCore(...)
     */
    public function __construct(private \Closure $aclCheck)
    {
    }

    public function canViewReceipt(): bool
    {
        return $this->anyGranted(self::RECEIPT_ACOS);
    }

    public function canCheckout(): bool
    {
        return $this->anyGranted(self::CHECKOUT_ACOS);
    }

    /**
     * @param list<array{string, string}> $acos
     */
    private function anyGranted(array $acos): bool
    {
        foreach ($acos as [$section, $value]) {
            if (($this->aclCheck)($section, $value)) {
                return true;
            }
        }
        return false;
    }
}
