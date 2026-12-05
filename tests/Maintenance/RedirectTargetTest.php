<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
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
 * The window's --redirect target is excluded from maintenance so a same-site redirect cannot loop.
 */
final class RedirectTargetTest extends TestCase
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

    private function mockRequest(string $path = '/', string $host = 'localhost'): IncomingRequest
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getGet')->willReturn(null);
        $request->method('getCookie')->willReturn(null);
        $request->method('getIPAddress')->willReturn('203.0.113.99');
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getUri')->willReturn(new URI('http://' . $host . $path));
        $request->method('isSecure')->willReturn(false);

        Services::injectMock('request', $request);

        return $request;
    }

    public function testSameSiteRedirectTargetIsReachable(): void
    {
        $config = $this->makeConfig();
        (new FileStorage($config))->save(MaintenanceData::fromArray([
            'message'      => 'x',
            'redirect_url' => '/status',
        ]));

        $service = new MaintenanceService($config);

        $this->assertSame('redirect_target', $service->check($this->mockRequest('/status'))->reason);
        $this->assertSame('redirect_target', $service->check($this->mockRequest('/status/'))->reason);
        $this->assertFalse($service->check($this->mockRequest('/dashboard'))->allowed);
    }

    public function testAbsoluteRedirectOnOtherHostIsNotExcluded(): void
    {
        $config = $this->makeConfig();
        (new FileStorage($config))->save(MaintenanceData::fromArray([
            'message'      => 'x',
            'redirect_url' => 'https://status.example.com/status',
        ]));

        $result = (new MaintenanceService($config))->check($this->mockRequest('/status'));

        $this->assertFalse($result->allowed);
    }
}
