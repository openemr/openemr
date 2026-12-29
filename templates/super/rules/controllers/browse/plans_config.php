<?php

/**
 * view/plans_config.php  UI for CDR admin rules plan
 *
 * UI to select or add new plans in plans configuration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jan Jajalla <Jajalla23@gmail.com>
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2014 Jan Jajalla <Jajalla23@gmail.com>
 * @copyright Copyright (c) 2014 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$globals = OEGlobalsBag::getInstance();
$pickerUrl = $globals->getWebRoot() . '/public/js/cdr_rule_picker.js?' . QueryString::build(['v' => $globals->getString('v_js_includes')]);
echo Header::setupAssets(['select2', 'select2-translated'])
    . '<script type="module" src="' . attr($pickerUrl) . '"></script>';
?>
<link rel="stylesheet" href="<?php Common::css_src('cdr-multiselect/plans_config.css') ?>" />

<script>
    $(function () {
        //load plans
        $.post(
            'index.php?action=ajax!getNonCQMPlans'
        ).done(function (data) {
            $.each(data, function (idx, obj) {
                $('<option id="' + jsAttr(obj.plan_id) + '" p_id="' + jsAttr(obj.plan_pid) + '" value="' + jsAttr(obj.plan_id) + '">' + jsText(obj.plan_title) + '</option>').insertAfter('#select_plan').insertBefore('#divider');
            });
        });

        //Change selected plan
        $("#cdr-plans-select").change(function () {
            $loadRules(
                $('#cdr-plans-select').find('option:selected').attr('id'),
                $('#cdr-plans-select').find('option:selected').attr('p_id')
            );
        });

        //Update Plan status
        $("#cdr-status").click(function () {
            // Show the new status only once the server has saved it.
            $togglePlanStatus(window.buttonStatus != "active");
        });

        //Cancel
        $("#cdr-button-cancel").click(function () {
            if (confirm(<?php echo xlj('Are you sure you want to cancel your changes?'); ?>)) {
                $loadRules(
                    $('#cdr-plans-select').find('option:selected').attr('id'),
                    $('#cdr-plans-select').find('option:selected').attr('p_id')
                );
            }
        });

        //Delete Plan
        $("#delete_plan").click(function () {
            if (confirm(<?php echo xlj('Are you sure you want to delete this plan?'); ?>)) {
                var selected_plan = $('#cdr-plans-select').find('option:selected').attr('id');
                var selected_plan_pid = $('#cdr-plans-select').find('option:selected').attr('p_id');

                $("body").addClass("loading");

                $.ajax({
                    type: 'POST', headers: {'X-CSRF-Token': top.csrf_token_js},
                    url: 'index.php?action=ajax!deletePlan&plan_id=' + encodeURIComponent(selected_plan)
                    + '&plan_pid=' + encodeURIComponent(selected_plan_pid)
                }).done(function (resp) {
                    $("body").removeClass("loading");
                    location.reload();
                }).fail(function (jqXHR, textStatus) {
                    console.log(textStatus);
                    alert(<?php echo xlj('Error while deleting the plan'); ?>);
                    $("body").removeClass("loading");
                });
            }
        });

        //Submit Changes
        $("#cdr-button-submit").click(function () {
            var plan_id = $('#cdr-plans-select').find('option:selected').attr('id');
            var plan_name = $('#cdr-plans-select').find('option:selected').text();
            var is_new_plan = false;

            if (plan_id == 'add_new_plan') {
                //reset
                $('#new_plan_name').css({
                    'border-color': '',
                    'border-width': ''
                });

                plan_name = $("#new_plan_name").val();
                is_new_plan = true;
            }

            const ruleChanges = window.cdrRulePicker.getChanges(document.getElementById('cdr_rules'));

            //Validate
            if (ruleChanges.added.length === 0 && ruleChanges.removed.length === 0) {
                alert(<?php echo xlj('No Changes Detected'); ?>);
                return;
            } else if (is_new_plan && plan_name.length == 0) {
                alert(<?php echo xlj('Plan Name Missing'); ?>);
                $('#new_plan_name').css({
                    'border-color': 'red',
                    'border-width': '3px'
                });
                $('#new_plan_name').focus();
                return;
            }

            $("body").addClass("loading");

            var postData =
                {
                    "plan_id": plan_id,
                    "added_rules": ruleChanges.added,
                    "removed_rules": ruleChanges.removed,
                    "plan_name": plan_name
                }
            var dataString = JSON.stringify(postData);

            $.ajax({type: 'POST', headers: {'X-CSRF-Token': top.csrf_token_js},
                url: 'index.php?action=ajax!commitChanges',
                data: dataString}).done(function (obj) {
                if (obj.status_code == '000') {
                    //Success
                    if (is_new_plan) {
                        $('<option id="' + jsAttr(obj.plan_id) + '" value="' + jsAttr(obj.plan_id) + '">' + jsText(obj.plan_title) + '</option>').insertAfter('#select_plan').insertBefore('#divider').prop('selected', $('#cdr-plans-select').val() === 'add_new_plan');
                        plan_id = obj.plan_id;

                        alert(<?php echo xlj('Plan Added Successfully'); ?>);

                    } else {
                        alert(<?php echo xlj('Plan Updated Successfully'); ?>);
                    }

                    // Leave the page alone if another plan was selected while this one saved.
                    if ($('#cdr-plans-select').find('option:selected').attr('id') === plan_id) {
                        $loadRules(plan_id, 0);
                        return;
                    }
                } else if (obj.status_code == '001') {
                    alert(<?php echo xlj('Unknown Error'); ?>);

                } else if (obj.status_code == '002') {
                    alert(<?php echo xlj('Plan Name Already Taken'); ?>);
                    $('#new_plan_name').css({
                        'border-color': 'red',
                        'border-width': '3px'
                    });
                    $('#new_plan_name').focus();
                } else {
                    //Error
                    console.log(obj.status_message);
                    if (is_new_plan) {
                        alert(<?php echo xlj('Error while adding new plan'); ?>);
                    } else {
                        alert(<?php echo xlj('Error while updating the plan'); ?>);
                    }
                }

                $("body").removeClass("loading");
            }).fail(function (jqXHR, textStatus) {
                console.log(textStatus);
                if (is_new_plan) {
                    alert(<?php echo xlj('Error while adding new plan'); ?>);
                } else {
                    alert(<?php echo xlj('Error while updating the plan'); ?>);
                }

                $("body").removeClass("loading");
            });
        });
    });

    $loadRules = function (selected_plan, selected_plan_pid) {
        const container = document.getElementById('cdr_rules');
        const isLatest = window.cdrRulePicker.startLoad(container);
        $('#new_plan_container').empty();

        if (selected_plan != 'select_plan') {
            $("body").addClass("loading");

            $("#cdr_hide_show-div").show();
            $("#delete_plan").show();
            $("#plan_status_div").show();

            if (selected_plan == 'add_new_plan') {
                $("#delete_plan").hide();
                $("#plan_status_div").hide();
                $newPlan();

            } else {
                $loadPlanStatus(selected_plan, selected_plan_pid, isLatest);
            }

            $.post(
                'index.php?action=ajax!getRulesInAndNotInPlan&plan_id=' + encodeURIComponent(selected_plan)
            ).done(function (data) {
                if (isLatest()) { window.cdrRulePicker.mount(container, data); }
            }).fail(function (jqXHR, textStatus) { if (isLatest()) { $reportError(jqXHR, textStatus); } }).always(function () {
                if (isLatest()) { $("body").removeClass("loading"); }
            });
        } else {
            $("body").removeClass("loading");
            $("#cdr_hide_show-div").hide();
            $("#delete_plan").hide();
        }
    }

    $reportError = function (jqXHR, textStatus) {
        console.log(textStatus);
        alert(<?php echo xlj('Error'); ?>);
    }

    $loadPlanStatus = function (selected_plan, selected_plan_pid, isLatest) {
        $.post(
            'index.php?action=ajax!getPlanStatus&plan_id=' + encodeURIComponent(selected_plan)
            + '&plan_pid=' + encodeURIComponent(selected_plan_pid)
        ).done(function (obj) {
            if (isLatest()) {
                if (obj.is_plan_active) { $activatePlan(); } else { $deactivatePlan(); }
            }
        }).fail(function (jqXHR, textStatus) { if (isLatest()) { $reportError(jqXHR, textStatus); } });
    }

    $newPlan = function () {
        $('#new_plan_container').append('<label>' + jsText(<?php echo xlj('Plan Name'); ?>) + ': </label>').append('<input class="col-4 form-control ml-1" id="new_plan_name" type="text" name="new_plan_name" />');

        $("#cdr-rules_cont").removeClass("overlay");
    }

    $togglePlanStatus = function (isActive) {
        var selected_plan = $('#cdr-plans-select').find('option:selected').attr('id');
        var selected_plan_pid = $('#cdr-plans-select').find('option:selected').attr('p_id');
        var action = 'activate';

        if (!isActive) {
            action = 'deactivate';
        }

        var postToggle =
            {
                "selected_plan": selected_plan,
                "plan_pid": selected_plan_pid,
                "plan_status": action
            }
        var dataStringToggle = JSON.stringify(postToggle);

        $.ajax({type: 'POST', headers: {'X-CSRF-Token': top.csrf_token_js},
            url: 'index.php?action=ajax!togglePlanStatus',
            data: dataStringToggle}).done(function (obj) {
            if (obj == '007') {
                // Leave the page alone if another plan was selected while this one saved.
                if ($('#cdr-plans-select').find('option:selected').attr('id') === selected_plan) {
                    if (isActive) { $activatePlan(); } else { $deactivatePlan(); }
                }
                alert(<?php echo xlj('Plan Status Changed'); ?>);
            }
            if (obj == '002') {
                alert(<?php echo xlj('Plan Status Failed to Change'); ?>);
            }
        }).fail($reportError);
    }

    $activatePlan = function () {
        $("#plan-status-label").text(jsText(<?php echo xlj('Status'); ?>) + ': ' + jsText(<?php echo xlj('Active{{Plan}}'); ?>));
        window.buttonStatus = "active";
        $("#cdr-status").removeAttr("disabled");
        $("#cdr-status").text(jsText(<?php echo xlj('Deactivate'); ?>));

        $("#cdr-rules_cont").removeClass("overlay");
    }

    $deactivatePlan = function () {
        $("#plan-status-label").text(jsText(<?php echo xlj('Status'); ?>) + ': ' + jsText(<?php echo xlj('Inactive'); ?>));
        window.buttonStatus = "inactive";
        $("#cdr-status").removeAttr("disabled");
        $("#cdr-status").text(jsText(<?php echo xlj('Activate'); ?>));

        $("#cdr-rules_cont").addClass("overlay");
    }

</script>

<div class="cdr-mappings col-12">
    <br />
    <header class="title"><?php echo xlt('View Plan Rules'); ?>
        <a href="index.php?action=browse!list" class="btn btn-primary btn-back mx-auto" onclick="top.restoreSession();"><?php echo xlt('Back'); ?></a>
    </header>
    <hr />
    <div id="cdr_mappings_form-div" class="cdr-form">
        <div class="cdr-plans input-group">
            <label><?php echo xlt('Plan') . ':'; ?></label>
            <select id="cdr-plans-select" name="cdr-plans-select" class="cdr-plans-select-class col-4 form-control ml-1 mb-2">
                <option id="select_plan" value="select_plan">- <?php echo xlt('Select Plan'); ?> -</option>
                <option id="divider" class="divider" value="divider" disabled></option>
                <option id="add_new_plan" value="add_new_plan"><?php echo xlt('Add New Plan'); ?></option>
            </select>
            <span class="ml-1">
                <button title="<?php echo xla('Delete Plan'); ?>" id="delete_plan" class="btn btn-outline-danger delete_button mt-2" type="button" style="display: none;"></button>
            </span>
        </div>
        <div id="new_plan_container" class="input-group"></div>
        <div id="cdr_hide_show-div" style="display: none;">
            <div id="plan_status_div" class="plan-status_div mt-2">
                <label id='plan-status-label'><?php echo xlt('Status') . ':'; ?></label>
                <button id='cdr-status' class="btn btn-sm btn-primary" disabled><?php echo xlt('Activate'); ?></button>
            </div>
            <br />
            <div id="cdr-rules_cont">
                <div id="cdr_rules" class="cdr-rules-class" data-add-all="<?php echo xla('Add all rules to plan'); ?>" data-remove-all="<?php echo xla('Remove all rules from plan'); ?>" data-count-label="<?php echo xla('rules already in plan'); ?>"></div>
                <div id="cdr_buttons_div" class="cdr-buttons-class btn-group my-1">
                    <button id='cdr-button-cancel' class="btn btn-secondary"><?php echo xlt('Cancel'); ?></button>
                    <button id='cdr-button-submit' class="btn btn-primary"><?php echo xlt('Submit'); ?></button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal"></div>
