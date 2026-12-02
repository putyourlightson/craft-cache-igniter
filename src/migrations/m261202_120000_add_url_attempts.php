<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\cacheigniter\migrations;

use craft\db\Migration;
use putyourlightson\cacheigniter\records\UrlRecord;

class m261202_120000_add_url_attempts extends Migration
{
    public function safeUp(): bool
    {
        $table = UrlRecord::tableName();
        if (!$this->db->columnExists($table, 'attempts')) {
            $this->addColumn($table, 'attempts', $this->integer()->notNull()->defaultValue(0));
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropColumn(UrlRecord::tableName(), 'attempts');

        return true;
    }
}
