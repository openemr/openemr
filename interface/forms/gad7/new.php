<?php

/**
 * gad-7 form using forms api     new.php    create a new form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ruth Moulton <moulton ruth@muswell.me.uk>
 * @copyright Copyright (c) 2021 ruth moulton <ruth@muswell.me.uk>
 *
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("gad7.inc.php"); // common strings, require_once(globals.php), other includes  etc

use OpenEMR\Common\Csrf\CsrfUtils;    // security module
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\FormActionBarSettings;
use OpenEMR\Common\Forms\Gad7Labels;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

EncounterFormAccess::requireViewAccess(CurrentRequest::get()->query, 'id', 'gad7');

$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');
$labels = new Gad7Labels();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
?>
<html>
<head>
    <title><?php echo text($labels->formTitle); ?> </title>
    <?php Header::setupHeader(); ?>
</head>
<body class="body_top">

<script>
var no_qs = 8; // number of questions in the form
var gad7_score = 0; // total score
var changes_made = false;
</script>

<SCRIPT
  src="<?php echo attr($rootdir . '/forms/gad7/gad7_javasrc.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>">
 </script>

 <script>
// stuff that uses embedded php must go here, not in the include javascript file -
// it must be executed on server side before page is sent to client. included
// javascript is only executed on the client
function create_q8(question, menu){
 // create the 8th question - the second part is italicised. Only displayed if score > 0
    var text = document.createTextNode(jsAttr(<?php echo js_escape($labels->q8); ?>));
    question.appendChild(text);
    var new_line = document.createElement("br"); // second part is in italics
    var ital = document.createElement("i"); /* second part is in italics */
    var question_2 = document.createTextNode(jsAttr(<?php echo js_escape($labels->q8Optional); ?>));
    ital.appendChild(question_2);
    question.name = "eighth";
    question.appendChild(new_line);
    question.appendChild(ital);
// populate the   the menu
     menu.options[0] = new Option ( <?php echo js_escape($labels->default);  ?>, "undef");
     menu.options[1] = new Option ( <?php echo js_escape($labels->not); ?>, "0");
     menu.options[2] = new Option ( <?php echo js_escape($labels->somewhat); ?>, "1");
     menu.options[3] = new Option ( <?php echo js_escape($labels->very); ?>, "2");
     menu.options[4] = new Option ( <?php echo js_escape($labels->extremely);?>, "3");
}
</script>
<form method=post action="<?php echo $rootdir;?>/forms/gad7/save.php?mode=new" name="my_form" onSubmit="return(check_all(true));" >
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
<br></br>
<span><font size=4><?php echo text($labels->formName); ?></font></span>
<br></br>
<input type="Submit" value="<?php echo xla('Save Form'); ?>" style="color: #483D8B" >
 &nbsp &nbsp
 <input type="button" value="<?php echo attr($labels->nosaveExit);?>" onclick="top.restoreSession();check_all(false);return( nosave_exit());" style="color: #483D8B">
<br><br></br>
<span class="text"> <h2><?php echo xlt('How often have you been bothered by the following over the past 2 weeks?'); ?></h2> </span>
<br>
<table><tr>
<td>
<span class="text" ><?php echo xlt('Feeling nervous, anxious, or on edge'); ?></span>
<select name="nervous_score" onchange="update_score(0, my_form.nervous_score.value);">
    <option selected value="undef"><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
<br>
</br>
</tr>
 </table>
<table>
<tr>
<td>
<span class="text" ><?php echo xlt('Not being able to stop or control worrying'); ?></span>
<select name="control_worry_score" onchange="update_score(1, my_form.control_worry_score.value);" >
    <option selected value="undef"><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
<br></br>
</tr>
 </table>
 <table>
 <tr> <td>
<span class=text ><?php echo xlt('Worrying too much about different things'); ?></span>
<select name="worry_score" onchange="update_score(2, my_form.worry_score.value);" >
    <option selected value="undef" ><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
 <br></br>
</tr>
 </table>
<table>
<tr>
<td>
<span class="text" ><?php echo xlt('Trouble relaxing'); ?></span>
 <select name="relax_score" onchange="update_score(3, my_form.relax_score.value);">
 <option selected value="undef" ><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
    <br></br>
</tr>
 </table>
<table>
  <tr>
<td>
<span class="text"><?php echo xlt("Being so restless that it's hard to sit still"); ?></span>
<select name="restless_score" onchange="update_score(4, my_form.restless_score.value);">
 <option selected value="undef" ><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
    <br></br>
</tr>
 </table>
<table>
 <tr>
<td>
<span class="text"><?php echo xlt('Becoming easily annoyed or irritable'); ?></span>
<select name="irritable_score" onchange="update_score(5, my_form.irritable_score.value);">
 <option selected value="undef" ><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
 <br></br>
 </table>
 </tr>
<table>
  <tr>
<td>
<span class="text"><?php echo xlt('Feeling afraid as if something awful might happen'); ?></span>
<select name="fear_score" onchange="update_score(6, my_form.fear_score.value);">
 <option selected value="undef" ><?php echo text($labels->default); ?></option>
    <option value="0"><?php echo text($labels->not); ?></option>
    <option value="1"><?php echo text($labels->several); ?></option>
    <option value="2"><?php echo text($labels->more); ?></option>
    <option value="3"><?php echo text($labels->nearly); ?></option>
    </select>
 <br><br>
</tr>
 </table>
<table  frame = above>
<tr><td>
 <span id="q8_place" class="text"><br></span>
 </table>
 <br></br>
 <SCRIPT>
function  check_all(prod_user) {
   // has each question been answered and save scores
   // if prod_user is true ask user to answer all the questions
    var  flag=false;
    var list='';
    for (i=0; i<(no_qs-1); i++) { // last questionis optional
          if ( !all_answered[i] ){
          list = list+Number(i+1) + ',';
          flag=true;
          }
          else {
            changes_made = true;
            }
    }
    if (flag && prod_user) {
          list[list.length-1] = ' '; /* get rid of trailing comma */
          alert(xl("Please answer all of the questions") + ": " + list + " " + xl("are unanswered"));
           return false;
     }
    return true;
  }
  // warn if about to exit without saving answers - check that's what the user really wants
function nosave_exit() {
var conf = true;
    if (changes_made){
        conf = confirm (<?php echo js_escape($labels->nosaveConfirm) ; ?>);
    }
    if (conf) {
        window.location.href="<?php echo FormActionBarSettings::EXIT_URL; ?>";
    }
    return ( conf );
}
</script>
<table frame=hsides><tr><td>
 <span id="show_gad7_score"><b><?php echo xlt("Total GAD-7 score"); ?>:</b> </td>
 </table>
 <script>
update_score("undef",gad7_score);
 </script>
 <br></br>
 <table>
 <tr><td>
 <input type="Submit" value="<?php echo xla('Save Form'); ?>" style="color: #483D8B">
 &nbsp &nbsp
 <input type="button" value="<?php echo attr($labels->nosaveExit); ?>" onclick="top.restoreSession();check_all(false);return(nosave_exit());" style="color: #483D8B">
 <br><br>
 </table>
</form>
<?php
formFooter();
?>
