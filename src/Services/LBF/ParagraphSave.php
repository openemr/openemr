<?php

/**
 * Save, lock, and render the protected paragraph of a layout-based form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\ESign\SignatureWriteLock;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\Controller\GenerateController;

final class ParagraphSave
{
    public bool $lookupFailed = false;
    public bool $kept = false;
    public bool $formLocked = false;
    public string $error = '';
    /** A paragraph check failed during the save, so the paragraph was kept from saving. */
    private bool $checkFailed = false;

    private string $field = '';
    private string $openedField = '';
    private bool $layoutLockHeld = false;
    private string $layoutLockName = '';
    private bool $locked = false;
    private int $lockId = 0;

    /** @var array<int|string, string> */
    private array $rejected = [];

    public function __construct(private readonly Queries $queries = new Queries())
    {
    }

    public function begin(bool $saveRequested, mixed $formid, mixed $formname): void
    {
        // get_layout_form_value() can die() on a length check, which skips the
        // finally that releases these locks. Release them when the request ends.
        register_shutdown_function($this->release(...));
        if ($saveRequested) {
            $openedStatementPosted = CurrentRequest::get()->request->all()['form_statement_field'] ?? null;
            $this->openedField = is_string($openedStatementPosted) ? $openedStatementPosted : '';
        }
        if ($saveRequested && $formid && is_string($formname)) {
            $this->layoutLockName = LayoutCatalog::layoutLockName($formname);
            try {
                $this->layoutLockHeld = $this->queries->acquireLock($this->layoutLockName);
            } catch (SqlQueryException $layoutLockError) {
                ServiceContainer::getLogger()->error('Could not lock the LBF layout before saving the form', [
                    'exception' => $layoutLockError,
                ]);
                $this->layoutLockHeld = false;
            }
            if (!$this->layoutLockHeld) {
                $this->lookupFailed = true;
                $this->error = xl('Could not check the statement paragraph, so this form was not saved. Try again.');
            }
        }
        if ($saveRequested && !$this->lookupFailed && $formid && is_string($formname)) {
            try {
                $this->field = (new LayoutCatalog($this->queries))->protectedParagraphField($formname);
            } catch (\InvalidArgumentException) {
                $this->field = '';
            } catch (SqlQueryException $statementLookupError) {
                ServiceContainer::getLogger()->error('Could not check statement paragraph field before saving LBF form', [
                    'exception' => $statementLookupError,
                ]);
                $this->lookupFailed = true;
                $this->error = xl('Could not check the statement paragraph, so this form was not saved. Try again.');
            }
            if ($this->lookupFailed && $this->layoutLockHeld) {
                try {
                    $this->queries->releaseLock($this->layoutLockName);
                } catch (SqlQueryException $layoutUnlockError) {
                    ServiceContainer::getLogger()->error('Could not release the LBF layout lock.', [
                        'exception' => $layoutUnlockError,
                    ]);
                }
                $this->layoutLockHeld = false;
            }
        }
    }

    public function lock(mixed $formid, mixed $my_form_id, mixed $formname): void
    {
        $this->kept = false;
        $this->formLocked = false;
        $this->locked = false;
        $this->lockId = 0;
        $this->checkFailed = false;
        $this->rejected = [];
        if ($formid && ($this->field !== '' || $this->openedField !== '')) {
            // The generator and a signature lock forms.id. form_id is the
            // layout row, and locking that does not exclude the other save.
            try {
                $formsRow = $this->queries->querySingleRow(
                    <<<'SQL'
                    SELECT id, encounter
                    FROM forms
                    WHERE
                        form_id = ?
                        AND formdir = ?
                        AND deleted = 0
                    SQL,
                    [$my_form_id, $formname]
                );
            } catch (SqlQueryException $formLookupError) {
                // Fail closed so a locked form cannot be overwritten when lock state is unknown.
                $this->logCheckFailure($formLookupError);
                $this->formLocked = true;
                $this->kept = true;
                return;
            }
            $formsId = is_array($formsRow) ? ($formsRow['id'] ?? null) : null;
            if (is_int($formsId)) {
                $this->lockId = $formsId;
            } elseif (is_string($formsId) && ctype_digit($formsId)) {
                $this->lockId = (int) $formsId;
            }
            $encounterRaw = is_array($formsRow) ? ($formsRow['encounter'] ?? null) : null;
            $encounterId = Values::asInt($encounterRaw);
            if ($this->lockId > 0) {
                try {
                    $this->locked = SignatureWriteLock::acquire('forms', $this->lockId);
                } catch (SqlQueryException $lockError) {
                    $this->logCheckFailure($lockError);
                    $this->formLocked = true;
                    $this->kept = true;
                    return;
                }
                if (!$this->locked) {
                    ServiceContainer::getLogger()->warning('Timed out waiting for signature write lock while saving LBF form', [
                        'forms_id' => $this->lockId,
                    ]);
                    $this->checkFailed = true;
                    $this->formLocked = true;
                    $this->kept = true;
                    return;
                }
                $this->formLocked = $this->checkLockingSignature($this->lockId, $encounterId);
                if ($this->formLocked) {
                    $this->kept = true;
                }
            }
        }
    }

    /**
     * Whether the submitted field may replace the stored value.
     * A refused paragraph is remembered so the form can show the unsaved draft.
     */
    public function mayWrite(mixed $formid, mixed $my_form_id, mixed $field_id, mixed $value): bool
    {
        if ($this->formLocked) {
            $this->kept = true;
            if (is_string($field_id) || is_int($field_id)) {
                $this->rejected[$field_id] = is_scalar($value) ? (string) $value : '';
            }
            return false;
        }
        // Generation may have written the previous destination after this
        // form opened. Leave that stored text when it no longer matches
        // the copy the editor loaded.
        if (
            $formid
            && $this->openedField !== ''
            && $field_id === $this->openedField
            && $this->openedField !== $this->field
        ) {
            $openedStored = $this->storedText($formid, $field_id);
            if ($openedStored === null) {
                $this->kept = true;
                $this->rejected[$field_id] = is_scalar($value) ? (string) $value : '';
                return false;
            }
            $rawOpenedBaseline = CurrentRequest::get()->request->all()['form_statement_baseline'] ?? null;
            $openedBaseline = is_string($rawOpenedBaseline) ? $rawOpenedBaseline : '';
            if (
                !$this->locked
                || !GenerateController::paragraphIsCurrent(
                    $openedBaseline,
                    Values::asInt($my_form_id),
                    $this->openedField,
                    $openedStored
                )
            ) {
                $this->kept = true;
                $this->rejected[$field_id] = is_scalar($value) ? (string) $value : '';
                return false;
            }
        }
        // A statement paragraph opened before generate ran must not replace that text,
        // including when the configured destination switched after this form opened.
        if (
            $formid
            && $field_id === $this->field
            && $this->field !== ''
        ) {
            $storedText = $this->storedText($formid, $field_id);
            if ($storedText === null) {
                $this->kept = true;
                $this->rejected[$field_id] = is_scalar($value) ? (string) $value : '';
                return false;
            }
            $rawPostedBaseline = CurrentRequest::get()->request->all()['form_statement_baseline'] ?? null;
            $postedBaseline = is_string($rawPostedBaseline) ? $rawPostedBaseline : '';
            $postedText = is_scalar($value) ? (string) $value : '';
            $destinationSwitched = $this->openedField !== '' && $this->openedField !== $this->field;
            if ($postedText === $storedText) {
                $staleDestination = false;
            } elseif ($destinationSwitched) {
                $staleDestination = $storedText !== '';
            } else {
                $staleDestination = !GenerateController::paragraphIsCurrent(
                    $postedBaseline,
                    Values::asInt($my_form_id),
                    $this->field,
                    $storedText
                );
            }
            if (!$this->locked || $staleDestination) {
                $this->kept = true;
                $this->rejected[$field_id] = is_scalar($value) ? (string) $value : '';
                return false;
            }
        }
        return true;
    }

    /**
     * The stored text of a paragraph field, or null when it could not be read.
     * A failed read must not look like an empty paragraph.
     */
    private function storedText(mixed $formid, mixed $fieldId): ?string
    {
        try {
            $row = $this->queries->querySingleRow(
                <<<'SQL'
                SELECT field_value
                FROM lbf_data
                WHERE
                    form_id = ?
                    AND field_id = ?
                SQL,
                [$formid, $fieldId]
            );
        } catch (SqlQueryException $readError) {
            $this->logCheckFailure($readError);
            return null;
        }
        if (!is_array($row)) {
            return '';
        }
        $raw = $row['field_value'] ?? '';

        return is_scalar($raw) ? (string) $raw : '';
    }

    private function checkLockingSignature(int $formsId, int $encounterId): bool
    {
        $globals = OEGlobalsBag::getInstance();
        try {
            if ($globals->getBoolean('lock_esign_individual') && $this->hasLockingSignature($formsId, 'forms')) {
                return true;
            }
            if ($globals->getBoolean('lock_esign_all') && $encounterId > 0 && $this->hasLockingSignature($encounterId, 'form_encounter')) {
                return true;
            }
        } catch (SqlQueryException $sigError) {
            $this->logCheckFailure($sigError);
            return true;
        }
        return false;
    }

    private function hasLockingSignature(int $tid, string $table): bool
    {
        $row = $this->queries->querySingleRow(
            <<<'SQL'
            SELECT id
            FROM esign_signatures
            WHERE
                tid = ?
                AND `table` = ?
                AND is_lock = 1
            LIMIT 1
            SQL,
            [$tid, $table]
        );
        return is_array($row);
    }

    private function logCheckFailure(SqlQueryException $error): void
    {
        ServiceContainer::getLogger()->error('Could not check the statement paragraph while saving an LBF form', [
            'exception' => $error,
        ]);
        $this->checkFailed = true;
    }

    public function release(): void
    {
        if ($this->locked) {
            SignatureWriteLock::release('forms', $this->lockId);
            $this->locked = false;
        }
        if ($this->layoutLockHeld) {
            try {
                $this->queries->releaseLock($this->layoutLockName);
            } catch (SqlQueryException $layoutUnlockError) {
                ServiceContainer::getLogger()->error('Could not release the LBF layout lock.', [
                    'exception' => $layoutUnlockError,
                ]);
            }
            $this->layoutLockHeld = false;
        }
    }

    public function appendConflictMessage(mixed $message): mixed
    {
        if (!$this->kept && !$this->formLocked) {
            return $message;
        }
        if ($this->formLocked && !$this->checkFailed) {
            $kept = xl('This form is locked by a signature, so your changes were not saved.');
        } elseif ($this->checkFailed) {
            $kept = xl('Could not check the statement paragraph, so that field was not saved. Try again.');
        } else {
            $kept = xl('The statement paragraph changed after this form was opened, so that field was not saved.');
        }

        return is_string($message) && $message !== '' ? $message . ' ' . $kept : $kept;
    }

    /**
     * @return array{field: string, text: string, loaded: bool, baseline: ?string, baselineField: ?string, rejected: list<string>}
     */
    public function render(mixed $formid, mixed $formname): array
    {
        $renderedField = '';
        $renderedText = '';
        $renderedLoaded = false;
        $baseline = null;
        $baselineField = null;
        if ($formid) {
            try {
                $renderedField = is_string($formname)
                    ? (new LayoutCatalog($this->queries))->protectedParagraphField($formname)
                    : '';
            } catch (SqlQueryException | \InvalidArgumentException) {
                $renderedField = '';
            }
            $renderedStored = $renderedField !== '' ? $this->storedText($formid, $renderedField) : null;
            if ($renderedField !== '' && $renderedStored === null) {
                // The paragraph could not be read. Without a baseline the next save keeps
                // the stored paragraph, and the field shows what the layout reads.
                $renderedField = '';
            } elseif ($renderedField !== '') {
                $renderedText = (string) $renderedStored;
                $renderedLoaded = true;
                if ($this->lookupFailed) {
                    $postedStatement = CurrentRequest::get()->request->all();
                    $postedBaseline = $postedStatement['form_statement_baseline'] ?? null;
                    $postedField = $postedStatement['form_statement_field'] ?? null;
                    $baseline = is_string($postedBaseline) ? $postedBaseline : '';
                    $baselineField = is_string($postedField) ? $postedField : '';
                } else {
                    $baseline = GenerateController::paragraphBaseline(Values::asInt($formid), $renderedField, $renderedText);
                    $baselineField = $renderedField;
                }
            } elseif ($this->lookupFailed) {
                $postedStatement = CurrentRequest::get()->request->all();
                $postedBaseline = $postedStatement['form_statement_baseline'] ?? null;
                $postedField = $postedStatement['form_statement_field'] ?? null;
                if (is_string($postedBaseline)) {
                    $baseline = $postedBaseline;
                }
                if (is_string($postedField) && $postedField !== '') {
                    $baselineField = $postedField;
                }
            }
        }
        return [
            'field' => $renderedField,
            'text' => $renderedText,
            'loaded' => $renderedLoaded,
            'baseline' => $baseline,
            'baselineField' => $baselineField,
            'rejected' => array_values($this->rejected),
        ];
    }

    /**
     * @param array{field: string, text: string, loaded: bool, baseline: ?string, baselineField: ?string, rejected: list<string>} $rendered
     */
    public function isRenderedField(mixed $fieldId, array $rendered): bool
    {
        return $rendered['loaded'] && $fieldId === $rendered['field'];
    }
}
