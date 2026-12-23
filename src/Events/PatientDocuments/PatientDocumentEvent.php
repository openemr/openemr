<?php

/**
 * PatientDocumentEvents
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

use Symfony\Contracts\EventDispatcher\Event;

class PatientDocumentEvent extends Event
{
    /**
     * Generic document-action anchor hook for modules (not fax-specific).
     */
    const ACTIONS_RENDER_ANCHOR = 'documents.actions.render.anchor';

    const ACTIONS_RENDER_FAX_ANCHOR = 'documents.actions.render.fax.anchor';
    const JAVASCRIPT_READY_FAX_DIALOG = 'documents.javascript.fax.dialog';
}
