<?php

/**
 * ROS form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * class
 *
 */

use OpenEMR\Common\ORDataObject\ORDataObject;
use OpenEMR\Core\OEGlobalsBag;

class FormROS extends ORDataObject
{
    /**
     * @access public
     */


    /**
     * static
     */

    /**
     * @access private
     */

    public $id;
    public $date;
    public $date_of_onset;
    public $pid;
    public $weight_change = "N/A";
    public $weakness = "N/A";
    public $fatigue = "N/A";
    public $anorexia = "N/A";
    public $fever = "N/A";
    public $chills = "N/A";
    public $night_sweats = "N/A";
    public $insomnia = "N/A";
    public $irritability = "N/A";
    public $heat_or_cold = "N/A";
    public $intolerance = "N/A";
    public $change_in_vision = "N/A";
    public $glaucoma_history = "N/A";
    public $eye_pain = "N/A";
    public $irritation = "N/A";
    public $redness = "N/A";
    public $excessive_tearing = "N/A";
    public $double_vision = "N/A";
    public $blind_spots = "N/A";
    public $photophobia = "N/A";
    public $hearing_loss = "N/A";
    public $discharge = "N/A";
    public $pain = "N/A";
    public $vertigo = "N/A";
    public $tinnitus = "N/A";
    public $frequent_colds = "N/A";
    public $sore_throat = "N/A";
    public $sinus_problems = "N/A";
    public $post_nasal_drip = "N/A";
    public $nosebleed = "N/A";
    public $snoring = "N/A";
    public $apnea = "N/A";
    public $breast_mass = "N/A";
    public $breast_discharge = "N/A";
    public $biopsy = "N/A";
    public $abnormal_mammogram = "N/A";
    public $cough = "N/A";
    public $sputum = "N/A";
    public $shortness_of_breath = "N/A";
    public $wheezing = "N/A";
    public $hemoptsyis = "N/A";
    public $asthma = "N/A";
    public $copd = "N/A";
    public $chest_pain = "N/A";
    public $palpitation = "N/A";
    public $syncope = "N/A";
    public $pnd = "N/A";
    public $doe = "N/A";
    public $orthopnea = "N/A";
    public $peripheal = "N/A";
    public $edema = "N/A";
    public $legpain_cramping = "N/A";
    public $history_murmur = "N/A";
    public $arrythmia = "N/A";
    public $heart_problem = "N/A";
    public $dysphagia = "N/A";
    public $heartburn = "N/A";
    public $bloating = "N/A";
    public $belching = "N/A";
    public $flatulence = "N/A";
    public $nausea = "N/A";
    public $vomiting = "N/A";
    public $hematemesis = "N/A";
    public $gastro_pain = "N/A";
    public $food_intolerance = "N/A";
    public $hepatitis = "N/A";
    public $jaundice = "N/A";
    public $hematochezia = "N/A";
    public $changed_bowel = "N/A";
    public $diarrhea = "N/A";
    public $constipation = "N/A";
    public $polyuria = "N/A";
    public $polydypsia = "N/A";
    public $dysuria = "N/A";
    public $hematuria = "N/A";
    public $frequency = "N/A";
    public $urgency = "N/A";
    public $incontinence = "N/A";
    public $renal_stones = "N/A";
    public $utis = "N/A";
    public $hesitancy = "N/A";
    public $dribbling = "N/A";
    public $stream = "N/A";
    public $nocturia = "N/A";
    public $erections = "N/A";
    public $ejaculations = "N/A";
    public $g = "N/A";
    public $p = "N/A";
    public $ap = "N/A";
    public $lc = "N/A";
    public $mearche = "N/A";
    public $menopause = "N/A";
    public $lmp = "N/A";
    public $f_frequency = "N/A";
    public $f_flow = "N/A";
    public $f_symptoms = "N/A";
    public $abnormal_hair_growth = "N/A";
    public $f_hirsutism = "N/A";
    public $joint_pain = "N/A";
    public $swelling = "N/A";
    public $m_redness = "N/A";
    public $m_warm = "N/A";
    public $m_stiffness = "N/A";
    public $muscle = "N/A";
    public $m_aches = "N/A";
    public $fms = "N/A";
    public $arthritis = "N/A";
    public $loc = "N/A";
    public $seizures = "N/A";
    public $stroke = "N/A";
    public $tia = "N/A";
    public $n_numbness = "N/A";
    public $n_weakness = "N/A";
    public $paralysis = "N/A";
    public $intellectual_decline = "N/A";
    public $memory_problems = "N/A";
    public $dementia = "N/A";
    public $n_headache = "N/A";
    public $s_cancer = "N/A";
    public $psoriasis = "N/A";
    public $s_acne = "N/A";
    public $s_other = "N/A";
    public $s_disease = "N/A";
    public $p_diagnosis = "N/A";
    public $p_medication = "N/A";
    public $depression = "N/A";
    public $anxiety = "N/A";
    public $social_difficulties = "N/A";
    public $thyroid_problems = "N/A";
    public $diabetes = "N/A";
    public $abnormal_blood = "N/A";
    public $anemia = "N/A";
    public $fh_blood_problems = "N/A";
    public $bleeding_problems = "N/A";
    public $allergies = "N/A";
    public $frequent_illness = "N/A";
    public $hiv = "N/A";
    public $hai_status = "N/A";

