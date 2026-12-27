<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Plugin;

use OpenEMR\Plugin\EnabledPluginsFile;
use PHPUnit\Framework\TestCase;

final class EnabledPluginsFileTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/oe-plugins-enabled-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $file = $this->tempDir . '/' . EnabledPluginsFile::FILENAME;
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testReadMissingFileReturnsEmptyList(): void
    {
        $store = new EnabledPluginsFile($this->tempDir);
        $this->assertSame([], $store->read());
    }

    public function testEnableDisableRoundTrip(): void
    {
        $store = new EnabledPluginsFile($this->tempDir);
        $store->enable('derm-ai', 'OpenEMR\\Modules\\DermAi\\DermAiPlugin', '/tmp/plugin');

        $rows = $store->read();
        $this->assertCount(1, $rows);
        $this->assertSame('derm-ai', $rows[0]['id']);
        $this->assertSame('OpenEMR\\Modules\\DermAi\\DermAiPlugin', $rows[0]['class']);
        $this->assertSame('/tmp/plugin', $rows[0]['path']);

        $store->enable('derm-ai', 'OpenEMR\\Modules\\DermAi\\DermAiPlugin', '/tmp/plugin-v2');
        $rows = $store->read();
        $this->assertCount(1, $rows);
        $this->assertSame('/tmp/plugin-v2', $rows[0]['path']);

        $store->disable('derm-ai');
        $this->assertSame([], $store->read());
    }
}
