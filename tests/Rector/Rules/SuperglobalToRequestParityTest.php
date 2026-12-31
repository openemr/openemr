<?php

/**
 * Pins that each read SuperglobalToRequestRector writes gives the value the
 * superglobal read gave
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use OpenEMR\Common\Http\InputString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class SuperglobalToRequestParityTest extends TestCase
{
    /**
     * @param array<string, string> $post
     */
    #[DataProvider('scalarInputs')]
    public function testStringReadsAgree(array $post): void
    {
        $bag = new InputBag($post);

        self::assertSame($post['k'] ?? null, InputString::of($bag, 'k'));
        self::assertSame($post['k'] ?? 'default', InputString::of($bag, 'k') ?? 'default');
        self::assertSame((string) ($post['k'] ?? null), (string) InputString::of($bag, 'k'));
        self::assertSame((int) ($post['k'] ?? null), (int) InputString::of($bag, 'k'));
        self::assertSame(isset($post['k']) ? trim($post['k']) : '', trim(InputString::of($bag, 'k') ?? ''));
    }

    /**
     * @param array<string, string|list<string>> $post
     */
    #[DataProvider('scalarInputs')]
    #[DataProvider('arrayInputs')]
    public function testPresenceChecksAgree(array $post): void
    {
        $bag = new InputBag($post);

        self::assertSame(isset($post['k']), $bag->has('k'));
        self::assertSame(empty($post['k']), InputString::isBlank($bag, 'k'));
    }

    /**
     * The one difference: a string read of a field sent as an array.
     *
     * @param array<string, list<string>> $post
     */
    #[DataProvider('arrayInputs')]
    public function testAStringReadOfAnArrayIsNull(array $post): void
    {
        self::assertNull(InputString::of(new InputBag($post), 'k'));
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scalarInputs(): array
    {
        return [
            'absent' => [[]],
            'empty string' => [['k' => '']],
            'zero' => [['k' => '0']],
            'zero with a decimal' => [['k' => '0.0']],
            'space' => [['k' => ' ']],
            'number' => [['k' => '42']],
            'padded text' => [['k' => ' text ']],
        ];
    }

    /**
     * @return array<string, array{array<string, list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function arrayInputs(): array
    {
        return [
            'empty array' => [['k' => []]],
            'array of an empty string' => [['k' => ['']]],
            'array of text' => [['k' => ['a', 'b']]],
        ];
    }
}
