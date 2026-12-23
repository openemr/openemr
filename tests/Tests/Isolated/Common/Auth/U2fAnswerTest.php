<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\U2fAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class U2fAnswerTest extends TestCase
{
    public function testASignedAnswer(): void
    {
        $answer = U2fAnswer::decode('{"clientData":"cd","keyHandle":"kh","signatureData":"sd","extra":[1]}');

        $this->assertInstanceOf(\stdClass::class, $answer);
        $this->assertSame(['clientData' => 'cd', 'keyHandle' => 'kh', 'signatureData' => 'sd'], get_object_vars($answer));
    }

    public function testASignedAnswerWithAZeroErrorCode(): void
    {
        $answer = U2fAnswer::decode('{"errorCode":0,"clientData":"cd","keyHandle":"kh","signatureData":"sd"}');

        $this->assertInstanceOf(\stdClass::class, $answer);
        $this->assertSame(['clientData' => 'cd', 'keyHandle' => 'kh', 'signatureData' => 'sd'], get_object_vars($answer));
    }

    public function testAnErrorAnswerKeepsOnlyTheCode(): void
    {
        $answer = U2fAnswer::decode('{"errorCode":4}');

        $this->assertInstanceOf(\stdClass::class, $answer);
        $this->assertSame(['errorCode' => 4], get_object_vars($answer));
    }

    #[DataProvider('notAnAnswerProvider')]
    public function testNotAnAnswer(string $json): void
    {
        $this->assertNull(U2fAnswer::decode($json));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notAnAnswerProvider(): array
    {
        return [
            'not JSON' => ['true}'],
            'a TOTP code' => ['123456'],
            'a JSON string' => ['"answer"'],
            'error code not an int' => ['{"errorCode":"4"}'],
            'client data an array' => ['{"clientData":[],"keyHandle":"kh","signatureData":"sd"}'],
            'no key handle' => ['{"clientData":"cd","signatureData":"sd"}'],
            'signature not a string' => ['{"clientData":"cd","keyHandle":"kh","signatureData":1}'],
        ];
    }
}
