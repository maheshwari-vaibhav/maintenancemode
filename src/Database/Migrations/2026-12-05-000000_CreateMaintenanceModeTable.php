<?php

namespace Daycry\Maintenance\Database\Migrations;

use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use Daycry\Maintenance\Config\Maintenance as MaintenanceConfig;

/**
 * Table for the 'database' storage driver.
 *
 *     php spark migrate -n "Daycry\Maintenance"
 */
class CreateMaintenanceModeTable extends Migration
{
    private string $table;

    public function __construct(?Forge $forge = null)
    {
        /** @var MaintenanceConfig $maintenance */
        $maintenance = config('Maintenance');
        $this->table = $maintenance->dbTable;

        if ($maintenance->dbGroup !== null) {
            $this->DBGroup = $maintenance->dbGroup;
        }

        parent::__construct($forge);
    }

    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'payload'    => ['type' => 'TEXT'],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable($this->table, true);
    }

    public function down(): void
    {
        $this->forge->dropTable($this->table, true);
    }
}