    /**
     * Constructor sets all Form attributes to their default value
     */

    public function __construct($id = "")
    {
        if (is_numeric($id)) {
            $this->id = $id;
        } else {
            $id = "";
        }

        $this->date = date("Y-m-d H:i:s");
        $this->date_of_onset = date("Y-m-d");
        $this->_table = "form_ros";

        $this->pid = OEGlobalsBag::getInstance()->get('pid');
        if ($id != "") {
            $this->populate();
        }
    }
    public function populate()
    {
        parent::populate();
    }

    public function set_id($id)
    {
        if (!empty($id) && is_numeric($id)) {
            $this->id = $id;
        }
    }
    public function get_id()
    {
        return $this->id;
    }
    public function set_pid($pid)
    {
        if (!empty($pid) && is_numeric($pid)) {
            $this->pid = $pid;
        }
    }
    public function get_pid()
    {
        return $this->pid;
    }

    public function get_date()
    {
        return $this->date;
    }

    public function set_date($date)
    {
        if (!empty($date)) {
            $this->date = $date;
        }
    }

    public function get_weight_change()
    {
        return $this->weight_change;
    }
    public function set_weight_change($data)
    {
        if (is_string($data)) {
            $this->weight_change = $data;
        }
    }

    public function get_weakness()
    {
        return $this->weakness;
    }
    public function set_weakness($data)
    {
        if (is_string($data)) {
            $this->weakness = $data;
        }
    }

    public function get_fatigue()
    {
        return $this->fatigue;
    }
    public function set_fatigue($data)
    {
        if (is_string($data)) {
            $this->fatigue = $data;
        }
    }

    public function get_anorexia()
    {
        return $this->anorexia;
    }
    public function set_anorexia($data)
    {
        if (is_string($data)) {
            $this->anorexia = $data;
        }
    }

    public function get_fever()
    {
        return $this->fever;
    }
    public function set_fever($data)
    {
        if (is_string($data)) {
            $this->fever = $data;
        }
    }

    public function get_chills()
    {
        return $this->chills;
    }
    public function set_chills($data)
    {
        if (is_string($data)) {
            $this->chills = $data;
        }
    }

    public function get_night_sweats()
    {
        return $this->night_sweats;
    }
    public function set_night_sweats($data)
    {
        if (is_string($data)) {
            $this->night_sweats = $data;
        }
    }

    public function get_insomnia()
    {
        return $this->insomnia;
    }
    public function set_insomnia($data)
    {
        if (is_string($data)) {
            $this->insomnia = $data;
        }
    }

    public function get_irritability()
    {
        return $this->irritability;
    }
    public function set_irritability($data)
    {
        if (is_string($data)) {
            $this->irritability = $data;
        }
    }

    public function get_heat_or_cold()
    {
        return $this->heat_or_cold;
    }
    public function set_heat_or_cold($data)
    {
        if (is_string($data)) {
            $this->heat_or_cold = $data;
        }
    }

