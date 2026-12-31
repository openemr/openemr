<?php

/**
 * QDM measure population set
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Qdm;

class PopulationSet
{
    public function __construct($jsonPopulationSet)
    {
        // sub class elements we will leave as arrays
        // TODO: do we need to populate these QDM models?
        $this->populations = $jsonPopulationSet['populations'] ?? [];
        $this->stratifications = $jsonPopulationSet['stratifications'] ?? [];
        $this->supplemental_data_elements = $jsonPopulationSet['supplemental_data_elements'] ?? [];
        $observations = $jsonPopulationSet['observations'] ?? [];
        $this->observations = is_array($observations) ? array_values(array_filter($observations, is_array(...))) : [];


        $this->population_set_id = $jsonPopulationSet['population_set_id'] ?? '';
        $this->title = $jsonPopulationSet['title'] ?? '';
    }
    // for now we treat this as a deserialized JSON array
    // @see projecttacoma/cqm-models app/models/cqm/population_set.rb
    //
    public $populations;

    /**
     * @var array
     */
    public $stratifications;

    /**
     * @var array
     */
    public $supplemental_data_elements;

    /**
     * @var list<array<mixed>>
     */
    public $observations;

    /**
     * @var string
     */
    public $title;

    /**
     * @var string
     */
    public $population_set_id;
}
