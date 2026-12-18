<?php

/**
 * Works out which global settings a save changed, from snapshots of the globals
 * table taken before and after it, for GlobalsSavedEvent.
 *
 * An encrypted setting is stored with fresh ciphertext on every save even when its
 * value is unchanged, so encrypted settings are compared by their decrypted value and
 * reported with null old and new values: a listener learns that the secret changed,
 * never the secret.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Configuration;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;

final readonly class GlobalsChangeSet
{
    /**
     * @param CryptoInterface $crypto decrypts stored values of encrypted settings for comparison
     */
    public function __construct(private CryptoInterface $crypto)
    {
    }

    /**
     * The settings whose value differs between the two snapshots. Values are
     * compared as the list of stored rows, so ['x,y'] and ['x', 'y'] differ; the
     * result joins a multiple-choice setting's values with commas.
     *
     * @param array<string, list<string>> $before         stored values by gl_name before the save
     * @param array<string, list<string>> $after          stored values by gl_name after the save
     * @param list<string>                $encryptedNames gl_names of settings stored encrypted
     * @return array<string, array{old: ?string, new: ?string}> sorted by gl_name
     */
    public function between(array $before, array $after, array $encryptedNames): array
    {
        $encrypted = array_flip($encryptedNames);
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $name) {
            $name = (string) $name;
            $old = $before[$name] ?? null;
            $new = $after[$name] ?? null;
            if (isset($encrypted[$name])) {
                if ($this->sameSecret(self::joined($old), self::joined($new))) {
                    continue;
                }
                $changes[$name] = ['old' => null, 'new' => null];
                continue;
            }
            if ($old !== $new) {
                $changes[$name] = ['old' => self::joined($old), 'new' => self::joined($new)];
            }
        }
        ksort($changes, SORT_STRING);
        return $changes;
    }

    /**
     * A setting's stored values joined with commas, or null when it has none.
     *
     * @param ?list<string> $values
     */
    private static function joined(?array $values): ?string
    {
        return $values === null ? null : implode(',', $values);
    }

    /**
     * Whether two stored values of an encrypted setting hold the same secret. Values
     * that cannot be decrypted are compared as stored.
     */
    private function sameSecret(?string $old, ?string $new): bool
    {
        if ($old === $new) {
            return true;
        }
        $oldPlain = $this->reveal($old);
        $newPlain = $this->reveal($new);
        if ($oldPlain === null || $newPlain === null) {
            return false;
        }
        return $oldPlain === $newPlain;
    }

    /**
     * The decrypted value, an empty string for an empty or missing value, or null
     * when it cannot be decrypted.
     */
    private function reveal(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return '';
        }
        try {
            return $this->crypto->decryptFromDatabase($stored);
        } catch (CryptoGenException) {
            return null;
        }
    }
}