    public function get_intolerance()
    {
        return $this->intolerance;
    }
    public function set_intolerance($data)
    {
        if (is_string($data)) {
            $this->intolerance = $data;
        }
    }

    public function get_change_in_vision()
    {
        return $this->change_in_vision;
    }
    public function set_change_in_vision($data)
    {
        if (is_string($data)) {
            $this->change_in_vision = $data;
        }
    }
    public function get_glaucoma_history()
    {
        return $this->glaucoma_history;
    }
    public function set_glaucoma_history($data)
    {
        if (is_string($data)) {
            $this->glaucoma_history = $data;
        }
    }
    public function get_eye_pain()
    {
        return $this->eye_pain;
    }
    public function set_eye_pain($data)
    {
        if (is_string($data)) {
            $this->eye_pain = $data;
        }
    }
    public function get_irritation()
    {
        return $this->irritation;
    }
    public function set_irritation($data)
    {
        if (is_string($data)) {
            $this->irritation = $data;
        }
    }
    public function get_redness()
    {
        return $this->redness;
    }
    public function set_redness($data)
    {
        if (is_string($data)) {
            $this->redness = $data;
        }
    }
    public function get_excessive_tearing()
    {
        return $this->excessive_tearing;
    }
    public function set_excessive_tearing($data)
    {
        if (is_string($data)) {
            $this->excessive_tearing = $data;
        }
    }
    public function get_double_vision()
    {
        return $this->double_vision;
    }
    public function set_double_vision($data)
    {
        if (is_string($data)) {
            $this->double_vision = $data;
        }
    }
    public function get_blind_spots()
    {
        return $this->blind_spots;
    }
    public function set_blind_spots($data)
    {
        if (is_string($data)) {
            $this->blind_spots = $data;
        }
    }
    public function get_photophobia()
    {
        return $this->photophobia;
    }
    public function set_photophobia($data)
    {
        if (is_string($data)) {
            $this->photophobia = $data;
        }
    }

