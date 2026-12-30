<?php

/**
 * TransmitProperties class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Kofi Appiah <kkappiah@medsov.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016-2026 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2023 omega systems group international <info@omegasystemsgroup.com>
 * @copyright Copyright (c) 2024-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule\Services;

use Composer\Pcre\Preg;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\ValueObjects\PhoneNumber;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FacilityService;

class TransmitProperties
{
    public $errors;
    private $payload;
    private $patient;
    private $provider_email;
    private $provider_pass;
    private $locid;
    private $vitals;
    private $cryptoGen;
    private $pharmacy;
    private mixed $responsibleParty;
    public mixed $wenoLocation;

    public function setWenoLocation(mixed $wenoLocation): TransmitProperties
    {
        $this->wenoLocation = $wenoLocation;
        return $this;
    }

    public function getWenoLocation(): mixed
    {
        return $this->wenoLocation;
    }

    public function __construct($returnFlag = false)
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->wenoLocation = CurrentRequest::get()->query->getString('location');
        $this->setWenoLocation($this->wenoLocation);
        $this->errors = ['errors' => '', 'warnings' => '', 'info' => '', 'string' => ''];
        // Fail early, as before, when the session has no CSRF key.
        CsrfUtils::collectCsrfToken(session: $session);
        $this->cryptoGen = ServiceContainer::getCrypto();
        $wenoProviderID = $this->getWenoProviderID();
        $ncpdp = $this->getPharmacy();
        $this->vitals = $this->getVitals();
        $this->patient = $this->getPatientInfo();
        $this->provider_email = $this->getProviderEmail();
        $this->provider_pass = $this->getProviderPassword();
        $this->locid = !empty($this->wenoLocation) ? $this->getFacilityForWenoId() : $this->getFacilityInfo();
        $this->pharmacy = $this->getPharmacy();
        $subscriber = $this->getSubscriber();
        // check if patient is under 19 years old
        $this->responsibleParty = '';
        if (self::getAge($this->patient['dob']) < 19) {
            $this->responsibleParty = $this->getResponsibleParty();
        }
        $encounter = $this->getEncounter();
        // Check every value a getter may have filled with a REQED, WARNS or
        // INFO message. The order sets the order of the messages shown.
        $this->errors = $this->collectErrors([
            $this->patient,
            $this->provider_email,
            $this->provider_pass,
            $this->locid,
            $this->vitals,
            $subscriber,
            $ncpdp,
            $this->pharmacy,
            $encounter,
            $wenoProviderID,
            $this->responsibleParty,
            $this->wenoLocation,
        ]);
        if (!empty($this->errors['errors'])) {
            // let's not create payload if there are errors.
            // nip it here so to speak.
            if ($returnFlag) {
                return;
            }
            self::echoError($this->errors);
        } elseif ($returnFlag) {
            return;
        }
        // validated so create json object
        $this->payload = $this->createJsonObject();
    }

    public function parseExternalId($external_id): mixed
    {
        $match = explode(":", (string) $external_id);
        if (count($match) > 1) {
            $external_id = $match;
        }
        return $external_id;
    }

    public function isJson($value): bool
    {
        return is_string($value) && json_decode($value) !== null && (json_last_error() == JSON_ERROR_NONE);
    }

    public function getPayload(): false|string
    {
        return $this->payload;
    }

    /**
     * Generate a list of errors, warnings and info messages.
     * Messages are translated where they are created and escaped here.
     *
     * @return string[]
     */
    public function checkErrors($obj): array
    {
        if (!is_object($obj)) {
            return self::buildErrorList([], 0);
        }
        $values = get_object_vars($obj);
        unset($values['errors']);
        return $this->collectErrors(array_values($values));
    }

    /**
     * Build the error list from values the getters returned, for the signed-in user.
     *
     * @param list<mixed> $values
     * @return array{errors: string, warnings: string, info: string, string: string}
     */
    private function collectErrors(array $values): array
    {
        $authUserID = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUserID');
        return self::buildErrorList($values, is_int($authUserID) || is_string($authUserID) ? $authUserID : 0);
    }

    /**
     * Sort the REQED, WARNS and INFO messages found in the values into errors,
     * warnings and info. A value is a message string or an array of them; any
     * other value, and any string without a marker, is skipped. A repeated
     * message is listed once.
     *
     * @param list<mixed> $values
     * @return array{errors: string, warnings: string, info: string, string: string}
     */
    public static function buildErrorList(array $values, int|string $authUserID): array
    {
        $error = ['errors' => '', 'warnings' => '', 'info' => '', 'string' => ''];
        // An integer ID is already a valid JavaScript literal.
        $uid = is_int($authUserID) ? $authUserID : attr_js($authUserID);
        foreach ($values as $value) {
            if (is_string($value)) {
                $messages = [$value];
            } elseif (is_array($value)) {
                $messages = $value;
            } else {
                continue;
            }
            foreach ($messages as $message) {
                if (!is_string($message)) {
                    continue;
                }
                if (str_contains($message, 'REQED')) {
                    $type = 'errors';
                } elseif (str_contains($message, 'WARNS')) {
                    $type = 'warnings';
                } elseif (str_contains($message, 'INFO')) {
                    $type = 'info';
                } else {
                    continue;
                }
                // The {action} tag names the dialog that fixes the problem.
                $action = '';
                if (Preg::match('/{([^}]*)}/', $message, $matches)) {
                    $action = $matches[1];
                    $message = str_replace('{' . $action . '}', '', $message);
                }
                $message = text($message);
                if (!str_contains($error[$type], $message)) {
                    $actionJs = attr_js($action);
                    $error[$type] .= "<i onclick='renderDialog($actionJs, $uid, event)' role='button' class='fas fa-pen text-warning mx-1'></i>" . $message . '<br>';
                }
            }
        }
        $error['string'] = $error['errors'] . $error['warnings'] . $error['info'];

        return $error;
    }

    public function createJsonObject(): false|string
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // default is testing mode
        $testing = OEGlobalsBag::getInstance()->has('weno_rx_enable_test');
        $mode = $testing ? 'Y' : 'N';
        $gender = $this->patient['sex'];
        $heightDate = explode(" ", $this->vitals['date'] ?? '');
        $phonePrimary = self::nationalDigits($this->patient['phone_cell'] ?? '');
        $age = self::getAge($this->patient['dob']);
        // create json array
        $wenObj = [];
        $wenObj['UserEmail'] = $this->provider_email['email'];
        $wenObj['MD5Password'] = md5((string) $this->provider_pass);
        $wenObj['LocationID'] = $this->locid['weno_id'];
        $wenObj['TestPatient'] = $mode;
        $wenObj['PatientType'] = 'Human';
        $wenObj['OrgPatientID'] = $this->patient['pid'] . ":" . ($session->get('authUserID') ?? 0);
        $wenObj['LastName'] = $this->patient['lname'];

        $wenObj['FirstName'] = $this->patient['fname'];
        $wenObj['Gender'] = $gender[0];
        $wenObj['DateOfBirth'] = $this->patient['dob'];
        $wenObj['AddressLine1'] = $this->patient['street'];
        $wenObj['City'] = $this->patient['city'];
        $wenObj['State'] = $this->patient['state'];
        $wenObj['PostalCode'] = $this->patient['postal_code'];
        $wenObj['CountryCode'] = "US";
        $wenObj['PrimaryPhone'] = $phonePrimary;
        $wenObj['SupportsSMS'] = 'Y';

        if ($age < 19) {
            $wenObj['PatientHeight'] = substr($this->vitals['height'] ?? '', 0, -3);
            $wenObj['PatientWeight'] = substr($this->vitals['weight'] ?? '', 0, -3);
            $wenObj['HeightWeightObservationDate'] = $heightDate[0];
        } elseif (!empty($this->vitals['height'] ?? '') && !empty($this->vitals['weight'] ?? '')) { // may as well send
            $wenObj['PatientHeight'] = substr($this->vitals['height'] ?? '', 0, -3);
            $wenObj['PatientWeight'] = substr($this->vitals['weight'] ?? '', 0, -3);
            $wenObj['HeightWeightObservationDate'] = $heightDate[0];
        }
        $wenObj["ResponsiblePartySameAsPatient"] = $age < 19 ? 'N' : 'Y';
        if ($age < 19 && !empty($this->responsibleParty)) {
            $wenObj['ResponsiblePartyLastName'] = $this->responsibleParty['ResponsiblePartyLastName'];
            $wenObj['ResponsiblePartyFirstName'] = $this->responsibleParty['ResponsiblePartyFirstName'];
            $wenObj['ResponsiblePartyAddressLine1'] = $this->responsibleParty['ResponsiblePartyAddressLine1'];
            if (!empty(($this->responsibleParty['ResponsiblePartyAddressLine2'] ?? ''))) {
                $wenObj['ResponsiblePartyAddressLine2'] = $this->responsibleParty['ResponsiblePartyAddressLine2'];
            }
            $wenObj['ResponsiblePartyCity'] = $this->responsibleParty['ResponsiblePartyCity'];
            $wenObj['ResponsiblePartyState'] = $this->responsibleParty['ResponsiblePartyState'];
            $wenObj['ResponsiblePartyPostalCode'] = $this->responsibleParty['ResponsiblePartyPostalCode'];
            $wenObj['ResponsiblePartyCountryCode'] = 'US';
            $wenObj['ResponsiblePartyPrimaryPhone'] = self::nationalDigits($this->responsibleParty['ResponsiblePartyPrimaryPhone'] ?? '');
        }
        $wenObj['PatientLocation'] = "Home";

        $wenObj['PrimaryPharmacyNCPCP'] = $this->pharmacy['primary'];
        if (!empty($this->pharmacy['alternate'])) {
            $wenObj['AlternativePharmacyNCPCP'] = $this->pharmacy['alternate'];
        }

        return json_encode($wenObj);
    }

    private function getResponsibleParty(): mixed
    {
        $guardian = <<<SQL
            SELECT guardiansname AS ResponsiblePartyLastName,
                   guardiansname AS ResponsiblePartyFirstName,
                   guardianaddress AS ResponsiblePartyAddressLine1,
                   guardianpostalcode AS ResponsiblePartyPostalCode,
                   guardiancity AS ResponsiblePartyCity,
                   guardianstate AS ResponsiblePartyState,
                   guardianphone AS ResponsiblePartyPrimaryPhone
              FROM patient_data
             WHERE pid = ?;
        SQL;

        $insurance = <<<SQL
        select subscriber_lname AS ResponsiblePartyLastName,
               subscriber_fname AS ResponsiblePartyFirstName,
               subscriber_street AS ResponsiblePartyAddressLine1,
               subscriber_postal_code AS ResponsiblePartyPostalCode,
               subscriber_city AS ResponsiblePartyCity,
               subscriber_state AS ResponsiblePartyState,
               subscriber_phone AS ResponsiblePartyPrimaryPhone,
               subscriber_street_line_2 AS ResponsiblePartyAddressLine2
          FROM insurance_data
         WHERE pid = ?
           AND subscriber_relationship > ''
           AND subscriber_relationship != 'self'
           AND type = 'primary'
        SQL;

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $relation = sqlQuery($guardian, [$session->get('pid')]);
        // if no guardian then check for primary insurance subscriber
        if (empty($relation['ResponsiblePartyLastName'])) {
            $relation = sqlQuery($insurance, [$session->get('pid')]);
        }
        if (empty($relation)) {
            return 'REQED:{demographics}' . xl("Patient is under 19 years old. A Responsible Party is required. From the Patient Chart select Demographics Primary Insurance or Guardian to add a person.");
        }
        if (empty($relation['ResponsiblePartyPostalCode']) || empty($relation['ResponsiblePartyAddressLine1']) || empty($relation['ResponsiblePartyCity'])) {
            return 'REQED:{demographics}' . xl("Responsible Party Zip, Street and or City Missing, From the Patient Chart select Demographics Primary Insurance or Guardian to add or edit a person.");
        }

        return $relation;
    }

    /**
     * The 10-digit national number Weno expects, or '' when the phone does
     * not parse as a possible number. The query rows hold strings or null.
     */
    private static function nationalDigits(mixed $phone): string
    {
        $parsed = is_string($phone) ? PhoneNumber::tryParse($phone) : null;
        return $parsed?->isPossible() ? ($parsed->getNationalDigits() ?? '') : '';
    }

    public static function getAge($dob, $as_of = ''): string
    {
        if (empty($as_of)) {
            $as_of = date('Y-m-d');
        }
        $a1 = explode('-', substr((string) $dob, 0, 10));
        $a2 = explode('-', substr((string) $as_of, 0, 10));
        $age = (int)$a2[0] - (int)$a1[0];
        if ($a2[1] < $a1[1] || ($a2[1] == $a1[1] && $a2[2] < $a1[2])) {
            --$age;
        }

        return $age;
    }

    public function getProviderEmail(): array|string
    {
        $provider_info = ['email' => (OEGlobalsBag::getInstance()->get('weno_provider_email') ?? '')];
        if (empty($provider_info['email'])) {
            return "REQED:{user_settings}" . (xl('Weno Prescriber Email is missing. Go to User Settings Weno Tab and enter your Weno User Email'));
        }

        return $provider_info;
    }

    public function getFacilityInfo(): array|null|false
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // is user logged into a facility
        $facilityId = $session->get('facilityId');
        if (!empty($facilityId)) {
            $locId = sqlQuery("select name, street, city, state, postal_code, phone, fax, weno_id from facility where weno_id > '' and id = ?", [$facilityId]);
        } else {
            // from users facility
            $facilityService = new FacilityService();
            $locId = $facilityService->getFacilityForUser($session->get('authUserID') ?? '');
        }

        if (empty($locId['weno_id'] ?? '')) {
            if (!empty($locId['id'])) {
                // weno_id is not set in service so at least we have their facility id
                // so we'll look if it's set there anyway. Bottom line is get users default facility.
                $default_facility = sqlQuery("SELECT name, street, city, state, postal_code, phone, fax, weno_id from facility where weno_id > '' and `id` = ? limit 1", [$locId['id']]);
            }
            if (empty($default_facility['weno_id'] ?? '')) {
                // if no default for user then get the first facility location id as default
                $default_facility = sqlQuery("SELECT name, street, city, state, postal_code, phone, fax, weno_id from facility where weno_id > '' order by id limit 1");
            }
            if (empty($default_facility['weno_id'])) {
                // still no joy so let user know and get it set!
                $default_facility['error'] = "REQED:{weno_manage}" . xl('Facility ID is missing. From Admin select Weno eRx Tools then Weno eRx Service Setup. Enter the Weno Location ID of your facility');
            }
            return $default_facility;
        }

        return $locId;
    }

    public function getFacilityForWenoId()
    {
        $record = [];
        return sqlQuery("SELECT * from facility where weno_id = ? limit 1", [$this->wenoLocation]);
    }

    private function getPatientInfo(): mixed
    {
        // Get patient data if in an encounter
        // Since the transmitProperties is called in the logproperties
        // need to check to see if in an encounter or not. Patient data is not required to view the Weno log

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $patient = sqlQuery("select title, fname, lname, mname, street, state, city, email, phone_cell, phone_home, postal_code, dob, sex, pid from patient_data where pid=?", [$session->get('pid')]);
        if (empty($patient['fname'])) {
            $patient['fname'] = "REQED:{demographics}" . xl("First Name Missing, From the Patient Chart select Demographics select Who.");
        }
        if (empty($patient['lname'])) {
            $patient['lname'] = "REQED:{demographics}" . xl("Last Name Missing, From the Patient Chart select Demographics select Who.");
        }
        if (empty($patient['dob'])) {
            $patient['dob'] = "REQED:{demographics}" . xl("Date of Birth Missing, From the Patient Chart select Demographics select Who.");
        }
        if (empty($patient['sex'])) {
            $patient['sex'] = "REQED:{demographics}" . xl("Gender Missing, From the Patient Chart select Demographics select Who.");
        }
        if (empty($patient['postal_code'])) {
            $patient['postal_code'] = "REQED:{demographics}" . xl("Zip Code Missing, From the Patient Chart select Demographics select Contact select Postal Code.");
        }
        if (empty($patient['street'])) {
            $patient['street'] = "REQED:{demographics}" . xl("Street Address Missing, From the Patient Chart select Demographics select Contact.");
        }
        if (empty($patient['city'])) {
            $patient['city'] = "REQED:{demographics}" . xl("City Missing, From the Patient Chart select Demographics select Contact.");
        }
        if (empty($patient['state'])) {
            $patient['state'] = "REQED:{demographics}" . xl("State Missing, From the Patient Chart select Demographics select Contact.");
        }
        if (empty($patient['phone_cell'])) {
            $patient['phone_cell'] = "REQED:{demographics}" . xl("Cell or Home Phone Missing, From the Patient Chart select Demographics select Contact.");
            if (!empty($patient['phone_home'])) {
                $patient['phone_cell'] = $patient['phone_home'];
            }
        }
        return $patient;
    }

    public static function styleErrors($error): string
    {
        return "<div><p style='font-size: 1.0rem; color: red;'>" . text($error) . "</p></div>";
    }

    public static function echoError($errors): void
    {
        $error = is_array($errors) ? $errors['errors'] . $errors['warnings'] . $errors['info'] : $errors;
        $log = self::styleErrors($error);
        echo($log);
    }

    /**
     * @return string
     * New Rx
     */
    public function cipherPayload(): string
    {
        $cipher = "aes-256-cbc"; // AES 256 CBC cipher
        try {
            $enc_key = $this->cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->get('weno_encryption_key'));
        } catch (CryptoGenException) {
            return "error";
        }

        if (!$enc_key) {
            return "error";
        }

        $key = substr(hash('sha256', $enc_key, true), 0, 32);
        $iv = str_repeat("\0", 16); // Generate an initialization vector

        return base64_encode(openssl_encrypt($this->payload, $cipher, $key, OPENSSL_RAW_DATA, $iv));
    }


    public function getProviderPassword(): mixed
    {
        if (!empty(OEGlobalsBag::getInstance()->get('weno_provider_password'))) {
            try {
                return $this->cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->get('weno_provider_password'));
            } catch (CryptoGenException) {
                return ("REQED:{user_settings}" . xl('Your Weno Prescriber Password fails decryption. Go to User Settings Weno Tab and reenter your Weno User Password'));
            }
        } else {
            return "REQED:{user_settings}" . xl('Your Weno Prescriber Password is missing. Go to User Settings Weno Tab and enter your Weno User Password');
        }
    }

    public function getVitals(): ?array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $vitals = sqlQuery("SELECT date, height, weight FROM form_vitals WHERE pid = ? ORDER BY id DESC", [$session->get('pid')]);
        // Check if vitals are empty or missing height and weight
        $patient = $this->getPatientInfo();
        if (self::getAge($patient['dob']) < 19) {
            if (empty($vitals) || ($vitals['height'] <= 0) || ($vitals['weight'] <= 0)) {
                return [
                    "REQED:{vitals}" . xl("Vitals Height and Weight required for patient under 19 yo. Create or add Vitals in an encounter.")
                ];
            }
        } elseif (empty($vitals)) {
            $vitals = [
                "date" => date('Y-m-d H:i:s'),
                "height" => 0,
                "weight" => 0
            ];
        }
        return $vitals;
    }

    private function getSubscriber(): mixed
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $relation = sqlQuery("select subscriber_relationship from insurance_data where pid = ? and type = 'primary'", [$session->get('pid')]);
        $relation ??= ['subscriber_relationship' => ''];

        return $relation['subscriber_relationship'] ?? '';
    }

    public function getPharmacy(): string|array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $data = sqlQuery("SELECT * FROM `weno_assigned_pharmacy` WHERE `pid` = ? ", [$session->get('pid')]);
        $response = [
            "primary" => $data['primary_ncpdp'] ?? '',
            "alternate" => $data['alternate_ncpdp'] ?? ''
        ];
        if (empty($data)) {
            $response['errors'] = true;
            // both primary and alternate are empty
        }

        if (empty($response['primary'])) {
            $response['errors'] = true;
            $e = 'REQED:{demographics}' . xl("Weno Primary Pharmacy not set. From Patient's Demographics Choices assign Primary Pharmacy");
            $response['primary'] = $e;
        }

        return $response;
    }

    public function getProviderName(): string
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $provider_info = sqlQuery("select fname, mname, lname from users where username=? ", [$session->get('authUser')]);
        $provider_info ??= ['fname' => '', 'mname' => '', 'lname' => ''];
        return $provider_info['fname'] . " " . $provider_info['mname'] . " " . $provider_info['lname'];
    }

    public function getPatientName(): string
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $patient_info = sqlQuery("select fname, mname, lname from patient_data where pid=? ", [$session->get('pid')]);
        $patient_info ??= ['fname' => '', 'mname' => '', 'lname' => ''];
        return $patient_info['fname'] . " " . $patient_info['mname'] . " " . $patient_info['lname'];
    }

    /**
     * @return int|mixed
     */
    private function getEncounter(): mixed
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return $session->get('encounter') ?? 0;
    }

    /**
     * @return mixed|string
     */
    public function getWenoProviderId($id = null): mixed
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $authUserId = $session->get('authUserID') ?? '';
        if (empty($id)) {
            $id = $authUserId;
        }
        // weno_provider_uid is an in-memory value for whoever is logged in, so it
        // is only a valid fallback when the target user is the session user.
        // Compared as strings: a loose == would treat 0 == '' as a match.
        $targetId = is_scalar($id) ? (string) $id : '';
        $sessionId = is_scalar($authUserId) ? (string) $authUserId : '';
        $isSessionUser = $targetId !== '' && $targetId === $sessionId;
        // Read all known sources for Weno UID.
        $provider = sqlQuery("SELECT weno_prov_id FROM users WHERE id = ?", [$id]);
        $userSetting = sqlQuery(
            "SELECT setting_value FROM user_settings WHERE setting_label = 'global:weno_provider_uid' AND setting_user = ? LIMIT 1",
            [$id]
        );

        $settingValue = $userSetting['setting_value'] ?? '';
        $globalValue = OEGlobalsBag::getInstance()->get('weno_provider_uid') ?? '';

        $userUid = trim((string) ($provider['weno_prov_id'] ?? ''));
        $settingsUid = trim(is_scalar($settingValue) ? (string) $settingValue : '');
        $globalUid = trim(is_scalar($globalValue) ? (string) $globalValue : '');

        // Priority: users table -> user_settings -> in-memory global.
        // Never allow a blank source to overwrite a populated one.
        $resolvedUid = $userUid;
        if ($resolvedUid === '' && $settingsUid !== '') {
            $resolvedUid = $settingsUid;
        }
        if ($resolvedUid === '' && $isSessionUser && $globalUid !== '') {
            $resolvedUid = $globalUid;
        }

        if ($resolvedUid === '') {
            return "REQED:{users}" . xl("Weno User Id missing. Select Admin then Users and edit the user to add Weno User Id");
        }

        if ($userUid !== $resolvedUid) {
            sqlQuery("UPDATE users SET weno_prov_id = ? WHERE id = ?", [$resolvedUid, $id]);
        }

        if ($settingsUid !== $resolvedUid) {
            sqlQuery(
                "INSERT INTO user_settings (setting_value, setting_user, setting_label)
                VALUES (?, ?, 'global:weno_provider_uid')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                [$resolvedUid, $id]
            );
        }

        OEGlobalsBag::getInstance()->set('weno_prov_id', $resolvedUid);
        OEGlobalsBag::getInstance()->set('weno_provider_uid', $resolvedUid);
        return $resolvedUid;
    }
}
