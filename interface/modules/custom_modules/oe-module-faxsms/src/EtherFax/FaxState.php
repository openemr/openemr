<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\EtherFax;

/**
 * OpenEMR\Modules\FaxSMS\EtherFax\FaxState values.
 */
class FaxState
{
    public const IDLE = 0;
    public const INITIALIZING = 1;
    public const DIALING = 2;
    public const ANSWERING = 3;
    public const NEGOTIATING = 4;
    public const SENDING = 5;
    public const RECEIVING = 6;
    public const CANCELLING = 7;
    public const DISCONNECTING = 8;

    /**
     * State names as getFaxState() reports them, keyed by value.
     */
    private const NAMES = [
        self::IDLE => 'Idle',
        self::INITIALIZING => 'Initializing',
        self::DIALING => 'Dialing',
        self::ANSWERING => 'Answering',
        self::NEGOTIATING => 'Negotiating',
        self::SENDING => 'Sending',
        self::RECEIVING => 'Receiving',
        self::CANCELLING => 'Cancelling',
        self::DISCONNECTING => 'Disconnecting',
    ];

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use FaxState::IDLE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Idle = self::IDLE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::INITIALIZING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Initializing = self::INITIALIZING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::DIALING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Dialing = self::DIALING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::ANSWERING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Answering = self::ANSWERING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::NEGOTIATING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Negotiating = self::NEGOTIATING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::SENDING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Sending = self::SENDING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::RECEIVING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Receiving = self::RECEIVING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::CANCELLING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Cancelling = self::CANCELLING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxState::DISCONNECTING; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Disconnecting = self::DISCONNECTING; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    /**
     * Returns the state name for the value provided, or null for an unknown value.
     *
     * The comparison stays loose, as it was when the names came from reflection,
     * so a null or empty state still reports as Idle.
     */
    public static function getFaxState(mixed $result): ?string
    {
        foreach (self::NAMES as $value => $name) {
            if ($value == $result) {
                return $name;
            }
        }

        return null;
    }
}