    public function get_hearing_loss()
    {
        return $this->hearing_loss;
    }
    public function set_hearing_loss($data)
    {
        if (is_string($data)) {
            $this->hearing_loss = $data;
        }
    }
    public function get_discharge()
    {
        return $this->discharge;
    }
    public function set_discharge($data)
    {
        if (is_string($data)) {
            $this->discharge = $data;
        }
    }
    public function get_pain()
    {
        return $this->pain;
    }
    public function set_pain($data)
    {
        if (is_string($data)) {
            $this->pain = $data;
        }
    }
    public function get_vertigo()
    {
        return $this->vertigo;
    }
    public function set_vertigo($data)
    {
        if (is_string($data)) {
            $this->vertigo = $data;
        }
    }
    public function get_tinnitus()
    {
        return $this->tinnitus;
    }
    public function set_tinnitus($data)
    {
        if (is_string($data)) {
            $this->tinnitus = $data;
        }
    }
    public function get_frequent_colds()
    {
        return $this->frequent_colds;
    }
    public function set_frequent_colds($data)
    {
        if (is_string($data)) {
            $this->frequent_colds = $data;
        }
    }
    public function get_sore_throat()
    {
        return $this->sore_throat;
    }
    public function set_sore_throat($data)
    {
        if (is_string($data)) {
            $this->sore_throat = $data;
        }
    }
    public function get_sinus_problems()
    {
        return $this->sinus_problems;
    }
    public function set_sinus_problems($data)
    {
        if (is_string($data)) {
            $this->sinus_problems = $data;
        }
    }
    public function get_post_nasal_drip()
    {
        return $this->post_nasal_drip;
    }
    public function set_post_nasal_drip($data)
    {
        if (is_string($data)) {
            $this->post_nasal_drip = $data;
        }
    }
    public function get_nosebleed()
    {
        return $this->nosebleed;
    }
    public function set_nosebleed($data)
    {
        if (is_string($data)) {
            $this->nosebleed = $data;
        }
    }
    public function get_snoring()
    {
        return $this->snoring;
    }
    public function set_snoring($data)
    {
        if (is_string($data)) {
            $this->snoring = $data;
        }
    }
    public function get_apnea()
    {
        return $this->apnea;
    }
    public function set_apnea($data)
    {
        if (is_string($data)) {
            $this->apnea = $data;
        }
    }
    public function get_breast_mass()
    {
        return $this->breast_mass;
    }
    public function set_breast_mass($data)
    {
        if (is_string($data)) {
            $this->breast_mass = $data;
        }
    }
    public function get_breast_discharge()
    {
        return $this->breast_discharge;
    }
    public function set_breast_discharge($data)
    {
        if (is_string($data)) {
            $this->breast_discharge = $data;
        }
    }
    public function get_biopsy()
    {
        return $this->biopsy;
    }
    public function set_biopsy($data)
    {
        if (is_string($data)) {
            $this->biopsy = $data;
        }
    }
    public function get_abnormal_mammogram()
    {
        return $this->abnormal_mammogram;
    }
    public function set_abnormal_mammogram($data)
    {
        if (is_string($data)) {
            $this->abnormal_mammogram = $data;
        }
    }
    public function get_cough()
    {
        return $this->cough;
    }
    public function set_cough($data)
    {
        if (is_string($data)) {
            $this->cough = $data;
        }
    }
    public function set_sputum($data)
    {
        if (is_string($data)) {
            $this->sputum = $data;
        }
    }
    public function get_sputum()
    {
        return $this->sputum;
    }
    public function get_shortness_of_breath()
    {
        return $this->shortness_of_breath;
    }
    public function set_shortness_of_breath($data)
    {
        if (is_string($data)) {
            $this->shortness_of_breath = $data;
        }
    }
    public function get_wheezing()
    {
        return $this->wheezing;
    }
    public function set_wheezing($data)
    {
        if (is_string($data)) {
            $this->wheezing = $data;
        }
    }
    public function get_hemoptsyis()
    {
        return $this->hemoptsyis;
    }
    public function set_hemoptsyis($data)
    {
        if (is_string($data)) {
            $this->hemoptsyis = $data;
        }
    }
    public function get_asthma()
    {
        return $this->asthma;
    }
    public function set_asthma($data)
    {
        if (is_string($data)) {
            $this->asthma = $data;
        }
    }
    public function get_copd()
    {
        return $this->copd;
    }
    public function set_copd($data)
    {
        if (is_string($data)) {
            $this->copd = $data;
        }
    }

    public function get_chest_pain()
    {
        return $this->chest_pain;
    }
    public function set_chest_pain($data)
    {
        if (is_string($data)) {
            $this->chest_pain = $data;
        }
    }
    public function get_palpitation()
    {
        return $this->palpitation;
    }
    public function set_palpitation($data)
    {
        if (is_string($data)) {
            $this->palpitation = $data;
        }
    }
    public function get_syncope()
    {
        return $this->syncope;
    }
    public function set_syncope($data)
    {
        if (is_string($data)) {
            $this->syncope = $data;
        }
    }
    public function get_pnd()
    {
        return $this->pnd;
    }
    public function set_pnd($data)
    {
        if (is_string($data)) {
            $this->pnd = $data;
        }
    }
    public function get_doe()
    {
        return $this->doe;
    }
    public function set_doe($data)
    {
        if (is_string($data)) {
            $this->doe = $data;
        }
    }
    public function get_orthopnea()
    {
        return $this->orthopnea;
    }
    public function set_orthopnea($data)
    {
        if (is_string($data)) {
            $this->orthopnea = $data;
        }
    }
    public function get_peripheal()
    {
        return $this->peripheal;
    }
    public function set_peripheal($data)
    {
        if (is_string($data)) {
            $this->peripheal = $data;
        }
    }
    public function get_edema()
    {
        return $this->edema;
    }
    public function set_edema($data)
    {
        if (is_string($data)) {
            $this->edema = $data;
        }
    }
    public function get_legpain_cramping()
    {
        return $this->legpain_cramping;
    }
    public function set_legpain_cramping($data)
    {
        if (is_string($data)) {
            $this->legpain_cramping = $data;
        }
    }
    public function get_history_murmur()
    {
        return $this->history_murmur;
    }
    public function set_history_murmur($data)
    {
        if (is_string($data)) {
            $this->history_murmur = $data;
        }
    }
    public function get_arrythmia()
    {
        return $this->arrythmia;
    }
    public function set_arrythmia($data)
    {
        if (is_string($data)) {
            $this->arrythmia = $data;
        }
    }
    public function get_heart_problem()
    {
        return $this->heart_problem;
    }
    public function set_heart_problem($data)
    {
        if (is_string($data)) {
            $this->heart_problem = $data;
        }
    }

