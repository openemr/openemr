<?php

/**
 * Isolated tests for GlobalsChangeSet.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Configuration;

use Composer\Pcre\Preg;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Services\Configuration\GlobalsChangeSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GlobalsChangeSetTest extends TestCase
{
    /**
     * between() reports only the settings whose value differs, sorted by name, and
     * withholds the values of encrypted settings.
     *
     * @param array<string, list<string>>                      $before
     * @param array<string, list<string>>                      $after
     * @param list<string>                                     $encrypted
     * @param array<string, array{old: ?string, new: ?string}> $expected
     */
    #[DataProvider('betweenProvider')]
    public function testBetween(array $before, array $after, array $encrypted, array $expected): void
    {
        $this->assertSame($expected, (new GlobalsChangeSet($this->fakeCrypto()))->between($before, $after, $encrypted));
    }

    /**
     * @return array<string, array{array<string, list<string>>, array<string, list<string>>, list<string>, array<string, array{old: ?string, new: ?string}>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function betweenProvider(): array
    {
        return [
            'nothing changed' => [
                ['a' => ['1'], 'b' => ['x']],
                ['b' => ['x'], 'a' => ['1']],
                [],
                [],
            ],
            'changed values, sorted' => [
                ['zeta' => ['1'], 'alpha' => ['x'], 'same' => ['s']],
                ['zeta' => ['0'], 'alpha' => ['y'], 'same' => ['s']],
                [],
                ['alpha' => ['old' => 'x', 'new' => 'y'], 'zeta' => ['old' => '1', 'new' => '0']],
            ],
            'setting added and removed' => [
                ['gone' => ['g']],
                ['added' => ['a']],
                [],
                ['added' => ['old' => null, 'new' => 'a'], 'gone' => ['old' => 'g', 'new' => null]],
            ],
            'empty string to value' => [
                ['a' => ['']],
                ['a' => ['0']],
                [],
                ['a' => ['old' => '', 'new' => '0']],
            ],
            'multiple choice, value split into two rows' => [
                ['multi' => ['x,y']],
                ['multi' => ['x', 'y']],
                [],
                ['multi' => ['old' => 'x,y', 'new' => 'x,y']],
            ],
            'multiple choice, value added' => [
                ['multi' => ['x']],
                ['multi' => ['x', 'y']],
                [],
                ['multi' => ['old' => 'x', 'new' => 'x,y']],
            ],
            'multiple choice unchanged' => [
                ['multi' => ['x', 'y']],
                ['multi' => ['x', 'y']],
                [],
                [],
            ],
            'encrypted, new ciphertext for the same secret' => [
                ['secret' => ['enc1:pw']],
                ['secret' => ['enc2:pw']],
                ['secret'],
                [],
            ],
            'encrypted secret changed, values withheld' => [
                ['secret' => ['enc1:pw']],
                ['secret' => ['enc2:other']],
                ['secret'],
                ['secret' => ['old' => null, 'new' => null]],
            ],
            'encrypted secret cleared' => [
                ['secret' => ['enc1:pw']],
                ['secret' => ['']],
                ['secret'],
                ['secret' => ['old' => null, 'new' => null]],
            ],
            'encrypted, empty both times' => [
                ['secret' => ['']],
                [],
                ['secret'],
                [],
            ],
            'encrypted, undecryptable values that differ' => [
                ['secret' => ['garbage1']],
                ['secret' => ['garbage2']],
                ['secret'],
                ['secret' => ['old' => null, 'new' => null]],
            ],
            'encrypted, undecryptable value kept as stored' => [
                ['secret' => ['garbage1']],
                ['secret' => ['garbage1']],
                ['secret'],
                [],
            ],
        ];
    }

    /**
     * A crypto stand-in: "encN:secret" decrypts to "secret", anything else fails.
     */
    private function fakeCrypto(): CryptoInterface
    {
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('decryptFromDatabase')->willReturnCallback(
            static function (?string $value): string {
                if ($value !== null && Preg::isMatchStrictGroups('/^enc\d+:(.*)$/', $value, $m)) {
                    return $m[1];
                }
                throw new CryptoGenException('Cannot decrypt');
            }
        );
        return $crypto;
    }
}
