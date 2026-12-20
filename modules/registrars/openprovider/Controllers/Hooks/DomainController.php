<?php

namespace OpenProvider\WhmcsRegistrar\Controllers\Hooks;

use OpenProvider\API\ApiHelper;
use OpenProvider\WhmcsRegistrar\helpers\DomainFullNameToDomainObject;
use OpenProvider\WhmcsRegistrar\src\Notification;
use WHMCS\Database\Capsule;
use WeDevelopCoffee\wPower\Models\Domain;

/**
 * Class DomainController
 * OpenProvider Registrar module
 *
 * @copyright Copyright (c) Openprovider 2018
 */

class DomainController
{
    /**
     * @var ApiHelper
     */
    private $apiHelper;
    /**
     * @var Domain
     */
    private $domain;

    /**
     * DomainController constructor.
     * @param ApiHelper $apiHelper
     */
    public function __construct(ApiHelper $apiHelper, Domain $domain)
    {
        $this->apiHelper = $apiHelper;
        $this->domain = $domain;
    }

    /**
     * @param $vars
     * @return false|void
     */
    public function saveDomainEdit ($vars)
    {
        if(!isset($_POST['domain']) && !isset($_POST['autorenew']))
            return;

        // Get the domain details
        $domain = $this->domain->find($vars['domainid']);

        // Check if OpenProvider is the provider
        if($domain->registrar != 'openprovider' || $domain->status != 'Active')
            return false;

        try {
            $op_domain_obj      = DomainFullNameToDomainObject::convert($domain->domain);
            $op_domain          = $this->apiHelper->getDomain($op_domain_obj);
            $this->apiHelper->toggleAutorenewDomain($domain, $op_domain);
        } catch (\Exception $e) {
                \logModuleCall('OpenProvider', 'Update auto renew', $domain->domain, @$op_domain, $e->getMessage(), [$vars['Password']]);
            return false;
        }
    }

    /**
     * Remember the ID protection value shown on the admin domain page.
     *
     * @param array $vars
     * @return array
     */
    public function rememberIdProtection($vars)
    {
        $domain = $this->domain->find($vars['id'] ?? 0);

        if ($domain && $domain->registrar == 'openprovider') {
            $_SESSION['op_idprotection'][(int) $domain->id] = [
                'idprotection'       => (int) $domain->idprotection,
                'recurringamount'    => $domain->recurringamount,
                'registrationperiod' => (int) $domain->registrationperiod,
                'dnsmanagement'      => (int) $domain->dnsmanagement,
                'emailforwarding'    => (int) $domain->emailforwarding,
            ];
        }

        return [];
    }

    /**
     * Send the ID protection setting to Openprovider when the admin changed it.
     *
     * @param array $vars
     * @return void
     */
    public function syncIdProtection($vars)
    {
        $domainId = (int) ($vars['domainid'] ?? 0);
        $previous = $_SESSION['op_idprotection'][$domainId] ?? null;

        // The domain page was not viewed, so the toggle was not used
        if (!is_array($previous))
            return;

        $domain = $this->domain->find($domainId);

        if (!$domain || $domain->registrar != 'openprovider' || $domain->status != 'Active')
            return;

        // Unrelated edits must not change privacy at Openprovider
        if ((int) $domain->idprotection === $previous['idprotection'])
            return;

        $op_domain = null;
        try {
            $op_domain = $this->apiHelper->getDomain(DomainFullNameToDomainObject::convert($domain->domain));
            $this->apiHelper->toggleWhoisProtection($domain, $op_domain);
        } catch (\Exception $e) {
            \logModuleCall('OpenProvider', 'Save identity toggle', $domain->domain, $op_domain, $e->getMessage(), []);

            // Keep WHMCS matching Openprovider
            $update = ['idprotection' => $previous['idprotection']];

            // Restore the price only if ID protection was its only change
            $priceRestored = $this->onlyIdProtectionChangedPrice($domain, $previous);
            if ($priceRestored)
                $update['recurringamount'] = $previous['recurringamount'];

            Capsule::table('tbldomains')->where('id', $domainId)->update($update);

            $_SESSION['op_idprotection_error'] = [
                'domainid'      => $domainId,
                'message'       => $e->getMessage(),
                'priceRestored' => $priceRestored,
                'ts'            => time(),
            ];

            if ($e->getMessage() == 'Wpp contract is not signed') {
                (new Notification())->WPP_contract_unsigned_one_domain($domain->domain)
                    ->send_to_admins();
            }
            return;
        }

        $_SESSION['op_idprotection'][$domainId]['idprotection'] = (int) $domain->idprotection;
    }