    public function get_polyuria()
    {
        return $this->polyuria;
    }
    public function set_polyuria($data)
    {
        if (is_string($data)) {
            $this->polyuria = $data;
        }
    }
    public function get_polydypsia()
    {
        return $this->polydypsia;
    }
    public function set_polydypsia($data)
    {
        if (is_string($data)) {
            $this->polydypsia = $data;
        }
    }
    public function get_dysuria()
    {
        return $this->dysuria;
    }
    public function set_dysuria($data)
    {
        if (is_string($data)) {
            $this->dysuria = $data;
        }
    }
    public function get_hematuria()
    {
        return $this->hematuria;
    }
    public function set_hematuria($data)
    {
        if (is_string($data)) {
            $this->hematuria = $data;
        }
    }
    public function get_frequency()
    {
        return $this->frequency;
    }
    public function set_frequency($data)
    {
        if (is_string($data)) {
            $this->frequency = $data;
        }
    }
    public function get_urgency()
    {
        return $this->urgency;
    }
    public function set_urgency($data)
    {
        if (is_string($data)) {
            $this->urgency = $data;
        }
    }
    public function get_incontinence()
    {
        return $this->incontinence;
    }
    public function set_incontinence($data)
    {
        if (is_string($data)) {
            $this->incontinence = $data;
        }
    }
    public function get_renal_stones()
    {
        return $this->renal_stones;
    }
    public function set_renal_stones($data)
    {
        if (is_string($data)) {
            $this->renal_stones = $data;
        }
    }
    public function get_utis()
    {
        return $this->utis;
    }
    public function set_utis($data)
    {
        if (is_string($data)) {
            $this->utis = $data;
        }
    }

    public function get_hesitancy()
    {
        return $this->hesitancy;
    }
    public function set_hesitancy($data)
    {
        if (is_string($data)) {
            $this->hesitancy = $data;
        }
    }
    public function get_dribbling()
    {
        return $this->dribbling;
    }
    public function set_dribbling($data)
    {
        if (is_string($data)) {
            $this->dribbling = $data;
        }
    }
    public function get_stream()
    {
        return $this->stream;
    }
    public function set_stream($data)
    {
        if (is_string($data)) {
            $this->stream = $data;
        }
    }
    public function get_nocturia()
    {
        return $this->nocturia;
    }
    public function set_nocturia($data)
    {
        if (is_string($data)) {
            $this->nocturia = $data;
        }
    }
    public function get_erections()
    {
        return $this->erections;
    }
    public function set_erections($data)
    {
        if (is_string($data)) {
            $this->erections = $data;
        }
    }
    public function get_ejaculations()
    {
        return $this->ejaculations;
    }
    public function set_ejaculations($data)
    {
        if (is_string($data)) {
            $this->ejaculations = $data;
        }
    }

