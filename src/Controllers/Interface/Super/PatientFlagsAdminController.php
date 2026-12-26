<?php

/**
 * Admin > Practice > Patient Flags: set up the flags staff put on patients, such as Controlled
 * substance (Yes / No) or Flu Vaccine (Yes / No / Unknown), with their badges and answers.
 *
 * One page listing the flags. A flag's settings and each of its answers are edited separately,
 * in a row just below the flag: `def=<id>` opens the flag's settings, `def=<id>&option=<id>`
 * one of its answers, and `def=<id>&option=new` a new answer. `def=new` opens a blank flag
 * below the list. Every change is a POST; a change that works redirects back to the list, and
 * a refused one renders the form again with what was typed and the reason.
 *
 * This class parses the request and builds the view; PatientFlagDefinitionService applies the
 * rules and owns the tables, and the markup is templates/super/patient_flags.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Super;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeRefusal;
use OpenEMR\Services\PatientFlags\FlagChangeRefusedException;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagDefinitionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

class PatientFlagsAdminController
{
    public const TEMPLATE = 'super/patient_flags.html.twig';
    public const PAGE = 'patient_flags.php';

    /** The `def` value that opens a blank flag, and the `option` value that opens a blank answer. */
    private const NEW_DEFINITION = 'new';
    private const NEW_OPTION = 'new';

    /** Answers a new flag can start with (anything else starts with none). Titles are stored in English and translated at display. */
    private const PRESET_YES_NO = 'yes_no';
    private const PRESET_YES_NO_UNKNOWN = 'yes_no_unknown';

    /** SNOMED CT codes for the preset answers, the same ones the yes_no_unknown list uses. */
    private const SNOMED_YES = '373066001';
    private const SNOMED_NO = '373067005';
    private const SNOMED_UNKNOWN = '261665006';

    /**
     * @param array<string, array<string, string>> $accessChoices section title => [section|value => object title],
     *        the access control objects a flag can be limited to
     * @param bool $canWrite whether the user may change flags (write on admin/practice); without it
     *        the page shows the list with no edit controls. Display only: a POST checks write itself.
     */
    public function __construct(
        private readonly PatientFlagDefinitionService $service,
        private readonly Environment $twig,
        private readonly SessionInterface $session,
        private readonly LoggerInterface $logger,
        private readonly array $accessChoices,
        private readonly bool $canWrite,
    ) {
    }

    /**
     * Show the page, applying a posted change first. Requires admin/practice, and for any POST
     * also write on it and a valid CSRF token.
     */
    public function dispatchAction(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'practice')) {
            AccessDeniedHelper::denyWithTemplate(
                'ACL check failed for admin/practice: Patient Flags',
                xl('Patient Flags')
            );
        }

        if ($request->getMethod() !== 'POST') {
            return $this->render($this->buildView($request->query, null, null, null));
        }

        if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $this->session)) {
            CsrfUtils::csrfNotVerified();
        }
        // Viewing the flags needs admin/practice; changing them needs write on it too.
        if (!AclMain::aclCheckCore('admin', 'practice', '', 'write')) {
            AccessDeniedHelper::deny('ACL check failed for admin/practice write: change Patient Flags');
        }

        $action = $request->request->getString('action');
        try {
            $location = $this->applyChange($action, $request->request);
        } catch (FlagChangeRefusedException $e) {
            $this->logger->info('Patient flag change refused', ['action' => $action, 'refusal' => $e->refusal->name]);

            return $this->render($this->buildView($request->query, $request->request, $action, self::refusalMessage($e->refusal)));
        } catch (SqlQueryException $e) {
            $this->logger->error('Patient flag change failed', ['action' => $action, 'exception' => $e]);

            return $this->render($this->buildView(
                $request->query,
                $request->request,
                $action,
                xl('The change could not be saved. See the error log for details.')
            ));
        }

        return new RedirectResponse($location, Response::HTTP_SEE_OTHER);
    }

    /**
     * Apply one change and say where to go next. The CSRF token has already been checked.
     *
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    public function applyChange(string $action, InputBag $post): string
    {
        return match ($action) {
            'save_definition' => $this->saveDefinition($post),
            'set_definition_active' => $this->setDefinitionActive($post),
            'delete_definition' => $this->deleteDefinition($post),
            'save_option' => $this->saveOption($post),
            'set_option_active' => $this->setOptionActive($post),
            'delete_option' => $this->deleteOption($post),
            default => self::PAGE,
        };
    }

    /**
     * Everything the template needs. When a refused POST is re-shown, $post holds what was typed.
     *
     * @param InputBag<string> $query
     * @param ?InputBag<string> $post
     * @return array<string, mixed>
     */
    public function buildView(InputBag $query, ?InputBag $post, ?string $failedAction, ?string $error): array
    {
        $definitions = $this->service->listDefinitions();
        $patientCounts = $this->service->patientCountsByDefinition();

        $defParam = $query->getString('def');
        $isNew = $defParam === self::NEW_DEFINITION;
        $selected = null;
        $selectedId = self::positiveId($query, 'def');
        if ($selectedId !== null) {
            foreach ($definitions as $definition) {
                if ($definition->id->value === $selectedId) {
                    $selected = $definition;
                    break;
                }
            }
        }

        // An answer is open when `option` names one of the selected flag's answers, or is `new`.
        $isNewOption = $selected !== null && $query->getString('option') === self::NEW_OPTION;
        $editingOption = null;
        $optionId = self::positiveId($query, 'option');
        if ($selected !== null && $optionId !== null) {
            foreach ($selected->options as $option) {
                if ($option->id->value === $optionId) {
                    $editingOption = $option;
                    break;
                }
            }
        }
        $answerOpen = $this->canWrite && ($isNewOption || $editingOption !== null);

        $definitionForm = null;
        if ($this->canWrite && ($isNew || ($selected !== null && !$answerOpen))) {
            $definitionForm = $post !== null && $failedAction === 'save_definition'
                ? self::definitionFormFromPost($post)
                : self::definitionFormFrom($selected);
        }

        $optionForm = null;
        if ($answerOpen) {
            $optionForm = $post !== null && $failedAction === 'save_option'
                ? self::optionFormFromPost($post)
                : self::optionFormFrom($editingOption);
        }

        $rows = [];
        foreach ($definitions as $definition) {
            $rows[] = [
                'id' => $definition->id->value,
                'title' => $definition->title,
                'abbreviation' => $definition->abbreviation,
                'badgeStyle' => self::firstBadgeStyle($definition)?->value,
                'answers' => array_map(
                    static fn(FlagOption $option): array => [
                        'id' => $option->id->value,
                        'title' => $option->title,
                        'active' => $option->active,
                        'editing' => $editingOption !== null && $option->id->value === $editingOption->id->value,
                    ],
                    $definition->options,
                ),
                'showInHeader' => $definition->showInHeader,
                'patients' => $patientCounts[$definition->id->value] ?? 0,
                'active' => $definition->active,
                'inUse' => $this->service->isDefinitionInUse($definition->id),
                'selected' => $selected !== null && $definition->id->value === $selected->id->value,
            ];
        }

        return [
            'page' => self::PAGE,
            'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
            'canWrite' => $this->canWrite,
            'definitions' => $rows,
            'isNew' => $isNew,
            'selected' => $selected === null ? null : [
                'id' => $selected->id->value,
                'title' => $selected->title,
                'abbreviation' => $selected->abbreviation,
                'badgeStyle' => self::firstBadgeStyle($selected)?->value,
                'active' => $selected->active,
                'inUse' => $this->service->isDefinitionInUse($selected->id),
            ],
            'definitionForm' => $definitionForm,
            'optionForm' => $optionForm,
            'editingAnswer' => $editingOption === null ? null : [
                'id' => $editingOption->id->value,
                'active' => $editingOption->active,
                'inUse' => $this->service->isOptionInUse($editingOption->id),
            ],
            'badgeStyles' => array_map(static fn(BadgeStyle $style): string => $style->value, BadgeStyle::cases()),
            'accessChoices' => $this->accessChoices,
            'unavailableAcoSpec' => $selected !== null && $selected->acoSpec !== '' && !$this->isAccessChoice($selected->acoSpec)
                ? $selected->acoSpec
                : null,
            'saved' => $query->getBoolean('saved'),
            'error' => $error,
        ];
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function saveDefinition(InputBag $post): string
    {
        $id = self::positiveId($post, 'definition_id');
        $acoSpec = $post->getString('aco_spec');
        $this->assertAccessChoiceAllowed($acoSpec, $id);

        $draft = new FlagDefinitionDraft(
            title: $post->getString('title'),
            description: $post->getString('description'),
            abbreviation: $post->getString('abbreviation'),
            codeSystem: $post->getString('code_system'),
            code: $post->getString('code'),
            acoSpec: $acoSpec,
            requiresReason: $post->getBoolean('requires_reason'),
            validForDays: self::optionalInt($post, 'valid_for_days', FlagChangeRefusal::ValidForDaysInvalid),
            showInHeader: $post->getBoolean('show_in_header'),
            seq: self::optionalInt($post, 'seq', FlagChangeRefusal::SeqInvalid) ?? 0,
        );

        if ($id === null) {
            $created = $this->service->createDefinition($draft, self::presetOptions($post->getString('preset')));

            return self::location($created->value);
        }

        $this->service->updateDefinition(new FlagDefinitionId($id), $draft);

        return self::location($id);
    }

    /**
     * A flag can be limited only to an access control object offered on the form. The one
     * exception is the flag's own stored restriction when that object no longer exists: it stays
     * as it is until an administrator picks another, so an unrelated edit never lifts it.
     *
     * @throws FlagChangeRefusedException
     */
    private function assertAccessChoiceAllowed(string $acoSpec, ?int $definitionId): void
    {
        if ($acoSpec === '' || $this->isAccessChoice($acoSpec)) {
            return;
        }
        $stored = $definitionId === null ? null : $this->service->findDefinition(new FlagDefinitionId($definitionId));
        if ($stored === null || $stored->acoSpec !== $acoSpec) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::AccessControlInvalid);
        }
    }

    private function isAccessChoice(string $acoSpec): bool
    {
        foreach ($this->accessChoices as $objects) {
            if (array_key_exists($acoSpec, $objects)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function setDefinitionActive(InputBag $post): string
    {
        $id = $this->requiredDefinitionId($post);
        $this->service->setDefinitionActive($id, $post->getBoolean('active'));

        return self::location($id->value);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function deleteDefinition(InputBag $post): string
    {
        $this->service->deleteDefinition($this->requiredDefinitionId($post));

        return self::location(null);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function saveOption(InputBag $post): string
    {
        $definitionId = $this->requiredDefinitionId($post);
        $badgeStyle = BadgeStyle::tryFrom($post->getString('badge_style'));
        $draft = new FlagOptionDraft(
            title: $post->getString('title'),
            seq: self::optionalInt($post, 'seq', FlagChangeRefusal::SeqInvalid),
            isDefault: $post->getBoolean('is_default'),
            showsBadge: $post->getBoolean('shows_badge'),
            badgeStyle: $badgeStyle,
            actionText: $post->getString('action_text'),
            code: $post->getString('code'),
        );

        $optionId = self::positiveId($post, 'option_id');
        if ($optionId === null) {
            $this->service->addOption($definitionId, $draft);
        } else {
            $this->service->updateOption(new FlagOptionId($optionId), $draft);
        }

        return self::location($definitionId->value);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function setOptionActive(InputBag $post): string
    {
        $definitionId = $this->requiredDefinitionId($post);
        $this->service->setOptionActive($this->requiredOptionId($post), $post->getBoolean('active'));

        return self::location($definitionId->value);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function deleteOption(InputBag $post): string
    {
        $definitionId = $this->requiredDefinitionId($post);
        $this->service->deleteOption($this->requiredOptionId($post));

        return self::location($definitionId->value);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function requiredDefinitionId(InputBag $post): FlagDefinitionId
    {
        $id = self::positiveId($post, 'definition_id');
        if ($id === null) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::DefinitionNotFound);
        }

        return new FlagDefinitionId($id);
    }

    /**
     * @param InputBag<string> $post
     * @throws FlagChangeRefusedException
     */
    private function requiredOptionId(InputBag $post): FlagOptionId
    {
        $id = self::positiveId($post, 'option_id');
        if ($id === null) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::OptionNotFound);
        }

        return new FlagOptionId($id);
    }

    /**
     * The answers a new flag starts with.
     *
     * @return list<FlagOptionDraft>
     */
    private static function presetOptions(string $preset): array
    {
        $yes = new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Warning, '', self::SNOMED_YES);
        $no = new FlagOptionDraft('No', 20, false, false, null, '', self::SNOMED_NO);

        return match ($preset) {
            self::PRESET_YES_NO => [$yes, $no],
            self::PRESET_YES_NO_UNKNOWN => [
                $yes,
                $no,
                new FlagOptionDraft('Unknown', 30, false, false, null, '', self::SNOMED_UNKNOWN),
            ],
            default => [],
        };
    }

    /**
     * Back to the list after a change, with any editor closed, scrolled to the changed flag.
     */
    private static function location(?int $definitionId): string
    {
        return self::PAGE . '?saved=1' . ($definitionId === null ? '' : '#flag-' . $definitionId);
    }

    /**
     * The color of the first answer that shows a badge, for previewing the flag's badge.
     */
    private static function firstBadgeStyle(FlagDefinition $definition): ?BadgeStyle
    {
        foreach ($definition->activeOptions() as $option) {
            if ($option->showsBadge) {
                return $option->badgeStyle;
            }
        }

        return null;
    }

    /**
     * @return array<string, string|bool|int|null>
     */
    private static function definitionFormFrom(?FlagDefinition $definition): array
    {
        return [
            'id' => $definition?->id->value,
            'title' => $definition->title ?? '',
            'description' => $definition->description ?? '',
            'abbreviation' => $definition->abbreviation ?? '',
            'codeSystem' => $definition->codeSystem ?? '',
            'code' => $definition->code ?? '',
            'acoSpec' => $definition->acoSpec ?? '',
            'requiresReason' => $definition->requiresReason ?? false,
            'validForDays' => (string) ($definition->validForDays ?? ''),
            'showInHeader' => $definition->showInHeader ?? true,
            'seq' => (string) ($definition->seq ?? 0),
            'preset' => self::PRESET_YES_NO,
        ];
    }

    /**
     * @param InputBag<string> $post
     * @return array<string, string|bool|int|null>
     */
    private static function definitionFormFromPost(InputBag $post): array
    {
        return [
            'id' => self::positiveId($post, 'definition_id'),
            'title' => $post->getString('title'),
            'description' => $post->getString('description'),
            'abbreviation' => $post->getString('abbreviation'),
            'codeSystem' => $post->getString('code_system'),
            'code' => $post->getString('code'),
            'acoSpec' => $post->getString('aco_spec'),
            'requiresReason' => $post->getBoolean('requires_reason'),
            'validForDays' => $post->getString('valid_for_days'),
            'showInHeader' => $post->getBoolean('show_in_header'),
            'seq' => $post->getString('seq'),
            'preset' => $post->getString('preset'),
        ];
    }

    /**
     * @return array<string, string|bool|int|null>
     */
    private static function optionFormFrom(?FlagOption $option): array
    {
        return [
            'id' => $option?->id->value,
            'title' => $option->title ?? '',
            'seq' => $option === null ? '' : (string) $option->seq,
            'isDefault' => $option->isDefault ?? false,
            'showsBadge' => $option->showsBadge ?? false,
            'badgeStyle' => $option->badgeStyle->value ?? BadgeStyle::Warning->value,
            'actionText' => $option->actionText ?? '',
            'code' => $option->code ?? '',
        ];
    }

    /**
     * @param InputBag<string> $post
     * @return array<string, string|bool|int|null>
     */
    private static function optionFormFromPost(InputBag $post): array
    {
        return [
            'id' => self::positiveId($post, 'option_id'),
            'title' => $post->getString('title'),
            'seq' => $post->getString('seq'),
            'isDefault' => $post->getBoolean('is_default'),
            'showsBadge' => $post->getBoolean('shows_badge'),
            'badgeStyle' => $post->getString('badge_style'),
            'actionText' => $post->getString('action_text'),
            'code' => $post->getString('code'),
        ];
    }

    /**
     * @param InputBag<string> $bag
     */
    private static function positiveId(InputBag $bag, string $field): ?int
    {
        $value = $bag->filter($field, null, FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]);

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * A whole number field that may be left blank.
     *
     * @param InputBag<string> $bag
     * @throws FlagChangeRefusedException with $refusal when the field holds something other than a whole number
     */
    private static function optionalInt(InputBag $bag, string $field, FlagChangeRefusal $refusal): ?int
    {
        $raw = trim($bag->getString($field));
        if ($raw === '') {
            return null;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new FlagChangeRefusedException($refusal);
        }

        return $value;
    }

    private static function refusalMessage(FlagChangeRefusal $refusal): string
    {
        return match ($refusal) {
            FlagChangeRefusal::TitleRequired => xl('Enter a name.'),
            FlagChangeRefusal::TitleTooLong => xl('The name is too long.'),
            FlagChangeRefusal::AbbreviationRequired => xl('Enter a badge label, such as CS for Controlled substance.'),
            FlagChangeRefusal::AbbreviationTooLong => xl('The badge label can be at most 10 characters.'),
            FlagChangeRefusal::CodeIncomplete => xl('Enter both a code system and a code, or neither.'),
            FlagChangeRefusal::CodeTooLong => xl('A code or code system can be at most 64 characters.'),
            FlagChangeRefusal::CodeInUse => xl('Another flag already uses this code.'),
            FlagChangeRefusal::AccessControlInvalid => xl('Choose who can see this flag from the list.'),
            FlagChangeRefusal::ValidForDaysInvalid => xl('Enter a whole number of days, or leave it blank.'),
            FlagChangeRefusal::SeqInvalid => xl('Enter a whole number for the order, or leave it blank.'),
            FlagChangeRefusal::ActionTextTooLong => xl('The instruction for staff can be at most 255 characters.'),
            FlagChangeRefusal::BadgeStyleRequired => xl('Choose a badge color for an answer that shows a badge.'),
            FlagChangeRefusal::OptionCodeInUse => xl('Another answer of this flag already uses this code.'),
            FlagChangeRefusal::DefinitionNotFound => xl('That flag no longer exists.'),
            FlagChangeRefusal::OptionNotFound => xl('That answer no longer exists.'),
            FlagChangeRefusal::DefinitionInUse => xl('This flag has been used on patients, so it can only be retired, not deleted.'),
            FlagChangeRefusal::OptionInUse => xl('This answer has been used on patients, so it can only be retired, not deleted.'),
        };
    }

    /**
     * @param array<string, mixed> $view
     */
    private function render(array $view): Response
    {
        return new Response(
            $this->twig->render(self::TEMPLATE, $view),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }
}
