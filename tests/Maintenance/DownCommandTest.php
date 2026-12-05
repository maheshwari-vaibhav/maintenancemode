<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Storage\FileStorage;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * mm:down estimated end, scheduled windows and stale-window replacement.
 */
final class DownCommandTest extends TestCase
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

        foreach (glob(WRITEPATH . 'maintenance/down*') ?: [] as $leftover) {
            @unlink($leftover);
        }
    }

    public function testDownEstimatedEndCountsFromScheduledStart(): void
    {
        $config = $this->makeConfig();
        Factories::injectMock('config', 'Maintenance', $config);

        command('mm:down -message "Later" -ip "10.0.0.1" -duration 30 -start "+2 hours"');

        $data = (new FileStorage($config))->getData();
        $this->assertNotNull($data);
        $this->assertSame($data->scheduled_start + 1800, $data->estimated_end);
    }

    public function testDownEstimatedEndUsesExplicitEnd(): void
    {
        $config = $this->makeConfig();
        Factories::injectMock('config', 'Maintenance', $config);

        command('mm:down -message "Window" -ip "10.0.0.1" -duration 5 -end "+3 hours"');

        $data = (new FileStorage($config))->getData();
        $this->assertNotNull($data);
        $this->assertSame($data->scheduled_end, $data->estimated_end);
    }

    public function testDownReplacesExpiredWindow(): void
    {
        $config = $this->makeConfig();
        Factories::injectMock('config', 'Maintenance', $config);

        (new FileStorage($config))->save(MaintenanceData::fromArray([
            'message'       => 'Old window',
            'scheduled_end' => time() - 60,
        ]));

        command('mm:down -message "New window" -ip "10.0.0.1"');

        $data = (new FileStorage($config))->getData();
        $this->assertNotNull($data);
        $this->assertSame('New window', $data->message);
    }
}
