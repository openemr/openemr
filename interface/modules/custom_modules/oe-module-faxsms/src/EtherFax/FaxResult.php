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
 * The result code of an EtherFax fax job, as its API reports it.
 */
enum FaxResult: int
{
    case SUCCESS = 0;
    case ERROR = 1;
    case IN_PROGRESS = 2;
    case LINE_BUSY = 3;
    case LINE_DEAD = 4;
    case LINE_FAILURE = 5;
    case NO_DIAL_TONE = 6;
    case NO_ANSWER = 7;
    case INVALID_OR_MISSING_NUMBER = 8;
    case INVALID_OR_MISSING_FILE = 9;
    case INVALID_CHANNEL = 10;
    case UNEXPECTED_DISCONNECT = 11;
    case NO_CHANNELS_AVAILABLE = 12;
    case CHANNEL_UNAVAILABLE = 13;
    case NOTHING_TO_CANCEL = 14;
    case DEVICE_TIMEOUT = 15;
    case DEVICE_BUSY = 16;
    case NOT_FAX_MACHINE = 17;
    case INCOMPATIBLE_FAX_MACHINE = 18;
    case FILE_ERROR = 19;
    case FILE_NOT_FOUND = 20;
    case FILE_UNSUPPORTED = 21;
    case CALL_COLLISION = 22;
    case CANCELLED = 23;
    case CALL_BLOCKED = 24;
    case DESTINATION_BLACK_LISTED = 25;
    case UNAUTHORIZED = 100;
    case INVALID_PARAMETER = 101;
    case NOT_IMPLEMENTED = 102;
    case ITEM_NOT_FOUND = 103;

    // Deprecated int constants under the names OpenEMR 8.6 shipped.
    #[\Deprecated('use FaxResult::SUCCESS->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Success = self::SUCCESS->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::ERROR->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Error = self::ERROR->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::IN_PROGRESS->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InProgress = self::IN_PROGRESS->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_BUSY->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineBusy = self::LINE_BUSY->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_DEAD->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineDead = self::LINE_DEAD->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_FAILURE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineFailure = self::LINE_FAILURE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_DIAL_TONE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoDialTone = self::NO_DIAL_TONE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_ANSWER->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoAnswer = self::NO_ANSWER->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_OR_MISSING_NUMBER->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidOrMissingNumber = self::INVALID_OR_MISSING_NUMBER->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_OR_MISSING_FILE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidOrMissingFile = self::INVALID_OR_MISSING_FILE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_CHANNEL->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidChannel = self::INVALID_CHANNEL->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::UNEXPECTED_DISCONNECT->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const UnexpectedDisconnect = self::UNEXPECTED_DISCONNECT->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_CHANNELS_AVAILABLE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoChannelsAvailable = self::NO_CHANNELS_AVAILABLE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CHANNEL_UNAVAILABLE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ChannelUnavailable = self::CHANNEL_UNAVAILABLE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOTHING_TO_CANCEL->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NothingToCancel = self::NOTHING_TO_CANCEL->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DEVICE_TIMEOUT->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DeviceTimeout = self::DEVICE_TIMEOUT->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DEVICE_BUSY->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DeviceBusy = self::DEVICE_BUSY->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOT_FAX_MACHINE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NotFaxMachine = self::NOT_FAX_MACHINE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INCOMPATIBLE_FAX_MACHINE->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const IncompatibleFaxMachine = self::INCOMPATIBLE_FAX_MACHINE->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_ERROR->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileError = self::FILE_ERROR->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_NOT_FOUND->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileNotFound = self::FILE_NOT_FOUND->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_UNSUPPORTED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileUnsupported = self::FILE_UNSUPPORTED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CALL_COLLISION->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const CallCollision = self::CALL_COLLISION->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CANCELLED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Cancelled = self::CANCELLED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CALL_BLOCKED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const CallBlocked = self::CALL_BLOCKED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DESTINATION_BLACK_LISTED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DestinationBlackListed = self::DESTINATION_BLACK_LISTED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::UNAUTHORIZED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Unauthorized = self::UNAUTHORIZED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_PARAMETER->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidParameter = self::INVALID_PARAMETER->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOT_IMPLEMENTED->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NotImplemented = self::NOT_IMPLEMENTED->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::ITEM_NOT_FOUND->value; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ItemNotFound = self::ITEM_NOT_FOUND->value; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    /**
     * Parses a result code from an EtherFax response, which carries it as a
     * JSON number. A string of digits is also accepted. Returns null for
     * anything else, including null and codes this enum does not know.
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
     * The result name as the module shows it to users and stores it in
     * FaxResultText.
     */
    public function label(): string
    {
        return match ($this) {
            self::SUCCESS => 'Success',
            self::ERROR => 'Error',
            self::IN_PROGRESS => 'InProgress',
            self::LINE_BUSY => 'LineBusy',
            self::LINE_DEAD => 'LineDead',
            self::LINE_FAILURE => 'LineFailure',
            self::NO_DIAL_TONE => 'NoDialTone',
            self::NO_ANSWER => 'NoAnswer',
            self::INVALID_OR_MISSING_NUMBER => 'InvalidOrMissingNumber',
            self::INVALID_OR_MISSING_FILE => 'InvalidOrMissingFile',
            self::INVALID_CHANNEL => 'InvalidChannel',
            self::UNEXPECTED_DISCONNECT => 'UnexpectedDisconnect',
            self::NO_CHANNELS_AVAILABLE => 'NoChannelsAvailable',
            self::CHANNEL_UNAVAILABLE => 'ChannelUnavailable',
            self::NOTHING_TO_CANCEL => 'NothingToCancel',
            self::DEVICE_TIMEOUT => 'DeviceTimeout',
            self::DEVICE_BUSY => 'DeviceBusy',
            self::NOT_FAX_MACHINE => 'NotFaxMachine',
            self::INCOMPATIBLE_FAX_MACHINE => 'IncompatibleFaxMachine',
            self::FILE_ERROR => 'FileError',
            self::FILE_NOT_FOUND => 'FileNotFound',
            self::FILE_UNSUPPORTED => 'FileUnsupported',
            self::CALL_COLLISION => 'CallCollision',
            self::CANCELLED => 'Cancelled',
            self::CALL_BLOCKED => 'CallBlocked',
            self::DESTINATION_BLACK_LISTED => 'DestinationBlackListed',
            self::UNAUTHORIZED => 'Unauthorized',
            self::INVALID_PARAMETER => 'InvalidParameter',
            self::NOT_IMPLEMENTED => 'NotImplemented',
            self::ITEM_NOT_FOUND => 'ItemNotFound',
        };
    }

    /**
     * Returns the result name for the value provided, or null for an unknown
     * value. The comparison is loose, so null and false report as Success.
     *
     * @deprecated since 8.7.0; use FaxResult::fromApi($result)?->label().
     *             Scheduled for removal no earlier than 8.8.0.
     */
    public static function getFaxResult(mixed $result): ?string
    {
        $name = null;
        foreach (self::cases() as $case) {
            if ($case->value == $result) {
                $name = $case->label();
                break;
            }
        }
        Deprecation::emit('FaxResult::getFaxResult() is deprecated; use FaxResult::fromApi($result)?->label().');
        return $name;
    }
}
