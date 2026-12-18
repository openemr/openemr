<?php

declare(strict_types=1);

namespace OpenEMR\Validators;

use Particle\Validator\Chain;
use Particle\Validator\Validator;

/**
 * Supports Immunization Record Validation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class ImmunizationValidator extends BaseValidator
{
    public static function isAdministeredDateValid(string $date): bool
    {
        return self::parseAdministeredDate($date) !== null;
    }

    public static function isAdministeredDateInFuture(string $date): bool
    {
        $administeredDate = self::parseAdministeredDate($date);
        return $administeredDate !== null && $administeredDate > new \DateTimeImmutable();
    }

    private static function parseAdministeredDate(string $date): ?\DateTimeImmutable
    {
        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $format) {
            $administeredDate = \DateTimeImmutable::createFromFormat($format, $date);
            $parseErrors = \DateTimeImmutable::getLastErrors();
            if (
                $administeredDate !== false
                && ($parseErrors === false || ($parseErrors['warning_count'] === 0 && $parseErrors['error_count'] === 0))
            ) {
                return $administeredDate;
            }
        }

        return null;
    }

    /**
     * Configures validations for the Immunization DB Insert and Update use-case.
     * The update use-case is comprised of the same fields as the insert use-case.
     * The update use-case differs from the insert use-case in that fields other than uuid are not required.
     */
    protected function configureValidator(): void
    {
        parent::configureValidator();

        // insert validations
        $this->validator->context(
            self::DATABASE_INSERT_CONTEXT,
            function (Validator $context): void {
                // Positive integers only, not numeric(). particle/validator's numeric() is a
                // bare is_numeric(), which passes '-1', '1.9' and '1e3'; patient_id and
                // administered_by_id land in bigint identifier columns, and insert() casts
                // patient_id only for the encounter lookup -- the original value is what
                // buildInsertColumns() hands to the INSERT. Same shape check cvx_code already
                // uses below.
                $context->required('patient_id')->regex('/^[1-9][0-9]*$/');
                // CVX codes are 1-4 digit integers per https://www2.cdc.gov/vaccines/iis/iisstandards/vaccines.asp
                // We don't enumerate the full set here (large + updated frequently); the
                // shape check rejects free text and length 255 abuses but defers value
                // membership to ListService::getCvxList() at read/import time.
                $context->required('cvx_code')->regex('/^[0-9]{1,4}$/');
                $context->required('administered_date')->datetime('Y-m-d')->callback(
                    fn($date): bool => !is_string($date) || !self::isAdministeredDateInFuture($date)
                );
                $context->optional('completion_status')->lengthBetween(1, 255);
                $context->optional('manufacturer')->lengthBetween(1, 255);
                // lot_number is a vendor-printed alphanumeric (sometimes with hyphens or
                // dots). Reject control characters / HTML so a stored-XSS path cannot be
                // smuggled through this field.
                $context->optional('lot_number')->regex('/^[A-Za-z0-9 .\-_\/]{1,255}$/');
                $context->optional('administered_by_id')->regex('/^[1-9][0-9]*$/');
                $context->optional('note');
                $context->optional('route')->lengthBetween(1, 255);
                $context->optional('administration_site')->lengthBetween(1, 255);
                // amount_administered is a vaccine dose volume in mL — bound it to a
                // sane range. 50 mL is well past any real-world single-dose.
                $context->optional('amount_administered')->numeric()->between(0, 50);
                $context->optional('amount_administered_unit')->lengthBetween(1, 255);
                // Shape only -- a past expiry is a legal value here. This column records the
                // expiry printed on the vial that was actually administered, so back-entry of
                // a historical dose and any import from another system carry dates long past.
                // (The earlier "must not be expired" rule did not relax on update either:
                // copyContext()'s required(false) drops the presence requirement, not the
                // callback, so re-submitting a stored historical record was rejected too.)
                $context->optional('expiration_date')->datetime('Y-m-d');
                $context->optional('refusal_reason')->lengthBetween(1, 255);
                $context->optional('information_source')->lengthBetween(1, 255);
            }
        );

        // update validations copied from insert
        $this->validator->context(
            self::DATABASE_UPDATE_CONTEXT,
            function (Validator $context): void {
                $context->copyContext(
                    self::DATABASE_INSERT_CONTEXT,
                    function (iterable $rules): void {
                        foreach ($rules as $chain) {
                            // Validator::runChainCallback hands the copied Chain[] to
                            // this callback; anything else is not ours to relax.
                            if ($chain instanceof Chain) {
                                $chain->required(false);
                            }
                        }
                    }
                );
                // additional uuid validation. validateId() returns ProcessingResult
                // on failure, which is truthy and would let invalid UUIDs through —
                // coerce to a strict boolean so the callback rule rejects properly.
                $context->required("uuid", "Immunization UUID")->callback(
                    fn($value): bool => $this->validateId("uuid", "immunizations", $value, true) === true
                )->uuid();
            }
        );
    }
}
