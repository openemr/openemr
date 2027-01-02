<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Source;

/**
 * The file formats the importer reads. Backed because the value is typed on the
 * command line and stored in ehi_import_batch.source_format.
 */
enum SourceFormat: string
{
    /** A directory of <table>.csv files as written by the EHI exporter */
    case EhiCsv = 'ehi-csv';

    /** A single CSV row per patient, with friendly template column names */
    case SimpleCsv = 'simple-csv';
}
