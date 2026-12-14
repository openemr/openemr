<?php

/**
 * The signed-in user acting on tasks: who creates, takes, changes and comments on them. As a task's
 * owner or requester they are a FHIR Practitioner, by their users.uuid.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Uuid\UuidRegistry;

final readonly class TaskActor
{
    /**
     * @param int    $userId users.id
     * @param string $uuid   users.uuid, as a string
     */
    public function __construct(public int $userId, public string $uuid)
    {
        if ($userId <= 0) {
            throw new \DomainException('A task actor is a user, with a positive users.id');
        }
        if (!UuidRegistry::isValidStringUUID($uuid)) {
            throw new \DomainException('A task actor needs the uuid of their user');
        }
    }
}
