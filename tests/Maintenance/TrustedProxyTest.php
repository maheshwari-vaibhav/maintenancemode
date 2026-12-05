<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Libraries\TrustedProxies;
use Daycry\Maintenance\Services\MaintenanceService;
use Daycry\Maintenance\Storage\FileStorage;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * Trusted-proxy presets ($trustedProxyPresets) used by the IP allow-list.
 */
final class TrustedProxyTest extends TestCase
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

    public function testCloudflarePresetUsesConnectingIpWhenPeerIsCloudflare(): void
    {
        $config = $this->makeConfig(['trustedProxyPresets' => ['cloudflare']]);
        $this->activate($config, ['allowed_ips' => ['192.0.2.10'], 'secret_bypass' => false]);

        $service = new MaintenanceService($config);
        $request = $this->mockRequest(ip: '104.16.1.1', headers: ['CF-Connecting-IP' => '192.0.2.10']);

        $this->assertSame('bypassed_ip', $service->check($request)->reason);
    }

    public function testCloudflareHeaderIgnoredWhenPeerIsNotCloudflare(): void
    {
        $config = $this->makeConfig(['trustedProxyPresets' => ['cloudflare']]);
        $this->activate($config, ['allowed_ips' => ['192.0.2.10'], 'secret_bypass' => false]);

        $service = new MaintenanceService($config);
        $request = $this->mockRequest(ip: '203.0.113.5', headers: ['CF-Connecting-IP' => '192.0.2.10']);

        $this->assertFalse($service->check($request)->allowed);
    }

    public function testUnknownPresetIsIgnored(): void
    {
        $this->assertNull(TrustedProxies::get('nope'));
        $this->assertNotNull(TrustedProxies::get('Cloudflare'));
    }
}
