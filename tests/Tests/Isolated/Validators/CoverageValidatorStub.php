<?php

/**
 * Test stub that overrides database-dependent methods
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\CoverageValidator;
use OpenEMR\Validators\ProcessingResult;

/**
 * Test stub that overrides database-dependent methods
 */
class CoverageValidatorStub extends CoverageValidator
{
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
     * Override validateId to avoid database calls
     */
    public static function validateId($field, $table, $lookupId, $isUuid = false)
    {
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
        return true;
    }

    /**
     * Override configureValidator to avoid complex database-dependent callbacks
     */
    protected function configureValidator(): void
    {
        // Configure only the basic contexts without calling parent which has database calls
        array_push($this->supportedContexts, self::DATABASE_INSERT_CONTEXT, self::DATABASE_UPDATE_CONTEXT);
        $this->supportedContexts[] = self::DATABASE_SWAP_CONTEXT;

        // Very simplified insert validations for testing - avoid all database calls
        $this->validator->context(
            self::DATABASE_INSERT_CONTEXT,
            function ($context): void {
                $context->required('pid')->numeric();
                $context->required('type')->inArray(['primary', 'secondary', 'tertiary'])
                    ->callback(function ($value): bool {
                        if ($GLOBALS['insurance_only_one']) {
                            if ($value !== 'primary') {
                                throw new \Particle\Validator\Exception\InvalidValueException("only primary insurance allowed with insurance_only_one global setting enabled", "INSURANCE_ONLY_ONE::INVALID_INSURANCE_TYPE");
                            }
                        }
                        return true;
                    });
                $context->required('provider')->numeric();
                $context->optional('plan_name')->lengthBetween(2, 255);
                $context->required('policy_number')->lengthBetween(2, 255);
                $context->optional('group_number')->lengthBetween(2, 255);
                $context->required('subscriber_lname')->lengthBetween(2, 255);
                $context->optional('subscriber_mname')->lengthBetween(1, 255);
                $context->required('subscriber_fname')->lengthBetween(1, 255);
                // Simplified - just check it's not empty
                $context->required('subscriber_relationship');
                $context->required('subscriber_DOB')->datetime('Y-m-d');
                $context->required('subscriber_street')->lengthBetween(2, 255);
                $context->required('subscriber_postal_code')->lengthBetween(2, 255);
                $context->required('subscriber_city')->lengthBetween(2, 255);
                // Simplified - just check it's not empty
                $context->required('subscriber_state');
                $context->optional('subscriber_country');
                $context->optional('subscriber_phone')->lengthBetween(2, 255);
                // Simplified - just check it's not empty
                $context->required('subscriber_sex');
                $context->required('accept_assignment')->inArray(['TRUE', 'FALSE']);
                $context->optional('policy_type')->allowEmpty(true);
                $context->optional('subscriber_employer')->lengthBetween(2, 255);
                $context->optional('copay');
                $context->required('date')->datetime('Y-m-d');
                $context->optional('date_end')->datetime('Y-m-d');
            }
        );

        // Simplified update validations
        $this->validator->context(
            self::DATABASE_UPDATE_CONTEXT,
            function ($context): void {
                $context->copyContext(
                    self::DATABASE_INSERT_CONTEXT,
                    function ($rules): void {
                        foreach ($rules as $key => $chain) {
                            if ($key !== 'type') {
                                $chain->required(false);
                            }
                        }
                    }
                );
                $context->required("uuid", "Coverage UUID")->callback(fn($value) => static::validateId("uuid", "insurance_data", $value, true))->uuid();
            }
        );

        // Simplified swap validations
        $this->validator->context(
            self::DATABASE_SWAP_CONTEXT,
            function ($context): void {
                $context->required("uuid", "Coverage UUID")->callback(fn($value) => static::validateId("uuid", "insurance_data", $value, true))->uuid();
                $context->required("pid", "Patient ID")->numeric();
                $context->required("type", "Coverage Type")->inArray(['primary', 'secondary', 'tertiary']);
            }
        );
    }
}
