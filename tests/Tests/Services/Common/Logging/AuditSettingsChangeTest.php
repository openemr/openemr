<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Logging;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\AuditSettingsChange;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class AuditSettingsChangeTest extends TestCase
{
    private const SETTINGS = ['enable_auditlog', 'gbl_force_log_breakglass'];

    /** @var array<string, ?string> */
    private array $savedSettings = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->savedSettings[$name] = $this->setting($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSettings as $name => $value) {
            $this->setSetting($name, $value);
        }
    }

    public function testAuditsEachSettingTheSaveChanged(): void
    {
        $before = AuditSettingsChange::before(new OEGlobalsBag(['enable_auditlog' => '1', 'gbl_force_log_breakglass' => '0']));
        $this->setSetting('enable_auditlog', '0');
        $this->setSetting('gbl_force_log_breakglass', '1');
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $calls = [];
        $auditLogger->expects(self::exactly(2))->method('auditSQLAuditTamper')
            ->willReturnCallback(static function (string $name, ?string $value) use (&$calls): void {
                $calls[] = [$name, $value];
            });

        $before->auditSaved($auditLogger);

        self::assertSame([['enable_auditlog', '0'], ['gbl_force_log_breakglass', '1']], $calls);
    }

    public function testAuditsNothingWhenTheSaveLeftThemAlone(): void
    {
        $before = AuditSettingsChange::before(new OEGlobalsBag(['enable_auditlog' => '1', 'gbl_force_log_breakglass' => '0']));
        $this->setSetting('enable_auditlog', '1');
        $this->setSetting('gbl_force_log_breakglass', null);
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects(self::never())->method('auditSQLAuditTamper');

        $before->auditSaved($auditLogger);
    }

    private function setting(string $name): ?string
    {
        $value = QueryUtils::fetchSingleValue('SELECT `gl_value` FROM `globals` WHERE `gl_name` = ? AND `gl_index` = 0', 'gl_value', [$name]);
        return is_string($value) ? $value : null;
    }

    private function setSetting(string $name, ?string $value): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `globals` WHERE `gl_name` = ?', [$name]);
        if ($value !== null) {
            QueryUtils::sqlStatementThrowException('INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`) VALUES (?, 0, ?)', [$name, $value]);
        }
    }
}
