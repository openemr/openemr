<?php

/**
 * Patient Flags dashboard card: each flag the user may see, the patient's answer to it, who set
 * it and when, its history, and (for users who may set flags) a form to change it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\PatientFlagHistoryEntry;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Services\PatientFlags\PatientFlagService;
use OpenEMR\Services\PatientFlags\PatientFlagStatus;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * @phpstan-type AnswerRow array{title: string, showsBadge: bool, badgeStyle: ?string, actionText: string}
 * @phpstan-type OptionRow array{id: int, title: string, selected: bool}
 * @phpstan-type HistoryRow array{oldAnswer: ?string, newAnswer: ?string, note: string, changedBy: string, changedAt: string}
 * @phpstan-type FlagRow array{
 *     id: int,
 *     title: string,
 *     description: string,
 *     abbreviation: string,
 *     requiresReason: bool,
 *     validForDays: ?int,
 *     answer: ?AnswerRow,
 *     lapsedAnswer: ?string,
 *     note: string,
 *     updatedBy: string,
 *     updatedAt: ?string,
 *     expiresAt: ?string,
 *     options: list<OptionRow>,
 *     history: list<HistoryRow>
 * }
 * @phpstan-type CardVariables array{
 *     id: string,
 *     title: string,
 *     initiallyCollapsed: bool,
 *     pid: int,
 *     flags: list<FlagRow>,
 *     canSet: bool,
 *     csrfToken: string,
 *     savedFlagId: ?int,
 *     error: ?string,
 *     errorFlagId: ?int
 * }
 */
class PatientFlagsViewCard extends CardModel
{
    public const CARD_ID = 'card_patient_flags';

    /** Query parameters the card's form handler sends back after a change. */
    public const QUERY_SAVED = 'flag_saved';
    public const QUERY_ERROR = 'flag_error';
    public const QUERY_FLAG = 'flag_def';

    /** Sent back in QUERY_ERROR when the database refused the change. */
    public const ERROR_SAVE_FAILED = 'SaveFailed';

    private const TEMPLATE_FILE = 'patient/card/patient_flags.html.twig';
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param bool $canSet whether the user may change flags (patients/flags write)
     * @param InputBag<string> $query the dashboard's query string, for the result of a change
     * @param bool $initiallyCollapsed the user's saved choice for this card
     */
    public function __construct(
        private readonly int $pid,
        private readonly PatientFlagService $service,
        private readonly bool $canSet,
        private readonly string $csrfToken,
        private readonly InputBag $query,
        private readonly bool $initiallyCollapsed,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct([
            'dispatcher' => $dispatcher,
            'acl' => ['patients', 'flags'],
            'initiallyCollapsed' => $initiallyCollapsed,
            'add' => false,
            'edit' => false,
            'collapse' => true,
            'templateFile' => self::TEMPLATE_FILE,
            'identifier' => self::CARD_ID,
            'title' => xl('Patient Flags'),
            'templateVariables' => [],
        ]);
    }

    public function getTemplateFile(): string
    {
        return self::TEMPLATE_FILE;
    }

    public function getTitle(): string
    {
        return xl('Patient Flags');
    }

    public function getIdentifier(): string
    {
        return self::CARD_ID;
    }

    public function isInitiallyCollapsed(): bool
    {
        return $this->initiallyCollapsed;
    }

    public function canAdd(): bool
    {
        return false;
    }

    public function canEdit(): bool
    {
        return false;
    }

    /**
     * @return CardVariables
     */
    public function getTemplateVariables(): array
    {
        $history = [];
        foreach ($this->service->historyForPatient($this->pid) as $entry) {
            $history[$entry->definitionId->value][] = self::historyRow($entry);
        }

        $flags = [];
        foreach ($this->service->flagsForPatient($this->pid) as $status) {
            $flags[] = self::flagRow($status, $history[$status->definition->id->value] ?? []);
        }

        $errorFlagId = $this->query->getInt(self::QUERY_FLAG);
        $saved = $this->query->getInt(self::QUERY_SAVED);

        return [
            'id' => self::CARD_ID,
            'title' => $this->getTitle(),
            'initiallyCollapsed' => $this->initiallyCollapsed,
            'pid' => $this->pid,
            'flags' => $flags,
            'canSet' => $this->canSet,
            'csrfToken' => $this->csrfToken,
            'savedFlagId' => $saved > 0 ? $saved : null,
            'error' => self::errorMessage($this->query->getString(self::QUERY_ERROR)),
            'errorFlagId' => $errorFlagId > 0 ? $errorFlagId : null,
        ];
    }

    /**
     * The message for an error code sent back by the form handler; null for none or an unknown code.
     */
    public static function errorMessage(string $code): ?string
    {
        if ($code === '') {
            return null;
        }
        if ($code === self::ERROR_SAVE_FAILED) {
            return xl('The change could not be saved. See the error log for details.');
        }
        foreach (PatientFlagRefusal::cases() as $refusal) {
            if ($refusal->name === $code) {
                return self::refusalMessage($refusal);
            }
        }

        return null;
    }

    private static function refusalMessage(PatientFlagRefusal $refusal): string
    {
        return match ($refusal) {
            PatientFlagRefusal::PatientNotFound => xl('This patient could not be found.'),
            PatientFlagRefusal::FlagNotFound => xl('That flag is no longer available.'),
            PatientFlagRefusal::AnswerNotOffered => xl('That answer is no longer available for this flag.'),
            PatientFlagRefusal::ReasonRequired => xl('This flag needs a reason. Enter one and save again.'),
        };
    }

    /**
     * @param list<HistoryRow> $history
     * @return FlagRow
     */
    private static function flagRow(PatientFlagStatus $status, array $history): array
    {
        $definition = $status->definition;

        return [
            'id' => $definition->id->value,
            'title' => $definition->title,
            'description' => $definition->description,
            'abbreviation' => $definition->abbreviation,
            'requiresReason' => $definition->requiresReason,
            'validForDays' => $definition->validForDays,
            'answer' => $status->answer === null ? null : self::answerRow($status->answer),
            'lapsedAnswer' => $status->lapsedAnswer?->title,
            'note' => $status->note,
            'updatedBy' => $status->updatedBy,
            'updatedAt' => $status->updatedAt?->format(self::DATETIME_FORMAT),
            'expiresAt' => $status->expiresAt?->format(self::DATETIME_FORMAT),
            'options' => array_map(
                static fn(FlagOption $option): array => [
                    'id' => $option->id->value,
                    'title' => $option->title,
                    'selected' => $status->answer !== null
                        ? $status->answer->id->value === $option->id->value
                        : $option->isDefault,
                ],
                $definition->activeOptions()
            ),
            'history' => $history,
        ];
    }

    /**
     * @return AnswerRow
     */
    private static function answerRow(FlagOption $option): array
    {
        return [
            'title' => $option->title,
            'showsBadge' => $option->showsBadge,
            'badgeStyle' => $option->badgeStyle?->value,
            'actionText' => $option->actionText,
        ];
    }

    /**
     * @return HistoryRow
     */
    private static function historyRow(PatientFlagHistoryEntry $entry): array
    {
        return [
            'oldAnswer' => $entry->oldAnswer,
            'newAnswer' => $entry->newAnswer,
            'note' => $entry->note,
            'changedBy' => $entry->changedBy,
            'changedAt' => $entry->changedAt->format(self::DATETIME_FORMAT),
        ];
    }
}
