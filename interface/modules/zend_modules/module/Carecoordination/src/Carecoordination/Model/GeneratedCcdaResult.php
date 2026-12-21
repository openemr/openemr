<?php

/**
 * GeneratedCcdaResult holds the generated ccda content.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Discover and Change <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Carecoordination\Model;

class GeneratedCcdaResult
{
    /**
     * @param int $id The database id from the ccda table for the generated ccda.
     * @param string $uuid The database uuid from the ccda table for the generated ccda.
     * @param string $filename The human readable file name for the generated ccda
     * @param string $content The xml content for the generated ccda
     */
    public function __construct(
        private int $id,
        private string $uuid,
        private string $filename,
        private string $content
    ) {
    }

    /**
     * @return int
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): GeneratedCcdaResult
    {
        $this->id = $id;
        return $this;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function setUuid(string $uuid): GeneratedCcdaResult
    {
        $this->uuid = $uuid;
        return $this;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): GeneratedCcdaResult
    {
        $this->content = $content;
        return $this;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function setFilename(string $filename): GeneratedCcdaResult
    {
        $this->filename = $filename;
        return $this;
    }
}
