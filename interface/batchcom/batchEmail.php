<?php

/**
 * Batch Email processor, included from batchcom
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  cfapress
 * @author  Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @copyright Copyright (c) 2008 cfapress
 * @copyright Copyright (c) 2017 Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// create file header.
// menu for fields could be added in the future
require_once("../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Services\Email\MyMailer;

// This script is meant to be required from batchcom.php, which sets $res
// (the SQL result of the patient query). Direct access has nothing to send.
if (!isset($res)) {
    require_once(__DIR__ . '/batchcom.php');
    exit;
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$m_error = false;
$m_error_count = 0;

?>
<html>
<head>
    <title><?php echo xlt('Email Notification Report'); ?></title>
    <?php Header::setupHeader(); ?>
</head>
<body class="body_top container">
<header class="row">
    <?php require_once("batch_navigation.php");?>
    <h1 class="col-md-12">
        <a href="batchcom.php"><?php echo xlt('Batch Communication Tool')?></a>
        <small><?php echo xlt('Email Notification Report'); ?></small>
    </h1>
</header>
<main class="row mx-4">
    <ul class="col-md-12">
        <?php
        $email_sender = $_POST['email_sender'];
        if (!is_string($email_sender)) {
            $email_sender = '';
        }
        $sent_by = $session->get('authUserID');

        while ($row = sqlFetchArray($res)) {
            // prepare text for ***NAME*** tag
            $pt_name = $row['title'] . ' ' . $row['fname'] . ' ' . $row['lname'];
            $pt_email = $row['email'];

            $email_subject = $_POST['email_subject'];
            $email_body = $_POST['email_body'];
            $email_subject = preg_replace('/\*{3}NAME\*{3}/', $pt_name, (string) $email_subject);
            $email_body = preg_replace('/\*{3}NAME\*{3}/', $pt_name, (string) $email_body);

            $mail = new MyMailer();
            $mail->setFrom($email_sender);
            $mail->addReplyTo($email_sender);
            $mail->addAddress((string) $pt_email, $pt_name);
            $mail->Subject = (string) $email_subject;
            $mail->Body = (string) $email_body;
            if ($mail->send()) {
                echo "<li>" . xlt('Email sent to') . ": " . text($pt_name) . " , " . text($pt_email) . "</li>";
            } else {
                $m_error = true;
                $m_error_count++;
            }
        }
        ?>
    </ul>
    <?php
    if ($m_error) {
        echo '<div class="alert alert-danger">' . xlt('Could not send email due to a server problem.') . ' ' . text((string) $m_error_count) . ' ' . xlt('emails not sent') . '</div>';
    }
    ?>
</main>
</body>
</html>
