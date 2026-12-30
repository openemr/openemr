<?php

/**
 * Test stub that extends BaseValidator for testing purposes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\BaseValidator;
use OpenEMR\Validators\ProcessingResult;

/**
 * Test stub that extends BaseValidator for testing purposes
 */
class BaseValidatorTestStub extends BaseValidator
{
    protected function getInnerValidator(): \Particle\Validator\Validator
    {
        if (empty($this->validator)) {
            $this->validator = new \OpenEMR\Validators\OpenEMRParticleValidator();
        }
        return $this->validator;
    }

    protected function configureValidator(): void
    {
        parent::configureValidator();

        // Configure some basic validation rules for testing
        $this->validator->context(
            self::DATABASE_INSERT_CONTEXT,
            function ($context): void {
                $context->required('name')->lengthBetween(1, 100);
            }
        );

        $this->validator->context(
            self::DATABASE_UPDATE_CONTEXT,
            function ($context): void {
                $context->required('name')->lengthBetween(1, 100);
            }
        );
    }

    /**
     * Make isValidContext public for testing
     */
    public function isValidContextPublic($context)
    {
        // Use reflection to access private method
        $reflection = new \ReflectionClass($this);
        $method = $reflection->getMethod('isValidContext');
        return $method->invoke($this, $context);
    }

    /**
     * Make getInnerValidator public for testing
     */
    public function getInnerValidatorPublic()
    {
        return $this->getInnerValidator();
    }

    /**
     * Make validateCode public for testing
     */
    public function validateCodePublic($code, $table, $valueset)
    {
        return $this->validateCode($code, $table, $valueset);
    }

    /**
     * Override validateId to avoid database calls
     */
    public static function validateId($field, $table, $lookupId, $isUuid = false)
    {
        // Simulate validation logic without database
        if ($isUuid) {
            // Simple UUID format check
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $lookupId)) {
                $validationResult = new ProcessingResult();
                $validationMessages = [
                    $field => ["invalid or nonexisting value" => "value " . $lookupId],
                ];
                $validationResult->setValidationMessages($validationMessages);
                return $validationResult;
            }
            return true;
        }

        // Check if it's a valid integer
        if (!is_numeric($lookupId) || intval($lookupId) != $lookupId) {
            $validationResult = new ProcessingResult();
            $validationMessages = [
                $field => ["invalid or nonexisting value" => "value " . $lookupId],
            ];
            $validationResult->setValidationMessages($validationMessages);
            return $validationResult;
        }

        // Simulate database lookup - return true for ID 123, false for others
        if (intval($lookupId) === 123) {
            return true;
        }

        $validationResult = new ProcessingResult();
        $validationMessages = [
            $field => ["invalid or nonexisting value" => "value " . $lookupId],
        ];
        $validationResult->setValidationMessages($validationMessages);
        return $validationResult;
    }

    /**
     * Override validateCode to avoid database calls
     */
    public function validateCode($code, $table, $valueset): bool
    {
        // Simulate database lookup - return true for 'valid_code', false for others
        return $code === 'valid_code';
    }
}
