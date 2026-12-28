<?php

/**
 * A reserved layout column stays reserved when the posted id differs only by case.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\LayoutReservedColumn;
use PHPUnit\Framework\TestCase;

final class LayoutReservedColumnTest extends TestCase
{
    public function testThePostedCaseStillNamesTheColumn(): void
    {
        $names = ['fname', 'DOB', 'providerID'];
        $this->assertTrue(LayoutReservedColumn::listed('FNAME', $names));
        $this->assertTrue(LayoutReservedColumn::listed('dob', $names));
        $this->assertTrue(LayoutReservedColumn::listed('providerid', $names));
        $this->assertFalse(LayoutReservedColumn::listed('fname_new', $names));
        $this->assertSame('fname', LayoutReservedColumn::canonical('FNAME', LayoutReservedColumn::forTable('patient_data')));
        $this->assertSame('DOB', LayoutReservedColumn::canonical('dob', LayoutReservedColumn::forTable('patient_data')));
        $this->assertNull(LayoutReservedColumn::canonical('fname_new', LayoutReservedColumn::forTable('patient_data')));
    }

    public function testResolveSubmittedFieldIdKeepsTheStoredReservedSpelling(): void
    {
        $names = LayoutReservedColumn::forTable('patient_data');
        $resolved = LayoutReservedColumn::resolveSubmittedFieldId('FNAME', 'FNAME', $names);

        $this->assertSame('FNAME', $resolved['field_id']);
        $this->assertSame('FNAME', $resolved['original_id']);
        $this->assertFalse($resolved['blocked']);

        $resolvedCanonical = LayoutReservedColumn::resolveSubmittedFieldId('FNAME', 'fname', $names);
        $this->assertSame('fname', $resolvedCanonical['field_id']);
        $this->assertSame('fname', $resolvedCanonical['original_id']);
        $this->assertFalse($resolvedCanonical['blocked']);

        $resolvedPid = LayoutReservedColumn::resolveSubmittedFieldId('PID', 'PID', $names);
        $this->assertSame('PID', $resolvedPid['field_id']);
        $this->assertSame('PID', $resolvedPid['original_id']);
        $this->assertFalse($resolvedPid['blocked']);
    }

    public function testResolveSubmittedFieldIdBlocksRenameAndKeepsTheStoredSpelling(): void
    {
        $names = LayoutReservedColumn::forTable('patient_data');
        $resolved = LayoutReservedColumn::resolveSubmittedFieldId('fname_new', 'FNAME', $names);

        $this->assertSame('FNAME', $resolved['field_id']);
        $this->assertSame('FNAME', $resolved['original_id']);
        $this->assertTrue($resolved['blocked']);
    }

    public function testResolveSubmittedFieldIdIgnoresCaseOnlyChangeWithoutBlocking(): void
    {
        $names = LayoutReservedColumn::forTable('patient_data');
        $resolved = LayoutReservedColumn::resolveSubmittedFieldId('dob', 'DOB', $names);

        $this->assertSame('DOB', $resolved['field_id']);
        $this->assertSame('DOB', $resolved['original_id']);
        $this->assertFalse($resolved['blocked']);
    }

    public function testResolveSubmittedFieldIdAllowsNonReservedRename(): void
    {
        $names = LayoutReservedColumn::forTable('patient_data');
        $resolved = LayoutReservedColumn::resolveSubmittedFieldId('custom_new', 'custom_old', $names);

        $this->assertSame('custom_new', $resolved['field_id']);
        $this->assertSame('custom_old', $resolved['original_id']);
        $this->assertFalse($resolved['blocked']);
    }

    public function testHistoryDataReservedColumnsAndUnknownTable(): void
    {
        $history = LayoutReservedColumn::forTable('history_data');
        $this->assertSame(['id', 'date', 'pid'], $history);
        $this->assertTrue(LayoutReservedColumn::listed('PID', $history));
        $this->assertFalse(LayoutReservedColumn::listed('fname', $history));
        $this->assertSame([], LayoutReservedColumn::forTable('unknown_table'));
    }

    public function testCustomFieldCannotBeRenamedOntoReservedOrVirtualColumn(): void
    {
        $names = LayoutReservedColumn::forTable('patient_data');
        $resolved = LayoutReservedColumn::resolveSubmittedFieldId('patient_groups', 'my_custom_col', $names);
        $this->assertSame('my_custom_col', $resolved['field_id']);
        $this->assertSame('my_custom_col', $resolved['original_id']);
        $this->assertTrue($resolved['blocked']);

        $resolvedCase = LayoutReservedColumn::resolveSubmittedFieldId('PATIENT_GROUPS', 'my_custom_col', $names);
        $this->assertSame('my_custom_col', $resolvedCase['field_id']);
        $this->assertTrue($resolvedCase['blocked']);
    }
}
