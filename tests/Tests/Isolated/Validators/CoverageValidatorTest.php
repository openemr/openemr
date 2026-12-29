<?php

/**
 * Isolated CoverageValidator Test
 *
 * Tests CoverageValidator functionality without database dependencies.
 * CoverageValidator handles insurance coverage record validation with
 * complex business logic for subscriber relationships and policy conflicts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\BaseValidator;
use OpenEMR\Validators\CoverageValidator;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;

final class CoverageValidatorTest extends TestCase
{
    private CoverageValidatorStub $validator;

    protected function setUp(): void
    {
        $this->validator = new CoverageValidatorStub();

        // Set up global variables that the validator expects
        $GLOBALS['insurance_only_one'] = false;
        $GLOBALS['state_list'] = 'state';
        $GLOBALS['country_list'] = 'country';
    }

    public function testValidatorInheritsFromBaseValidator(): void
    {
        $this->assertInstanceOf(BaseValidator::class, $this->validator);
    }

    public function testValidatorIsInstantiable(): void
    {
        $validator = new CoverageValidatorStub();
        $this->assertInstanceOf(CoverageValidator::class, $validator);
    }

    public function testValidatorSupportsAllContexts(): void
    {
        // Test that all expected contexts are supported
        $this->assertTrue($this->validator->isValidContextPublic(BaseValidator::DATABASE_INSERT_CONTEXT));
        $this->assertTrue($this->validator->isValidContextPublic(BaseValidator::DATABASE_UPDATE_CONTEXT));
        $this->assertTrue($this->validator->isValidContextPublic(CoverageValidator::DATABASE_SWAP_CONTEXT));
    }

    public function testValidatorConstants(): void
    {
        $this->assertEquals('database-swap', CoverageValidator::DATABASE_SWAP_CONTEXT);
    }

    public function testGetInnerValidatorReturnsOpenEMRParticleValidator(): void
    {
        $innerValidator = $this->validator->getInnerValidatorPublic();
        $this->assertInstanceOf(\OpenEMR\Validators\OpenEMRParticleValidator::class, $innerValidator);
    }

    public function testInsertValidationWithValidData(): void
    {
        $validData = [
            'pid' => 123,
            'type' => 'primary',
            'provider' => 456,
            'policy_number' => 'POL123456',
            'subscriber_lname' => 'Doe',
            'subscriber_fname' => 'John',
            'subscriber_relationship' => 'self',
            'subscriber_DOB' => '1980-01-01',
            'subscriber_street' => '123 Main St',
            'subscriber_postal_code' => '12345',
            'subscriber_city' => 'Anytown',
            'subscriber_state' => 'CA',
            'subscriber_sex' => 'Male',
            'accept_assignment' => 'TRUE',
            'date' => '2024-01-01',
            'subscriber_ss' => '123-45-6789'
        ];

        $result = $this->validator->validate($validData, BaseValidator::DATABASE_INSERT_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);

        // Basic validation should pass for our stub
        if (!$result->isValid()) {
            $errors = $result->getValidationMessages();
            $this->fail('Validation failed with errors: ' . print_r($errors, true));
        }
        $this->assertTrue($result->isValid());
    }

    public function testInsertValidationWithMissingRequiredFields(): void
    {
        $invalidData = [
            'pid' => 123,
            // Missing required fields like 'type', 'provider', etc.
        ];

        $result = $this->validator->validate($invalidData, BaseValidator::DATABASE_INSERT_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getValidationMessages());
    }

    public function testInsertValidationWithInvalidType(): void
    {
        $invalidData = [
            'pid' => 123,
            'type' => 'invalid_type', // Should be primary, secondary, or tertiary
            'provider' => 456,
            'policy_number' => 'POL123456',
            'subscriber_lname' => 'Doe',
            'subscriber_fname' => 'John',
            'subscriber_relationship' => 'self',
            'subscriber_DOB' => '1980-01-01',
            'subscriber_street' => '123 Main St',
            'subscriber_postal_code' => '12345',
            'subscriber_city' => 'Anytown',
            'subscriber_state' => 'CA',
            'subscriber_sex' => 'Male',
            'accept_assignment' => 'TRUE',
            'date' => '2024-01-01'
        ];

        $result = $this->validator->validate($invalidData, BaseValidator::DATABASE_INSERT_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertFalse($result->isValid());
    }

    public function testInsertValidationWithSecondaryTypeWhenOnlyPrimaryAllowed(): void
    {
        // Set global to only allow primary insurance
        $GLOBALS['insurance_only_one'] = true;

        $invalidData = [
            'pid' => 123,
            'type' => 'secondary', // Should fail when insurance_only_one is true
            'provider' => 456,
            'policy_number' => 'POL123456',
            'subscriber_lname' => 'Doe',
            'subscriber_fname' => 'John',
            'subscriber_relationship' => 'self',
            'subscriber_DOB' => '1980-01-01',
            'subscriber_street' => '123 Main St',
            'subscriber_postal_code' => '12345',
            'subscriber_city' => 'Anytown',
            'subscriber_state' => 'CA',
            'subscriber_sex' => 'Male',
            'accept_assignment' => 'TRUE',
            'date' => '2024-01-01'
        ];

        $result = $this->validator->validate($invalidData, BaseValidator::DATABASE_INSERT_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertFalse($result->isValid());

        // Reset global
        $GLOBALS['insurance_only_one'] = false;
    }

    public function testUpdateValidationWithValidUuid(): void
    {
        $validData = [
            'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'type' => 'primary',
            'policy_number' => 'POL123456'
        ];

        $result = $this->validator->validate($validData, BaseValidator::DATABASE_UPDATE_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);

        // Should pass with valid UUID
        if (!$result->isValid()) {
            $errors = $result->getValidationMessages();
            $this->fail('Update validation failed with errors: ' . print_r($errors, true));
        }
        $this->assertTrue($result->isValid());
    }

    public function testUpdateValidationWithInvalidUuid(): void
    {
        $invalidData = [
            'uuid' => 'invalid-uuid-format',
            'type' => 'primary'
        ];

        $result = $this->validator->validate($invalidData, BaseValidator::DATABASE_UPDATE_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertFalse($result->isValid());
    }

    public function testSwapValidationWithValidData(): void
    {
        $validData = [
            'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'pid' => 123,
            'type' => 'primary'
        ];

        $result = $this->validator->validate($validData, CoverageValidator::DATABASE_SWAP_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);

        // Should pass with valid data
        if (!$result->isValid()) {
            $errors = $result->getValidationMessages();
            $this->fail('Swap validation failed with errors: ' . print_r($errors, true));
        }
        $this->assertTrue($result->isValid());
    }

    public function testSwapValidationWithMissingRequiredFields(): void
    {
        $invalidData = [
            'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            // Missing 'pid' and 'type'
        ];

        $result = $this->validator->validate($invalidData, CoverageValidator::DATABASE_SWAP_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertFalse($result->isValid());
    }

    public function testValidationWithOptionalFields(): void
    {
        $dataWithOptionals = [
            'pid' => 123,
            'type' => 'primary',
            'provider' => 456,
            'policy_number' => 'POL123456',
            'subscriber_lname' => 'Doe',
            'subscriber_fname' => 'John',
            'subscriber_relationship' => 'self',
            'subscriber_DOB' => '1980-01-01',
            'subscriber_street' => '123 Main St',
            'subscriber_postal_code' => '12345',
            'subscriber_city' => 'Anytown',
            'subscriber_state' => 'CA',
            'subscriber_sex' => 'Male',
            'accept_assignment' => 'TRUE',
            'date' => '2024-01-01',
            // Optional fields
            'plan_name' => 'Test Plan',
            'group_number' => 'GRP123',
            'subscriber_mname' => 'Middle',
            'subscriber_country' => 'US',
            'subscriber_phone' => '555-1234',
            'policy_type' => 'HMO',
            'subscriber_employer' => 'Test Corp',
            'copay' => '20.00',
            'date_end' => '2024-12-31'
        ];

        $result = $this->validator->validate($dataWithOptionals, BaseValidator::DATABASE_INSERT_CONTEXT);
        $this->assertInstanceOf(ProcessingResult::class, $result);

        if (!$result->isValid()) {
            $errors = $result->getValidationMessages();
            $this->fail('Validation with optionals failed: ' . print_r($errors, true));
        }
        $this->assertTrue($result->isValid());
    }

    public function testClassExists(): void
    {
        $this->assertTrue(class_exists(CoverageValidator::class));
    }

    public function testValidatorRejectsUnsupportedContexts(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unsupported context: invalid-context');

        $this->validator->validate(['test' => 'data'], 'invalid-context');
    }
}
