<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Acceptance;

use OpenEMR\Tests\Acceptance\Support\OAuth2\DcrStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins the version gate the acceptance DCR assertions use: released
 * artifacts before 8.6.0 return 200, 8.6.0 and later return 201
 * (openemr/openemr#15449; 200 is still accepted there until the
 * published next image is rebuilt), and runs with no expected version
 * accept either.
 */
#[Group('isolated')]
class DcrStatusTest extends TestCase
{
    private string|false $savedExpectedVersion = false;

    protected function setUp(): void
    {
        $this->savedExpectedVersion = getenv('ACCEPTANCE_EXPECTED_VERSION');
        putenv('ACCEPTANCE_EXPECTED_VERSION');
    }

    protected function tearDown(): void
    {
        if ($this->savedExpectedVersion === false) {
            putenv('ACCEPTANCE_EXPECTED_VERSION');
            return;
        }
        putenv("ACCEPTANCE_EXPECTED_VERSION={$this->savedExpectedVersion}");
    }

    public function testAcceptsEitherStatusWithoutExpectedVersion(): void
    {
        self::assertSame([200, 201], DcrStatus::expected());
        self::assertSame(
            'DCR should return 200 or 201 (no expected version set, so either is accepted)',
            DcrStatus::describe(),
        );
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('versionProvider')]
    public function testExpectedStatusFollowsVersion(string $version, array $expected, string $description): void
    {
        putenv("ACCEPTANCE_EXPECTED_VERSION={$version}");
        self::assertSame($expected, DcrStatus::expected());
        self::assertSame($description, DcrStatus::describe());
    }

    /**
     * @return array<string, array{string, list<int>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function versionProvider(): array
    {
        return [
            'released 8.5.0 returns 200' => [
                '8.5.0',
                [200],
                'DCR should return 200 on 8.5.0 (pre-RFC 7591 behavior, before 8.6.0; see openemr/openemr#15449)',
            ],
            'patch release 8.4.1 returns 200' => [
                '8.4.1',
                [200],
                'DCR should return 200 on 8.4.1 (pre-RFC 7591 behavior, before 8.6.0; see openemr/openemr#15449)',
            ],
            'first fixed release 8.6.0 accepts 201 (and 200 for now)' => [
                '8.6.0',
                [200, 201],
                'DCR should return 201 on 8.6.0 (RFC 7591 §3.2.1, from 8.6.0; see openemr/openemr#15449), or 200 until the published next image is rebuilt',
            ],
            'later release 9.0.0 accepts 201 (and 200 for now)' => [
                '9.0.0',
                [200, 201],
                'DCR should return 201 on 9.0.0 (RFC 7591 §3.2.1, from 8.6.0; see openemr/openemr#15449), or 200 until the published next image is rebuilt',
            ],
        ];
    }

    public function testMalformedExpectedVersionFailsLoudly(): void
    {
        putenv('ACCEPTANCE_EXPECTED_VERSION=8.6');
        $this->expectException(RuntimeException::class);
        DcrStatus::expected();
    }
}
