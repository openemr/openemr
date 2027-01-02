<?php

/**
 * C_FormPainMap.class.php, used to control a clickmap based form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Forms\PainMap;

/* Include the class we're extending. */

use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\Clickmap\AbstractClickmapController;

require_once(OEGlobalsBag::getInstance()->getProjectDir() . "/interface/clickmap/C_AbstractClickmap.php");

/* included so that we can instantiate FormPainMap in createModel, to model the data contained in this form. */
require_once("FormPainMap.php");

/**
 * @class FormPainMapController
 *
 * @brief This class extends the AbstractClickmapController class, to create a form useful for modelling patient pain complaints.
 */
class FormPainMapController extends AbstractClickmapController
{
    /**
     * The title of the form, used when calling addform().
     *
     * @var string
     */
    public static $FORM_TITLE = "Graphical Pain Map";
    /**
     * The 'code' of the form, also used when calling addform().
     *
     * @var string
     */
    public static $FORM_CODE = "painmap";

    /* initializer, just calls parent's initializer. */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @brief Overrides parent to gate the form load on session-patient ownership
     *  before delegating to parent::view_action().
     * @param int|string|null $form_id The form's id; anything not numeric opens a new form.
     */
    public function view_action($form_id): string
    {
        $formId = is_numeric($form_id) ? (int) $form_id : 0;
        EncounterFormAccess::assertFormBelongsToSessionPatient($formId, self::$FORM_CODE);

        return parent::view_action((string) $formId);
    }

    /**
     * @brief Called by AbstractClickmapController's members to instantiate a Model object on demand.
     *
     * @param mixed $form_id
     *  optional id of a form in the EMR, to populate data from.
     */
    public function createModel($form_id = ""): FormPainMap
    {
        if ($form_id != "") {
            return new FormPainMap($form_id);
        }

        return new FormPainMap();
    }

    /**
     * @brief return the path to the backing image relative to the webroot.
     */
    public function getImage(): string
    {
        return OEGlobalsBag::getInstance()->getWebRoot() . "/interface/forms/" . FormPainMapController::$FORM_CODE . "/templates/painmap.png";
    }

    /**
     * @brief return a n arra containing the options for the dropdown box.
     */
    public function getOptionList(): array
    {
        return [  "0" => "None",
                       "1" => "Level 1",
                       "2" => "Level 2",
                       "3" => "Level 3",
                       "4" => "Level 4",
                       "5" => "Moderate",
                       "6" => "Level 6",
                       "7" => "Level 7",
                       "8" => "Level 8",
                       "9" => "Level 9",
                       "10" => "Worst Possible" ];
    }

    /**
     * @brief return a label for the dropdown boxes on the form, as a string.
     */
    public function getOptionsLabel(): string
    {
        return "Pain Scale";
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(FormPainMapController::class, 'C_FormPainMap');