    public function get_g()
    {
        return $this->g;
    }
    public function set_g($data)
    {
        if (is_string($data)) {
            $this->g = $data;
        }
    }
    public function get_p()
    {
        return $this->p;
    }
    public function set_p($data)
    {
        if (is_string($data)) {
            $this->p = $data;
        }
    }
    public function get_ap()
    {
        return $this->ap;
    }
    public function set_ap($data)
    {
        if (is_string($data)) {
            $this->ap = $data;
        }
    }
    public function get_lc()
    {
        return $this->lc;
    }
    public function set_lc($data)
    {
        if (is_string($data)) {
            $this->lc = $data;
        }
    }
    public function get_mearche()
    {
        return $this->mearche;
    }
    public function set_mearche($data)
    {
        if (is_string($data)) {
            $this->mearche = $data;
        }
    }
    public function get_menopause()
    {
        return $this->menopause;
    }
    public function set_menopause($data)
    {
        if (is_string($data)) {
            $this->menopause = $data;
        }
    }
    public function get_lmp()
    {
        return $this->lmp;
    }
    public function set_lmp($data)
    {
        if (is_string($data)) {
            $this->lmp = $data;
        }
    }
    public function get_f_frequency()
    {
        return $this->f_frequency;
    }
    public function set_f_frequency($data)
    {
        if (is_string($data)) {
            $this->f_frequency = $data;
        }
    }
    public function get_f_flow()
    {
        return $this->f_flow;
    }
    public function set_f_flow($data)
    {
        if (is_string($data)) {
            $this->f_flow = $data;
        }
    }
    public function get_f_symptoms()
    {
        return $this->f_symptoms;
    }
    public function set_f_symptoms($data)
    {
        if (is_string($data)) {
            $this->f_symptoms = $data;
        }
    }
    public function get_abnormal_hair_growth()
    {
        return $this->abnormal_hair_growth;
    }
    public function set_abnormal_hair_growth($data)
    {
        if (is_string($data)) {
            $this->abnormal_hair_growth = $data;
        }
    }
    public function get_f_hirsutism()
    {
        return $this->f_hirsutism;
    }
    public function set_f_hirsutism($data)
    {
        if (is_string($data)) {
            $this->f_hirsutism = $data;
        }
    }

    public function get_joint_pain()
    {
        return $this->joint_pain;
    }
    public function set_joint_pain($data)
    {
        if (is_string($data)) {
            $this->joint_pain = $data;
        }
    }
    public function get_swelling()
    {
        return $this->swelling;
    }
    public function set_swelling($data)
    {
        if (is_string($data)) {
            $this->swelling = $data;
        }
    }
    public function get_m_redness()
    {
        return $this->m_redness;
    }
    public function set_m_redness($data)
    {
        if (is_string($data)) {
            $this->m_redness = $data;
        }
    }
    public function get_m_warm()
    {
        return $this->m_warm;
    }
    public function set_m_warm($data)
    {
        if (is_string($data)) {
            $this->m_warm = $data;
        }
    }
    public function get_m_stiffness()
    {
        return $this->m_stiffness;
    }
    public function set_m_stiffness($data)
    {
        if (is_string($data)) {
            $this->m_stiffness = $data;
        }
    }
    public function get_muscle()
    {
        return $this->muscle;
    }
    public function set_muscle($data)
    {
        if (is_string($data)) {
            $this->muscle = $data;
        }
    }
    public function get_m_aches()
    {
        return $this->m_aches;
    }
    public function set_m_aches($data)
    {
        if (is_string($data)) {
            $this->m_aches = $data;
        }
    }
    public function get_fms()
    {
        return $this->fms;
    }
    public function set_fms($data)
    {
        if (is_string($data)) {
            $this->fms = $data;
        }
    }
    public function get_arthritis()
    {
        return $this->arthritis;
    }
    public function set_arthritis($data)
    {
        if (is_string($data)) {
            $this->arthritis = $data;
        }
    }

    public function get_loc()
    {
        return $this->loc;
    }
    public function set_loc($data)
    {
        if (is_string($data)) {
            $this->loc = $data;
        }
    }
    public function get_seizures()
    {
        return $this->seizures;
    }
    public function set_seizures($data)
    {
        if (is_string($data)) {
            $this->seizures = $data;
        }
    }
    public function get_stroke()
    {
        return $this->stroke;
    }
    public function set_stroke($data)
    {
        if (is_string($data)) {
            $this->stroke = $data;
        }
    }
    public function get_tia()
    {
        return $this->tia;
    }
    public function set_tia($data)
    {
        if (is_string($data)) {
            $this->tia = $data;
        }
    }
    public function get_n_numbness()
    {
        return $this->n_numbness;
    }
    public function set_n_numbness($data)
    {
        if (is_string($data)) {
            $this->n_numbness = $data;
        }
    }
    public function get_n_weakness()
    {
        return $this->n_weakness;
    }
    public function set_n_weakness($data)
    {
        if (is_string($data)) {
            $this->n_weakness = $data;
        }
    }
    public function get_paralysis()
    {
        return $this->paralysis;
    }
    public function set_paralysis($data)
    {
        if (is_string($data)) {
            $this->paralysis = $data;
        }
    }
    public function get_intellectual_decline()
    {
        return $this->intellectual_decline;
    }
    public function set_intellectual_decline($data)
    {
        if (is_string($data)) {
            $this->intellectual_decline = $data;
        }
    }
    public function get_memory_problems()
    {
        return $this->memory_problems;
    }
    public function set_memory_problems($data)
    {
        if (is_string($data)) {
            $this->memory_problems = $data;
        }
    }
    public function get_dementia()
    {
        return $this->dementia;
    }
    public function set_dementia($data)
    {
        if (is_string($data)) {
            $this->dementia = $data;
        }
    }
    public function get_n_headache()
    {
        return $this->n_headache;
    }
    public function set_n_headache($data)
    {
        if (is_string($data)) {
            $this->n_headache = $data;
        }
    }

