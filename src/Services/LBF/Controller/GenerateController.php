<?php

/**
 * Generate screen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF\Controller;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\ESign\SignatureWriteLock;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\Bootstrap;
use OpenEMR\Services\LBF\FormLockedException;
use OpenEMR\Services\LBF\Identifiers;
use OpenEMR\Services\LBF\LayoutCatalog;
use OpenEMR\Services\LBF\LbfReader;
use OpenEMR\Services\LBF\LbfWriter;
use OpenEMR\Services\LBF\MissingFormException;
use OpenEMR\Services\LBF\Queries;
use OpenEMR\Services\LBF\RequestFields;
use OpenEMR\Services\LBF\ScreenAccess;
use OpenEMR\Services\LBF\StaleParagraphException;
use OpenEMR\Services\LBF\StaleProposalException;
use OpenEMR\Services\LBF\StatementApplier;
use OpenEMR\Services\LBF\StatementEngine;
use OpenEMR\Services\LBF\StatementParagraph;
use OpenEMR\Services\LBF\StatementRepository;
use OpenEMR\Services\LBF\Values;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class GenerateController
{
    private readonly ScreenAccess $access;

    /**
     * @param Bootstrap                  $bootstrap Module Twig and public URL helper.
     * @param ScreenAccess|null          $access    Permission and token checks, or the real ones when omitted.
     * @param LayoutCatalog|null         $catalog   Layout metadata, or a new catalog when omitted.
     * @param StatementRepository|null   $rules     Statement rules, or a new repository when omitted.
     * @param LbfReader|null             $reader    Chart reads, or a new reader when omitted.
     * @param LbfWriter|null             $writer    Paragraph writes, or a new writer when omitted.
     */
    public function __construct(
        private readonly Bootstrap $bootstrap,
        ?ScreenAccess $access = null,
        private readonly ?LayoutCatalog $catalog = null,
        private readonly ?StatementRepository $rules = null,
        private readonly ?LbfReader $reader = null,
        private readonly ?LbfWriter $writer = null,
    ) {
        $this->access = $access ?? new ScreenAccess();
    }

    /**
     * Render the generate screen. A field that is not text is a 400.
     */
    public function run(Request $request): void
    {
        try {
            $this->handle($request);
        } catch (BadRequestException) {
            $this->sendPage($this->bootstrap->getTwig()->render('error/400.html.twig', [
                'statusCode' => 400,
                'errorMessage' => xl('The form was not submitted as text.'),
            ]), 400);
        }
    }

    /**
     * Render the generate screen and persist an edited paragraph on POST.
     */
    public function handle(Request $request): void
    {
        if (!$this->access->allows('encounters', 'notes') && !$this->access->allows('encounters', 'notes_a')) {
            $this->sendPage(xl('Access Denied'), 403);
            return;
        }
        if ($request->isMethod('POST') && !$this->access->csrfValid(INPUT_POST)) {
            $this->sendPage(xl('Invalid CSRF token'), 403);
            return;
        }

        $twig = $this->bootstrap->getTwig();

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $authUser = Values::asString($session->get('authUser'));
        $notesAny = $this->access->allows('encounters', 'notes_a');
        $notesOwn = $this->access->allows('encounters', 'notes');

        $catalog = $this->catalog ?? new LayoutCatalog();
        $repo = $this->rules ?? new StatementRepository();
        $reader = $this->reader ?? new LbfReader();
        $writer = $this->writer ?? new LbfWriter();
        $engine = new StatementEngine();
        $applier = new StatementApplier();

        $layouts = $catalog->listLbfForms();
        $ruleFormIds = $repo->formIdsWithRules();
        $formChoices = [];
        foreach ($layouts as $layout) {
            if (in_array($layout['form_id'], $ruleFormIds, true)) {
                $formChoices[] = $layout;
            }
        }

        $message = '';
        $error = '';
        $formId = $this->stringParam($request, 'form_id');
        $invalidFormId = false;
        if ($formId !== '' && !Identifiers::isLayoutId($formId)) {
            $error = xl('Invalid form.');
            $formId = '';
            $invalidFormId = true;
        }

        $pid = $this->intParam($request, 'pid');
        $instanceId = $this->intParam($request, 'instance_id');
        if ($formId !== '' && !in_array($formId, $ruleFormIds, true)) {
            $error = xl('This form has no statement rules.');
            $formId = '';
            $instanceId = 0;
            $invalidFormId = true;
        }
        if ($pid > 0) {
            $have = $this->visibleFormdirs($reader, $pid, $ruleFormIds, $notesAny, $notesOwn, $authUser);
            $limited = self::limitFormsToPatient($formChoices, $have, $formId, $instanceId);
            $formChoices = $limited[0];
            $formId = Values::asString($limited[1]);
            $instanceId = Values::asInt($limited[2]);
            if (!$invalidFormId && !$request->isMethod('POST') && $formId === '' && count($formChoices) === 1) {
                $formId = Values::asString($formChoices[0]['form_id'] ?? '');
            }
        }

        $actions = [];
        $rules = [];
        $patient = '';
        $instances = [];
        $values = [];
        $meta = [];
        $keptDraft = '';
        $keepSubmission = false;
        $submittedText = '';
        $baselineOverride = null;
        $redirectAfter = '';
        $paragraphField = '';
        $paragraphTitle = '';
        $paragraphCurrent = '';
        $encounter = 0;
        $formLocked = false;
        $reloadRequired = false;

        $selectedInstance = null;
        $layoutWrite = $this->layoutWriteAllowed($catalog, $formId);
        if (!$layoutWrite && $error === '') {
            $error = xl('Access Denied');
        }
        if ($layoutWrite && $formId !== '' && $pid > 0) {
            $instances = $this->visibleInstances(
                $reader->instancesForPatient($formId, $pid),
                $notesAny,
                $notesOwn,
                $authUser
            );
            if (!$request->isMethod('POST') && $instanceId === 0 && count($instances) === 1) {
                $instanceId = Values::asInt($instances[0]['instance_id']);
            }
        }

        if ($layoutWrite && $instanceId > 0 && $formId !== '') {
            $row = $reader->instanceRow($instanceId, $formId);
            if ($row === null) {
                $error = xl('Form instance not found.');
                $instanceId = 0;
            } elseif ($pid > 0 && Values::rowInt($row, 'pid') !== $pid) {
                $error = xl('That form does not belong to this patient.');
                if (!$request->request->has('generate')) {
                    $instanceId = 0;
                }
            } else {
                $rowPid = Values::rowInt($row, 'pid');
                $rowEncounter = Values::rowInt($row, 'encounter');
                if (!$this->mayReadEncounter($reader, $rowPid, $rowEncounter, $notesAny, $notesOwn, $authUser)) {
                    $error = xl('Access Denied');
                    $instanceId = 0;
                } else {
                    $pid = $rowPid;
                    $encounter = $rowEncounter;
                    $formLocked = $this->writeIsLocked($reader, Values::rowInt($row, 'id'), $encounter);
                    $values = $reader->readValues($instanceId);
                    $meta = $catalog->fieldMeta($formId);
                    $paragraphField = $catalog->paragraphField($formId);
                    if ($paragraphField === '') {
                        $error = $error !== '' ? $error : xl('No paragraph field is configured for this form.');
                    } else {
                        $paragraphTitle = $meta[$paragraphField]['title'] ?? $paragraphField;
                        $paragraphCurrent = $values[$paragraphField] ?? '';
                        $rules = $this->rulesWithLists($repo->rulesForForm($formId, true), $meta);
                        $actions = $engine->evaluate($formId, $values, $rules, $reader->patientSex($pid));
                    }
                }
            }
        } elseif (!$layoutWrite) {
            $instanceId = 0;
            $instances = [];
        }

        if ($pid > 0) {
            $have = $this->visibleFormdirs($reader, $pid, $ruleFormIds, $notesAny, $notesOwn, $authUser);
            $previousFormId = $formId;
            $limited = self::limitFormsToPatient($formChoices, $have, $formId, $instanceId);
            $formChoices = $limited[0];
            $formId = Values::asString($limited[1]);
            $instanceId = Values::asInt($limited[2]);
            if ($previousFormId !== '' && $formId === '') {
                $values = [];
                $rules = [];
                $actions = [];
                $paragraphField = '';
                $paragraphTitle = '';
                $paragraphCurrent = '';
                $encounter = 0;
                $selectedInstance = null;
                $instances = [];
                if ($error === '') {
                    $error = xl('This form is not on this patient.');
                }
            } elseif (!$invalidFormId && !$request->isMethod('POST') && $formId === '' && count($formChoices) === 1) {
                $formId = Values::asString($formChoices[0]['form_id'] ?? '');
            }
            $patient = $this->access->allows('patients', 'demo') ? $reader->patientName($pid) : '';
            $layoutWrite = $this->layoutWriteAllowed($catalog, $formId);
            if (!$layoutWrite) {
                $instances = [];
                $instanceId = 0;
                if ($error === '') {
                    $error = xl('Access Denied');
                }
            } elseif ($formId !== '' && $instances === []) {
                $instances = $this->visibleInstances(
                    $reader->instancesForPatient($formId, $pid),
                    $notesAny,
                    $notesOwn,
                    $authUser
                );
            }
        }

        if ($request->isMethod('POST') && $request->request->has('generate')) {
            $csrfOk = $this->access->csrfValid(INPUT_POST);
            if (!$csrfOk) {
                $error = xl('Invalid CSRF token');
            }
            if (
                $csrfOk && !self::maySaveParagraph(
                    $this->access->allows('encounters', 'notes', '', 'write')
                    || $this->access->allows('encounters', 'notes_a', '', 'write'),
                    $this->layoutWriteAllowed($catalog, $formId)
                )
            ) {
                $error = xl('Access Denied');
            } elseif ($csrfOk && ($instanceId <= 0 || $pid <= 0 || $formId === '')) {
                if ($error === '') {
                    $error = xl('Select a patient and form instance.');
                }
                $postedParagraph = $request->request->get('paragraph_text');
                if (is_string($postedParagraph)) {
                    $keptDraft = $postedParagraph;
                    $keepSubmission = true;
                }
            } elseif ($csrfOk && !in_array($formId, $ruleFormIds, true)) {
                if ($error === '') {
                    $error = xl('This form has no statement rules.');
                }
                $postedParagraph = $request->request->get('paragraph_text');
                if (is_string($postedParagraph)) {
                    $keptDraft = $postedParagraph;
                    $keepSubmission = true;
                }
            } elseif ($csrfOk && $paragraphField === '') {
                $owner = $reader->instanceRow($instanceId, $formId);
                if ($owner === null || Values::rowInt($owner, 'pid') !== $pid) {
                    $error = xl('That form does not belong to this patient.');
                    $instanceId = 0;
                } else {
                    $error = xl('No paragraph field is configured for this form.');
                }
                $postedParagraph = $request->request->get('paragraph_text');
                if (is_string($postedParagraph)) {
                    $keptDraft = $postedParagraph;
                }
            } elseif ($csrfOk) {
                $row = $reader->instanceRow($instanceId, $formId);
                if ($row === null || Values::rowInt($row, 'pid') !== $pid) {
                    $error = xl('That form does not belong to this patient.');
                    $instanceId = 0;
                } elseif (!$reader->encounterOwnedBy(Values::rowInt($row, 'pid'), Values::rowInt($row, 'encounter'))) {
                    $error = xl('Encounter does not belong to this patient.');
                } elseif (
                    !$this->mayReadEncounter(
                        $reader,
                        Values::rowInt($row, 'pid'),
                        Values::rowInt($row, 'encounter'),
                        $notesAny,
                        $notesOwn,
                        $authUser
                    )
                ) {
                    $error = xl('Access Denied');
                } elseif (
                    !$this->mayWriteEncounter(
                        $reader,
                        Values::rowInt($row, 'pid'),
                        Values::rowInt($row, 'encounter'),
                        $authUser
                    )
                ) {
                    $error = xl('Access Denied');
                } elseif (!$this->categoryAllows($this->categoryId($reader, Values::rowInt($row, 'pid'), Values::rowInt($row, 'encounter')), true)) {
                    $error = xl('Access Denied');
                } elseif ($this->writeIsLocked($reader, Values::rowInt($row, 'id'), Values::rowInt($row, 'encounter'))) {
                    $error = xl('This form is locked.');
                    $formLocked = true;
                    $postedParagraph = $request->request->get('paragraph_text');
                    if (is_string($postedParagraph)) {
                        $keptDraft = $postedParagraph;
                    }
                } elseif ($this->stringParam($request, 'paragraph_field') !== $paragraphField) {
                    $error = xl('The paragraph field changed after this page was opened. Reload it and try again.');
                    $postedParagraph = $request->request->get('paragraph_text');
                    if (is_string($postedParagraph)) {
                        $keptDraft = $postedParagraph;
                    }
                } elseif (!is_string($request->request->get('paragraph_text'))) {
                    $error = xl('The paragraph was not submitted. Reload the page and try again.');
                } else {
                    $edited = $request->request->getString('paragraph_text');
                    $submittedText = $edited;
                    $baseline = $this->stringParam($request, 'paragraph_baseline');
                    $measurementBaseline = $this->stringParam($request, 'measurement_baseline');
                    $proposalBaseline = $this->stringParam($request, 'proposal_baseline');
                    $after = $this->stringParam($request, 'after');
                    if (!in_array($after, ['', 'print', 'form'], true)) {
                        $error = xl('Choose save, the encounter, or print.');
                    } elseif (
                        !self::proposalIsCurrent(
                            $proposalBaseline,
                            self::proposalSentences($actions)
                        )
                    ) {
                        $error = xl('The statement rules changed after this page was opened. Reload it and try again.');
                        $keptDraft = $edited;
                    } elseif (
                        !self::measurementsAreCurrent(
                            $measurementBaseline,
                            $values
                        )
                    ) {
                        $error = xl('The measurements changed after this page was opened. Reload it and try again.');
                        $keptDraft = $edited;
                    } elseif ($this->paragraphExceedsMaxLength($meta, $paragraphField, $edited)) {
                        $error = xl('The paragraph is too long for this field.');
                        $keepSubmission = true;
                    } else {
                        $newValues = $applier->apply($values, $actions, 'overwrite', $paragraphField, $edited);
                        $actionsToWrite = $applier->writeActions($paragraphField);
                        $formsId = Values::rowInt($row, 'id');
                        $encounterId = Values::rowInt($row, 'encounter');
                        $lockedForm = false;
                        $lockedEncounter = false;
                        $layoutLock = LayoutCatalog::layoutLockName($formId);
                        $layoutQueries = new Queries();
                        $layoutLocked = $layoutQueries->acquireLock($layoutLock);
                        if (!$layoutLocked) {
                            $error = xl('The form could not be saved. Try again.');
                            $keepSubmission = true;
                        }
                        try {
                            if (!$layoutLocked) {
                                $lockedForm = false;
                            } else {
                                $lockedForm = SignatureWriteLock::acquire('forms', $formsId);
                                if ($lockedForm) {
                                    $lockedEncounter = SignatureWriteLock::acquire('form_encounter', $encounterId);
                                }
                            }
                            if (!$lockedForm || !$lockedEncounter) {
                                $error = xl('The form could not be saved. Try again.');
                                $keepSubmission = true;
                                $baselineOverride = $baseline;
                            } else {
                                try {
                                    $sql = new Queries();
                                    $sql->inTransaction(function () use (
                                        $reader,
                                        $writer,
                                        $repo,
                                        $catalog,
                                        $engine,
                                        $instanceId,
                                        $paragraphField,
                                        $baseline,
                                        $measurementBaseline,
                                        $proposalBaseline,
                                        $newValues,
                                        $actionsToWrite,
                                        $formId,
                                        $pid,
                                        $authUser,
                                        $formsId,
                                        $encounterId
                                    ): void {
                                        $reader->lockFormRow($instanceId, $formId);
                                        if ($this->writeIsLocked($reader, $formsId, $encounterId)) {
                                            throw new FormLockedException('This form is locked.');
                                        }
                                        if ($catalog->paragraphField($formId) !== $paragraphField) {
                                            throw new StaleParagraphException('The paragraph field changed after this page was opened.');
                                        }
                                        $live = $reader->readValuesForUpdate($instanceId);
                                        if (!self::measurementsAreCurrent($measurementBaseline, $live)) {
                                            throw new StaleParagraphException('The measurements changed after this page was opened.');
                                        }
                                        $liveRules = $this->rulesWithLists(
                                            $repo->rulesForForm($formId, true),
                                            $catalog->fieldMeta($formId)
                                        );
                                        $liveActions = $engine->evaluate(
                                            $formId,
                                            $live,
                                            $liveRules,
                                            $reader->patientSex($pid)
                                        );
                                        if (
                                            !self::proposalIsCurrent(
                                                $proposalBaseline,
                                                self::proposalSentences($liveActions)
                                            )
                                        ) {
                                            throw new StaleProposalException('The statement rules changed after this page was opened.');
                                        }
                                        $hasParagraph = array_key_exists($paragraphField, $live);
                                        $storedText = $hasParagraph ? $live[$paragraphField] : '';
                                        if (!self::paragraphIsCurrent($baseline, $instanceId, $paragraphField, $storedText)) {
                                            throw new StaleParagraphException('The paragraph changed after this page was opened.');
                                        }
                                        $oldValues = $live;
                                        if (!$hasParagraph) {
                                            unset($oldValues[$paragraphField]);
                                        }
                                        $writer->apply($instanceId, $newValues, $oldValues, $actionsToWrite);
                                        $repo->logRun($formId, $pid, $instanceId, $authUser, 'overwrite');
                                    });
                                    $message = xl('Saved.');
                                    try {
                                        $values = $reader->readValues($instanceId);
                                        $paragraphCurrent = $values[$paragraphField] ?? '';
                                        // The next baseline is this preview. It has to use the
                                        // rules on file now, not the set from the start of the request.
                                        $meta = $catalog->fieldMeta($formId);
                                        $rules = $this->rulesWithLists(
                                            $repo->rulesForForm($formId, true),
                                            $meta
                                        );
                                        $actions = self::actionsForValues(
                                            $engine,
                                            $formId,
                                            $values,
                                            $rules,
                                            $reader->patientSex($pid)
                                        );
                                        $instances = $this->visibleInstances(
                                            $reader->instancesForPatient($formId, $pid),
                                            $notesAny,
                                            $notesOwn,
                                            $authUser
                                        );
                                    } catch (\RuntimeException $refreshFailure) {
                                        ServiceContainer::getLogger()->error('Saved paragraph could not be reloaded', [
                                        'exception' => $refreshFailure,
                                        ]);
                                        $paragraphCurrent = $newValues[$paragraphField] ?? $edited;
                                        $message = xl('Saved. Reload the page to see the form.');
                                        $reloadRequired = true;
                                    }
                                    if ($after === 'print' || $after === 'form') {
                                        $redirectAfter = $after;
                                    }
                                } catch (FormLockedException) {
                                    $error = xl('This form is locked.');
                                    $formLocked = true;
                                    $keptDraft = $edited;
                                } catch (MissingFormException) {
                                    $error = xl('That form is no longer on file.');
                                    $keptDraft = $edited;
                                    $instanceId = 0;
                                    $encounter = 0;
                                } catch (StaleProposalException) {
                                    $error = xl('The statement rules changed after this page was opened. Reload it and try again.');
                                    $keptDraft = $edited;
                                    $values = $reader->readValues($instanceId);
                                    $paragraphCurrent = $values[$paragraphField] ?? '';
                                    $rules = $this->rulesWithLists(
                                        $repo->rulesForForm($formId, true),
                                        $catalog->fieldMeta($formId)
                                    );
                                    $actions = $engine->evaluate($formId, $values, $rules, $reader->patientSex($pid));
                                } catch (StaleParagraphException) {
                                    $error = xl('The paragraph changed after this page was opened. Reload it and try again.');
                                    $keptDraft = $edited;
                                    $values = $reader->readValues($instanceId);
                                    $paragraphField = $catalog->paragraphField($formId);
                                    $meta = $catalog->fieldMeta($formId);
                                    $paragraphTitle = $paragraphField !== ''
                                        ? ($meta[$paragraphField]['title'] ?? $paragraphField)
                                        : '';
                                    $paragraphCurrent = $paragraphField !== '' ? ($values[$paragraphField] ?? '') : '';
                                    $rules = $this->rulesWithLists(
                                        $repo->rulesForForm($formId, true),
                                        $meta
                                    );
                                    $actions = $engine->evaluate($formId, $values, $rules, $reader->patientSex($pid));
                                } finally {
                                    // A release failure is logged and does not change a committed save.
                                    // The form lock still releases when the encounter release fails.
                                    try {
                                        try {
                                            SignatureWriteLock::release('form_encounter', $encounterId);
                                        } catch (SqlQueryException $releaseFailure) {
                                            ServiceContainer::getLogger()->error('Could not release the encounter lock', [
                                                'exception' => $releaseFailure,
                                            ]);
                                        }
                                    } finally {
                                        try {
                                            SignatureWriteLock::release('forms', $formsId);
                                        } catch (SqlQueryException $releaseFailure) {
                                            ServiceContainer::getLogger()->error('Could not release the form lock', [
                                                'exception' => $releaseFailure,
                                            ]);
                                        }
                                        $lockedForm = false;
                                        $lockedEncounter = false;
                                    }
                                }
                            }
                        } finally {
                            if ($lockedForm) {
                                SignatureWriteLock::release('forms', $formsId);
                            }
                            if ($layoutLocked) {
                                try {
                                    $layoutQueries->releaseLock($layoutLock);
                                } catch (SqlQueryException $releaseFailure) {
                                    ServiceContainer::getLogger()->error('Could not release the layout lock', [
                                        'exception' => $releaseFailure,
                                    ]);
                                }
                            }
                        }
                        if ($redirectAfter !== '') {
                            $this->redirectAfterSave($formId, $pid, $instanceId, $redirectAfter);
                        }
                    }
                }
            }
        }

        if ($instanceId > 0) {
            foreach ($instances as $inst) {
                if ($inst['instance_id'] === $instanceId) {
                    $selectedInstance = $inst;
                    break;
                }
            }
        }

        $paragraphProposed = StatementParagraph::fromActions($actions);
        $paragraphEditor = self::textareaAfterSave(
            $paragraphCurrent,
            $paragraphProposed,
            $submittedText,
            $message !== '' && $error === '',
            $keepSubmission,
            $actions
        );
        $measurements = [];
        $traces = [];
        if ($values !== [] && $rules !== []) {
            $seen = [];
            foreach ($rules as $rule) {
                foreach (['source_field_id', 'source_field_id_2'] as $key) {
                    $fid = Values::rowString($rule, $key);
                    if ($fid === '' || isset($seen[$fid])) {
                        continue;
                    }
                    $val = trim($values[$fid] ?? '');
                    if ($val === '') {
                        continue;
                    }
                    $seen[$fid] = true;
                    $measurements[] = [
                        'title' => $meta[$fid]['title'] ?? $fid,
                        'value' => $val,
                    ];
                }
            }
            foreach ($actions as $action) {
                $from = [];
                $src = $action['source_field_id'];
                if ($src !== '') {
                    $from[] = trim(($meta[$src]['title'] ?? $src) . ' ' . $action['source_value']);
                }
                $src2 = $action['source_field_id_2'];
                if ($src2 !== null && $src2 !== '') {
                    $from[] = trim(($meta[$src2]['title'] ?? $src2) . ' ' . ($action['source_value_2'] ?? ''));
                }
                $traces[] = [
                    'from' => implode(', ', $from),
                    'sentence' => $action['sentence'],
                ];
            }
        }

        $printUrl = '';
        $formUrl = '';
        $csrfTokenValue = '';
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        try {
            $csrfTokenValue = CsrfUtils::collectCsrfToken($session);
        } catch (\RuntimeException) {
            $csrfTokenValue = '';
        }
        if ($instanceId > 0 && $formId !== '' && $pid > 0 && $csrfTokenValue !== '') {
            $openParams = [
                'form_id' => $formId,
                'pid' => $pid,
                'instance_id' => $instanceId,
                'csrf_token_form' => $csrfTokenValue,
            ];
            $formUrl = Bootstrap::pageUrl('open') . '?' . http_build_query($openParams + ['dest' => 'form'], '', '&', PHP_QUERY_RFC3986);
            $printUrl = Bootstrap::pageUrl('open') . '?' . http_build_query($openParams + ['dest' => 'print'], '', '&', PHP_QUERY_RFC3986);
        }

        $this->sendPage($twig->render('generate.html.twig', [
            'formChoices' => $formChoices,
            'form_id' => $formId,
            'pid' => $pid,
            'instance_id' => $instanceId,
            'encounter' => $encounter,
            'patient' => $patient,
            'finderUrl' => OEGlobalsBag::getInstance()->getWebRoot()
                . '/interface/main/calendar/find_patient_popup.php?pflag=0',
            'instances' => $instances,
            'selectedInstance' => $selectedInstance,
            'paragraphField' => $paragraphField,
            'paragraphTitle' => $paragraphTitle,
            'paragraphCurrent' => $paragraphCurrent,
            'paragraphBaseline' => $baselineOverride ?? self::paragraphBaseline($instanceId, $paragraphField, $paragraphCurrent),
            'paragraphProposed' => $paragraphProposed,
            'paragraphEditor' => $paragraphEditor,
            'keptDraft' => $keptDraft,
            'measurementBaseline' => self::measurementBaseline($values),
            'measurements' => $measurements,
            'traces' => $traces,
            'message' => $message,
            'error' => $error,
            'printUrl' => $printUrl,
            'formUrl' => $formUrl,
            'csrfTokenValue' => $csrfTokenValue,
            'canSave' => $encounter > 0
                && self::maySaveParagraph(
                    $this->mayWriteEncounter($reader, $pid, $encounter, $authUser),
                    $this->layoutWriteAllowed($catalog, $formId)
                )
                && $this->categoryAllows($this->categoryId($reader, $pid, $encounter), true)
                && !$formLocked,
            'formLocked' => $formLocked,
            'reloadRequired' => $reloadRequired,
            'proposalBaseline' => self::proposalBaseline(self::proposalSentences($actions)),
            'canAdmin' => $this->access->allows('admin', 'super'),
            'activeTab' => 'generate',
            'postUrl' => Bootstrap::pageUrl('generate'),
            'generateUrl' => Bootstrap::pageUrl('generate'),
            'adminUrl' => Bootstrap::pageUrl('admin'),
            'assetBase' => $this->bootstrap->getPublicUrl(),
            'cssUrl' => $this->bootstrap->getStylesheetUrl(),
        ]));
    }

    /**
     * Send one rendered page. The status is the HTTP status.
     */
    private function sendPage(string $html, int $status = 200): void
    {
        (new Response($html, $status))->send();
    }

    /**
     * Text stored on the form: the note already there, plus generated
     * sentences that are not already in it.
     */
    /**
     * Sentences for the measurements on this response.
     *
     * The page reads the form again after a save. The proposal has to
     * use that read. An earlier copy can name a value the page no longer shows.
     *
     * @param array<string, string> $values
     * @param list<array<string, mixed>> $rules
     * @return list<array{
     *   sentence: string,
     *   source_field_id: string,
     *   source_value: string,
     *   source_field_id_2: ?string,
     *   source_value_2: ?string
     * }>
     */
    public static function actionsForValues(
        StatementEngine $engine,
        string $formId,
        array $values,
        array $rules,
        ?string $patientSex
    ): array {
        return $engine->evaluate($formId, $values, $rules, $patientSex);
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    public static function editorParagraph(string $current, string $proposed, array $actions = []): string
    {
        if ($actions !== []) {
            $merged = (new StatementApplier())->apply(
                ['summary' => $current],
                $actions,
                'append',
                'summary'
            );

            return $merged['summary'] ?? $current;
        }
        if ($proposed === '') {
            return $current;
        }
        $merged = (new StatementApplier())->apply(
            ['summary' => $current],
            [],
            'append',
            'summary',
            $proposed
        );
        return $merged['summary'] ?? $current;
    }

    /**
     * After a save, open the printed form or the encounter that shows it.
     */
    private function redirectAfterSave(string $formId, int $pid, int $instanceId, string $dest): never
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $token = '';
        try {
            $token = CsrfUtils::collectCsrfToken($session);
        } catch (\RuntimeException) {
            $token = '';
        }
        $url = Bootstrap::pageUrl('open') . '?' . http_build_query([
            'form_id' => $formId,
            'pid' => $pid,
            'instance_id' => $instanceId,
            'dest' => $dest,
            'csrf_token_form' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        (new RedirectResponse($url, Response::HTTP_FOUND))->send();
        exit;
    }

    /**
     * Keep layouts this patient has. Clear form_id and instance_id when the
     * selected form is not in that list.
     *
     * @param list<array<string, mixed>> $formChoices
     * @param list<string> $have
     * @return array{0: list<array<string, mixed>>, 1: string, 2: int}
     */
    public static function limitFormsToPatient(
        array $formChoices,
        array $have,
        string $formId,
        int $instanceId
    ): array {
        $formChoices = array_values(array_filter(
            $formChoices,
            static fn (array $layout): bool => in_array($layout['form_id'] ?? '', $have, true)
        ));
        if ($formId !== '' && !in_array($formId, $have, true)) {
            $formId = '';
            $instanceId = 0;
        }
        return [$formChoices, $formId, $instanceId];
    }

    /**
     * True when this user may read or overwrite the layout.
     *
     * Encounter notes are checked earlier. A missing or inactive layout
     * is refused. An empty rule on an active layout adds nothing. A super
     * user is allowed, matching the layout form.
     */
    private function layoutWriteAllowed(LayoutCatalog $catalog, string $formId): bool
    {
        if ($formId === '') {
            return true;
        }
        if (!$catalog->isActiveLbfForm($formId)) {
            return self::activeLayoutMayBeWritten(false, '', false, false);
        }
        $acoSpec = $catalog->acoSpec($formId);
        if ($acoSpec === '') {
            return self::activeLayoutMayBeWritten(true, '', false, false);
        }
        $rule = self::categoryRule($acoSpec);
        $hasLayoutWrite = is_array($rule)
            && $this->access->allows($rule['section'], $rule['value'], '', 'write');

        return self::activeLayoutMayBeWritten(
            true,
            $acoSpec,
            $this->access->allows('admin', 'super'),
            $hasLayoutWrite
        );
    }

    /**
     * An inactive layout is refused before its access rule is considered.
     */
    public static function activeLayoutMayBeWritten(
        bool $layoutIsActive,
        string $acoSpec,
        bool $isSuperUser,
        bool $hasLayoutWrite,
    ): bool {
        if (!$layoutIsActive) {
            return false;
        }

        return self::layoutWriteDecision($acoSpec, $isSuperUser, $hasLayoutWrite);
    }

    /**
     * A view of encounter notes is not enough to store a paragraph.
     *
     * The layout rule is checked as well. An empty layout rule does not
     * replace the notes write.
     */
    public static function maySaveParagraph(bool $hasNotesWrite, bool $layoutAllowsWrite): bool
    {
        return $hasNotesWrite && $layoutAllowsWrite;
    }

    /**
     * Decide write access from an already loaded layout access rule.
     */
    public static function layoutWriteDecision(
        string $acoSpec,
        bool $isSuperUser,
        bool $hasLayoutWrite,
    ): bool {
        if ($isSuperUser || $acoSpec === '') {
            return true;
        }

        return $hasLayoutWrite;
    }

    /**
     * Form layouts that have at least one encounter this user may open.
     *
     * @param list<string> $formIds
     * @return list<string>
     */
    private function visibleFormdirs(
        LbfReader $reader,
        int $pid,
        array $formIds,
        bool $notesAny,
        bool $notesOwn,
        string $authUser
    ): array {
        $have = [];
        foreach ($reader->encountersForPatient($pid, $formIds) as $row) {
            if (!$this->rowVisible($row, $notesAny, $notesOwn, $authUser)) {
                continue;
            }
            if (!$this->categoryAllows(Values::asInt($row['pc_catid']), false)) {
                continue;
            }
            $dir = $row['formdir'];
            if (!in_array($dir, $have, true)) {
                $have[] = $dir;
            }
        }
        return $have;
    }

    /**
     * Drop instances the user cannot open.
     *
     * @param list<array<string, mixed>> $instances
     * @return list<array<string, mixed>>
     */
    private function visibleInstances(
        array $instances,
        bool $notesAny,
        bool $notesOwn,
        string $authUser
    ): array {
        $kept = [];
        foreach ($instances as $instance) {
            if (!$this->rowVisible($instance, $notesAny, $notesOwn, $authUser)) {
                continue;
            }
            if (!$this->categoryAllows(Values::asInt($instance['pc_catid']), false)) {
                continue;
            }
            $kept[] = $instance;
        }
        return $kept;
    }

    /**
     * True when this user may read or change the encounter.
     */
    private function mayReadEncounter(
        LbfReader $reader,
        int $pid,
        int $encounter,
        bool $notesAny,
        bool $notesOwn,
        string $authUser
    ): bool {
        $policy = $reader->encounterPolicy($pid, $encounter);
        if ($policy === null) {
            return false;
        }
        if (!$this->categoryAllows(Values::asInt($policy['pc_catid']), false)) {
            return false;
        }

        return $this->rowVisible($policy, $notesAny, $notesOwn, $authUser);
    }

    /**
     * Encounter-list rule: any-encounter notes, or this user's own encounter,
     * and a sensitivity the user is allowed to see.
     *
     * @param array<string, mixed> $row
     */
    private function rowVisible(array $row, bool $notesAny, bool $notesOwn, string $authUser): bool
    {
        $sensitivity = Values::asString($row['sensitivity'] ?? '');
        $sensitivityAllowed = $sensitivity === '' || AclMain::aclCheckCore('sensitivities', $sensitivity);

        return self::encounterVisible(
            $notesAny,
            $notesOwn,
            Values::asString($row['encounter_user'] ?? ''),
            $authUser,
            $sensitivityAllowed
        );
    }

    /**
     * Own-encounter notes do not open someone else's encounter.
     */
    public static function encounterVisible(
        bool $notesAny,
        bool $notesOwn,
        string $encounterUser,
        string $authUser,
        bool $sensitivityAllowed
    ): bool {
        if (!$sensitivityAllowed) {
            return false;
        }
        if ($notesAny) {
            return true;
        }

        return $notesOwn && $encounterUser !== '' && $encounterUser === $authUser;
    }

    /**
     * Any-encounter write, or this user's own encounter when they can write notes.
     */
    private function mayWriteEncounter(
        LbfReader $reader,
        int $pid,
        int $encounter,
        string $authUser
    ): bool {
        $policy = $reader->encounterPolicy($pid, $encounter);
        if ($policy === null) {
            return false;
        }

        return self::encounterWritable(
            $this->access->allows('encounters', 'notes_a', '', 'write'),
            $this->access->allows('encounters', 'notes', '', 'write'),
            Values::asString($policy['encounter_user']),
            $authUser
        );
    }

    /**
     * A note written by someone else needs permission to write any encounter.
     */
    public static function encounterWritable(
        bool $notesAnyWrite,
        bool $notesOwnWrite,
        string $encounterUser,
        string $authUser
    ): bool {
        if ($notesAnyWrite) {
            return true;
        }

        return $notesOwnWrite && $encounterUser !== '' && $encounterUser === $authUser;
    }

    /**
     * No rule is null. An invalid rule is false. A usable rule is its two sides.
     *
     * @return array{section: string, value: string}|false|null
     */
    public static function categoryRule(string $spec): array|false|null
    {
        if ($spec === '') {
            return null;
        }
        if (!str_contains($spec, '|')) {
            return false;
        }
        [$section, $value] = explode('|', $spec, 2);
        if ($section === '' || $value === '') {
            return false;
        }

        return ['section' => $section, 'value' => $value];
    }

    /**
     * Hash of the instance, the paragraph field, and the text the editor loaded.
     */
    public static function paragraphBaseline(int $instanceId, string $fieldId, string $stored): string
    {
        return hash('sha256', $instanceId . "\n" . $fieldId . "\n" . $stored);
    }

    /**
     * True when the stored paragraph is still the field and text the editor loaded.
     */
    public static function paragraphIsCurrent(string $baseline, int $instanceId, string $fieldId, string $stored): bool
    {
        if (strlen($baseline) !== 64) {
            return false;
        }

        return hash_equals($baseline, self::paragraphBaseline($instanceId, $fieldId, $stored));
    }

    /**
     * An empty category rule does not restrict the encounter.
     */
    public static function categorySpecAllows(string $acoSpec, bool $permitted): bool
    {
        if ($acoSpec === '') {
            return true;
        }

        return $permitted;
    }

    /**
     * Calendar-category read for a list or preview, and write for a save.
     */
    private function categoryAllows(int $pcCatId, bool $write): bool
    {
        if ($pcCatId <= 0) {
            return true;
        }
        $spec = AclMain::fetchPostCalendarCategoryACO($pcCatId);
        if (!is_string($spec)) {
            return true;
        }
        $rule = self::categoryRule($spec);
        if ($rule === null) {
            return true;
        }
        if ($rule === false) {
            return false;
        }

        return $write
            ? AclMain::aclCheckCore($rule['section'], $rule['value'], '', 'write')
            : AclMain::aclCheckCore($rule['section'], $rule['value']);
    }

    /**
     * A max length of 0 means the layout does not limit the paragraph.
     *
     * @param array<string, array{max_length?: int}> $meta
     */
    private function paragraphExceedsMaxLength(array $meta, string $fieldId, string $text): bool
    {
        $maxLength = $meta[$fieldId]['max_length'] ?? 0;
        if ($maxLength <= 0) {
            return false;
        }

        return mb_strlen($text) > $maxLength;
    }

    private function categoryId(LbfReader $reader, int $pid, int $encounter): int
    {
        $policy = $reader->encounterPolicy($pid, $encounter);
        if ($policy === null) {
            return 0;
        }

        return Values::asInt($policy['pc_catid']);
    }

    /**
     * Same lock decision as the encounter form: the form's own lock, then
     * the encounter lock when that setting is on.
     */
    private function writeIsLocked(LbfReader $reader, int $formsId, int $encounter): bool
    {
        $globals = OEGlobalsBag::getInstance();
        if ($globals->getBoolean('lock_esign_individual') && $reader->signatureIsLock($formsId, 'forms')) {
            return true;
        }

        return $globals->getBoolean('lock_esign_all') && $reader->signatureIsLock($encounter, 'form_encounter');
    }

    /**
     * First matching POST or GET string for $key.
     */
    /**
     * Text already on the form, the generated draft, or the text just submitted.
     */
    /**
     * @param list<array<string, mixed>> $actions
     */
    public static function textareaAfterSave(
        string $stored,
        string $proposed,
        string $submitted,
        bool $saved,
        bool $keepSubmission,
        array $actions = []
    ): string {
        if ($saved) {
            return $stored;
        }
        if ($keepSubmission) {
            return $submitted;
        }

        return self::editorParagraph($stored, $proposed, $actions);
    }

    /**
     * Hash of the measurements the editor was built from.
     *
     * @param array<array-key, string> $values
     */
    public static function measurementBaseline(array $values): string
    {
        ksort($values, SORT_STRING);
        $parts = [];
        foreach ($values as $id => $value) {
            $id = (string) $id;
            $parts[] = strlen($id) . ':' . $id . "\n" . strlen($value) . ':' . $value;
        }

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * True when the posted hash still matches these measurements.
     *
     * @param array<array-key, string> $values
     */
    public static function measurementsAreCurrent(string $baseline, array $values): bool
    {
        if (strlen($baseline) !== 64) {
            return false;
        }

        return hash_equals($baseline, self::measurementBaseline($values));
    }

    /**
     * True when the posted proposal is still the one these rules generate.
     */
    /**
     * @param list<string> $sentences
     */
    public static function proposalBaseline(array $sentences): string
    {
        return hash('sha256', self::proposalFingerprint($sentences));
    }

    /**
     * True when the posted baseline is still these findings.
     *
     * Each sentence is hashed on its own, so two findings do not match
     * one finding that contains both. A 64-character digest is the value
     * the page submits. Line endings inside a sentence are ignored.
     *
     * @param list<string> $sentences
     */
    public static function proposalIsCurrent(string $baseline, array $sentences): bool
    {
        $fingerprint = self::proposalFingerprint($sentences);
        $baseline = self::normalizeProposal($baseline);
        if (strlen($baseline) === 64 && ctype_xdigit($baseline)) {
            return hash_equals($baseline, hash('sha256', $fingerprint));
        }

        return $baseline === $fingerprint;
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @return list<string>
     */
    public static function proposalSentences(array $actions): array
    {
        $sentences = [];
        foreach ($actions as $action) {
            $sentences[] = Values::asString($action['sentence'] ?? '');
        }

        return $sentences;
    }

    /**
     * @param list<string> $sentences
     */
    private static function proposalFingerprint(array $sentences): string
    {
        $parts = [];
        foreach ($sentences as $sentence) {
            $sentence = self::normalizeProposal($sentence);
            $parts[] = strlen($sentence) . ':' . $sentence;
        }

        return implode("\n", $parts);
    }

    private static function normalizeProposal(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Copy each source field's list id onto the rule so list values match exactly.
     * Drop rules whose source field is missing from active layout metadata.
     *
     * @param list<array<string, mixed>> $rules
     * @param array<string, array{list_id: string, data_type?: int}> $meta
     * @return list<array<string, mixed>>
     */
    private function rulesWithLists(array $rules, array $meta): array
    {
        $resolved = [];
        foreach ($rules as $rule) {
            $source = Values::asString($rule['source_field_id'] ?? '');
            if ($source !== '' && !isset($meta[$source])) {
                continue;
            }
            $source2 = Values::asString($rule['source_field_id_2'] ?? '');
            if ($source2 !== '' && !isset($meta[$source2])) {
                continue;
            }
            $rule['source_list_id'] = $source !== '' ? $meta[$source]['list_id'] : '';
            $rule['source_data_type'] = $source !== ''
                ? Values::asInt($meta[$source]['data_type'] ?? 0)
                : 0;
            $resolved[] = $rule;
        }

        return $resolved;
    }

    /**
     * First matching POST or GET string for $key.
     */
    private function stringParam(Request $request, string $key): string
    {
        return RequestFields::string($request, $key);
    }

    /**
     * Integer form of stringParam(), or 0.
     */
    private function intParam(Request $request, string $key): int
    {
        return Values::asInt($this->stringParam($request, $key));
    }
}
