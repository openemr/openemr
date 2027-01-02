<?php

/**
 * Patient payment allocator tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\PaymentProcessing;

use OpenEMR\PaymentProcessing\PatientPaymentAllocator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PatientPaymentAllocatorTest extends TestCase
{
    #[Test]
    public function testCopayCarriesAcrossLineItemsWithoutCreatingNegativeAllocations(): void
    {
        $firstLine = PatientPaymentAllocator::allocateLine(10, 25, 0, 0, 135);
        $secondLine = PatientPaymentAllocator::allocateLine(
            100,
            $firstLine['remainingCopay'],
            0,
            0,
            $firstLine['remainingAmount'],
        );
        $thirdLine = PatientPaymentAllocator::allocateLine(
            50,
            $secondLine['remainingCopay'],
            0,
            0,
            $secondLine['remainingAmount'],
        );

        $this->assertSame(0.0, $firstLine['allocatedAmount']);
        $this->assertSame(15.0, $firstLine['remainingCopay']);
        $this->assertSame(85.0, $secondLine['allocatedAmount']);
        $this->assertSame(0.0, $secondLine['remainingCopay']);
        $this->assertSame(50.0, $thirdLine['allocatedAmount']);
        $this->assertSame(0.0, $thirdLine['remainingAmount']);
    }

    #[Test]
    public function testOverpaidLineDoesNotCreateNegativePatientPayment(): void
    {
        $allocation = PatientPaymentAllocator::allocateLine(10, 25, 20, 0, 135);

        $this->assertSame(0.0, $allocation['allocatedAmount']);
        $this->assertSame(135.0, $allocation['remainingAmount']);
        $this->assertSame(25.0, $allocation['remainingCopay']);
    }

    #[Test]
    public function testNegativeCopayPreservesMasterAllocationOnFirstLine(): void
    {
        $allocation = PatientPaymentAllocator::allocateLine(100, -20, 0, 0, 200);

        $this->assertSame(120.0, $allocation['allocatedAmount']);
        $this->assertSame(80.0, $allocation['remainingAmount']);
        $this->assertSame(0.0, $allocation['remainingCopay']);
    }

    #[Test]
    public function testNegativePaymentIsAllocatedToFirstLineWithRemainingBalance(): void
    {
        $allocation = PatientPaymentAllocator::allocateLine(100, 0, 0, 0, -30);

        $this->assertSame(-30.0, $allocation['allocatedAmount']);
        $this->assertSame(0.0, $allocation['remainingAmount']);
    }

    #[Test]
    public function testNegativePaymentSkipsPaidLinesUntilOneHasARemainingBalance(): void
    {
        $firstLine = PatientPaymentAllocator::allocateLine(100, 0, 100, 0, -20);
        $secondLine = PatientPaymentAllocator::allocateLine(
            50,
            0,
            0,
            0,
            $firstLine['remainingAmount'],
        );

        $this->assertSame(0.0, $firstLine['allocatedAmount']);
        $this->assertSame(-20.0, $firstLine['remainingAmount']);
        $this->assertSame(-20.0, $secondLine['allocatedAmount']);
        $this->assertSame(0.0, $secondLine['remainingAmount']);
    }

    #[Test]
    public function testNegativePaymentIsAllocatedToAnOverpaidLine(): void
    {
        $allocation = PatientPaymentAllocator::allocateLine(100, 0, 120, 0, -20);

        $this->assertSame(-20.0, $allocation['allocatedAmount']);
        $this->assertSame(0.0, $allocation['remainingAmount']);
    }

    #[Test]
    public function testSubCentFloatingPointRemainderIsNotAllocated(): void
    {
        $allocation = PatientPaymentAllocator::allocateLine(100, 0, 0, 0, 1.4E-14);

        $this->assertSame(0.0, $allocation['allocatedAmount']);
        $this->assertSame(1.4E-14, $allocation['remainingAmount']);
    }
}
