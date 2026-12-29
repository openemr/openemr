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
use OpenEMR\Services\LBF\Controller\GenerateController;

final class ParagraphSave
{
    public bool $lookupFailed = false;
    public bool $kept = false;
    public string $error = '';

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
        $this->rejected = [];
        if ($formid && ($this->field !== '' || $this->openedField !== '')) {
            // The generator and a signature lock forms.id. form_id is the
            // layout row, and locking that does not exclude the other save.
            $formsRow = $this->queries->querySingleRow(
                <<<'SQL'
                SELECT id
                FROM forms
                WHERE
                    form_id = ?
                    AND formdir = ?
                    AND deleted = 0
                SQL,
                [$my_form_id, $formname]
            );
            $formsId = is_array($formsRow) ? ($formsRow['id'] ?? null) : null;
            if (is_int($formsId)) {
                $this->lockId = $formsId;
            } elseif (is_string($formsId) && ctype_digit($formsId)) {
                $this->lockId = (int) $formsId;
            }
            if ($this->lockId > 0) {
                $this->locked = SignatureWriteLock::acquire('forms', $this->lockId);
            }
        }
    }

    /**
     * Whether the submitted field may replace the stored value.
     * A refused paragraph is remembered so the form can show the unsaved draft.
     */
    public function mayWrite(mixed $formid, mixed $my_form_id, mixed $field_id, mixed $value): bool
    {
        // Generation may have written the previous destination after this
        // form opened. Leave that stored text when it no longer matches
        // the copy the editor loaded.
        if (
            $formid
            && $this->openedField !== ''
            && $field_id === $this->openedField
            && $this->openedField !== $this->field
        ) {
            $openedStored = '';
            $openedRow = $this->queries->querySingleRow(
                <<<'SQL'
                SELECT field_value
                FROM lbf_data
                WHERE
                    form_id = ?
                    AND field_id = ?
                SQL,
                [$formid, $field_id]
            );
            if (is_array($openedRow)) {
                $rawOpened = $openedRow['field_value'] ?? '';
                $openedStored = is_scalar($rawOpened) ? (string) $rawOpened : '';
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
            $storedText = '';
            $storedRow = $this->queries->querySingleRow(
                <<<'SQL'
                SELECT field_value
                FROM lbf_data
                WHERE
                    form_id = ?
                    AND field_id = ?
                SQL,
                [$formid, $field_id]
            );
            if (is_array($storedRow)) {
                $rawStored = $storedRow['field_value'] ?? '';
                $storedText = is_scalar($rawStored) ? (string) $rawStored : '';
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
        if (!$this->kept) {
            return $message;
        }
        $kept = xl('The statement paragraph changed after this form was opened, so that field was not saved.');

        return is_string($message) && $message !== '' ? $message . ' ' . $kept : $kept;
    }

    /**
     * @return array{field: string, text: string, loaded: bool, inputs: string, rejected: string}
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
            if ($renderedField !== '') {
                $renderedStored = $this->queries->querySingleRow(
                    <<<'SQL'
                    SELECT field_value
                    FROM lbf_data
                    WHERE
                        form_id = ?
                        AND field_id = ?
                    SQL,
                    [$formid, $renderedField]
                );
                if (is_array($renderedStored)) {
                    $rawRendered = $renderedStored['field_value'] ?? '';
                    $renderedText = is_scalar($rawRendered) ? (string) $rawRendered : '';
                }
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
        $context = [
            'baseline' => $baseline,
            'baselineField' => $baselineField,
            'rejected' => array_values($this->rejected),
        ];
        $inputs = '';
        $rejected = '';
        if ($baseline !== null || $baselineField !== null || $this->rejected !== []) {
            $twig = ServiceContainer::getTwig();
            if ($baseline !== null || $baselineField !== null) {
                $inputs = $twig->render('lbf-statements/_form_paragraph_inputs.html.twig', $context);
            }
            if ($this->rejected !== []) {
                $rejected = $twig->render('lbf-statements/_form_paragraph_rejected.html.twig', $context);
            }
        }

        return [
            'field' => $renderedField,
            'text' => $renderedText,
            'loaded' => $renderedLoaded,
            'inputs' => $inputs,
            'rejected' => $rejected,
        ];
    }

    /**
     * @param array{field: string, text: string, loaded: bool, inputs: string, rejected: string} $rendered
     */
    public function isRenderedField(mixed $fieldId, array $rendered): bool
    {
        return $rendered['loaded'] && $fieldId === $rendered['field'];
    }
}
