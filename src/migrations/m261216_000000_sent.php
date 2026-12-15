<?php
/**
 * Cron Guard plugin for Craft CMS
 *
 * @link      https://suprim.com.au
 * @author suprim <support@suprim.com.au> <https://suprim.com.au>
 * @copyright Copyright (c) 2026 suprim
 */

namespace suprim\cronguard\migrations;

use craft\db\Migration;
use suprim\cronguard\services\Runs;

/**
 * 1.2.0: a table of what’s sent once only, such as each week’s summary.
 */
class m261216_000000_sent extends Migration
{
    public function safeUp(): bool
    {
        self::createSentTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Runs::TABLE_SENT);

        return true;
    }

    public static function createSentTable(Migration $migration): void
    {
        if ($migration->db->tableExists(Runs::TABLE_SENT)) {
            return;
        }
        $migration->createTable(Runs::TABLE_SENT, [
            'id' => $migration->primaryKey(),
            'name' => $migration->string(64)->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ]);
        $migration->createIndex(null, Runs::TABLE_SENT, ['name'], true);
    }
}
