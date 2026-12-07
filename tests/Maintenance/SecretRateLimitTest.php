<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\Mock\MockCache;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Services\MaintenanceService;
use Daycry\Maintenance\Storage\FileStorage;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * Brute-force protection for ?maintenance_secret= ($secretMaxAttempts).
 */
final class SecretRateLimitTest extends TestCase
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

    /**
     * @param array<string, string> $get
     * @param array<string, string> $headers
     */
    private function mockRequest(
        array $get = [],
        string $ip = '203.0.113.99',
        ?string $remoteAddr = null,
        array $headers = [],
    ): IncomingRequest {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getGet')->willReturnCallback(static fn ($k) => $get[$k] ?? null);
        $request->method('getCookie')->willReturn(null);
        $request->method('getIPAddress')->willReturn($ip);
        $request->method('getServer')->willReturnCallback(
            static fn ($k = null) => $k === 'REMOTE_ADDR' ? ($remoteAddr ?? $ip) : null,
        );
        $request->method('getHeaderLine')->willReturnCallback(static function ($name) use ($headers) {
            foreach ($headers as $key => $value) {
                if (strcasecmp($key, $name) === 0) {
                    return $value;
                }
            }

            return '';
        });
        $request->method('getUri')->willReturn(new URI('http://localhost/'));
        $request->method('isSecure')->willReturn(false);

        Services::injectMock('request', $request);

        return $request;
    }

    private function activate(Maintenance $config, array $data = []): void
    {
        (new FileStorage($config))->save(MaintenanceData::fromArray($data + [
            'message'       => 'Down',
            'secret_bypass' => true,
            'secret_key'    => 'right-secret',
        ]));
    }

    public function testWrongSecretsThrottleEvenCorrectOneAfterLimit(): void
    {
        $config = $this->makeConfig(['secretMaxAttempts' => 3, 'secretAttemptWindow' => 60]);
        $this->activate($config);

        $service = new MaintenanceService($config, null, null, new MockCache());

        // Correct secret works before any failures.
        $this->assertTrue($service->check($this->mockRequest(['maintenance_secret' => 'right-secret']))->allowed);

        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($service->check($this->mockRequest(['maintenance_secret' => 'guess-' . $i]))->allowed);
        }

        $throttled = false;
        Events::on('maintenance.secret_throttled', static function () use (&$throttled): void {
            $throttled = true;
        });

        $this->assertFalse($service->check($this->mockRequest(['maintenance_secret' => 'right-secret']))->allowed);
        $this->assertTrue($throttled);

        // Other IPs are unaffected.
        $this->assertTrue($service->check($this->mockRequest(['maintenance_secret' => 'right-secret'], '198.51.100.7'))->allowed);
    }

    public function testRateLimitDisabledByDefault(): void
    {
        $config = $this->makeConfig();
        $this->activate($config);

        $service = new MaintenanceService($config, null, null, new MockCache());

        for ($i = 0; $i < 20; $i++) {
            $service->check($this->mockRequest(['maintenance_secret' => 'nope']));
        }

        $this->assertTrue($service->check($this->mockRequest(['maintenance_secret' => 'right-secret']))->allowed);
    }
}
