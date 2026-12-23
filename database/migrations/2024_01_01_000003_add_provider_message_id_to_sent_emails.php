<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // PostgreSQL cannot create an index concurrently inside a transaction.
    public $withinTransaction = false;

    public function up(): void
    {
        $tableName = $this->tableName();
        $connection = Schema::getConnection();
        $columnExists = Schema::hasColumn($tableName, 'provider_message_id');

        if (! $columnExists) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('provider_message_id')->nullable();
            });
        }

        if ($connection->getDriverName() === 'pgsql') {
            $grammar = $connection->getSchemaGrammar();
            $table = $grammar->wrapTable($tableName);
            $index = $grammar->wrap($connection->getTablePrefix().$tableName.'_provider_message_id_index');

            if ($columnExists) {
                // An interrupted concurrent build can leave an invalid index behind.
                $connection->statement("drop index concurrently if exists {$index}");
            }

            $connection->statement("create index concurrently {$index} on {$table} (\"provider_message_id\")");

            return;
        }

        if (! Schema::hasIndex($tableName, ['provider_message_id'])) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->index('provider_message_id');
            });
        }
    }

    public function down(): void
    {
        // Dropping the column also drops the index on PostgreSQL.
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            Schema::table($this->tableName(), function (Blueprint $table) {
                $table->dropIndex(['provider_message_id']);
            });
        }

        Schema::table($this->tableName(), function (Blueprint $table) {
            $table->dropColumn('provider_message_id');
        });
    }

    private function tableName(): string
    {
        $prefix = config('email-tracker.table_prefix', '');

        return $prefix ? "{$prefix}_sent_emails" : 'sent_emails';
    }
};
