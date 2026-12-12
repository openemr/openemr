<?php

/**
 * Handles the Patient Flags dashboard card's form: sets or clears one of the current patient's
 * flags, then sends the browser back to the dashboard with the result in the query string.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Patient\Cards\PatientFlagsViewCard;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagChange;
use OpenEMR\Services\PatientFlags\PatientFlagChangeNotAnnouncedException;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Services\PatientFlags\PatientFlagRefusedException;
use OpenEMR\Services\PatientFlags\PatientFlagService;
use OpenEMR\Services\PatientFlags\PatientId;
use OpenEMR\Services\PatientFlags\UserId;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PatientFlagsCardController
{
    /** The dashboard, beside this handler's entry point. */
    public const DASHBOARD = 'demographics.php';
    /** The dashboard's parameter that reloads a patient's chart and the patient header with it. */
    public const QUERY_SET_PID = 'set_pid';

    public function __construct(
        private PatientFlagService $service,
        private SessionInterface $session,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Requires a POST with a valid CSRF token, patients/flags write, and the patient open in the
     * session.
     */
    public function handle(Request $request): Response
    {
        if ($request->getMethod() !== 'POST') {
            return new RedirectResponse(self::DASHBOARD, Response::HTTP_SEE_OTHER);
        }
        if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $this->session)) {
            CsrfUtils::csrfNotVerified();
        }
        if (!AclMain::aclCheckCore('patients', 'flags', '', 'write')) {
            AccessDeniedHelper::deny('ACL check failed for patients/flags write: set a patient flag');
        }

        return new RedirectResponse(
            self::DASHBOARD . '?' . http_build_query($this->apply($request->request)),
            Response::HTTP_SEE_OTHER
        );
    }

    /**
     * Make the posted change and say how it went, as the dashboard's query parameters. When the
     * change is refused or fails, the answer chosen goes back too, so the form reopens on it. The
     * reason does not: it can hold clinical detail, which doesn't belong in a URL.
     *
     * @param InputBag<string> $post
     * @return array<string, int|string>
     */
    public function apply(InputBag $post): array
    {
        $definitionId = $post->getInt('definition_id');
        $postedPid = $post->getInt('pid');
        $sessionPid = $this->sessionPid();
        if ($postedPid > 0 && $sessionPid > 0 && $postedPid !== $sessionPid) {
            // The form was for a patient another window has since replaced in this session. Change
            // nothing, and reload the open patient's chart with set_pid so the patient header
            // follows it: without that the header would still name the form's patient over the
            // other patient's dashboard. The open patient needs no CSRF token to reopen.
            $this->logger->info('Patient flag change refused: another patient is open', ['definition_id' => $definitionId]);

            return [
                self::QUERY_SET_PID => $sessionPid,
                PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_PATIENT_CHANGED,
            ];
        }
        try {
            $change = $this->parse($post);
            $this->service->setFlag($change, $this->userId());
        } catch (PatientFlagRefusedException $e) {
            $this->logger->info('Patient flag change refused', ['refusal' => $e->refusal->name, 'definition_id' => $definitionId]);
            if ($e->refusal === PatientFlagRefusal::PatientNotFound) {
                // The post was for another patient (or none); don't reopen a form on this one.
                return [PatientFlagsViewCard::QUERY_ERROR => $e->refusal->name];
            }

            return [
                PatientFlagsViewCard::QUERY_ERROR => $e->refusal->name,
                PatientFlagsViewCard::QUERY_FLAG => $definitionId,
                PatientFlagsViewCard::QUERY_OPTION => self::postedOption($post),
            ];
        } catch (PatientFlagChangeNotAnnouncedException $e) {
            // Saved, so the card shows it saved, with a warning that the announcement failed.
            $this->logger->error('Patient flag change saved but not announced', [
                'definition_id' => $e->event->definitionId->value,
                'pid' => $e->event->pid->value,
                'exception' => $e,
            ]);

            return [
                PatientFlagsViewCard::QUERY_SAVED => $e->event->definitionId->value,
                PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_NOT_ANNOUNCED,
            ];
        } catch (SqlQueryException $e) {
            $this->logger->error('Patient flag change failed', ['definition_id' => $definitionId, 'exception' => $e]);

            return [
                PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_SAVE_FAILED,
                PatientFlagsViewCard::QUERY_FLAG => $definitionId,
                PatientFlagsViewCard::QUERY_OPTION => self::postedOption($post),
            ];
        }

        return [PatientFlagsViewCard::QUERY_SAVED => $change->definitionId->value];
    }

    /**
     * @param InputBag<string> $post
     * @throws PatientFlagRefusedException when the patient is not the one open, or an id is missing
     */
    private function parse(InputBag $post): PatientFlagChange
    {
        $pid = $post->getInt('pid');
        if ($pid <= 0 || $pid !== $this->sessionPid()) {
            // The card only changes the patient open in this session.
            throw new PatientFlagRefusedException(PatientFlagRefusal::PatientNotFound);
        }
        $definitionId = $post->getInt('definition_id');
        if ($definitionId <= 0) {
            throw new PatientFlagRefusedException(PatientFlagRefusal::FlagNotFound);
        }
        $optionText = $post->getString('option_id');
        $optionId = null;
        if ($optionText !== '') {
            $option = filter_var($optionText, FILTER_VALIDATE_INT);
            if ($option === false || $option <= 0) {
                throw new PatientFlagRefusedException(PatientFlagRefusal::AnswerNotOffered);
            }
            $optionId = new FlagOptionId($option);
        }

        return new PatientFlagChange(new PatientId($pid), new FlagDefinitionId($definitionId), $optionId, $post->getString('note'));
    }

    /**
     * The answer posted, as the card reads it back: its id, or 0 for "Not answered" (and for
     * anything that isn't an id).
     *
     * @param InputBag<string> $post
     */
    private static function postedOption(InputBag $post): int
    {
        $option = filter_var($post->getString('option_id'), FILTER_VALIDATE_INT);

        return $option === false || $option <= 0 ? 0 : $option;
    }

    private function sessionPid(): int
    {
        $pid = filter_var($this->session->get('pid'), FILTER_VALIDATE_INT);

        return $pid === false ? 0 : $pid;
    }

    /**
     * The signed-in user; the ACL check before this has already required one.
     */
    private function userId(): UserId
    {
        $userId = filter_var($this->session->get('authUserID'), FILTER_VALIDATE_INT);
        if ($userId === false) {
            throw new \UnexpectedValueException('No signed-in user to record the flag change against');
        }

        return new UserId($userId);
    }
}
