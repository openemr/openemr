<?php

/**
 * Additional provider taxonomy codes for a user.
 *
 * users.taxonomy stays the user's primary taxonomy. A provider who practices in more than one specialty
 * (for example internal medicine and cardiology) keeps the other codes in users_taxonomy.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;

final class UserTaxonomyService
{
    /** list_options list that carries the NUCC provider taxonomy names. */
    public const NAME_LIST_ID = 'us-core-provider-specialty';

    /**
     * A NUCC Health Care Provider Taxonomy code: 10 characters, three digits, six letters or digits, then X.
     */
    public static function normalize(string $raw): ?string
    {
        $code = strtoupper(trim($raw));
        return preg_match('/^[0-9]{3}[A-Z0-9]{6}X$/', $code) === 1 ? $code : null;
    }

    /**
     * Turn posted values into the list to store. Blank entries are skipped, codes are upper-cased,
     * duplicates and the primary taxonomy are dropped, and anything that is not a taxonomy code is returned
     * in invalid so the caller can tell the user.
     *
     * @param list<mixed> $raw
     * @return array{codes: list<string>, invalid: list<string>}
     */
    public static function cleanList(array $raw, string $primary = ''): array
    {
        $primary = strtoupper(trim($primary));
        $codes = [];
        $invalid = [];
        foreach ($raw as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '') {
                continue;
            }
            $code = self::normalize($value);
            if ($code === null) {
                $invalid[] = $value;
                continue;
            }
            if ($code === $primary || in_array($code, $codes, true)) {
                continue;
            }
            $codes[] = $code;
        }
        return ['codes' => $codes, 'invalid' => $invalid];
    }

    /**
     * The additional taxonomy codes of a user, in the order they were entered.
     *
     * @return list<string>
     */
    public function getExtras(int $userId): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `taxonomy` FROM `users_taxonomy` WHERE `user_id` = ? ORDER BY `seq`, `id`',
            [$userId]
        );
        $codes = [];
        foreach ($rows as $row) {
            if (is_string($row['taxonomy'])) {
                $codes[] = $row['taxonomy'];
            }
        }
        return $codes;
    }

    /**
     * Replace the additional taxonomy codes of a user. The codes must already be clean (see cleanList).
     *
     * @param list<string> $codes
     */
    public function replaceExtras(int $userId, array $codes): void
    {
        QueryUtils::inTransaction(function () use ($userId, $codes): void {
            QueryUtils::sqlStatementThrowException('DELETE FROM `users_taxonomy` WHERE `user_id` = ?', [$userId]);
            foreach ($codes as $seq => $code) {
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO `users_taxonomy` (`user_id`, `taxonomy`, `seq`) VALUES (?, ?, ?)',
                    [$userId, $code, $seq]
                );
            }
        });
    }

    /**
     * Save the additional codes posted from the user edit form: clean the list against the user's primary
     * taxonomy and replace the stored codes. When any posted value is not a taxonomy code nothing is saved,
     * so a mistyped edit cannot silently remove a code that was stored, and the invalid values are returned
     * for the caller to report.
     *
     * @param array<array-key, mixed> $posted
     * @return list<string> the posted values that are not taxonomy codes (empty when the list was saved)
     */
    public function saveExtras(int $userId, array $posted): array
    {
        $primary = QueryUtils::fetchSingleValue('SELECT `taxonomy` FROM `users` WHERE `id` = ?', 'taxonomy', [$userId]);
        $clean = self::cleanList(array_values($posted), is_string($primary) ? $primary : '');
        if ($clean['invalid'] !== []) {
            return $clean['invalid'];
        }
        $this->replaceExtras($userId, $clean['codes']);
        return [];
    }

    /**
     * The code to keep from a chosen one: the chosen code when it is one of the provider's additional codes,
     * otherwise null (no choice: the provider's primary taxonomy applies). The primary is kept apart from the
     * additional list, so a provider with no primary (blank) can still choose an additional code.
     *
     * @param string       $primary users.taxonomy, blank when the provider has none
     * @param list<string> $extras  the provider's additional codes (users_taxonomy)
     */
    public static function pickAllowed(string $primary, array $extras, ?string $chosen): ?string
    {
        $code = self::normalize((string) $chosen);
        if ($code === null || $code === self::normalize($primary)) {
            return null;
        }
        return in_array($code, $extras, true) ? $code : null;
    }

    /**
     * Whether a taxonomy stored on an encounter must be cleared because the encounter's provider changed:
     * the stored code was chosen for the previous provider. Unknown ids on either side count as unchanged
     * only when both are unknown, so a missing stored provider is treated as a change.
     */
    public static function providerChanged(mixed $storedProviderId, mixed $newProviderId): bool
    {
        return filter_var($storedProviderId, FILTER_VALIDATE_INT) !== filter_var($newProviderId, FILTER_VALIDATE_INT);
    }

    /**
     * The primary taxonomy of a user (users.taxonomy, upper-cased; blank when there is none).
     */
    public function getPrimary(int $userId): string
    {
        $primary = QueryUtils::fetchSingleValue('SELECT `taxonomy` FROM `users` WHERE `id` = ?', 'taxonomy', [$userId]);
        return is_string($primary) ? strtoupper(trim($primary)) : '';
    }

    /**
     * The code an encounter was done under, when it is a valid choice for that provider; null otherwise.
     */
    public function resolveChoice(int $userId, ?string $chosen): ?string
    {
        if ($chosen === null || trim($chosen) === '') {
            return null;
        }
        return self::pickAllowed($this->getPrimary($userId), $this->getExtras($userId), $chosen);
    }

    /**
     * Providers with additional taxonomy codes, for the encounter form: user id => the primary first (an empty
     * string when the provider has no primary), then the additional codes.
     *
     * @return array<int, list<string>>
     */
    public function getChoicesByUser(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT u.`id`, u.`taxonomy` AS `primary_code`, t.`taxonomy` AS `extra_code` FROM `users_taxonomy` t'
            . ' JOIN `users` u ON u.`id` = t.`user_id` WHERE u.`active` = 1 ORDER BY t.`user_id`, t.`seq`, t.`id`'
        );
        $byUser = [];
        foreach ($rows as $row) {
            $id = filter_var($row['id'], FILTER_VALIDATE_INT);
            if ($id === false || !is_string($row['extra_code'])) {
                continue;
            }
            if (!isset($byUser[$id])) {
                $byUser[$id] = [is_string($row['primary_code']) ? strtoupper(trim($row['primary_code'])) : ''];
            }
            if (!in_array($row['extra_code'], $byUser[$id], true)) {
                $byUser[$id][] = $row['extra_code'];
            }
        }
        return array_filter($byUser, static fn(array $codes): bool => count($codes) > 1);
    }

    /**
     * Taxonomy names by code for the picker, or an empty array when the list is not installed.
     *
     * @return array<string, string>
     */
    public function getNames(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `option_id`, `title` FROM `list_options` WHERE `list_id` = ? AND `activity` = 1 ORDER BY `seq`, `title`',
            [self::NAME_LIST_ID]
        );
        $names = [];
        foreach ($rows as $row) {
            if (is_string($row['option_id']) && is_string($row['title'])) {
                $names[$row['option_id']] = $row['title'];
            }
        }
        return $names;
    }
}
