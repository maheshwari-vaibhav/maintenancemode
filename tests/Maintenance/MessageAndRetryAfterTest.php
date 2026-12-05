<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Services\MaintenanceService;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * lang: maintenance messages and Retry-After derived from the estimated end.
 */
final class MessageAndRetryAfterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['setting', 'filesystem', 'cookie', 'text']);
        $this->nukeAllStorage();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Services::reset();
        Factories::reset('config');
        $this->nukeAllStorage();
    }

    private function makeConfig(array $overrides = []): Maintenance
    {
        $config                    = new Maintenance();
        $config->enableLogging     = false;
        $config->allowSecretBypass = false;
        $config->secretBypassKey   = '';
        $config->useCache          = false;
        $config->driver            = 'file';
        $config->filePath          = WRITEPATH . 'maintenance/';

        foreach ($overrides as $property => $value) {
            $config->{$property} = $value;
        }

        return $config;
    }

    private function nukeAllStorage(): void
    {
        try {
            (new MaintenanceStorage($this->makeConfig()))->clearAll();
        } catch (Throwable) {
        }
    }

    public function testLangPrefixedMessageIsTranslated(): void
    {
        $service = new MaintenanceService($this->makeConfig());
        $data    = MaintenanceData::fromArray(['message' => 'lang:Maintenance.scheduled']);

        $this->assertSame(lang('Maintenance.scheduled'), $service->resolveMessage($data));
        $this->assertStringNotContainsString('lang:', $service->resolveMessage($data));
    }

    public function testPlainAndEmptyMessages(): void
    {
        $config  = $this->makeConfig(['defaultMessage' => 'Default text']);
        $service = new MaintenanceService($config);

        $this->assertSame('Plain', $service->resolveMessage(MaintenanceData::fromArray(['message' => 'Plain'])));
        $this->assertSame('Default text', $service->resolveMessage(MaintenanceData::fromArray(['message' => ''])));
        $this->assertSame('Default text', $service->resolveMessage(null));
    }

    public function testRetryAfterFromEstimatedEnd(): void
    {
        $data = MaintenanceData::fromArray(['message' => 'x', 'estimated_end' => time() + 600]);

        $fixed = new MaintenanceService($this->makeConfig(['retryAfterSeconds' => 3600]));
        $this->assertSame(3600, $fixed->getRetryAfterSeconds($data));

        $dynamic = new MaintenanceService($this->makeConfig([
            'retryAfterSeconds'          => 3600,
            'retryAfterFromEstimatedEnd' => true,
        ]));
        $seconds = $dynamic->getRetryAfterSeconds($data);
        $this->assertGreaterThan(590, $seconds);
        $this->assertLessThanOrEqual(600, $seconds);

        $overdue = MaintenanceData::fromArray(['message' => 'x', 'estimated_end' => time() - 10]);
        $this->assertSame(3600, $dynamic->getRetryAfterSeconds($overdue));
    }
}
