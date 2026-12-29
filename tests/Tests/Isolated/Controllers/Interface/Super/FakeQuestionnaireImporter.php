<?php

/**
 * Questionnaire importer stand-in for the import controller tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Super;

use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportRefusal;
use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportRefused;
use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportRequest;
use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportResult;
use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportReview;
use OpenEMR\Services\Questionnaire\Import\QuestionnaireImportService;

final class FakeQuestionnaireImporter extends QuestionnaireImportService
{
    public ?QuestionnaireImportRequest $received = null;
    public ?string $reviewedName = 'not called';
    public ?QuestionnaireImportRefusal $refuseWith = null;
    public bool $rejectByModel = false;

    /** @var ?array{name: string, json: string} */
    public ?array $preview = null;

    public function __construct()
    {
    }

    public function review(string $json, ?string $name = null): QuestionnaireImportReview
    {
        $this->reviewedName = $name;

        return new QuestionnaireImportReview([], 'Reviewed', [], null, null);
    }

    /**
     * Record the request, or refuse it with the refusal a test set.
     */
    public function import(QuestionnaireImportRequest $request): QuestionnaireImportResult
    {
        if ($this->refuseWith !== null) {
            throw new QuestionnaireImportRefused($this->refuseWith);
        }
        if ($this->rejectByModel) {
            throw new \InvalidArgumentException('Invalid value for FHIRQuestionnaire field');
        }
        $this->received = $request;

        return new QuestionnaireImportResult(7, false);
    }

    public function findForPreview(int $id): ?array
    {
        return $this->preview;
    }

    public function categories(): array
    {
        return ['survey' => 'Survey'];
    }

    public function templateCategories(): array
    {
        return ['' => 'General'];
    }
}
