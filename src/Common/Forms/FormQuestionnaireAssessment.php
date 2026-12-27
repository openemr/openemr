<?php

/**
 * FormQuestionnaireAssessment represents an encounter forms_questionnaire_assessment database table record used
 * inside OpenEMR.  It sets up default properties from the session but consumers can override the options.
 *
 * @see \OpenEMR\Services\FormService on how this class is saved in the database.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Discover and Change, Inc. <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Forms;

class FormQuestionnaireAssessment extends BaseForm
{
    private ?string $response_id;
    private int $activity;
    private ?string $copyright;
    private ?string $response_meta;
    private ?string $questionnaire_id;
    private ?string $questionnaire;
    private ?string $questionnaire_response;
    private ?string $lform;
    private ?string $lform_response;

    public function __construct()
    {
        parent::__construct();
        $this->setFormdir("questionnaire_assessments");
        $this->setFormName("questionnaire_assessment");
        $this->response_id = null;
        $this->activity = 1;
        $this->copyright = null;
        $this->response_meta = null;
        $this->questionnaire_id = null;
        $this->questionnaire = null;
        $this->questionnaire_response = null;
        $this->lform = null;
        $this->lform_response = null;
    }

    public function getFormTableDataForSave(): array
    {
        return [
            'date' => $this->getDate()->format("Y-m-d H:i:s")
            ,'response_id' => $this->getResponseId()
            ,'pid' => $this->getPid()
            ,'user' => $this->getUser()
            ,'groupname' => $this->getGroupname()
            ,'authorized' => $this->getAuthorized()
            ,'activity' => $this->getActivity()
            ,'copyright' => $this->getCopyright()
            ,'form_name' => $this->getFormName()
            ,'response_meta' => $this->getResponseMeta()
            ,'questionnaire_id' => $this->getQuestionnaireId()
            ,'questionnaire' => $this->getQuestionnaire()
            ,'questionnaire_response' => $this->getQuestionnaireResponse()
            ,'lform' => $this->getLform()
            ,'lform_response' => $this->getLformResponse()
        ];
    }

    public function getFormTableName(): string
    {
        return "form_questionnaire_assessments";
    }

    public function getResponseId(): ?string
    {
        return $this->response_id;
    }

    /**
     * @param mixed $response_id
     * @return $this
     */
    public function setResponseId($response_id): static
    {
        $this->response_id = $response_id;
        return $this;
    }

    public function getActivity(): int
    {
        return $this->activity;
    }

    /**
     * @param mixed $activity
     * @return $this
     */
    public function setActivity($activity): static
    {
        $this->activity = $activity;
        return $this;
    }

    public function getCopyright(): ?string
    {
        return $this->copyright;
    }

    /**
     * @param mixed $copyright
     * @return $this
     */
    public function setCopyright($copyright): static
    {
        $this->copyright = $copyright;
        return $this;
    }

    public function getResponseMeta(): ?string
    {
        return $this->response_meta;
    }

    /**
     * @param mixed $response_meta
     * @return $this
     */
    public function setResponseMeta($response_meta): static
    {
        $this->response_meta = $response_meta;
        return $this;
    }

    public function getQuestionnaireId(): ?string
    {
        return $this->questionnaire_id;
    }

    /**
     * @param mixed $questionnaire_id
     * @return $this
     */
    public function setQuestionnaireId($questionnaire_id): static
    {
        $this->questionnaire_id = $questionnaire_id;
        return $this;
    }

    public function getQuestionnaireResponse(): ?string
    {
        return $this->questionnaire_response;
    }

    /**
     * @param mixed $questionnaire_response
     * @return $this
     */
    public function setQuestionnaireResponse($questionnaire_response): static
    {
        $this->questionnaire_response = $questionnaire_response;
        return $this;
    }

    public function getLform(): ?string
    {
        return $this->lform;
    }

    /**
     * @param mixed $lform
     * @return $this
     */
    public function setLform($lform): static
    {
        $this->lform = $lform;
        return $this;
    }

    public function getLformResponse(): ?string
    {
        return $this->lform_response;
    }

    /**
     * @param mixed $lform_response
     * @return $this
     */
    public function setLformResponse($lform_response): static
    {
        $this->lform_response = $lform_response;
        return $this;
    }

    public function getQuestionnaire(): ?string
    {
        return $this->questionnaire;
    }

    /**
     * @param mixed $questionnaire
     * @return $this
     */
    public function setQuestionnaire($questionnaire): static
    {
        $this->questionnaire = $questionnaire;
        return $this;
    }
}
