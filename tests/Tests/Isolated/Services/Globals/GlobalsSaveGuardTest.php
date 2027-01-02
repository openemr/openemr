<?php

/**
 * Isolated unit tests for GlobalsSaveGuard.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Globals;

use OpenEMR\Services\Globals\GlobalsSaveGuard;
use PHPUnit\Framework\TestCase;

final class GlobalsSaveGuardTest extends TestCase
{
    public function testDecodeGlobalIdMapParsesValidManifestAndRejectsInvalid(): void
    {
        $this->assertSame(
            [0 => 'language_default', 1 => 'translate_layout'],
            GlobalsSaveGuard::decodeGlobalIdMap('["language_default","translate_layout"]'),
        );
        $this->assertSame(
            [0 => 'language_default', 1 => 'translate_layout'],
            GlobalsSaveGuard::decodeGlobalIdMap('{"0":"language_default","1":"translate_layout"}'),
        );
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap(null));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap(''));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('{broken'));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('{"a":"foo"}'));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('{"-1":"foo"}'));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('{"0":""}'));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('{"0":123}'));
        $this->assertNull(GlobalsSaveGuard::decodeGlobalIdMap('"scalar"'));
    }

    public function testIsTruncatedGlobalPostDetectsMissingOrMalformedTrailingMap(): void
    {
        $this->assertFalse(GlobalsSaveGuard::isTruncatedGlobalPost(true, '["language_default"]'));
        $this->assertFalse(GlobalsSaveGuard::isTruncatedGlobalPost(true, '{"0":"language_default"}'));
        $this->assertTrue(GlobalsSaveGuard::isTruncatedGlobalPost(true, null));
        $this->assertTrue(GlobalsSaveGuard::isTruncatedGlobalPost(true, ''));
        $this->assertTrue(GlobalsSaveGuard::isTruncatedGlobalPost(true, '{broken'));
        $this->assertFalse(GlobalsSaveGuard::isTruncatedGlobalPost(false, null));
        $this->assertFalse(GlobalsSaveGuard::isTruncatedGlobalPost(false, '{broken'));
    }

    public function testPostedGlobalIdMatchesRejectsMissingIdWhenRequired(): void
    {
        $this->assertTrue(GlobalsSaveGuard::postedGlobalIdMatches('foo', null, false));
        $this->assertFalse(GlobalsSaveGuard::postedGlobalIdMatches('foo', null, true));
        $this->assertFalse(GlobalsSaveGuard::postedGlobalIdMatches('foo', '', true));
        $this->assertTrue(GlobalsSaveGuard::postedGlobalIdMatches('foo', 'foo', true));
        $this->assertFalse(GlobalsSaveGuard::postedGlobalIdMatches('foo', 'bar', true));
    }

    public function testHasPostedGlobalIdsIgnoresManifestAndNumericKeys(): void
    {
        $this->assertTrue(GlobalsSaveGuard::hasPostedGlobalIds(['form_save', 'global_id_0']));
        $this->assertFalse(GlobalsSaveGuard::hasPostedGlobalIds([0, 'form_save', 'form_0']));
        $this->assertFalse(GlobalsSaveGuard::hasPostedGlobalIds(['form_save', 'global_id_map', 'global_id_map_expected']));
    }
}
