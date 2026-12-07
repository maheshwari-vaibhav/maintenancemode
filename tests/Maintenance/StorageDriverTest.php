<?php

namespace Tests\Maintenance;

use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use Daycry\Maintenance\Config\Maintenance;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\MaintenanceStorage;
use Daycry\Maintenance\Storage\DatabaseStorage;
use Daycry\Maintenance\Storage\FileStorage;
use Daycry\Maintenance\Storage\StorageFactory;
use Tests\Support\TestCase;
use Throwable;

/**
 * @internal
 *
 * Storage driver resolution, atomic file writes and file-to-cache migration.
 */
final class StorageDriverTest extends TestCase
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

    public function testFactoryBuildsDatabaseDriver(): void
    {
        $storage = StorageFactory::make($this->makeConfig(['driver' => 'database']));

        $this->assertInstanceOf(DatabaseStorage::class, $storage);
        $this->assertSame('database', StorageFactory::driverName($this->makeConfig(['driver' => 'database'])));
    }
}
