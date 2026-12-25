<?php

/**
 * InvalidExportHeaderException.php  Class InvalidExportHeaderException Represents an invalid export header per Bulk FHIR Spect
 *
 * @see https://hl7.org/fhir/uv/bulkdata/export/index.html#headers
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\FHIR\Operations;

/**
 * @package OpenEMR\RestControllers\FHIR
 */
class InvalidExportHeaderException extends \Exception
{
}
