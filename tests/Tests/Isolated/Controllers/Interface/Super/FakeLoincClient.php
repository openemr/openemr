<?php

/**
 * LOINC form client stand-in for the import controller tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Super;

use OpenEMR\Services\Questionnaire\Import\LoincFormClient;
use OpenEMR\Services\Questionnaire\Import\LoincFormUnavailable;

final class FakeLoincClient extends LoincFormClient
{
    public string $searched = '';
    public ?LoincFormUnavailable $failure = null;

    public function __construct()
    {
    }

    /**
     * One canned result, or the failure a test set.
     *
     * @return list<array{code: string, name: string}>
     */
    public function search(string $terms): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->searched = $terms;

        return [['code' => '44249-1', 'name' => 'PHQ-9']];
    }

    public function fetch(string $loincNumber): array
    {
        return [
            'name' => 'Form',
            'code' => $loincNumber,
            'items' => [['questionCode' => '1-1', 'question' => 'Odd', 'dataType' => 'WHAT']],
        ];
    }
}
