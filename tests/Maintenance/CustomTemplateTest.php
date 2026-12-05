<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\Controllers\Maintenance as MaintenanceController;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * Blocked HTML requests are rendered with --render / $templateByEnv / $customTemplate.
 */
final class CustomTemplateTest extends TestCase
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

    public function testCustomTemplateIsRenderedOnBlockedRequest(): void
    {
        $config = $this->makeConfig([
            'customTemplate'    => 'Tests\Support\Views\welcome_message',
            'retryAfterSeconds' => 120,
        ]);
        Factories::injectMock('config', 'Maintenance', $config);

        (new MaintenanceStorage($config))->save(['message' => 'Custom page', 'allowed_ips' => []]);
        $this->mockRequest('/');

        $response = MaintenanceController::check();

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('120', $response->getHeaderLine('Retry-After'));
        $this->assertNotSame('', (string) $response->getBody());
    }
}
