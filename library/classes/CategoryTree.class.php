<?php

/**
 * Document category tree
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * class CategoryTree
 * This is a class for storing document categories using the MPTT implementation
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class CategoryTree extends Tree
{
    /*
    *   This just sits on top of the parent constructor, only a shell so that the _table var gets set
    */
    public function __construct($root, $root_type = ROOT_TYPE_ID)
    {
        $this->_table = "categories";
        parent::__construct($root, $root_type);
    }

    public function should_translate_name(): bool
    {
        return true;
    }

    public function get_translated_name($name)
    {
        return xl_document_category($name);
    }

    /**
     * @return non-empty-array[]
     */
    public function getCategoriesArray($patient_id, $user = ''): array
    {
        $categories = [];
        $sqlArray = [];
        $sql = "SELECT c.id, c.name, c.aco_spec, d.id AS document_id, d.name AS document_name, d.type, d.url, d.docdate"
            . " FROM categories AS c, documents AS d, categories_to_documents AS c2d"
            . " WHERE c.id = c2d.category_id"
            . " AND c2d.document_id = d.id AND d.deleted = 0";

        if (is_numeric($patient_id)) {
            if ($patient_id == "00") {
      // Collect documents that are not assigned to a patient
                $sql .= " AND (d.foreign_id = 0 OR d.foreign_id IS NULL) ";
            } else {
      // Collect documents for a specific patient
                $sql .= " AND d.foreign_id = ? ";
                $sqlArray[] = $patient_id;
            }
        }

        $sql .= " ORDER BY c.id ASC, d.docdate DESC, d.url ASC";

        $result = $this->_db->Execute($sql, $sqlArray);

        while ($result && !$result->EOF) {
            $categories[$result->fields['id']][$result->fields['document_id']] = $result->fields;
            $result->MoveNext();
        }

        return $categories;
    }

    /**
     * @param mixed $patient_id
     * @param mixed $user
     * @return array<mixed>
     */
    #[\Deprecated('use getCategoriesArray(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _get_categories_array($patient_id, $user = ''): array // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->getCategoriesArray($patient_id, $user);
    }
}
