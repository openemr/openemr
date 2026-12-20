<?php

/**
 * EncounterInfo - pairs an encounter's ID with the date of the encounter
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2013 OEMR <https://www.open-emr.org/wiki/index.php/OEMR_wiki_page>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\FeeSheet\Review;

class EncounterInfo
{
    public function __construct(
        public int $id,
        public string $date
    ) {
    }

    public function getID(): int
    {
        return $this->id;
    }
}
