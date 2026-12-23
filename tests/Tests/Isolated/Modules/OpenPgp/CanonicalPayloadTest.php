<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Modules\OpenPgp\Payload\CanonicalPayload;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class CanonicalPayloadTest extends TestCase
    {
        public function testSortsObjectKeysAndOmitsWhitespace(): void
        {
            $json = CanonicalPayload::encode(['z' => 1, 'a' => ['c' => 3, 'b' => 2]]);
            $this->assertSame('{"a":{"b":2,"c":3},"z":1}', $json);
        }

        public function testPreservesListOrder(): void
        {
            $json = CanonicalPayload::encode(['items' => [3, 1, 2]]);
            $this->assertSame('{"items":[3,1,2]}', $json);
        }

        public function testUnicodeUnescaped(): void
        {
            $json = CanonicalPayload::encode(['n' => 'æøå']);
            $this->assertSame('{"n":"æøå"}', $json);
        }
    }
}
