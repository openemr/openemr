<?php

/**
 * @package   OpenEMR
 * @license   http://www.gnu.org/licenses/licenses.html#GPL GNU GPL V3+
 * @author    Sharon Cohen <sharonco@matrix.co.il>
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @link      https://www.open-emr.org
 */

namespace OpenEMR\Validators;

class LbfValidation
{
    /* If another library is used the key names can be modified here */
    const VJS_KEY_REQUIRED = 'presence';
    /*
 * Function to generate the constraints used in validation.js library
 * Using the data save in layout options validation
 */
    public static function generate_validate_constraints($form_id)
    {
        // to prevent an empty form id error do :
        if (!$form_id || $form_id == '') {
            return json_encode([]);
        }

        $fres = sqlStatement(
            "SELECT layout_options.*,list_options.notes as validation_json
              FROM layout_options
              LEFT JOIN list_options ON layout_options.validation = list_options.option_id AND list_options.list_id = 'LBF_Validations' AND list_options.activity = 1
              WHERE layout_options.form_id = ? AND layout_options.uor > 0 AND layout_options.field_id != ''
              ORDER BY layout_options.group_id, layout_options.seq ",
            [$form_id]
        );
        $constraints = [];
        $validation_arr = [];
        $required = [];
        while ($frow = sqlFetchArray($fres)) {
            $id = 'form_' . $frow['field_id'];
            $validation_arr = [];
            $required = [];
            // Keep "required" option from the LBF form
            if ($frow['uor'] == 2) {
                $required = [self::VJS_KEY_REQUIRED => true];
            }

            if ($frow['validation_json']) {
                if (json_decode((string) $frow['validation_json'])) {
                    $validation_arr = json_decode((string) $frow['validation_json'], true);
                    if (is_array($validation_arr)) {
                        $format = $validation_arr['format'] ?? null;
                        if (is_array($format) && isset($format['pattern']) && is_string($format['pattern'])) {
                            $format['pattern'] = \OpenEMR\Common\Forms\LayoutFieldConstraint::repairPattern(
                                $format['pattern']
                            );
                            $validation_arr['format'] = $format;
                        }
                    }
                } else {
                    trigger_error($frow['validation_json'] . " is not a valid json ", E_USER_WARNING);
                }
            }

            if (!empty($required) || !empty($validation_arr)) {
                $constraints[$id] = array_merge($required, $validation_arr);
            }
        }

        return json_encode($constraints);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(LbfValidation::class, 'LBF_Validation');
