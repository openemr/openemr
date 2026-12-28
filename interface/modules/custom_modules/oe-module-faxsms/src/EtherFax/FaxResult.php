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
 * FaxResult values.
 */
class FaxResult
{
    public const SUCCESS = 0;
    public const ERROR = 1;
    public const IN_PROGRESS = 2;
    public const LINE_BUSY = 3;
    public const LINE_DEAD = 4;
    public const LINE_FAILURE = 5;
    public const NO_DIAL_TONE = 6;
    public const NO_ANSWER = 7;
    public const INVALID_OR_MISSING_NUMBER = 8;
    public const INVALID_OR_MISSING_FILE = 9;
    public const INVALID_CHANNEL = 10;
    public const UNEXPECTED_DISCONNECT = 11;
    public const NO_CHANNELS_AVAILABLE = 12;
    public const CHANNEL_UNAVAILABLE = 13;
    public const NOTHING_TO_CANCEL = 14;
    public const DEVICE_TIMEOUT = 15;
    public const DEVICE_BUSY = 16;
    public const NOT_FAX_MACHINE = 17;
    public const INCOMPATIBLE_FAX_MACHINE = 18;
    public const FILE_ERROR = 19;
    public const FILE_NOT_FOUND = 20;
    public const FILE_UNSUPPORTED = 21;
    public const CALL_COLLISION = 22;
    public const CANCELLED = 23;
    public const CALL_BLOCKED = 24;
    public const DESTINATION_BLACK_LISTED = 25;
    public const UNAUTHORIZED = 100;
    public const INVALID_PARAMETER = 101;
    public const NOT_IMPLEMENTED = 102;
    public const ITEM_NOT_FOUND = 103;

    /**
     * Result names as getFaxResult() reports them, keyed by value.
     */
    private const NAMES = [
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
    ];

    // Deprecated aliases for the old constant names.
    #[\Deprecated('use FaxResult::SUCCESS; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Success = self::SUCCESS; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::ERROR; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Error = self::ERROR; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::IN_PROGRESS; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InProgress = self::IN_PROGRESS; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_BUSY; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineBusy = self::LINE_BUSY; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_DEAD; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineDead = self::LINE_DEAD; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::LINE_FAILURE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const LineFailure = self::LINE_FAILURE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_DIAL_TONE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoDialTone = self::NO_DIAL_TONE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_ANSWER; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoAnswer = self::NO_ANSWER; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_OR_MISSING_NUMBER; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidOrMissingNumber = self::INVALID_OR_MISSING_NUMBER; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_OR_MISSING_FILE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidOrMissingFile = self::INVALID_OR_MISSING_FILE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_CHANNEL; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidChannel = self::INVALID_CHANNEL; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::UNEXPECTED_DISCONNECT; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const UnexpectedDisconnect = self::UNEXPECTED_DISCONNECT; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NO_CHANNELS_AVAILABLE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NoChannelsAvailable = self::NO_CHANNELS_AVAILABLE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CHANNEL_UNAVAILABLE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ChannelUnavailable = self::CHANNEL_UNAVAILABLE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOTHING_TO_CANCEL; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NothingToCancel = self::NOTHING_TO_CANCEL; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DEVICE_TIMEOUT; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DeviceTimeout = self::DEVICE_TIMEOUT; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DEVICE_BUSY; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DeviceBusy = self::DEVICE_BUSY; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOT_FAX_MACHINE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NotFaxMachine = self::NOT_FAX_MACHINE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INCOMPATIBLE_FAX_MACHINE; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const IncompatibleFaxMachine = self::INCOMPATIBLE_FAX_MACHINE; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_ERROR; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileError = self::FILE_ERROR; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_NOT_FOUND; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileNotFound = self::FILE_NOT_FOUND; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::FILE_UNSUPPORTED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const FileUnsupported = self::FILE_UNSUPPORTED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CALL_COLLISION; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const CallCollision = self::CALL_COLLISION; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CANCELLED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Cancelled = self::CANCELLED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::CALL_BLOCKED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const CallBlocked = self::CALL_BLOCKED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::DESTINATION_BLACK_LISTED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const DestinationBlackListed = self::DESTINATION_BLACK_LISTED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::UNAUTHORIZED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const Unauthorized = self::UNAUTHORIZED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::INVALID_PARAMETER; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const InvalidParameter = self::INVALID_PARAMETER; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::NOT_IMPLEMENTED; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const NotImplemented = self::NOT_IMPLEMENTED; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias
    #[\Deprecated('use FaxResult::ITEM_NOT_FOUND; a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public const ItemNotFound = self::ITEM_NOT_FOUND; // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase -- deprecated alias

    /**
     * Returns the result name for the value provided, or null for an unknown value.
     *
     * The comparison stays loose, as it was when the names came from reflection,
     * so a null or empty result still reports as Success.
     */
    public static function getFaxResult(mixed $result): ?string
    {
        foreach (self::NAMES as $value => $name) {
            if ($value == $result) {
                return $name;
            }
        }

        return null;
    }
}
