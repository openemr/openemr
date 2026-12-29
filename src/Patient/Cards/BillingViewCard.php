<?php

/**
 * BillingViewCard - presentation view of a patient's billing information in a card widget.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Patient\Cards;

use OpenEMR\Billing\PatientBalance\PatientBalanceLedger;
use OpenEMR\Billing\PatientBalance\PatientBalanceLoader;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Services\Globals\UserSettingsService;
use OpenEMR\Services\Insurance\EffectiveInsuranceRule;

class BillingViewCard extends CardModel
{
    private const TEMPLATE_FILE = 'patient/card/billing.html.twig';

    private const CARD_ID = 'billing';

    public function __construct(
        private $pid,
        private $insco_name,
        private $billingNote,
        private $primaryInsurance,
        array $opts = [],
        private readonly PatientBalanceLoader $balanceLoader = new PatientBalanceLoader(),
    ) {
        $opts = $this->setupOpts($opts);
        parent::__construct($opts);
    }
    private function setupOpts(array $opts)
    {
        $opts['acl'] = [];
        $opts['title'] = xl('Billing');
        $opts['identifier'] = self::CARD_ID;
        $opts['templateFile'] = self::TEMPLATE_FILE;
        $opts['initiallyCollapsed'] = (UserSettingsService::getUserSetting(self::CARD_ID . '_expand') == 0);
        $opts['templateVariables'] = [];
        return $opts;
    }


    public function getTemplateVariables(): array
    {
        // having us do this allows us to defer the execution of the expensive functions until we need them
        $templateVars = parent::getTemplateVariables();
        $billingDataVars = $this->setupBillingData();
        return array_merge($templateVars, $billingDataVars);
    }

    private function setupBillingData(): array
    {
        $pid = $this->pid;
        $ed = $this->getEventDispatcher();
        $forceBillingExpandAlways = OEGlobalsBag::getInstance()->getBoolean('force_billing_widget_open');
        $patientId = EffectiveInsuranceRule::storedId($pid);
        $ledger = $patientId === null
            ? new PatientBalanceLedger([])
            : $this->balanceLoader->load($patientId);
        $patientbalance = $ledger->balance(false);
        $insurancebalance = $ledger->balance(true) - $patientbalance;
        $totalbalance = $patientbalance + $insurancebalance;
        $unallocated_amt = get_unallocated_patient_balance($pid);
        $collectionbalance = $ledger->balance(false, true);

        $id = self::CARD_ID . "_ps_expand";
        $dispatchResult = $ed->dispatch(new RenderEvent('billing'), RenderEvent::EVENT_HANDLE);

        $viewArgs = [
            'title' => xl('Billing'),
            'id' => $id,
            'initiallyCollapsed' => UserSettingsService::getUserSetting($id) == 0,
            'hideBtn' => true,
            'patientBalance' => $patientbalance,
            'insuranceBalance' => $insurancebalance,
            'totalBalance' => $totalbalance,
            'collectionBalance' => $collectionbalance,
            'unallocated' => $unallocated_amt,
            'forceAlwaysOpen' => $forceBillingExpandAlways,
            'prependedInjection' => $dispatchResult->getPrependedInjection(),
            'appendedInjection' => $dispatchResult->getAppendedInjection(),
        ];

        if (!empty($this->billingNote)) {
            $viewArgs['billingNote'] = $this->billingNote;
        }

        if (!empty($this->primaryInsurance['provider'])) {
            $viewArgs['provider'] = true;
            $viewArgs['insName'] = $this->insco_name;
            $viewArgs['copay'] = $this->primaryInsurance['copay'];
            $viewArgs['effDate'] = $this->primaryInsurance['effdate'];
            $viewArgs['effDateEnd'] = $this->primaryInsurance['effdate_end'];
        }
        return $viewArgs;
    }
}
