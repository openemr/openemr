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
use OpenEMR\Services\PatientFlags\PatientId;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * @phpstan-type AnswerRow array{title: string, showsBadge: bool, badgeStyle: ?string, actionText: string}
 * @phpstan-type OptionRow array{id: int, title: string, selected: bool, retired: bool}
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
 *     settingsUrl: ?string,
 *     csrfToken: string,
 *     savedFlagId: ?int,
 *     error: ?string,
 *     errorFlagId: ?int
 * }
 */
class PatientFlagsViewCard extends CardModel
{
    public const CARD_ID = 'card_patient_flags';

    /**
     * The card's collapse target and the user setting that remembers it. The dashboard saves a
     * collapse only for a target ending in _expand (library/ajax/user_settings.php).
     */
    public const EXPAND_SETTING = self::CARD_ID . '_expand';

    /** Query parameters the card's form handler sends back after a change. */
    public const QUERY_SAVED = 'flag_saved';
    public const QUERY_ERROR = 'flag_error';
    public const QUERY_FLAG = 'flag_def';
    /** With QUERY_ERROR: the answer that was refused, so the form reopens on it; 0 for "Not answered". */
    public const QUERY_OPTION = 'flag_option';

    /** Sent back in QUERY_ERROR when the database refused the change. */
    public const ERROR_SAVE_FAILED = 'SaveFailed';
    /** Sent back in QUERY_ERROR, with QUERY_SAVED, when the change was saved but announcing it failed. */
    public const ERROR_NOT_ANNOUNCED = 'NotAnnounced';
    /** Sent back in QUERY_ERROR when the form was for a patient other than the one now open. */
    public const ERROR_PATIENT_CHANGED = 'PatientChanged';

    private const TEMPLATE_FILE = 'patient/card/patient_flags.html.twig';
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param bool $canSet whether the user may change flags (patients/flags write)
     * @param ?string $settingsUrl the flag setup page, for users who may set up flags (admin/practice); null hides the settings icon
     * @param InputBag<string> $query the dashboard's query string, for the result of a change
     * @param bool $initiallyCollapsed the user's saved choice for this card
     */
    public function __construct(
        private readonly int $pid,
        private readonly PatientFlagService $service,
        private readonly bool $canSet,
        private readonly ?string $settingsUrl,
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
        // No patient open: the card lists nothing.
        $patient = $this->pid > 0 ? new PatientId($this->pid) : null;
        $history = [];
        foreach ($patient === null ? [] : $this->service->historyForPatient($patient) as $entry) {
            $history[$entry->definitionId->value][] = self::historyRow($entry);
        }

        $errorFlagId = $this->query->getInt(self::QUERY_FLAG);
        $error = self::errorMessage($this->query->getString(self::QUERY_ERROR));
        // Reopen a refused change's form on the answer chosen, not the stored one.
        $refusedOption = ($error !== null && $errorFlagId > 0 && $this->query->has(self::QUERY_OPTION))
            ? $this->query->getInt(self::QUERY_OPTION)
            : null;

        $flags = [];
        foreach ($patient === null ? [] : $this->service->flagsForPatient($patient) as $status) {
            $flags[] = self::flagRow(
                $status,
                $history[$status->definition->id->value] ?? [],
                $status->definition->id->value === $errorFlagId ? $refusedOption : null,
            );
        }

        $saved = $this->query->getInt(self::QUERY_SAVED);

        return [
            'id' => self::EXPAND_SETTING,
            'title' => $this->getTitle(),
            'initiallyCollapsed' => $this->initiallyCollapsed,
            'pid' => $this->pid,
            'flags' => $flags,
            'canSet' => $this->canSet,
            'settingsUrl' => $this->settingsUrl,
            'csrfToken' => $this->csrfToken,
            'savedFlagId' => $saved > 0 ? $saved : null,
            'error' => $error,
            'errorFlagId' => $error !== null && $errorFlagId > 0 ? $errorFlagId : null,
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
        if ($code === self::ERROR_NOT_ANNOUNCED) {
            return xl('The change was saved, but other parts of OpenEMR that follow flag changes may not know about it. See the error log for details.');
        }
        if ($code === self::ERROR_PATIENT_CHANGED) {
            return xl('Another patient was opened in this login, so the change was not saved. The chart now shows that patient.');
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
     * @param ?int $refusedOption the answer of a refused change to this flag (0 for "Not answered"),
     *        to reopen the form on
     * @return FlagRow
     */
    private static function flagRow(PatientFlagStatus $status, array $history, ?int $refusedOption): array
    {
        $definition = $status->definition;
        $options = $definition->activeOptions();
        $current = $status->answer;
        if ($current !== null && !$current->active) {
            // A retired answer is still the patient's; offer it so saving only a new reason keeps it.
            array_unshift($options, $current);
        }
        $optionIds = array_map(static fn(FlagOption $option): int => $option->id->value, $options);
        if ($refusedOption !== null && $refusedOption !== 0 && !in_array($refusedOption, $optionIds, true)) {
            // The refused answer is no longer offered; reopen on the stored answer instead (or "Not
            // answered" when there is none), so an unchanged save doesn't change it.
            $refusedOption = $current?->id->value ?? 0;
        }
        $selectedId = $refusedOption ?? $current?->id->value;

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
                    'selected' => ($refusedOption !== null || $current !== null)
                        ? $selectedId === $option->id->value
                        : $option->isDefault,
                    'retired' => !$option->active,
                ],
                $options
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
