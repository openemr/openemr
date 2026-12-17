<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\InputString;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class InputStringTest extends TestCase
{
    public function testAStringField(): void
    {
        $this->assertSame('value', InputString::of(Request::create('/', 'POST', ['field' => 'value'])->request, 'field'));
    }

    public function testAnEmptyStringField(): void
    {
        $this->assertSame('', InputString::of(Request::create('/', 'POST', ['field' => ''])->request, 'field'));
    }

    public function testAnAbsentField(): void
    {
        $this->assertNull(InputString::of(Request::create('/', 'POST', [])->request, 'field'));
    }

    public function testAnArrayFieldDoesNotThrow(): void
    {
        $this->assertNull(InputString::of(Request::create('/', 'POST', ['field' => ['value']])->request, 'field'));
    }
}
