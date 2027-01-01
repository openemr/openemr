<?php

/**
 * Isolated tests for ProcedureStatsDemographicsFilter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Altispeed Technologies <https://www.altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use OpenEMR\Services\Procedure\ProcedureStatsDemographicsFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProcedureStatsDemographicsFilterTest extends TestCase
{
    /** @var list<string> */
    private const SAMPLE_COLUMNS = [
        'pid',
        'fname',
        'mname',
        'lname',
        'sex',
        'city',
        'state',
        'occupation',
        'referral_source',
    ];

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function fieldProvider(): iterable
    {
        yield 'real patient_data column city' => ['city', true];
        yield 'real patient_data column occupation' => ['occupation', true];
        yield 'virtual related_persons layout field' => ['related_persons', false];
        yield 'virtual additional_addresses layout field' => ['additional_addresses', false];
        yield 'virtual telecoms layout field' => ['telecoms', false];
        yield 'virtual patient_groups layout field' => ['patient_groups', false];
        yield 'excluded fname column' => ['fname', false];
        yield 'excluded mname column' => ['mname', false];
        yield 'excluded lname column' => ['lname', false];
        yield 'empty field id' => ['', false];
        yield 'case mismatch' => ['City', false];
    }

    #[DataProvider('fieldProvider')]
    public function testIsSelectablePatientColumn(string $fieldId, bool $expected): void
    {
        $this->assertSame(
            $expected,
            ProcedureStatsDemographicsFilter::isSelectablePatientColumn($fieldId, self::SAMPLE_COLUMNS)
        );
    }
}
