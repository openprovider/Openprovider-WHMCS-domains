<?php

namespace OpenProvider\WhmcsRegistrar\Tests\Controllers\Hooks;

use Mockery;
use OpenProvider\API\ApiHelper;
use OpenProvider\WhmcsRegistrar\Controllers\Hooks\DomainController;
use OpenProvider\WhmcsRegistrar\src\Configuration;
use phpmock\mockery\PHPMockery;
use PHPUnit\Framework\TestCase;

class DomainExpiryTest extends TestCase
{
    /** @runInSeparateProcess */
    public function testRegistrationAndTransferUseConfiguredExpiryDate(): void
    {
        $api = Mockery::mock(ApiHelper::class);
        $api->shouldReceive('getDomain')->andReturn([
            'renewalDate' => '2026-09-16 00:00:00',
            'expirationDate' => '2026-09-22 00:00:00',
        ]);
        $model = Mockery::mock('alias:WeDevelopCoffee\\wPower\\Models\\Domain');
        $controller = new DomainController($api, $model);
        $vars = ['params' => ['registrar' => 'openprovider', 'domainid' => 42, 'sld' => 'example', 'tld' => 'es']];
        $dates = [];
        PHPMockery::mock('OpenProvider\\WhmcsRegistrar\\Controllers\\Hooks', 'localAPI')
            ->with('UpdateClientDomain', Mockery::any())
            ->andReturnUsing(function ($command, $data) use (&$dates) {
                $dates[] = $data['expirydate'];
            });

        $config = new \ReflectionProperty(Configuration::class, 'config');
        $config->setAccessible(true);
        $original = $config->getValue();
        try {
            foreach ([['renewalDateSync' => false], ['renewalDateSync' => true], ['other' => true]] as $values) {
                $config->setValue(null, $values);
                $controller->updateExpiryDateAfterRegistration($vars);
                $controller->updateExpiryDateAfterTransfer($vars);
            }
            $this->assertSame([
                '2026-09-22', '2026-09-22',
                '2026-09-16', '2026-09-16',
                '2026-09-16', '2026-09-16',
            ], $dates);
        } finally {
            $config->setValue(null, $original);
            Mockery::close();
        }
    }
}
