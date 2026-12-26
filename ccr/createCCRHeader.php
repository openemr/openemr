<?php

/**
 * CCR Script.
 *
 * @package   OpenEMR
 * @author    Garden State Health Systems <http://www.gshsys.com/>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010 Garden State Health Systems <http://www.gshsys.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;

global $pid;

/**
 * @var \DOMDocument $ccr (created in createCCR.php)
 * @var \DOMDocument $e_ccr (created in createCCR.php)
 */
           $e_ccrDocObjID = $ccr->createElement('CCRDocumentObjectID', ServiceContainer::getUuidFactory()->uuid4()->toString());
           $e_ccr->appendChild($e_ccrDocObjID);

           $e_Language = $ccr->createElement('Language');
           $e_ccr->appendChild($e_Language);

           $e_Text = $ccr->createElement('Text', 'English');
           $e_Language->appendChild($e_Text);

           $e_Version = $ccr->createElement('Version', 'V1.0');
           $e_ccr->appendChild($e_Version);

           $e_dateTime = $ccr->createElement('DateTime');
           $e_ccr->appendChild($e_dateTime);

           $e_ExactDateTime = $ccr->createElement('ExactDateTime', date('Y-m-d\TH:i:s\Z'));
           $e_dateTime->appendChild($e_ExactDateTime);

           $e_patient = $ccr->createElement('Patient');
           $e_ccr->appendChild($e_patient);

           //$e_ActorID = $ccr->createElement('ActorID', $row['patient_id']);
           $e_ActorID = $ccr->createElement('ActorID', 'A1234'); // This value and ActorID in createCCRActor.php should be same.
           $e_patient->appendChild($e_ActorID);

           //Header From:
           $e_From = $ccr->createElement('From');
           $e_ccr->appendChild($e_From);

           $e_ActorLink = $ccr->createElement('ActorLink');
           $e_From->appendChild($e_ActorLink);

           $e_ActorID = $ccr->createElement('ActorID', $authorID);
           $e_ActorLink->appendChild($e_ActorID);

           $e_ActorRole = $ccr->createElement('ActorRole');
           $e_ActorLink->appendChild($e_ActorRole);

           $e_Text = $ccr->createElement('Text', 'author');
           $e_ActorRole->appendChild($e_Text);

           //Header To:
           $e_To = $ccr->createElement('To');
           $e_ccr->appendChild($e_To);

           $e_ActorLink = $ccr->createElement('ActorLink');
           $e_To->appendChild($e_ActorLink);

           //$e_ActorID = $ccr->createElement('ActorID', $row['patient_id']);
           $e_ActorID = $ccr->createElement('ActorID', 'A1234');
           $e_ActorLink->appendChild($e_ActorID);

           $e_ActorRole = $ccr->createElement('ActorRole');
           $e_ActorLink->appendChild($e_ActorRole);

           $e_Text = $ccr->createElement('Text', 'patient');
           $e_ActorRole->appendChild($e_Text);

           //Header Purpose:
           $e_Purpose = $ccr->createElement('Purpose');
           $e_ccr->appendChild($e_Purpose);

           $e_Description = $ccr->createElement('Description');
           $e_Purpose->appendChild($e_Description);

           $e_Text = $ccr->createElement('Text', 'Summary of patient information');
           $e_Description->appendChild($e_Text);
