<?php

/**
 * Who may open a layout instance from the statements screen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF {
    use OpenEMR\Services\LBF\OpenForm;
    use PHPUnit\Framework\TestCase;

    final class OpenFormTest extends TestCase
    {
        /**
         * Own-encounter notes do not open another clinician's encounter.
         */
        public function testMayOpenRefusesAnotherUsersEncounter(): void
        {
            $this->assertFalse(OpenForm::mayOpen(false, true, 'other', 'me', true, '', false));
            $this->assertTrue(OpenForm::mayOpen(false, true, 'me', 'me', true, '', false));
            $this->assertTrue(OpenForm::mayOpen(true, false, 'other', 'me', true, '', false));
        }

        /**
         * A category rule still applies after the encounter is visible.
         */
        public function testMayOpenRefusesADeniedCategory(): void
        {
            $this->assertFalse(OpenForm::mayOpen(true, true, 'me', 'me', true, 'patients|demo', false));
            $this->assertTrue(OpenForm::mayOpen(true, true, 'me', 'me', true, 'patients|demo', true));
        }

        /**
         * A sensitivity the user cannot see stays closed.
         */
        public function testMayOpenRefusesAHiddenSensitivity(): void
        {
            $this->assertFalse(OpenForm::mayOpen(true, true, 'me', 'me', false, '', false));
        }
    }
}
