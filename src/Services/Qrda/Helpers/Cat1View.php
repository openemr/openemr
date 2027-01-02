<?php

/**
 * Cat1View is a mustache helper trait with helper methods specific to the Cat1 report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Discover and Change, Inc <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Qrda\Helpers;

use Mustache_Context;
use OpenEMR\Services\CodeTypesService;
use Ramsey\Uuid\UuidInterface;

trait Cat1View
{
    public function negation_ind(Mustache_Context $context): string
    {
        $negationRationale = $context->find('negationRationale');
        return empty($negationRationale) ? "" : ' negationInd="true"';
    }

    public function negated(Mustache_Context $context): bool
    {
        return !empty($context->find('negationRationale'));
    }

    public function multiple_codes(Mustache_Context $context): bool
    {
        $codes = $context->find('dataElementCodes');
        if (!empty($codes)) {
            return count($codes) > 1;
        }
        // if its empty there are not multiple codes
        return false;
    }

    public function display_author_dispenser_id(Mustache_Context $context): bool
    {
        $category = $context->find('qdmCategory');
        $status = $context->find('qdmStatus');
        return $category == 'medication' && $status == 'dispensed';
    }

    public function display_author_prescriber_id(Mustache_Context $context): bool
    {
        $category = $context->find('qdmCategory');
        $status = $context->find('qdmStatus');
        return $category == 'medication' && $status == 'order';
    }

    public function id_or_null_flavor(Mustache_Context $context): bool
    {
        $namingSystem = $context->find('namingSystem');
        $value = $context->find('value');

        if (empty($namingSystem) && empty($value)) {
            return '<id nullFlavor="NA"/>';
        }

        return '<id root="' . $namingSystem . '" extension="' . $value . '"/>';
    }

    public function code_and_codesystem(Mustache_Context $context): string
    {
        return $this->codeAttributes($context->find('code'), $context->find('system'));
    }

    public function primary_code_and_codesystem(Mustache_Context $context): string
    {
        return $this->dataElementCodeAttributes($context)[0] ?? '';
    }

    public function translation_codes_and_codesystem_list(Mustache_Context $context): string
    {
        // Skip the first code: primary_code_and_codesystem() writes it.
        $translations = array_slice($this->dataElementCodeAttributes($context), 1);
        return implode('', array_map(
            static fn(string $attributes): string => '<translation ' . $attributes . '/>',
            $translations
        ));
    }

    /**
     * The XML attributes of each code of the data element, in order.
     *
     * @return list<string>
     */
    private function dataElementCodeAttributes(Mustache_Context $context): array
    {
        $codes = $context->find('dataElementCodes');
        $attributes = [];
        foreach (is_array($codes) ? $codes : [] as $code) {
            if (is_array($code)) {
                $attributes[] = $this->codeAttributes($code['code'] ?? null, $code['system'] ?? $code['codeSystem'] ?? null);
            }
        }
        return $attributes;
    }

    private function codeAttributes(mixed $code, mixed $oid): string
    {
        $code = is_scalar($code) ? (string) $code : '';
        $oid = is_string($oid) ? $oid : '';
        if ($oid === '' && $code !== '') {
            $resolvedOid = (new CodeTypesService())->resolveCode($code, '', '')['system_oid'] ?? null;
            $oid = is_string($resolvedOid) ? $resolvedOid : '';
        }
        // The templates write this result into the XML as it is, and some codes are typed by hand.
        $code = htmlspecialchars($code, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE);
        if ($oid === '') {
            return 'nullFlavor="NA" sdtc:valueSet="' . $code . '"';
        }

        $codeSystem = $this->get_code_system_for_oid($oid);
        return 'code="' . $code . '" codeSystem="' . $oid . '" codeSystemName="' . $codeSystem . '"';
    }

    public function value_as_float(Mustache_Context $context): float
    {
        $value = $context->find('value');
        return floatval($value);
    }

    public function dose_quantity_value(Mustache_Context $context): string
    {
        $value = $this->value_as_float($context);
        $unit = $context->find('unit');
        if (!empty($unit)) {
            return '<doseQuantity value="' . $value . '" unit="' . $unit . '"/>';
        }

        return '<doseQuantity value="' . $value . '" />';
    }

    public function result_value(Mustache_Context $context)
    {
        $result = $context->find('result');
        if (empty($result)) {
            return '<value xsi:type="CD" nullFlavor="UNK"/>';
        }
        if (is_array($result)) {
            // indexed array
            if (array_key_exists(0, $result)) {
                $result_string = $this->result_value_as_string($result[0]);
            } else { // hashmap
                $result_string = $this->result_value_as_string($result);
            }
            // string
        } elseif (is_string($result)) {
            $result_string = '<value xsi:type="ST">' . xmlEscape($result) . "</value>";
            // non-null value
        } else {
            if (is_numeric($result ?? null)) {
                $result_string = '<value xsi:type="PQ" value="' . $result . '" unit="1"/>';
            } else {
                return '<value xsi:type="CD" nullFlavor="UNK"/>';
            }
        }
        return $result_string;
    }

    public function result_value_as_string($result): string
    {
        // Result could be a code or value, but if we have neither, we return null/UNK
        if (empty($result['code']) && empty($result['value'])) {
            return '<value xsi:type="CD" nullFlavor="UNK"/>';
        }
        // Not all results will have code
        $oid = $result['system'] ?? $result['codeSystem'] ?? '';
        if (!empty($result['code']) && !empty($oid)) {
            $system = $this->get_code_system_for_oid($oid) ?: $result['codeSystem'];
            return '<value xsi:type="CD" code="' . $result['code'] . '" codeSystem="' . $oid
                . '" codeSystemName="' . $system . '"/>';
        }
        if (is_numeric($result['value'])) {
            // Such as value 10.2 unit ml/??
            return '<value xsi:type="PQ" value="' . $result['value'] . '" unit="' . ($result['unit'] ?: "UNK") . '"/>';
        }
        if (is_string($result['value'])) {
            // Such as urine color YELLOW
            return '<value xsi:type="ST" value="' . xmlEscape($result['value']) . '"/>';
        }
        return "";
    }

    public function authordatetime_or_dispenserid(Mustache_Context $context): bool
    {
        $authorDateTime = $context->find('authorDatetime');
        $dispenserId = $context->find('dispenserId');
        return !empty($authorDateTime) || !empty($dispenserId);
    }

    /**
     * The id of an entry another entry's relatedTo can name (an Intervention Order's): the data
     * element's QDM id, scoped to this document by its guid (random_id()), so the same QDM id in
     * another patient's document, or another export, is another id; a random one when the element
     * has no QDM id. related_id() scopes the reference the same way, so the two match.
     */
    public function entry_id(Mustache_Context $context): string
    {
        $id = $context->find('id');
        return is_string($id) && $id !== '' ? $this->documentScopedId($id) : $this->object_id();
    }

    /**
     * The id a relatedTo item names, inside {{#relatedTo}} (the item is the context's top), scoped to
     * this document as entry_id() scopes the entry's own.
     */
    public function related_id(Mustache_Context $context): string
    {
        $id = $context->last();
        return is_string($id) && $id !== '' ? $this->documentScopedId($id) : '';
    }

    /** $id prefixed with this document's guid, so an id stays unique across the documents of one export. */
    private function documentScopedId(string $id): string
    {
        $guid = $this->random_id();
        return ($guid instanceof UuidInterface ? $guid->toString() : (is_string($guid) ? $guid : '')) . '-' . $id;
    }

    private function get_code_system_for_oid($oid): string
    {
        $codesService = new CodeTypesService();
        return $codesService->getCodeSystemNameFromSystem($oid);
    }
}
