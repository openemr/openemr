<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class ReportTypes
{
    const TYPE_INDEX = 0;
    const CLASS_INDEX = 1;

    const AMC = 'amc';
    const CQM = 'cqm';

    public static function getType($ruleId)
    {
        return self::$_types[$ruleId][self::TYPE_INDEX];
    }

    public static function getClassName($ruleId)
    {
        return self::$_types[$ruleId][self::CLASS_INDEX];
    }

    protected static $_types = [
        "rule_htn_bp_measure_cqm" => [ ReportTypes::CQM, "Nqf0013" ],
        "rule_tob_use_assess_cqm" => [ ReportTypes::CQM, "Nqf0028a" ],
        "rule_tob_cess_inter_cqm" => [ ReportTypes::CQM, "Nqf0028b" ],
        "rule_adult_wt_screen_fu_cqm" => [ ReportTypes::CQM, "Nqf0421" ],
        "rule_wt_assess_couns_child_cqm" => [ ReportTypes::CQM, "Nqf0024" ],
        "rule_influenza_ge_50_cqm" => [ ReportTypes::CQM, "Nqf0041" ],
        "rule_child_immun_stat_cqm" => [ ReportTypes::CQM, "Nqf0038" ],
        "rule_pneumovacc_ge_65_cqm" => [ ReportTypes::CQM, "Nqf0043" ],
        "rule_dm_eye_cqm" => [ ReportTypes::CQM, "NqfUnimplemented" ],
        "rule_dm_foot_cqm" => [ ReportTypes::CQM, "NqfUnimplemented" ],
        "rule_dm_bp_control_cqm" => [ ReportTypes::CQM, "NqfUnimplemented" ],
        "rule_dm_a1c_cqm" => [ ReportTypes::CQM, "Nqf0059" ],
        "rule_dm_ldl_cqm" => [ ReportTypes::CQM, "Nqf0064" ],
        "rule_children_pharyngitis_cqm" => [ ReportTypes::CQM, "Nqf0002" ],
        "rule_fall_screening_cqm" => [ ReportTypes::CQM, "Nqf0101" ],
        "rule_pain_intensity_cqm" => [ ReportTypes::CQM, "Nqf0384" ],
        "rule_child_immun_stat_2014_cqm" => [ ReportTypes::CQM, "Nqf00382014" ], //MU-2014-CQM Immunization Status
        "rule_tob_use_2014_cqm" => [ ReportTypes::CQM, "Nqf00282014" ],
        "problem_list_amc" => [ ReportTypes::AMC, "Amc302c" ], // MU-2014-AMC: 170.314(g)(1)/(2)–4
        "med_list_amc" => [ ReportTypes::AMC, "Amc302d" ], // MU-2014-AMC: 170.314(g)(1)/(2)–5
        "med_allergy_list_amc" => [ ReportTypes::AMC, "Amc302e" ], // MU-2014-AMC: 170.314(g)(1)/(2)–6
        "record_vitals_amc" => [ ReportTypes::AMC, "Amc302f" ],
        "record_smoke_amc" => [ ReportTypes::AMC, "Amc302g" ], // MU-2014-AMC: 170.314(g)(1)/(2)–11
        "lab_result_amc" => [ ReportTypes::AMC, "Amc302h" ], // MU-2014-AMC: 170.314(g)(1)/(2)–12
        "med_reconc_amc" => [ ReportTypes::AMC, "Amc302j" ], // MU-2014-AMC: 170.314(g)(1)/(2)–17
        "patient_edu_amc" => [ ReportTypes::AMC, "Amc302m" ],
        "cpoe_med_amc" => [ ReportTypes::AMC, "Amc304a" ],
        "e_prescribe_amc" => [ ReportTypes::AMC, "Amc304b" ],
        "record_dem_amc" => [ ReportTypes::AMC, "Amc304c" ], // MU-2014-AMC: 170.314(g)(1)/(2)–9
        "send_reminder_amc" => [ ReportTypes::AMC, "Amc304d" ],
        "provide_rec_pat_amc" => [ ReportTypes::AMC, "Amc304f" ],
        "timely_access_amc" => [ ReportTypes::AMC, "Amc304g" ],
        "provide_sum_pat_amc" => [ ReportTypes::AMC, "Amc304h" ],
        "send_sum_amc" => [ ReportTypes::AMC, "Amc304i" ],
        "image_results_amc" => [ ReportTypes::AMC, "Amc314g1220" ],
        "family_health_history_amc" => [ ReportTypes::AMC, "Amc314g1221" ],
        "electronic_notes_amc" => [ ReportTypes::AMC, "Amc314g1222" ],
        "secure_messaging_amc" => [ ReportTypes::AMC, "Amc314g1219" ],
        "view_download_transmit_amc" => [ ReportTypes::AMC, "Amc314g1214" ],  //Stage 1&2 View Download Transmit
        "cpoe_radiology_amc" => [ ReportTypes::AMC, "Amc304a1" ],   //Stage 2 CPOE Radiology Orders
        "cpoe_proc_orders_amc" => [ ReportTypes::AMC, "Amc304a2" ], //Stage 2 CPOE Procedure Orders
        "cpoe_med_stage2_amc" => [ ReportTypes::AMC, "Amc304a3" ], //Stage 2 CPOE Medication Orders
        "cpoe_med_stage1_amc_alternative" => [ ReportTypes::AMC, "Amc304a3" ], //Stage 1 CPOE Medication Orders. Alternative
        "send_reminder_stage2_amc" => [ ReportTypes::AMC, "Amc304dSTG2" ], //Stage 2 Patient Reminders
        "patient_edu_stage2_amc" => [ ReportTypes::AMC, "Amc302mSTG2" ], //Stage 2 patient education
        "record_vitals_1_stage1_amc" => [ ReportTypes::AMC, "Amc302f1STG1" ],//Stage 1 vitals set1
        "record_vitals_2_stage1_amc" => [ ReportTypes::AMC, "Amc302f2STG1" ],//Stage 1 vitals set2
        "record_vitals_3_stage1_amc" => [ ReportTypes::AMC, "Amc302f3STG1" ],//Stage 1 vitals set3
        "record_vitals_4_stage1_amc" => [ ReportTypes::AMC, "Amc302f4STG1" ],//Stage 1 vitals set4
        "record_vitals_stage2_amc" => [ ReportTypes::AMC, "Amc302fSTG2" ],//Stage 2 vitals
        "provide_sum_pat_stage2_amc" => [ ReportTypes::AMC, "Amc304hSTG2" ], //Stage 2 Clinical Summary
        "vdt_stage2_amc" => [ ReportTypes::AMC, "Amc314g1214STG2" ],  //Stage 1&2 View Download Transmit
        "send_sum_stage1_amc" => [ ReportTypes::AMC, "Amc304iSTG1" ], //Stage 1 Summary of care
        "send_sum_1_stage2_amc" => [ ReportTypes::AMC, "Amc304iSTG1" ], //Stage 2 Summary of care Measure A(Same as Stage1)
        "send_sum_stage2_amc" => [ ReportTypes::AMC, "Amc304iSTG2" ], //Stage 2 Summary of care Measure B
        "send_sum_2015_amc" => [ReportTypes::AMC, "Amc315g7"], // 2015 Summary of Care
        "e_prescribe_stage1_amc" => [ ReportTypes::AMC, "Amc304bSTG1" ],//Stage 1 eRx
        "e_prescribe_1_stage2_amc" => [ ReportTypes::AMC, "Amc304b1STG2" ],//Stage 2 eRx(Controlled Substances)
        "e_prescribe_2_stage2_amc" => [ ReportTypes::AMC, "Amc304b2STG2" ],//Stage 2 eRx(UnControlled Substances)
        "patient_access_amc" => [ReportTypes::AMC, Amc315g2c::class]
    ];
}
