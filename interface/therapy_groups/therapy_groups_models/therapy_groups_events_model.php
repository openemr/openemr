<?php

/**
 * interface/therapy_groups/therapy_groups_models/therapy_groups_events_model.php contains the model for therapy group events.
 *
 * This model fetches the events for the therapy group from the DB.
 *
 * @package OpenEMR
 * @author  Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author  Amiel Elboim <amielel@matrix.co.il>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

class Therapy_Groups_Events
{
    const TABLE = 'openemr_postcalendar_events';

    /**
     * Get all events of specified group.
     *
     * @param $gid
     */
    public function getGroupEvents($gid): array
    {

        $appts_to_show = OEGlobalsBag::getInstance()->getInt('number_of_group_appts_to_show');
        $current_date = date('Y-m-d');
        return fetchNextXAppts($current_date, null, $appts_to_show, $gid);
    }
}
