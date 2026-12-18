<?php

namespace OpenProvider\WhmcsRegistrar\Tests\helpers;

use Mockery;
use OpenProvider\API\ApiHelper;
use OpenProvider\WhmcsRegistrar\helpers\DNS;
use OpenProvider\WhmcsRegistrar\src\Configuration;
use PHPUnit\Framework\TestCase;

class DnsSidebarTest extends TestCase
{
    /** @runInSeparateProcess */
    public function testSidebarOnlyOffersManagedDns(): void
    {
        $db = Mockery::mock('alias:WHMCS\\Database\\Capsule');
        $db->shouldReceive('table')->with('tbldomains')->andReturnSelf();
        $db->shouldReceive('where')->with('id', 42)->andReturnSelf();
        $db->shouldReceive('first')->andReturn((object) [
            'registrar' => 'openprovider', 'status' => 'Active', 'domain' => 'example.org',
        ]);

        $external = ['nameServers' => [['name' => 'ns1.example.org'], ['name' => 'ns2.example.org']]];
        $managed = ['nameServers' => [['name' => 'NS2.OPENPROVIDER.BE.'], ['name' => 'ns1.openprovider.nl']]];
        $duplicate = ['nameServers' => [['name' => 'ns1.openprovider.nl'], ['name' => 'ns1.openprovider.nl']]];
        $api = Mockery::mock(ApiHelper::class);
        $api->shouldReceive('getDomain')->times(6)->andReturn(
            $external, $duplicate, $managed, $external, $managed, ['hasActiveSectigoZone' => true]
        );
        $api->shouldReceive('getDnsDomainToken')->once()->with('example.org', 'openprovider')->andReturn(['url' => 'panel']);
        $api->shouldReceive('getDnsDomainToken')->once()->with('example.org', 'sectigo')->andReturn(['url' => 'sectigo']);
        $dns = new DNS($api);
        $config = new \ReflectionProperty(Configuration::class, 'config');
        $config->setAccessible(true);
        $original = $config->getValue();
        try {
            $config->setValue(null, ['useNewDnsManagerFeature' => false]);
            $this->assertFalse($dns->getDnsUrlOrFail(42, false, 'local'));
            $this->assertFalse($dns->getDnsUrlOrFail(42, false, 'local'));
            $this->assertSame('local', $dns->getDnsUrlOrFail(42, false, 'local'));

            $config->setValue(null, ['useNewDnsManagerFeature' => true]);
            $this->assertFalse($dns->getDnsUrlOrFail(42, false, 'local'));
            $this->assertSame('panel', $dns->getDnsUrlOrFail(42, false, 'local'));
            $this->assertSame('sectigo', $dns->getDnsUrlOrFail(42, false, 'local'));

            $config->setValue(null, ['require_op_dns_servers' => false]);
            $this->assertSame('local', $dns->getDnsUrlOrFail(42, false, 'local'));
        } finally {
            $config->setValue(null, $original);
            Mockery::close();
        }
    }
}
