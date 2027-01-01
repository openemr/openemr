<?php

/**
 * AuthHash::passwordNeedsRehash() with the SHA512HASH algorithm.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../library/sanitize.inc.php';

final class PasswordNeedsRehashTest extends TestCase
{
    private const KEYS = ['gbl_auth_hash_algo', 'gbl_auth_sha512_rounds'];

    /** @var array<string, mixed> The values of the keys that were set before the test */
    private array $previousGlobals = [];

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach (self::KEYS as $key) {
            if ($globals->has($key)) {
                $this->previousGlobals[$key] = $globals->get($key);
            }
        }
        $globals->set('gbl_auth_hash_algo', 'SHA512HASH');
        $globals->set('gbl_auth_sha512_rounds', '5000');
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $this->previousGlobals)) {
                $globals->set($key, $this->previousGlobals[$key]);
            } else {
                $globals->remove($key);
            }
        }
    }

    #[Test]
    public function hashWithTheConfiguredRoundsDoesNotNeedRehash(): void
    {
        $hash = crypt('pass', '$6$rounds=5000$abcdefghijklmnop$');

        $this->assertFalse((new AuthHash())->passwordNeedsRehash($hash));
    }

    #[Test]
    public function hashWithOtherRoundsNeedsRehash(): void
    {
        $hash = crypt('pass', '$6$rounds=6000$abcdefghijklmnop$');

        $this->assertTrue((new AuthHash())->passwordNeedsRehash($hash));
    }

    #[Test]
    public function hashFromAnotherAlgorithmNeedsRehash(): void
    {
        $hash = password_hash('pass', PASSWORD_BCRYPT);

        $this->assertTrue((new AuthHash())->passwordNeedsRehash($hash));
    }
}
