<?php

/**
 * Billing export to an external billing system, in a custom CSV format.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (C) 2005 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Copyright (C) 2005 Rod Roark <rod@sunsetsystems.com>
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.

// This class exports billing information to an external billing
// system.  In this case we are writing a custom CSV format, but
// it would be easy and more generally useful to write X12 (837p)
// format and then have some separate utilities for converting to
// HCFA 1500, UB-92, etc.
//
// To implement this feature, rename this file to BillingExport.php.

use OpenEMR\Common\ValueObjects\PhoneNumber;

class BillingExport
{
  // You should customize these paths.  They must share the same
  // physical disk partition so that the final rename will be an
  // atomic operation.
    public $TMP_DIR    = "/home/billing/tmp";
    public $TARGET_DIR = "/home/billing/ftp";

    /** @var string */
    public $tmpname; // output filename including path
    /** @var resource */
    public $tmpfh;   // output file handle

    private function fixString(mixed $string): string
    {
        return trim((string) $string);
    }

    private function fixMI(mixed $string): string
    {
        return substr(trim((string) $string), 0, 1);
    }

    private function fixSex(mixed $sex): string
    {
        $sex = substr(strtoupper(trim((string) $sex)), 0, 1);
        if ($sex === 'M') {
            return 'Male';
        }

        if ($sex === 'F') {
            return 'Female';
        }

        return '';
    }

    private function fixSSN(mixed $ssn): string
    {
        $tmparr = [];
        if (preg_match("/(\d\d\d)\D*(\d\d)\D*(\d\d\d\d)/", (string) $ssn, $tmparr)) {
            return $tmparr[1] . '-' . $tmparr[2] . '-' . $tmparr[3];
        }

        return '';
    }

    private function fixEStatus(mixed $employer): string
    {
        $status = strtoupper(trim((string) $employer));
        if (! $status) {
            return '';
        }

        if ($status === 'STUDENT') {
            return 'Student';
        }

        if ($status === 'RETIRED') {
            return 'Retired';
        }

        return 'Full-time';
    }

    private function fixRelation(mixed $rel): string
    {
        return ucfirst(trim((string) $rel));
    }

    private function fixCPT(mixed $code, mixed $mod): string
    {
        $code = trim((string) $code);
        $mod = trim((string) $mod);
        if ($mod) {
            $code .= '-' . $mod;
        }

        return $code;
    }

    private function fixJust(mixed $str): string
    {
        return trim(str_replace(':', ' ', (string) $str));
    }

    private function fixDate(mixed $date): string
    {
        return substr((string) $date, 0, 10);
    }

    private function fixPhone(mixed $phone): string
    {
        $parsed = is_string($phone) ? PhoneNumber::tryParse($phone) : null;
        return $parsed?->isPossible() ? $parsed->formatLocal() : '';
    }

    /**
     * @param list<bool|float|int|string|null> $fields
     */
    private function writeCsvRow(array $fields): void
    {
        if (fputcsv($this->tmpfh, $fields) === false) {
            throw new RuntimeException('Unable to write billing export row.');
        }
    }

  // Creating a BillingExport object opens the output file.
  // Filename format is "transYYYYMMDDHHMMSS.txt".
  //
    public function __construct()
    {
        $this->tmpname = $this->TMP_DIR . '/trans' . date("YmdHis") . '.txt';
        $handle = fopen($this->tmpname, 'w');
        if ($handle === false) {
            throw new RuntimeException('Unable to open billing export file: ' . $this->tmpname);
        }

        $this->tmpfh = $handle;
    }

  // Call this once for each claim to be processed.
  //
    public function addClaim($patient_id, $encounter): void
    {

        // Patient information:

        $query = "SELECT p.pubpid, p.ss, p.lname, p.fname, p.mname, p.DOB, " .
        "p.street, p.city, p.state, p.postal_code, p.phone_home, p.phone_biz, " .
        "p.status, p.sex, e.name " .
        "FROM patient_data AS p " .
        "LEFT OUTER JOIN employer_data AS e ON e.pid = ? " .
        "WHERE p.pid = ? " .
        "LIMIT 1";
        $prow = sqlQuery($query, [$patient_id, $patient_id]);

        // Patient line.
        $this->writeCsvRow([
            'PT',
            $this->fixString($prow['pubpid']),
            $this->fixString($prow['lname']),
            $this->fixString($prow['fname']),
            $this->fixMI($prow['mname']),
            $this->fixString($prow['street']),
            '',
            $this->fixString($prow['city']),
            $this->fixString($prow['state']),
            $this->fixString($prow['postal_code']),
            $this->fixPhone($prow['phone_home'] ?? ''),
            $this->fixPhone($prow['phone_biz'] ?? ''),
            $this->fixSex($prow['sex']),
            $this->fixDate($prow['DOB']),
            $this->fixSSN($prow['ss']),
            $this->fixEStatus($prow['name']),
            $this->fixString($prow['name']),
        ]);

        // Encounter information:

        $query = "SELECT e.date, e.facility, " .
          "u.id, u.lname, u.fname, u.mname, u.upin, " .
          "f.street, f.city, f.state, f.postal_code, f.pos_code, " .
          "f.domain_identifier AS clia_code " .
          "FROM form_encounter AS e " .
          "LEFT OUTER JOIN forms ON forms.formdir = 'newpatient' AND " .
          "forms.form_id = e.id AND forms.pid = ? " .
          "LEFT OUTER JOIN users AS u ON u.username = forms.user " .
          "LEFT OUTER JOIN facility AS f ON f.name = e.facility " .
          "WHERE e.pid = ? AND e.encounter = ? " .
          "LIMIT 1";
        $erow = sqlQuery($query, [$patient_id, $patient_id, $encounter]);

        // Performing Provider line.
        $this->writeCsvRow([
            'PP',
            $this->fixString($erow['lname']),
            $this->fixString($erow['fname']),
            $this->fixMI($erow['mname']),
            $this->fixString($erow['upin']),
        ]);

        // TBD: Referring Provider line when we have such a thing.

        // Insurance information, up to 3 lines:

        $query = "SELECT " .
          "d.type, d.policy_number, d.group_number, " .
          "d.subscriber_lname, d.subscriber_fname, d.subscriber_mname, " .
          "d.subscriber_street, d.subscriber_city, d.subscriber_state, " .
          "d.subscriber_postal_code, d.subscriber_DOB, d.subscriber_sex, " .
          "d.subscriber_relationship, " .
          "c.name, " .
          "a.line1, a.line2, a.city, a.state, a.zip, " .
          "p.area_code, p.prefix, p.number, " .
          "n.provider_number " .
          "FROM insurance_data AS d " .
          "LEFT OUTER JOIN insurance_companies AS c ON c.id = d.provider " .
          "LEFT OUTER JOIN addresses AS a ON a.foreign_id = c.id " .
          "LEFT OUTER JOIN phone_numbers AS p ON p.foreign_id = c.id AND p.type = 2 " .
          "LEFT OUTER JOIN insurance_numbers AS n ON n.provider_id = ? " .
          "AND n.insurance_company_id = c.id " .
          "WHERE d.pid = ? AND d.provider != '' " .
          "ORDER BY d.type ASC, d.date DESC";
        $ires = sqlStatement($query, [$erow['id'], $patient_id]);

        $prev_type = '?';
        while ($irow = sqlFetchArray($ires)) {
            if (strcmp((string) $irow['type'], (string) $prev_type) == 0) {
                continue;
            }

              $prev_type = $irow['type'];

              $this->writeCsvRow([
                  'IN',
                  $this->fixString($irow['subscriber_lname']),
                  $this->fixString($irow['subscriber_fname']),
                  $this->fixMI($irow['subscriber_mname']),
                  $this->fixString($irow['subscriber_street']),
                  $this->fixString($irow['subscriber_city']),
                  $this->fixString($irow['subscriber_state']),
                  $this->fixString($irow['subscriber_postal_code']),
                  $this->fixDate($irow['subscriber_DOB']),
                  $this->fixRelation($irow['subscriber_relationship']),
                  $this->fixString($irow['policy_number']),
                  $this->fixString($irow['group_number']),
                  $this->fixString($irow['name']),
                  $this->fixString($irow['line1']),
                  $this->fixString($irow['line2']),
                  $this->fixString($irow['city']),
                  $this->fixString($irow['state']),
                  $this->fixString($irow['zip']),
                  $this->fixPhone(($irow['area_code'] ?? '') . ($irow['prefix'] ?? '') . ($irow['number'] ?? '')),
                  $this->fixString($irow['provider_number']),
                  $this->fixString($irow['provider_number']), // TBD: referring provider
              ]);
        }

        // Procedure information:

        $query = "SELECT id, code, modifier, justify " .
        "FROM billing " .
        "WHERE pid = ? AND encounter = ? " .
        "AND activity = 1 AND code_type = 'CPT4' " .
        "ORDER BY id";
        $bres = sqlStatement($query, [$patient_id, $encounter]);

        while ($brow = sqlFetchArray($bres)) {
              $this->writeCsvRow([
                  'PR',
                  $this->fixCPT($brow['code'], $brow['modifier']),
                  $this->fixJust($brow['justify']),
                  $this->fixDate($erow['date']),
                  $this->fixString($erow['pos_code']),
                  $this->fixString($erow['clia_code']),
                  $this->fixString($erow['facility']),
                  $this->fixString($erow['street']),
                  '',
                  $this->fixString($erow['city']),
                  $this->fixString($erow['state']),
                  $this->fixString($erow['postal_code']),
              ]);
        }
    }

  // Close the output file and move it to the ftp download area.
  //
    public function close(): void
    {
        fclose($this->tmpfh);
        chmod($this->tmpname, 0666);
        rename($this->tmpname, $this->TARGET_DIR . '/' . basename((string) $this->tmpname));
    }
}
