<?php

/**
 * An e-sign controller that records which of its methods ran.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ESign;

use ESign\Abstract_Controller;
use ESign\Request;

final class RecordingController extends Abstract_Controller
{
    /** @var list<string> */
    public array $calls = [];

    /** @param string|list<string> $method */
    public static function forMethod(string|array $method): self
    {
        return new self(new class ($method) extends Request {
            /** @param string|list<string> $method */
            public function __construct(string|array $method)
            {
                $this->_params = ['method' => $method];
            }
        });
    }

    public function esign_form_view(): void
    {
        $this->calls[] = __FUNCTION__;
    }

    public function esign_log_view(): void
    {
        $this->calls[] = __FUNCTION__;
    }

    public function esign_form_submit(): void
    {
        $this->calls[] = __FUNCTION__;
    }

    /** @codeCoverageIgnore Runs only if the endpoint fails to refuse it. */
    public function publicHelper(): void
    {
        $this->calls[] = __FUNCTION__;
    }

    /** @codeCoverageIgnore Runs only if the endpoint fails to refuse it. */
    protected function protectedHelper(): void
    {
        $this->calls[] = __FUNCTION__;
    }
}
