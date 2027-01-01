<?php

/**
 * Session-backed opaque token store for the Resolve Orphans patient-match dialog.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

use OpenEMR\Common\Session\SessionUtil;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Keeps patient demographics out of the patient_match_dialog.php URL by storing
 * pending match keys in the user's session under random 128-bit hex tokens.
 */
final class PatientMatchTokenStore
{
    private const SESSION_KEY = 'procedure_patient_match_tokens';
    private const TOKEN_BYTES = 16;
    private const TOKEN_HEX_LENGTH = self::TOKEN_BYTES * 2;
    private const MAX_TOKENS = 200;

    public static function register(SessionInterface $session, string $matchKey): string
    {
        $map = self::registerMany($session, [$matchKey]);
        return $map[$matchKey];
    }

    /**
     * Register a batch of pending match keys in a single session write so
     * read_and_close sessions only reopen once per page render and rows on the
     * same page are never evicted mid-render.
     *
     * @param list<string> $matchKeys
     * @return array<string, string> map of matchKey => opaque token
     */
    public static function registerMany(SessionInterface $session, array $matchKeys): array
    {
        if ($matchKeys === []) {
            return [];
        }

        $result = [];
        SessionUtil::updateSessionAttribute($session, self::SESSION_KEY, static function (mixed $raw) use ($matchKeys, &$result): array {
            // Merge into the stored map as it is now, inside the write, so tokens
            // another tab registered meanwhile are kept.
            $tokens = self::normalizeTokens($raw);
            $keyToToken = array_flip($tokens);

            foreach ($matchKeys as $matchKey) {
                if (isset($keyToToken[$matchKey])) {
                    $existingToken = $keyToToken[$matchKey];
                    // Move to the most-recent position so active links are not evicted early.
                    unset($tokens[$existingToken]);
                    $tokens[$existingToken] = $matchKey;
                    $result[$matchKey] = $existingToken;
                    continue;
                }

                $token = bin2hex(random_bytes(self::TOKEN_BYTES));
                $tokens[$token] = $matchKey;
                $keyToToken[$matchKey] = $token;
                $result[$matchKey] = $token;
            }

            $limit = max(self::MAX_TOKENS, count($result));
            if (count($tokens) > $limit) {
                $tokens = array_slice($tokens, -$limit, null, true);
            }

            return $tokens;
        });

        return $result;
    }

    public static function resolve(SessionInterface $session, string $token): ?string
    {
        if (strlen($token) !== self::TOKEN_HEX_LENGTH || !ctype_xdigit($token)) {
            return null;
        }

        $tokens = self::readTokens($session);
        return $tokens[$token] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private static function readTokens(SessionInterface $session): array
    {
        return self::normalizeTokens($session->get(self::SESSION_KEY, []));
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeTokens(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $tokens = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $tokens[$key] = $value;
            }
        }

        return $tokens;
    }
}
