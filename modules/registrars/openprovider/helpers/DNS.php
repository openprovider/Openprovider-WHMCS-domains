<?php

namespace OpenProvider\WhmcsRegistrar\helpers;

use OpenProvider\API\APIConfig;
use OpenProvider\API\ApiHelper;
use OpenProvider\WhmcsRegistrar\src\Configuration;
use OpenProvider\WhmcsRegistrar\helpers\DomainFullNameToDomainObject;
use WHMCS\Database\Capsule;

class DNS
{
    /**
     * @var ApiHelper
     */
    private $apiHelper;
    
    /**
     * ConfigController constructor.
     */
    public function __construct(ApiHelper $apiHelper)
    {
        $this->apiHelper = $apiHelper;
    }

    /**
     * Get the DNS URL
     *
     * @param int $domain_id
     * @param bool $skipConfigCheck  Whether to ignore useNewDnsManagerFeature flag
     * @param string|false $fallbackUrl Local page for a managed zone without a panel URL
     * @return string|bool
     */
    public function getDnsUrlOrFail($domain_id, bool $skipConfigCheck = false, $fallbackUrl = false)
    {
        // Get the domain details
        $domain = Capsule::table('tbldomains')
            ->where('id', $domain_id)
            ->first();
        
        if (!$domain) {
            return false;
        }

        // Check if OpenProvider is the provider
        if($domain->registrar != 'openprovider' || $domain->status != 'Active')
            return false;

        $usePanel = $skipConfigCheck || Configuration::getOrDefault('useNewDnsManagerFeature', false) === true;
        $checkServers = !$skipConfigCheck && Configuration::getOrDefault('require_op_dns_servers', true);
        if (!$usePanel && (!$fallbackUrl || !$checkServers)) {
            return $fallbackUrl;
        }

        try {
            $domainOp = $this->apiHelper->getDomain(DomainFullNameToDomainObject::convert($domain->domain));
        } catch (\Exception $e) {
            logModuleCall('OpenProvider', 'getDomain', $domain->domain, $e->getMessage(), '', []);
            return $checkServers ? false : $fallbackUrl;
        }

        $sectigo = filter_var($domainOp['hasActiveSectigoZone'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || filter_var($domainOp['isSectigoDnsEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || stripos((string) ($domainOp['nsGroup'] ?? ''), 'sectigo') !== false;
        if ($checkServers && !$sectigo && !$this->usesOpenproviderNameservers($domainOp['nameServers'] ?? [])) {
            return false;
        }
        if (!$usePanel) {
            return $fallbackUrl;
        }

        try {
            $response = $this->apiHelper->getDnsDomainToken($domain->domain, $sectigo ? 'sectigo' : 'openprovider');
            return !empty($response['url']) ? $response['url'] : $fallbackUrl;
        } catch (\Exception $e) {
            logModuleCall('OpenProvider', 'getDnsDomainToken', $domain->domain, $e->getMessage(), '', []);
            return $fallbackUrl;
        }
    }

    private function usesOpenproviderNameservers(array $servers): bool
    {
        $names = [];
        foreach ($servers as $server) {
            $names[] = strtolower(rtrim($server['name'] ?? '', '.'));
        }

        return count(array_intersect(APIConfig::getDefaultNameservers(), $names)) >= 2;
    }
}
