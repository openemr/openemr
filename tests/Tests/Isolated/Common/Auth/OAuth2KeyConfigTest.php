<?php

/**
 * Isolated tests for OAuth2KeyConfig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\OAuth2KeyConfig;
use OpenEMR\Common\Auth\OAuth2KeyException;
use PHPUnit\Framework\TestCase;

final class OAuth2KeyConfigTest extends TestCase
{
    public function testGetEncryptionKeyThrowsBeforeTheKeyIsLoaded(): void
    {
        // Skip the constructor, which checks key files on disk and in the
        // database. The key stays unloaded until configKeyPairs() runs.
        $config = (new \ReflectionClass(OAuth2KeyConfig::class))->newInstanceWithoutConstructor();

        $this->expectException(OAuth2KeyException::class);
        $this->expectExceptionMessage('call configKeyPairs() first');
        $config->getEncryptionKey();
    }
}
