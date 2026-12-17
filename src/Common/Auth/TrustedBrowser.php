<?php

/**
 * Optional remembered-browser credentials for local workforce password sign-in.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\OEGlobalsBag;
use RuntimeException;

final class TrustedBrowser
{
    public const FACTOR_PROOF = 'trusted_browser_factor_proof';
    public const REMEMBERED_SESSION = 'login_with_remembered_browser';
    public const CHALLENGE = 'trusted_browser_offer';
    private const LIFECYCLE_DIGEST = '2943c46e3a357594522be06cdd28b8fcf3f43508ea9d930e04ef1525c95043ba';
    private const MAX_DEVICES = 12;

    public function __construct(
        private readonly Connection $db,
        private readonly string $key,
        private readonly string $scope,
        private readonly ?Closure $cookieWriter = null,
    ) {
        if (strlen($key) !== 32 || $scope === '') {
            throw new RuntimeException('Browser trust configuration unavailable');
        }
    }

    public static function forRequest(): ?self
    {
        $request = CurrentRequest::get();
        $origin = getenv('OPENEMR_TRUSTED_BROWSER_ORIGIN');
        $file = getenv('OPENEMR_TRUSTED_BROWSER_KEY_FILE');
        if (!is_string($origin) || !is_string($file) || $file === '') {
            return null;
        }
        // Require TLS at the web server. Never infer it from a client header.
        if (strtolower((string) $request->server->get('HTTPS')) !== 'on'
            || $origin !== 'https://' . $request->getHttpHost() || headers_sent()) {
            return null;
        }
        $path = realpath($file);
        $root = realpath(dirname(__DIR__, 3));
        $documentRoot = $request->server->get('DOCUMENT_ROOT');
        $served = is_string($documentRoot) && $documentRoot !== '' ? realpath($documentRoot) : false;
        if (!$path || !$root || str_starts_with($path, $root . DIRECTORY_SEPARATOR)
            || ($served !== false && str_starts_with($path, rtrim($served, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))
            || !is_file($path) || !is_readable($path) || (fileperms($path) & 0027) !== 0 || filesize($path) !== 32) {
            return null;
        }
        $key = file_get_contents($path);
        if ($key === false) {
            return null;
        }
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        return new self(DatabaseConnectionFactory::createDbal(DatabaseConnectionOptions::forSite($site), false), $key, $site . '|' . $origin);
    }

    private function mac(string $purpose, string $data): string
    {
        return hash_hmac('sha256', $this->scope . "\0" . $purpose . "\0" . $data, $this->key);
    }

    public static function hasFreshProof(mixed $proof, int $id, int $now): bool
    {
        return is_array($proof) && $id > 0 && ($proof[0] ?? null) === $id
            && is_int($proof[1] ?? null) && $proof[1] <= $now && $proof[1] >= $now - 300;
    }

    public function cookieName(int $id): string
    {
        return '__Host-OETrust-' . substr($this->mac('cookie', (string) $id), 0, 24);
    }

    /** @return list<string> */
    public static function terms(bool $privileged): array
    {
        return $privileged ? ['off', '30d', '90d'] : ['off', '30d', '90d', '6m', '1y', 'until'];
    }

    public static function deadline(string $term, int $now): ?int
    {
        if ($term === 'until') {
            return null;
        }
        $date = new DateTimeImmutable('@' . $now);
        if ($term === '30d' || $term === '90d') {
            return $now + ($term === '30d' ? 30 : 90) * 86400;
        }
        $months = match ($term) {
            '6m' => 6,
            '1y' => 12,
            default => throw new RuntimeException('Unsupported browser trust policy'),
        };
        $target = $date->modify('first day of this month')->modify("+$months months");
        return $target->setDate((int) $target->format('Y'), (int) $target->format('n'), min((int) $date->format('j'), (int) $target->format('t')))->getTimestamp();
    }

    public function checkCoverage(): void
    {
        $ddl = file_get_contents(dirname(__DIR__, 3) . '/sql/trusted_browser_lifecycle.sql');
        if (!is_string($ddl) || hash('sha256', $ddl) !== self::LIFECYCLE_DIGEST) {
            throw new RuntimeException('Browser lifecycle definition unavailable');
        }
        $triggers = $this->db->fetchAllAssociativeIndexed(
            "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_STATEMENT
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ACTION_TIMING='AFTER' AND LEFT(TRIGGER_NAME,3)='tb_'"
        );
        foreach (array_slice(explode("\n", trim($ddl)), 1, -1) as $line) {
            if (str_starts_with($line, 'DROP TRIGGER IF EXISTS ')) {
                continue;
            }
            if (!preg_match('/^CREATE TRIGGER (\w+) AFTER (INSERT|UPDATE|DELETE) ON `(\w+)` FOR EACH ROW (.+);$/D', $line, $match)
                || array_values($triggers[$match[1]] ?? []) !== [$match[3], $match[2], $match[4]]) {
                throw new RuntimeException('Browser lifecycle coverage incomplete');
            }
        }
    }

    /** Gets the security generations under lock. Account-wide revocation uses the same row. */
    private function state(int $id, string $username): array
    {
        $this->db->executeStatement('INSERT IGNORE INTO login_browser_generation (subject,nonce) VALUES (?,RANDOM_BYTES(16))', [$id]);
        $siteEpoch = $this->db->fetchOne('SELECT HEX(nonce) FROM login_browser_generation WHERE subject=0 LOCK IN SHARE MODE');
        $row = $this->db->fetchAssociative(
            "SELECT HEX(s.nonce) AS account_epoch, HEX(u.uuid) AS account_uuid
             FROM login_browser_generation s JOIN users u ON u.id=s.subject
             WHERE s.subject=? AND u.active=1 AND BINARY u.username=? AND EXISTS (SELECT 1 FROM login_mfa_registrations m WHERE m.user_id=u.id AND m.method IN ('TOTP','U2F'))
             LOCK IN SHARE MODE", [$id, $username]
        );
        if (!$siteEpoch || !$row || !$id || $username === '' || AuthUtils::useActiveDirectory($username)) {
            throw new RuntimeException('Account unavailable for browser trust');
        }
        if (!$this->db->fetchOne("SELECT 1 FROM gacl_aro WHERE section_value='users' AND value=?", [$username])) {
            throw new RuntimeException('Account access-control principal unavailable');
        }
        // Conservatively count any direct or inherited administrative grant,
        // including locally defined ACOs. A more specific deny cannot downgrade
        // a user into the longer standard trust policy. Use the same DBAL
        // transaction as the lifecycle generations, independent of session ACLs.
        $adminGrant = $this->db->fetchOne(
            "SELECT EXISTS (
                SELECT 1 FROM gacl_acl acl JOIN gacl_aco_map ac ON ac.acl_id=acl.id
                WHERE acl.enabled=1 AND acl.allow=1 AND ac.section_value='admin' AND (
                    EXISTS (SELECT 1 FROM gacl_aro_map ar WHERE ar.acl_id=acl.id AND ar.section_value='users' AND ar.value=?)
                    OR EXISTS (SELECT 1 FROM gacl_aro_groups_map grant_group
                        JOIN gacl_aro_groups parent ON parent.id=grant_group.group_id
                        JOIN gacl_aro_groups child ON parent.lft<=child.lft AND parent.rgt>=child.rgt
                        JOIN gacl_groups_aro_map member ON member.group_id=child.id
                        JOIN gacl_aro u ON u.id=member.aro_id
                        WHERE grant_group.acl_id=acl.id AND u.section_value='users' AND u.value=?)
                )
            )", [$username, $username]
        );
        if (!in_array((string) $adminGrant, ['0', '1'], true)) {
            throw new RuntimeException('Administrative policy classification unavailable');
        }
        $policy = (int) $adminGrant === 1 ? 'trusted_browser_privileged_duration' : 'trusted_browser_duration';
        $term = $this->db->fetchOne('SELECT gl_value FROM globals WHERE gl_name=? AND gl_index=0 LOCK IN SHARE MODE', [$policy]);
        if ($term === 'off' || !in_array($term, self::terms($policy === 'trusted_browser_privileged_duration'), true)) {
            throw new RuntimeException('Account policy requires an authenticator');
        }
        return [$term, $this->mac('state', json_encode([$id, $username, $siteEpoch, $row, $policy, $term], JSON_THROW_ON_ERROR))];
    }

    public function offer(int $id, string $username): string
    {
        $this->checkCoverage();
        return $this->db->transactional(fn () => $this->state($id, $username)[1]);
    }

    /** The audit row and credential change commit or roll back together. No bearer value is recorded. */
    private function event(int $actor, int $subject, string $action, string $selector): void
    {
        $this->db->insert('login_browser_event', [
            'actor_id' => $actor, 'subject_id' => $subject, 'action' => $action,
            'device_label' => substr($selector, 0, 12), 'occurred' => time(),
        ]);
    }

    private function end(int $actor, int $subject, string $selector, string $reason): void
    {
        if ($this->db->executeStatement('UPDATE login_trusted_browser SET ended=?,end_reason=? WHERE selector=? AND user_id=? AND ended IS NULL', [time(), $reason, $selector, $subject])) {
            $this->event($actor, $subject, $reason, $selector);
        }
    }

    private function deliver(int $id, string $selector, string $validator, ?int $end): bool
    {
        $writer = $this->cookieWriter ?? setcookie(...);
        return $writer($this->cookieName($id), $selector . '.' . $validator, [
            'expires' => min($end ?? PHP_INT_MAX, time() + 400 * 86400), 'path' => '/',
            'secure' => true, 'httponly' => true, 'samesite' => 'Strict',
        ]);
    }

    public function issue(int $id, string $username, string $originalState): bool
    {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        try {
            return $this->db->transactional(function () use ($id, $username, $originalState, $selector, $validator): bool {
                [$term, $state] = $this->state($id, $username);
                if (!hash_equals($originalState, $state)) {
                    throw new RuntimeException('Account changed during challenge');
                }
                $devices = $this->db->fetchFirstColumn('SELECT selector FROM login_trusted_browser WHERE user_id=? AND ended IS NULL ORDER BY issued DESC, selector FOR UPDATE', [$id]);
                $end = self::deadline($term, time());
                // Queue the cookie before retiring any existing device. A later rollback
                // must also retract this response header to preserve any prior cookie.
                if (!$this->deliver($id, $selector, $validator, $end)) {
                    $this->event($id, $id, 'cookie-unavailable', $selector);
                    return false;
                }
                foreach (array_slice($devices, self::MAX_DEVICES - 1) as $old) {
                    $this->end($id, $id, $old, 'replaced');
                }
                $this->db->executeStatement(
                    'INSERT INTO login_trusted_browser(selector,user_id,validator_hash,security_state,issued,expires) VALUES (?,?,UNHEX(?),UNHEX(?),?,?)',
                    [$selector, $id, $this->mac('validator', $validator), $state,time(), $end]
                );
                $this->event($id, $id, 'issued', $selector);
                return true;
            });
        } catch (\Throwable $error) {
            // PHP has no API to remove one Set-Cookie by name. Remove only the
            // uncommitted selector and retain every other cookie in original order.
            $prefix = 'Set-Cookie: ' . $this->cookieName($id) . '=' . $selector . '.';
            $cookies = array_filter(headers_list(), static fn (string $h): bool => stripos($h, 'Set-Cookie:') === 0);
            $keep = array_filter($cookies, static fn (string $h): bool => !str_starts_with($h, $prefix));
            if (count($cookies) !== count($keep) && !headers_sent()) {
                header_remove('Set-Cookie');
                foreach ($keep as $header) {
                    header($header, false);
                }
            }
            throw $error;
        }
    }

    public function recognize(int $id, string $username, mixed $cookie): bool
    {
        if (!is_string($cookie) || !preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D', $cookie, $parts)) {
            return false;
        }
        [, $selector, $validator] = $parts;
        $next = bin2hex(random_bytes(32));
        $expires = $this->db->transactional(function () use ($id, $username, $selector, $validator, $next) {
            [, $state] = $this->state($id, $username);
            $row = $this->db->fetchAssociative('SELECT * FROM login_trusted_browser WHERE selector=? AND user_id=? AND ended IS NULL FOR UPDATE', [$selector, $id]);
            if (!$row) {
                return false;
            }
            $hash = hex2bin($this->mac('validator', $validator));
            if (!hash_equals($row['validator_hash'], $hash)) {
                if (is_string($row['previous_hash']) && hash_equals($row['previous_hash'], $hash)) {
                    $this->end($id, $id, $selector, 'rotation-conflict');
                }
                return false;
            }
            if ($row['expires'] !== null && (int) $row['expires'] <= time()) {
                $this->end($id, $id, $selector, 'expired');
                return false;
            }
            if (!hash_equals(bin2hex($row['security_state']), $state)) {
                $this->end($id, $id, $selector, 'invalidated');
                return false;
            }
            $this->db->executeStatement('UPDATE login_trusted_browser SET previous_hash=validator_hash,validator_hash=UNHEX(?),last_used=? WHERE selector=?', [$this->mac('validator', $next),time(), $selector]);
            $this->event($id, $id, 'rotated', $selector);
            return $row['expires'] === null ? null : (int) $row['expires'];
        });
        if ($expires === false) {
            return false;
        }
        if (!$this->deliver($id, $selector, $next, $expires)) {
            $this->db->transactional(fn () => $this->end($id, $id, $selector, 'cookie-unavailable'));
            return false;
        }
        return true;
    }

    public static function expireUnused(): void
    {
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        $db = DatabaseConnectionFactory::createDbal(DatabaseConnectionOptions::forSite($site), false);
        $now = time();
        $db->transactional(static function () use ($db, $now): void {
            $rows = $db->fetchAllAssociative(
                'SELECT selector,user_id FROM login_trusted_browser WHERE ended IS NULL AND expires<=? ORDER BY expires,selector LIMIT 250 FOR UPDATE',
                [$now]
            );
            foreach ($rows as $row) {
                $db->executeStatement("UPDATE login_trusted_browser SET ended=?,end_reason='expired' WHERE selector=?", [$now, $row['selector']]);
                $db->insert('login_browser_event', [
                    'actor_id' => 0, 'subject_id' => $row['user_id'], 'action' => 'expired',
                    'device_label' => substr($row['selector'], 0, 12), 'occurred' => $now,
                ]);
            }
        });
    }

    public function devices(int $id, string $username): array
    {
        try {
            $state = $this->offer($id, $username);
        } catch (\Throwable) {
            $state = null;
        }
        $rows = $this->db->fetchAllAssociative('SELECT selector,issued,last_used,expires,ended,end_reason,HEX(security_state) AS state FROM login_trusted_browser WHERE user_id=? ORDER BY issued DESC LIMIT 100', [$id]);
        foreach ($rows as &$row) {
            $row['status'] = $row['end_reason'] ?? match (true) {
                $row['expires'] !== null && (int) $row['expires'] <= time() => 'expired',
                $state === null || !hash_equals($state, strtolower($row['state'])) => 'unavailable',
                default => 'active',
            };
            unset($row['state']);
        }
        return $rows;
    }

    public function revoke(int $actor, int $subject, ?string $selector): void
    {
        $this->db->transactional(function () use ($actor, $subject, $selector) {
            $params = [$subject];
            $filter = '';
            if ($selector === null) {
                $this->db->executeStatement('INSERT INTO login_browser_generation (subject,nonce) VALUES (?,RANDOM_BYTES(16)) ON DUPLICATE KEY UPDATE nonce=VALUES(nonce)', [$subject]);
                $this->event($actor, $subject, 'revoke-all', '');
            } else {
                $filter = ' AND selector=?';
                $params[] = $selector;
            }
            foreach ($this->db->fetchFirstColumn('SELECT selector FROM login_trusted_browser WHERE user_id=? AND ended IS NULL' . $filter . ' ORDER BY selector FOR UPDATE', $params) as $device) {
                $this->end($actor, $subject, $device, 'revoked');
            }
        });
    }
}
