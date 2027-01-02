<?php

/**
 * ValidationUtils is intended for validation methods that are used in OpenEMR.
 *
 * @package    OpenEMR
 * @link       https://www.open-emr.org
 * @author     Cassian LUP <cassi.lup@gmail.com>
 * @author     Stephen Nielson <snielson@discoverandchange.com>
 * @author     Michael A. Smith <michael@opencoreemr.com>
 * @author     Jerry Padgett <sjpadgett@gmail.com>
 * @copyright  Copyright (c) 2011 Cassian LUP <cassi.lup@gmail.com>
 * @copyright  Copyright (c) 2022 Discover and Change, Inc <snielson@discoverandchange.com>
 * @copyright  Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright  Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license    https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Utils;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;
use OpenEMR\Common\Uuid\UuidRegistry;

class ValidationUtils
{
    public static function isValidEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    /**
     * Validates an IP address using filter_var.
     *
     * @param string $ip    The IP address to validate
     * @param int    $flags Optional flags: FILTER_FLAG_IPV4, FILTER_FLAG_IPV6,
     *                      FILTER_FLAG_NO_PRIV_RANGE, FILTER_FLAG_NO_RES_RANGE
     * @return bool True if valid IP address, false otherwise
     */
    public static function isValidIpAddress(string $ip, int $flags = 0): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    /**
     * Validates an integer, optionally within a range.
     *
     * @param mixed $value The value to validate
     * @param ?int  $min   Minimum allowed value (inclusive)
     * @param ?int  $max   Maximum allowed value (inclusive)
     * @return int|false The validated integer, or false if invalid
     */
    public static function validateInt(mixed $value, ?int $min = null, ?int $max = null): int|false
    {
        $options = [];
        if ($min !== null) {
            $options['min_range'] = $min;
        }
        if ($max !== null) {
            $options['max_range'] = $max;
        }

        return filter_var($value, FILTER_VALIDATE_INT, empty($options) ? 0 : ['options' => $options]);
    }

    /**
     * Validates a float, optionally within a range.
     *
     * @param mixed  $value The value to validate
     * @param ?float $min   Minimum allowed value (inclusive)
     * @param ?float $max   Maximum allowed value (inclusive)
     * @return float|false The validated float, or false if invalid
     */
    public static function validateFloat(mixed $value, ?float $min = null, ?float $max = null): float|false
    {
        $options = [];
        if ($min !== null) {
            $options['min_range'] = $min;
        }
        if ($max !== null) {
            $options['max_range'] = $max;
        }

        return filter_var($value, FILTER_VALIDATE_FLOAT, empty($options) ? 0 : ['options' => $options]);
    }

    /**
     * Parses a monetary amount that must be strictly greater than zero.
     *
     * validateFloat()'s min_range is inclusive, so it cannot express "positive"
     * without also admitting zero. Payment amounts need the exclusive bound: a
     * zero or negative amount is a tampered or mistyped request, not a payment.
     *
     * Returns null rather than false for every rejected input so callers branch
     * on a single null check instead of distinguishing false from 0.0.
     *
     * @param mixed $value The raw value to parse, typically request input
     * @return ?float The parsed amount, or null if it is not a positive number
     */
    public static function parsePositiveAmount(mixed $value): ?float
    {
        $amount = self::validateFloat($value);
        if ($amount === false) {
            return null;
        }

        $roundedAmount = round($amount, 2);
        if ($roundedAmount <= 0) {
            return null;
        }

        return $roundedAmount;
    }

    /**
     * Parses a positive integer id: an int above zero, or a string of decimal
     * digits with no sign, whitespace, or leading zero.
     *
     * Returns null for everything else, including a string past PHP_INT_MAX,
     * so callers branch on a single null check.
     *
     * @param mixed $value The raw value to parse, typically request input or a database column
     * @return ?positive-int The parsed integer, or null if it is not a positive integer
     */
    public static function parsePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value) || $value[0] === '0') {
            return null;
        }
        $int = (int) $value;

        return $int > 0 && (string) $int === $value ? $int : null;
    }

    /**
     * Validates a National Provider Identifier (NPI).
     *
     * NPIs are 10-digit numbers that must pass the Luhn algorithm check
     * with the healthcare prefix 80840.
     *
     * @param string $npi The NPI to validate
     * @return bool True if valid NPI, false otherwise
     * @see https://www.cms.gov/Regulations-and-Guidance/Administrative-Simplification/NationalProvIdentStand
     */
    public static function isValidNPI(string $npi): bool
    {
        // NPI must be exactly 10 digits
        if (!preg_match('/^\d{10}$/', $npi)) {
            return false;
        }

        // Apply Luhn algorithm with 80840 prefix (ISO standard for US healthcare)
        // Prepend 80840 to make a 15-digit number for the check
        $prefixedNpi = '80840' . $npi;

        return self::luhnCheck($prefixedNpi);
    }

    /**
     * Performs Luhn algorithm check on a numeric string.
     *
     * @param string $number The number to check
     * @return bool True if the number passes the Luhn check
     */
    private static function luhnCheck(string $number): bool
    {
        $sum = 0;
        $length = strlen($number);
        $parity = $length % 2;

        for ($i = 0; $i < $length; $i++) {
            $digit = (int)$number[$i];

            if ($i % 2 === $parity) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
        }

        return ($sum % 10) === 0;
    }

    /**
     * Validates a postal code based on country.
     *
     * @param string $postalCode The postal code to validate
     * @param string $country    The country code (US, CA, etc.)
     * @return bool True if valid postal code for the country, false otherwise
     */
    public static function isValidPostalCode(string $postalCode, string $country = 'US'): bool
    {
        return match (strtoupper($country)) {
            'US' => self::isValidUSPostalCode($postalCode),
            'CA' => self::isValidCAPostalCode($postalCode),
            default => !empty($postalCode), // For other countries, just check non-empty
        };
    }

    /**
     * Validates a US postal code (ZIP code).
     *
     * Accepts 5-digit ZIP (12345) or ZIP+4 format (12345-6789).
     *
     * @param string $postalCode The postal code to validate
     * @return bool True if valid US postal code
     */
    public static function isValidUSPostalCode(string $postalCode): bool
    {
        return (bool)preg_match('/^\d{5}(-\d{4})?$/', $postalCode);
    }

    /**
     * Validates a Canadian postal code.
     *
     * Format: A1A 1A1 or A1A1A1 (letter-digit-letter space digit-letter-digit)
     *
     * @param string $postalCode The postal code to validate
     * @return bool True if valid Canadian postal code
     */
    public static function isValidCAPostalCode(string $postalCode): bool
    {
        return (bool)preg_match('/^[A-Z]\d[A-Z]\s?\d[A-Z]\d$/i', $postalCode);
    }

    /**
     * Validates a URL using filter_var.
     *
     * @param string $url          The URL to validate
     * @param bool   $requireHttps If true, only accept HTTPS URLs
     * @return bool True if valid URL, false otherwise
     */
    public static function isValidUrl(?string $url, bool $requireHttps = false): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        if ($requireHttps) {
            $scheme = parse_url((string)$url, PHP_URL_SCHEME);
            return is_string($scheme) && strtolower($scheme) === 'https';
        }

        return true;
    }

    /**
     * Validates a UUID string.
     *
     * @param string $uuid The UUID to validate
     * @return bool True if valid UUID, false otherwise
     */
    public static function isValidUuid(string $uuid): bool
    {
        return UuidRegistry::isValidStringUUID($uuid);
    }

    /**
     * Validates a TCP/UDP port number.
     *
     * Valid port numbers are 1-65535. Port 0 is reserved and not considered
     * valid for connection purposes.
     *
     * @param string $port The port to validate
     * @return bool True if valid port number, false otherwise
     */
    public static function isValidPort(string $port): bool
    {
        return self::validateInt($port, 1, 65535) !== false;
    }

    /**
     * Validates a phone number using libphonenumber.
     *
     * Accepts phone numbers in various formats including:
     * - National format: (555) 123-4567, 555-123-4567
     * - E.164 format: +15551234567
     * - With country code: 1-555-123-4567
     *
     * @param string $phone         The phone number to validate
     * @param string $defaultRegion Default region code (e.g., 'US') for parsing numbers without country code
     * @param bool   $strict        If true, validates against real area codes. If false, only checks format/length.
     *                              Use strict=false for test/demo data with fake numbers like 555-xxx-xxxx.
     * @return bool True if valid phone number, false otherwise
     */
    public static function isValidPhoneNumber(string $phone, string $defaultRegion = 'US', bool $strict = true): bool
    {
        if (empty($phone)) {
            return false;
        }

        $phoneUtil = PhoneNumberUtil::getInstance();
        try {
            $parsedNumber = $phoneUtil->parse($phone, $defaultRegion);
        } catch (NumberParseException) {
            return false;
        }

        return $strict
            ? $phoneUtil->isValidNumber($parsedNumber)
            : $phoneUtil->isPossibleNumber($parsedNumber);
    }
}
