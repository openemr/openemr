<?php

/**
 * Isolated tests for PatientSelectInput
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\PatientSelect;

use OpenEMR\Services\PatientSelect\PatientSelectInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class PatientSelectInputTest extends TestCase
{
    private const CRITERIA = [
        'popup' => '1',
        'fstart' => '100',
        'lname' => '  Smith  ',
        'from_page' => 'cdr_report',
        'report_id' => '7',
        'itemized_test_id' => '3',
        'numerator_label' => 'Numerator 2',
        'pass_id' => 'fail',
        'print_patients' => '1',
        'patient' => 'smi',
        'findBy' => 'Last',
        'searchFields' => 'lname~fname',
    ];

    // Regression for #16516: PHP without a php.ini puts cookies in $_REQUEST.
    public function testCookiesNeverSupplyCriteria(): void
    {
        $input = PatientSelectInput::fromRequest(new Request(cookies: self::CRITERIA + ['message' => 'hi']));

        $this->assertSame(0, $input->fstart);
        $this->assertFalse($input->popup);
        $this->assertSame('', $input->message);
        $this->assertSame('', $input->fromPage);
        $this->assertSame(0, $input->reportId);
        $this->assertSame('all', $input->passId);
        $this->assertSame('', $input->patient);
        $this->assertSame('', $input->field('lname'));
        $this->assertSame([], $input->paginationParams());
    }

    public function testGetReadsTheQueryString(): void
    {
        $request = new Request(query: self::CRITERIA + ['message' => 'Saved'], request: ['patient' => 'body']);
        $input = PatientSelectInput::fromRequest($request);

        $this->assertSame(100, $input->fstart);
        $this->assertTrue($input->popup);
        $this->assertSame('Saved', $input->message);
        $this->assertSame('cdr_report', $input->fromPage);
        $this->assertSame(7, $input->reportId);
        $this->assertSame(3, $input->itemizedTestId);
        $this->assertSame('Numerator 2', $input->numeratorLabel);
        $this->assertSame('fail', $input->passId);
        $this->assertSame(1, $input->printPatients);
        $this->assertSame('smi', $input->patient);
        $this->assertSame('Last', $input->findBy);
        $this->assertSame('lname~fname', $input->searchFields);
        $this->assertSame('Smith', $input->field('lname'));
        $this->assertSame(self::CRITERIA + ['message' => 'Saved'], $input->paginationParams());
    }

    public function testPostReadsTheBody(): void
    {
        $request = Request::create('/patient_select.php', 'POST', self::CRITERIA);
        $request->query->set('patient', 'query');
        $input = PatientSelectInput::fromRequest($request);

        $this->assertSame('smi', $input->patient);
        $this->assertSame(100, $input->fstart);
        $this->assertSame(self::CRITERIA, $input->paginationParams());
    }

    public function testServiceCodeFollowsTheRequestMethod(): void
    {
        // Pagination links carry the code from a posted search in the query string.
        $get = PatientSelectInput::fromRequest(new Request(query: ['search_service_code' => '99213']));
        $this->assertSame('99213', $get->searchServiceCode);

        $post = PatientSelectInput::fromRequest(
            Request::create('/patient_select.php', 'POST', ['search_service_code' => ' 99213 '])
        );
        $this->assertSame('99213', $post->searchServiceCode);
    }

    public function testMessageComesOnlyFromTheQueryString(): void
    {
        $request = Request::create('/patient_select.php?message=Saved', 'POST', ['message' => 'body']);
        $this->assertSame('Saved', PatientSelectInput::fromRequest($request)->message);
    }

    public function testMethodOverrideDoesNotSwitchTheBag(): void
    {
        $request = Request::create('/patient_select.php', 'POST', ['patient' => 'smi']);
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'GET');
        $request->query->set('patient', 'query');

        $this->assertSame('smi', PatientSelectInput::fromRequest($request)->patient);
    }

    public function testNonIntegerOffsetIsABadRequest(): void
    {
        $this->expectException(BadRequestHttpException::class);
        PatientSelectInput::fromRequest(new Request(query: ['fstart' => 'abc']));
    }

    public function testArrayPopupFieldIsABadRequest(): void
    {
        // fromRequest runs before the page writes output, so it must reject the list itself.
        $this->expectException(BadRequestHttpException::class);
        PatientSelectInput::fromRequest(new Request(query: ['popup' => '1', 'fname' => ['x']]));
    }
}
