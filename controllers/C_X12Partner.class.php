<?php

/**
 * controller class for x-12 partner screen
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\X12Partner;
use OpenEMR\Billing\X12Receive\ReceivePartnerRepository;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;

class X12PartnerController extends Controller
{
    public $providers;
    /** @var X12Partner[] */
    public $x12_partners;

    public function __construct()
    {
        parent::__construct();
        $this->x12_partners = [];
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->assign("CURRENT_ACTION", OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=x12_partner&");
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
    }

    public function default_action(): string
    {
        return $this->list_action();
    }

    public function edit_action($id = "", $x_obj = null)
    {
        if ($x_obj instanceof X12Partner) {
            $this->x12_partners[0] = $x_obj;
        } elseif (is_numeric($id)) {
            $this->x12_partners[0] = new X12Partner($id);
        } else {
            $this->x12_partners[0] = new X12Partner();
        }

        // If we have an SFTP password set, decrypt it
        $sftpPass = $this->x12_partners[0]->get_x12_sftp_pass();
        if ($sftpPass) {
            $cryptoGen = ServiceContainer::getCrypto();
            $this->x12_partners[0]->set_x12_sftp_pass($cryptoGen->decryptFromDatabase(is_string($sftpPass) ? $sftpPass : null));
        }

        // Same for the claim status API client secret; a secret saved before it was encrypted reads as is.
        // One that can't be decrypted shows as empty, so it can be entered and saved again.
        $clientSecret = $this->x12_partners[0]->get_x12_client_secret();
        if ($clientSecret !== null) {
            try {
                $clientSecret = ServiceContainer::getCrypto()->decryptFromDatabase($clientSecret);
            } catch (CryptoGenException) {
                $clientSecret = '';
            }
            $this->x12_partners[0]->set_x12_client_secret($clientSecret);
        }

        $this->assign("partner", $this->x12_partners[0]);
        $this->assign("auto_post_users", (new ReceivePartnerRepository())->autoPostUserChoices(
            $this->x12_partners[0]->get_x12_era_auto_post_user()
        ));
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "x12_partners/" . $this->template_mod . "_edit.html");
    }

    public function list_action(): string
    {
        $x = new X12Partner();
        $this->assign("partners", $x->x12_partner_factory());
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "x12_partners/" . $this->template_mod . "_list.html");
    }


    public function edit_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $this->x12_partners[0] = is_numeric($_POST['id']) ? new X12Partner($_POST['id']) : new X12Partner();

        parent::populate_object($this->x12_partners[0]);

        // If we are setting the SFTP password, encrypt it
        if (!empty($_POST['x12_sftp_pass'])) {
            $cryptoGen = ServiceContainer::getCrypto();
            $currentPass = $this->x12_partners[0]->x12_sftp_pass;
            $this->x12_partners[0]->x12_sftp_pass = $cryptoGen->encryptForDatabase(is_string($currentPass) ? $currentPass : null);
        }

        $savingPartner = $this->x12_partners[0];
        if ($savingPartner instanceof X12Partner && CurrentRequest::get()->request->getString('x12_client_secret') !== '') {
            $savingPartner->x12_client_secret = ServiceContainer::getCrypto()->encryptForDatabase($savingPartner->x12_client_secret);
        }

        // Reject sender/receiver IDs over 15 characters. ISA06 and ISA08 are
        // fixed at 15 characters (AN 15/15); an oversized value would shift
        // the ISA separators and make the interchange unparsable. Do not
        // truncate: a truncated ID would send the wrong value to the payer.
        $partner = $this->x12_partners[0];
        if ($partner instanceof X12Partner) {
            $idError = $this->x12IdLengthError($partner);
            if ($idError !== null) {
                $this->assign("ERROR", $idError);
                $this->_state = false;
                return $this->edit_action(null, $partner);
            }
        }

        $this->x12_partners[0]->persist();
        // persist() skips empty fields, so a receive folder that was emptied is cleared here.
        $savedPartner = $this->x12_partners[0];
        $partnerId = $savedPartner instanceof X12Partner ? $savedPartner->get_id() : null;
        if (is_numeric($partnerId)) {
            (new ReceivePartnerRepository())->clearFolders(
                (int) $partnerId,
                ReceivePartnerRepository::emptiedFolderColumns(CurrentRequest::get()->request->all())
            );
        }
        // insurance numbers need to be repopulated so that insurance_company_name receives a value
        $this->x12_partners[0]->populate();

        $_POST['process'] = "";
        $this->_state = false;
        header('Location:' . OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=x12_partner&sub_action=list");// Z&H
    }

    /**
     * ISA06 and ISA08 are AN 15/15. The ISA is fixed at 106 characters so a
     * receiver can locate the separators by position; an oversized ID shifts
     * them and the interchange cannot be parsed. The ID is rejected, never
     * truncated, because a truncated ID would send the wrong value.
     *
     * @return string|null translated error, or null when both IDs fit in 15 characters
     */
    private function x12IdLengthError(X12Partner $partner): ?string
    {
        $senderId = $partner->get_x12_sender_id();
        $receiverId = $partner->get_x12_receiver_id();
        if ((is_string($senderId) && strlen($senderId) > 15) || (is_string($receiverId) && strlen($receiverId) > 15)) {
            return xl("Sender ID and Receiver ID must be 15 characters or fewer. Please shorten the value and try again.");
        }
        return null;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(X12PartnerController::class, 'C_X12Partner');
