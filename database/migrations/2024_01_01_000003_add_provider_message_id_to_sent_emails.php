<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->tableName(), function (Blueprint $table) {
            $table->string('provider_message_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table($this->tableName(), function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
        });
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
