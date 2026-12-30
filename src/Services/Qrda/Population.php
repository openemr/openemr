<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Qrda;

class Population
{
    public $type;
    public $value;
    public $id;
    public $stratifications = [];
    public $statifications_hash = [];
    public $supplemental_data;
    public $observation;

    public function add_stratification($id, $value, $observation)
    {
        if (!isset($this->statifications_hash[$id])) {
            $this->stratifications[] = new Stratification($id, $value, $observation);
            $this->statifications_hash[$id] = true;
        }
    }
}
