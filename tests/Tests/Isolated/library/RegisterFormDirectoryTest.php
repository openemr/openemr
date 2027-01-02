<?php

/**
 * registerForm() accepts only an existing form directory under interface/forms.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegisterFormDirectoryTest extends TestCase
{
    private const FORMS_ROOT = __DIR__ . '/../../../../interface/forms';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../library/registry.inc.php';
    }

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     * @return array<string, array{mixed}>
     */
    public static function refusedDirectories(): array
    {
        return [
            'parent directory' => ['..'],
            'relative path out of forms' => ['../../sites/default'],
            'nested path' => ['vitals/../../sites'],
            'absolute path' => ['/etc'],
            'backslash path' => ['..\\sites'],
            'empty' => [''],
            'space' => ['my form'],
            'null byte' => ["vitals\0"],
            'trailing newline' => ["vitals\n"],
            'not a string' => [['vitals']],
            'nonexistent folder' => ['does_not_exist_form_dir'],
            'excluded LBF folder' => ['LBF'],
            'excluded CVS folder' => ['CVS'],
        ];
    }

    #[DataProvider('refusedDirectories')]
    public function testInvalidOrTraversalDirectoryIsRefused(mixed $directory): void
    {
        self::assertFalse(isValidFormDirectory($directory, self::FORMS_ROOT));
        self::assertFalse(registerForm($directory));
    }

    public function testExistingFormDirectoryIsAccepted(): void
    {
        self::assertTrue(isValidFormDirectory('vitals', self::FORMS_ROOT));
    }

    public function testSymlinkEscapingFormsRootIsRefused(): void
    {
        $tmpRoot = sys_get_temp_dir() . '/oe-forms-root-' . bin2hex(random_bytes(6));
        $outside = sys_get_temp_dir() . '/oe-outside-' . bin2hex(random_bytes(6));
        mkdir($tmpRoot, 0700, true);
        mkdir($outside, 0700, true);
        symlink($outside, $tmpRoot . '/escaped_form');
        try {
            self::assertFalse(isValidFormDirectory('escaped_form', $tmpRoot));
        } finally {
            @unlink($tmpRoot . '/escaped_form');
            @rmdir($tmpRoot);
            @rmdir($outside);
        }
    }
}
