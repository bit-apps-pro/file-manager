<?php

use BitApps\FM\Config;
use BitApps\FM\Drive\WpDriveRecords;
use BitApps\FM\Vendor\BitApps\WPDatabase\Blueprint;
use BitApps\FM\Vendor\BitApps\WPDatabase\Connection;
use BitApps\FM\Vendor\BitApps\WPDatabase\Schema;
use BitApps\FM\Vendor\BitApps\WPKit\Migration\Migration;

if (!\defined('ABSPATH')) {
    exit;
}

final class BitAppsFMDrivesTableMigration extends Migration
{
    /**
     * Creates the drives table when it is missing.
     */
    public function up()
    {
        self::schema()->create(WpDriveRecords::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('name')->length(191);
            $table->string('service')->length(32);
            $table->string('status')->length(32);
            $table->longtext('settings');
            $table->longtext('secrets');
            $table->longtext('access');
            $table->int('created_by', 11);
            $table->datetime('created_at');
            $table->datetime('updated_at');
        });
    }

    /**
     * Drops the drives table, with the same prefix up() used.
     */
    public function down()
    {
        self::schema()->drop(WpDriveRecords::TABLE);
    }

    /**
     * Returns the schema builder with this plugin's table prefix.
     */
    private static function schema(): Schema
    {
        return Schema::withPrefix(Connection::wpPrefix() . Config::VAR_PREFIX);
    }
}
