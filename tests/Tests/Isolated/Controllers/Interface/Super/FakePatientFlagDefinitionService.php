<?php

/**
 * In-memory stand-in for PatientFlagDefinitionService in the admin controller tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Super;

use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagDefinitionService;

/**
 * Remembers what the controller asked for, and serves one stored flag.
 */
class FakePatientFlagDefinitionService extends PatientFlagDefinitionService
{
    /** @var list<array{FlagDefinitionDraft, list<FlagOptionDraft>}> */
    public array $created = [];

    /** @var list<array{FlagDefinitionId, FlagDefinitionDraft}> */
    public array $updated = [];

    /** @var list<array{FlagDefinitionId, FlagOptionDraft}> */
    public array $addedOptions = [];

    /** @var list<array{FlagOptionId, FlagOptionDraft}> */
    public array $updatedOptions = [];

    /** @var list<array{int, bool}> */
    public array $activeChanges = [];

    /** The access restriction stored on flag 1. */
    public string $storedAcoSpec = '';

    public function listDefinitions(): array
    {
        $id = new FlagDefinitionId(1);

        return [new FlagDefinition(
            id: $id,
            uuid: null,
            title: 'Controlled substance',
            description: '',
            abbreviation: 'CS',
            codeSystem: null,
            code: null,
            acoSpec: $this->storedAcoSpec,
            requiresReason: false,
            validForDays: null,
            showInHeader: true,
            showOnFlowBoard: false,
            seq: 0,
            active: true,
            options: [
                new FlagOption(new FlagOptionId(1), $id, 'Yes', 10, false, true, BadgeStyle::Danger, 'Check the PDMP', null, true),
                new FlagOption(new FlagOptionId(2), $id, 'No', 20, false, false, null, '', null, true),
                new FlagOption(new FlagOptionId(3), $id, 'Maybe', 30, false, false, null, '', null, false),
            ],
        )];
    }

    public function findDefinition(FlagDefinitionId $id): ?FlagDefinition
    {
        foreach ($this->listDefinitions() as $definition) {
            if ($definition->id->value === $id->value) {
                return $definition;
            }
        }

        return null;
    }

    public function patientCountsByDefinition(): array
    {
        return [1 => 4];
    }

    public function isDefinitionInUse(FlagDefinitionId $id): bool
    {
        return true;
    }

    public function isOptionInUse(FlagOptionId $id): bool
    {
        return $id->value === 1;
    }

    public function createDefinition(FlagDefinitionDraft $draft, array $options = []): FlagDefinitionId
    {
        $this->created[] = [$draft, $options];

        return new FlagDefinitionId(count($this->created));
    }

    public function updateDefinition(FlagDefinitionId $id, FlagDefinitionDraft $draft): void
    {
        $this->updated[] = [$id, $draft];
    }

    public function setDefinitionActive(FlagDefinitionId $id, bool $active): void
    {
        $this->activeChanges[] = [$id->value, $active];
    }

    public function addOption(FlagDefinitionId $definitionId, FlagOptionDraft $draft): FlagOptionId
    {
        $this->addedOptions[] = [$definitionId, $draft];

        return new FlagOptionId(count($this->addedOptions));
    }

    public function updateOption(FlagOptionId $id, FlagOptionDraft $draft): void
    {
        $this->updatedOptions[] = [$id, $draft];
    }
}
