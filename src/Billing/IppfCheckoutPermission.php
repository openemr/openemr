<?php

/**
 * Decides whether the session user may check out a visit at the IPPF point of sale.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Acl\AclMain;

/**
 * The fee sheet uses this to show its checkout button, and
 * pos_checkout_ippf.php uses it to admit the user, so the two cannot drift.
 */
final readonly class IppfCheckoutPermission
{
    /**
     * Any one of these ACO section/value pairs grants checkout.
     *
     * @var list<array{string, string}>
     */
    private const array ACOS = [
        ['admin', 'super'],
        ['acct', 'bill'],
        ['acct', 'disc'],
    ];

    /** @var \Closure(string, string): bool */
    private \Closure $aclCheck;

    /**
     * @param ?\Closure(string, string): bool $aclCheck takes an ACO section and value; defaults to AclMain::aclCheckCore for the session user
     */
    public function __construct(?\Closure $aclCheck = null)
    {
        $this->aclCheck = $aclCheck ?? AclMain::aclCheckCore(...);
    }

    public function isGranted(): bool
    {
        foreach (self::ACOS as [$section, $value]) {
            if (($this->aclCheck)($section, $value)) {
                return true;
            }
        }
        return false;
    }
}