    /**
     * Check that no other price input changed in the same save.
     *
     * @param object $domain
     * @param array $previous
     * @return bool
     */
    private function onlyIdProtectionChangedPrice($domain, array $previous): bool
    {
        foreach (['registrationperiod', 'dnsmanagement', 'emailforwarding'] as $field) {
            if ((int) $domain->$field !== ($previous[$field] ?? null))
                return false;
        }

        // A typed amount in the form is the admin's own price
        if (isset($_POST['recurringamount']) && !$this->samePrice($_POST['recurringamount'], $previous['recurringamount']))
            return false;

        return true;
    }

    /**
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    private function samePrice($a, $b): bool
    {
        return round((float) $a, 2) === round((float) $b, 2);
    }

    /**
     * Show the admin why the ID protection change was not saved.
     *
     * @param array $vars
     * @return string
     */
    public function idProtectionErrorPopup($vars)
    {
        $error = $_SESSION['op_idprotection_error'] ?? null;

        if (!$error || ($vars['filename'] ?? '') !== 'clientsdomains')
            return '';

        unset($_SESSION['op_idprotection_error']);

        // Only on the saved domain, right after the save
        $domainId = (int) ($_GET['id'] ?? $_GET['domainid'] ?? 0);
        if ($domainId !== (int) $error['domainid'] || time() - (int) $error['ts'] > 30)
            return '';

        $message = !empty($error['priceRestored'])
            ? 'Openprovider rejected the ID Protection change, so ID Protection and its price were set back to their previous values.'
            : 'Openprovider rejected the ID Protection change, so ID Protection was set back to its previous value. Other price settings also changed in this save, so the Recurring Amount was not changed: please check it.';
        $message .= ' Error: ' . $error['message'];
        $text = json_encode($message, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

        return <<<HTML
        <div class="modal fade" id="opIdProtectModal" tabindex="-1" role="dialog">
          <div class="modal-dialog" role="document">
            <div class="modal-content">
              <div class="modal-header" style="background:#f2dede;color:#a94442;">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span>&times;</span></button>
                <h4 class="modal-title" style="color:#a94442;">ID Protection: Not Changed</h4>
              </div>
              <div class="modal-body"><p id="opIdProtectMessage"></p></div>
              <div class="modal-footer"><button type="button" class="btn btn-danger" data-dismiss="modal">OK</button></div>
            </div>
          </div>
        </div>
        <script>
        (function () {
            var text = {$text};
            if (window.jQuery && jQuery.fn.modal) {
                jQuery(function () {
                    jQuery('#opIdProtectMessage').text(text);
                    jQuery('#opIdProtectModal').modal('show');
                });
            } else {
                alert(text);
            }
        })();
        </script>
        HTML;
    }

    /**
     * Hook handler for AfterRegistrarRegistration
     */
    public function updateExpiryDateAfterRegistration(array $vars): void
    {
        $this->updateExpiryDate($vars, 'AfterRegistrarRegistration');
    }

    /**
     * Hook handler for AfterRegistrarTransfer
     */
    public function updateExpiryDateAfterTransfer(array $vars): void
    {
        $this->updateExpiryDate($vars, 'AfterRegistrarTransfer');
    }

    /**
     * Shared logic to fetch and update expiry date from Openprovider API.
     *
     * @param array $vars
     * @param string $context
     * @return void
     */
    private function updateExpiryDate(array $vars, string $context): void
    {
        try {
            if (($vars['params']['registrar'] ?? '') !== 'openprovider') {
                return;
            }

            $domainId   = $vars['params']['domainid'] ?? null;
            $domainName = ($vars['params']['sld'] ?? '') . '.' . ($vars['params']['tld'] ?? '');

            if (!$domainId || !$domainName) {
                return;
            }

            // Fetch actual expiry from Openprovider API
            $domainObj = DomainFullNameToDomainObject::convert($domainName);
            $opDomain  = $this->apiHelper->getDomain($domainObj);

            if (!empty($opDomain['renewalDate'])) {
                $expiryDate = date('Y-m-d', strtotime($opDomain['renewalDate']));

                localAPI('UpdateClientDomain', [
                    'domainid'   => $domainId,
                    'expirydate' => $expiryDate,
                ]);
            }
        } catch (\Exception $e) {
            \logModuleCall(
                'OpenProvider',
                $context . ' Hook',
                ['domain' => $vars['params']['sld'] . '.' . $vars['params']['tld']],
                $e->getMessage(),
                [],
                []
            );
        }
    }
}
