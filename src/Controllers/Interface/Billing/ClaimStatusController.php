<?php

/**
 * Checks one of the current patient's encounters with its payer in real time and shows
 * what the payer said: the dialog the Visit History billing view opens.
 *
 * Needs acct/eob or acct/bill write, as the Billing Manager link beside it does. The check
 * sends a request to the payer, so the link carries a CSRF token.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Billing;

use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusClient;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

final readonly class ClaimStatusController
{
    public const TEMPLATE = 'billing/claim_status.html.twig';

    public function __construct(
        private ClaimStatusRepository $repository,
        private ClaimStatusClient $client,
        private Environment $twig,
        private SessionInterface $session,
        private LoggerInterface $logger,
    ) {
    }

    public function dispatchAction(Request $request): Response
    {
        if (!AclMain::aclCheckCore('acct', 'eob', '', 'write') && !AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
            AccessDeniedHelper::denyWithTemplate('ACL check failed for acct/eob or acct/bill: Claim Status', xl('Claim Status'));
        }
        if (!CsrfUtils::verifyCsrfToken($request->query->getString('csrf_token_form'), $this->session)) {
            CsrfUtils::csrfNotVerified();
        }

        return $this->show($request);
    }

    /**
     * Check the encounter the query names, for the payer level it names or the level being
     * billed. Access and the CSRF token are already checked.
     */
    public function show(Request $request): Response
    {
        $encounterParam = $request->query->getString('encounter');
        $encounter = ctype_digit($encounterParam) ? (int) $encounterParam : 0;
        $payerLevel = match ($request->query->getString('payer_level')) {
            '1' => 1,
            '2' => 2,
            '3' => 3,
            default => null,
        };
        $pid = $this->session->get('pid');

        $context = [
            'encounter' => $encounter,
            'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
            'target' => null,
            'statuses' => [],
            'errors' => [],
            'httpStatus' => 0,
            'failure' => '',
        ];

        try {
            if ($encounter === 0 || !is_numeric($pid)) {
                throw new ClaimStatusException('Choose an encounter of the current patient');
            }
            $target = $this->repository->forEncounter($encounter, $payerLevel, (int) $pid);
            $response = $this->client->check($target->partner, $target->inquiry);
            $context['target'] = $target;
            $context['statuses'] = $response->statuses();
            $context['errors'] = $response->errors();
            $context['httpStatus'] = $response->httpStatus;
        } catch (ClaimStatusException $e) {
            // The message is written for the biller and names no patient data; the HTTP
            // client error behind it, if any, goes only to the log.
            $this->logger->warning('Claim status check failed', ['encounter' => $encounter, 'exception' => $e]);
            $context['failure'] = $e->getMessage();
        }

        return new Response(
            $this->twig->render(self::TEMPLATE, $context),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8'],
        );
    }
}
