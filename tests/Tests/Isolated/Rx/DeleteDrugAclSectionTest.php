<?php

/**
 * Source check that library/deletedrug.php asks for the patients/rx write permission.
 *
 * The page needs a session and a database to run, so this test reads its source.
 * It used to check the section "patient", which does not exist, so the check
 * refused every user who is not a superuser.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Rx;

use Composer\Pcre\Preg;
use PHPUnit\Framework\TestCase;

final class DeleteDrugAclSectionTest extends TestCase
{
    private const DELETE_DRUG = __DIR__ . '/../../../../library/deletedrug.php';
    private const INSTALLER = __DIR__ . '/../../../../library/classes/Installer.class.php';

    public function testDeleteDrugChecksThePatientsRxWritePermission(): void
    {
        $source = file_get_contents(self::DELETE_DRUG);
        self::assertIsString($source);
        self::assertSame(
            1,
            Preg::match(
                "/if\\s*\\(\\s*!AclMain::aclCheckCore\\('patients',\\s*'rx',\\s*'',\\s*'write'\\)\\s*\\)\\s*\\{[^}]*\\bexit\\b/s",
                $source
            ),
            'deletedrug.php must deny and exit when patients/rx write ACL fails'
        );
        self::assertStringNotContainsString("aclCheckCore('patient',", $source);
    }

    public function testTheInstallerCreatesRxUnderThePatientsSection(): void
    {
        $source = file_get_contents(self::INSTALLER);
        self::assertIsString($source);
        self::assertStringContainsString("add_object('patients', 'Prescriptions (write,addonly optional)', 'rx',", $source);
        self::assertSame(0, Preg::matchAll("/add_object_section\\([^)]*'patient',/", $source));
    }
}
