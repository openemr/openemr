<?php

/**
 * Custom validator stub that only supports insert context
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Validators;

use OpenEMR\Validators\BaseValidator;

/**
 * Custom validator stub that only supports insert context
 */
class BaseValidatorCustomStub extends BaseValidator
{
    protected function getInnerValidator(): \Particle\Validator\Validator
    {
        return new \OpenEMR\Validators\OpenEMRParticleValidator();
    }

    protected function configureValidator(): void
    {
        // Only support insert context, not update
        $this->supportedContexts[] = self::DATABASE_INSERT_CONTEXT;

        // Configure validation rule for insert context
        $this->validator->context(
            self::DATABASE_INSERT_CONTEXT,
            function ($context): void {
                $context->required('test');
            }
        );
    }

    public function isValidContextPublic($context)
    {
        // Use reflection to access private method
        $reflection = new \ReflectionClass($this);
        $method = $reflection->getMethod('isValidContext');
        return $method->invoke($this, $context);
    }
}
