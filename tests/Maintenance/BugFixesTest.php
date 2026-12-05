<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\Controllers\Maintenance as MaintenanceController;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Services\MaintenanceService;
use Daycry\Maintenance\Storage\FileStorage;
use Daycry\Maintenance\Storage\StorageFactory;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * Regression tests for the fixes on the fix/bug-fixes branch.
 */
final class BugFixesTest extends TestCase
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

    // ---------- Redirect target is excluded (no redirect loop) ----------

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

    // ---------- Custom templates are actually rendered ----------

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

    // ---------- mm:down ----------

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

    // ---------- Storage ----------

    public function testDriverNameHonoursExplicitDriverOverLegacyFlag(): void
    {
        $this->assertSame('file', StorageFactory::driverName($this->makeConfig(['driver' => 'file', 'useCache' => true])));
        $this->assertSame('cache', StorageFactory::driverName($this->makeConfig(['driver' => 'cache', 'useCache' => false])));
        $this->assertSame('cache', StorageFactory::driverName($this->makeConfig(['driver' => null, 'useCache' => true])));
    }

    public function testFileSaveLeavesNoTempFilesBehind(): void
    {
        $config  = $this->makeConfig();
        $storage = new FileStorage($config);

        $this->assertTrue($storage->save(MaintenanceData::fromArray(['message' => 'one'])));
        $this->assertTrue($storage->save(MaintenanceData::fromArray(['message' => 'two'])));

        $this->assertSame('two', $storage->getData()?->message);
        $this->assertSame([], glob(WRITEPATH . 'maintenance/down.tmp*') ?: []);
    }

    public function testMigrateToCacheRefusesForFileDriverUnlessForced(): void
    {
        $config  = $this->makeConfig(['driver' => 'file']);
        $storage = new MaintenanceStorage($config);

        (new FileStorage($config))->save(MaintenanceData::fromArray(['message' => 'migrate me']));

        $this->assertFalse($storage->migrateToCache());
        $this->assertTrue($storage->migrateToCache(true));
        $this->assertFalse((new FileStorage($config))->isActive());
    }
}
