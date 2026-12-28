<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\EtherFax;

use OpenEMR\BC\Deprecation;

/**
 * The state of the line during an EtherFax fax job, as its API reports it.
 */
enum FaxState: int
{
    case IDLE = 0;
    case INITIALIZING = 1;
    case DIALING = 2;
    case ANSWERING = 3;
    case NEGOTIATING = 4;
    case SENDING = 5;
    case RECEIVING = 6;
    case CANCELLING = 7;
    case DISCONNECTING = 8;

    // Deprecated int constants under the names OpenEMR 8.6 shipped.
    #[\Deprecated('use FaxState::IDLE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Idle = self::IDLE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::INITIALIZING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Initializing = self::INITIALIZING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::DIALING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Dialing = self::DIALING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::ANSWERING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Answering = self::ANSWERING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::NEGOTIATING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Negotiating = self::NEGOTIATING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::SENDING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Sending = self::SENDING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::RECEIVING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Receiving = self::RECEIVING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::CANCELLING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Cancelling = self::CANCELLING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::DISCONNECTING->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Disconnecting = self::DISCONNECTING->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    /**
     * Parses a state from an EtherFax response, which carries it as a JSON
     * number. A string of digits is also accepted. Returns null for anything
     * else, including null and states this enum does not know.
     */
    public static function fromApi(mixed $value): ?self
    {
        if (is_int($value)) {
            return self::tryFrom($value);
        }
        if (is_string($value) && ctype_digit($value)) {
            return self::tryFrom((int) $value);
        }
        return null;
    }

    /**
     * The state name, as getFaxState() reported it.
     */
    public function label(): string
    {
        return match ($this) {
            self::IDLE => 'Idle',
            self::INITIALIZING => 'Initializing',
            self::DIALING => 'Dialing',
            self::ANSWERING => 'Answering',
            self::NEGOTIATING => 'Negotiating',
            self::SENDING => 'Sending',
            self::RECEIVING => 'Receiving',
            self::CANCELLING => 'Cancelling',
            self::DISCONNECTING => 'Disconnecting',
        };
    }

    /**
     * Returns the state name for the value provided, or null for an unknown
     * value. The comparison is loose, so null and false report as Idle.
     *
     * @deprecated since 8.7.0; use FaxState::fromApi($result)?->label().
     *             Scheduled for removal no earlier than 8.8.0.
     */
    public static function getFaxState(mixed $result): ?string
    {
        $name = null;
        foreach (self::cases() as $case) {
            if ($case->value == $result) {
                $name = $case->label();
                break;
            }
        }
        Deprecation::emit('FaxState::getFaxState() is deprecated; use FaxState::fromApi($result)?->label().');
        return $name;
    }
}
