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

        if ($domain && $domain->registrar == 'openprovider')
            $_SESSION['op_idprotection'][(int) $domain->id] = (int) $domain->idprotection;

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
        if ($previous === null)
            return;

        $domain = $this->domain->find($domainId);

        if (!$domain || $domain->registrar != 'openprovider' || $domain->status != 'Active')
            return;

        // Unrelated edits must not change privacy at Openprovider
        if ((int) $domain->idprotection === $previous)
            return;

        $_SESSION['op_idprotection'][$domainId] = (int) $domain->idprotection;

        $op_domain = null;
        try {
            $op_domain = $this->apiHelper->getDomain(DomainFullNameToDomainObject::convert($domain->domain));
            $this->apiHelper->toggleWhoisProtection($domain, $op_domain);
        } catch (\Exception $e) {
            \logModuleCall('OpenProvider', 'Save identity toggle', $domain->domain, $op_domain, $e->getMessage(), []);

            if ($e->getMessage() == 'Wpp contract is not signed') {
                (new Notification())->WPP_contract_unsigned_one_domain($domain->domain)
                    ->send_to_admins();
            }
        }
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