    public function get_s_cancer()
    {
        return $this->s_cancer;
    }
    public function set_s_cancer($data)
    {
        if (is_string($data)) {
            $this->s_cancer = $data;
        }
    }
    public function get_psoriasis()
    {
        return $this->psoriasis;
    }
    public function set_psoriasis($data)
    {
        if (is_string($data)) {
            $this->psoriasis = $data;
        }
    }
    public function get_s_acne()
    {
        return $this->s_acne;
    }
    public function set_s_acne($data)
    {
        if (is_string($data)) {
            $this->s_acne = $data;
        }
    }
    public function get_s_other()
    {
        return $this->s_other;
    }
    public function set_s_other($data)
    {
        if (is_string($data)) {
            $this->s_other = $data;
        }
    }
    public function get_s_disease()
    {
        return $this->s_disease;
    }
    public function set_s_disease($data)
    {
        if (is_string($data)) {
            $this->s_disease = $data;
        }
    }

    public function get_p_diagnosis()
    {
        return $this->p_diagnosis;
    }
    public function set_p_diagnosis($data)
    {
        if (is_string($data)) {
            $this->p_diagnosis = $data;
        }
    }
    public function get_p_medication()
    {
        return $this->p_medication;
    }
    public function set_p_medication($data)
    {
        if (is_string($data)) {
            $this->p_medication = $data;
        }
    }
    public function get_depression()
    {
        return $this->depression;
    }
    public function set_depression($data)
    {
        if (is_string($data)) {
            $this->depression = $data;
        }
    }
    public function get_anxiety()
    {
        return $this->anxiety;
    }
    public function set_anxiety($data)
    {
        if (is_string($data)) {
            $this->anxiety = $data;
        }
    }
    public function get_social_difficulties()
    {
        return $this->social_difficulties;
    }
    public function set_social_difficulties($data)
    {
        if (is_string($data)) {
            $this->social_difficulties = $data;
        }
    }

    public function get_thyroid_problems()
    {
        return $this->thyroid_problems;
    }
    public function set_thyroid_problems($data)
    {
        if (is_string($data)) {
            $this->thyroid_problems = $data;
        }
    }
    public function get_diabetes()
    {
        return $this->diabetes;
    }
    public function set_diabetes($data)
    {
        if (is_string($data)) {
            $this->diabetes = $data;
        }
    }
    public function get_abnormal_blood()
    {
        return $this->abnormal_blood;
    }
    public function set_abnormal_blood($data)
    {
        if (is_string($data)) {
            $this->abnormal_blood = $data;
        }
    }

