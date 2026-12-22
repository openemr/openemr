<?php

/**
 * Validates encounter data
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Validators;

use Particle\Validator\Chain;
use Particle\Validator\Validator;

/**
 * Supports Encounter Record Validation.
 */
class EncounterValidator extends BaseValidator
{
    /**
     * Configures validations for the Encounter DB Insert and Update use-case.
     * The update use-case is comprised of the same fields as the insert use-case.
     * The update use-case differs from the insert use-case in that fields other than pid are not required.
     */
    protected function configureValidator(): void
    {
        parent::configureValidator();

        // insert validations
        $this->validator->context(
            self::DATABASE_INSERT_CONTEXT,
            function (Validator $context): void {
                $context->required('pc_catid');
                $context->required('class_code')->callback(
                    fn($value) => $this->validateCode($value, "list_options", "_ActEncounterCode")
                );
                $context->required("puuid", "Patient UUID")->callback(
                    fn($value) => $this->validateId('uuid', "patient_data", $value, true)
                )->uuid();
            }
        );

        // update validations copied from insert
        $this->validator->context(
            self::DATABASE_UPDATE_CONTEXT,
            function (Validator $context): void {
                $context->copyContext(
                    self::DATABASE_INSERT_CONTEXT,
                    /** @param array<string, Chain> $rules */
                    function (array $rules): void {
                        foreach ($rules as $chain) {
                            /** @var Chain $chain */
                            $chain->required(false);
                        }
                    }
                );
                // additional euuid validation
                $context->required("euuid", "Encounter UUID")->callback(fn($value) => $this->validateId("uuid", "form_encounter", $value, true))->uuid();
                // additional puuid validation
                $context->required("puuid", "Patient UUID")->callback(fn($value) => $this->validateId('uuid', "patient_data", $value, true))->uuid();
                $context->required("user", "Encounter Author")->callback(fn($value) => $this->validateId('username', "users", $value))->string();
                $context->required("group", "Encounter Provider Group")->string();
                $context->optional('class_code')->callback(
                    fn($value) => $this->validateCode($value, "list_options", "_ActEncounterCode")
                );
            }
        );
    }
}