    public function get_anemia()
    {
        return $this->anemia;
    }
    public function set_anemia($data)
    {
        if (is_string($data)) {
            $this->anemia = $data;
        }
    }
    public function get_fh_blood_problems()
    {
        return $this->fh_blood_problems;
    }
    public function set_fh_blood_problems($data)
    {
        if (is_string($data)) {
            $this->fh_blood_problems = $data;
        }
    }
    public function get_bleeding_problems()
    {
        return $this->bleeding_problems;
    }
    public function set_bleeding_problems($data)
    {
        if (is_string($data)) {
            $this->bleeding_problems = $data;
        }
    }
    public function get_allergies()
    {
        return $this->allergies;
    }
    public function set_allergies($data)
    {
        if (is_string($data)) {
            $this->allergies = $data;
        }
    }
    public function get_frequent_illness()
    {
        return $this->frequent_illness;
    }
    public function set_frequent_illness($data)
    {
        if (is_string($data)) {
            $this->frequent_illness = $data;
        }
    }
    public function get_hiv()
    {
        return $this->hiv;
    }
    public function set_hiv($data)
    {
        if (is_string($data)) {
            $this->hiv = $data;
        }
    }
    public function get_hai_status()
    {
        return $this->hai_status;
    }
    public function set_hai_status($data)
    {
        if (is_string($data)) {
            $this->hai_status = $data;
        }
    }

    public function get_options(): array
    {
        $ret = ["N/A" => xlt('N/A'),"YES" => xlt('YES'),"NO" => xlt('NO')];
        return $ret;
    }

    public function get_dysphagia()
    {
        return $this->dysphagia;
    }
    public function set_dysphagia($data)
    {
        if (is_string($data)) {
            $this->dysphagia = $data;
        }
    }
    public function get_heartburn()
    {
        return $this->heartburn;
    }
    public function set_heartburn($data)
    {
        if (is_string($data)) {
            $this->heartburn = $data;
        }
    }
    public function get_bloating()
    {
        return $this->bloating;
    }
    public function set_bloating($data)
    {
        if (is_string($data)) {
            $this->bloating = $data;
        }
    }
    public function get_belching()
    {
        return $this->belching;
    }
    public function set_belching($data)
    {
        if (is_string($data)) {
            $this->belching = $data;
        }
    }
    public function get_flatulence()
    {
        return $this->flatulence;
    }
    public function set_flatulence($data)
    {
        if (is_string($data)) {
            $this->flatulence = $data;
        }
    }
    public function get_nausea()
    {
        return $this->nausea;
    }
    public function set_nausea($data)
    {
        if (is_string($data)) {
            $this->nausea = $data;
        }
    }
    public function get_vomiting()
    {
        return $this->vomiting;
    }
    public function set_vomiting($data)
    {
        if (is_string($data)) {
            $this->vomiting = $data;
        }
    }
    public function get_hematemesis()
    {
        return $this->hematemesis;
    }
    public function set_hematemesis($data)
    {
        if (is_string($data)) {
            $this->hematemesis = $data;
        }
    }
    public function get_gastro_pain()
    {
        return $this->gastro_pain;
    }
    public function set_gastro_pain($data)
    {
        if (is_string($data)) {
            $this->gastro_pain = $data;
        }
    }
    public function get_food_intolerance()
    {
        return $this->food_intolerance;
    }
    public function set_food_intolerance($data)
    {
        if (is_string($data)) {
            $this->food_intolerance = $data;
        }
    }
    public function get_hepatitis()
    {
        return $this->hepatitis;
    }
    public function set_hepatitis($data)
    {
        if (is_string($data)) {
            $this->hepatitis = $data;
        }
    }
    public function get_jaundice()
    {
        return $this->jaundice;
    }
    public function set_jaundice($data)
    {
        if (is_string($data)) {
            $this->jaundice = $data;
        }
    }
    public function get_hematochezia()
    {
        return $this->hematochezia;
    }
    public function set_hematochezia($data)
    {
        if (is_string($data)) {
            $this->hematochezia = $data;
        }
    }
    public function get_changed_bowel()
    {
        return $this->changed_bowel;
    }
    public function set_changed_bowel($data)
    {
        if (is_string($data)) {
            $this->changed_bowel = $data;
        }
    }
    public function get_diarrhea()
    {
        return $this->diarrhea;
    }
    public function set_diarrhea($data)
    {
        if (is_string($data)) {
            $this->diarrhea = $data;
        }
    }
    public function get_constipation()
    {
        return $this->constipation;
    }
    public function set_constipation($data)
    {
        if (is_string($data)) {
            $this->constipation = $data;
        }
    }
    public function toString($html = false): string
    {
        $string = "\n" . "ID: " . $this->id . "\n";
        return $html ? nl2br($string) : $string;
    }
}   // end of Form
