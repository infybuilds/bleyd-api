<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parent_requests', function (Blueprint $table) {
            $table->string('request_type', 48)
                ->default('parent_access')
                ->after('requester_user_id');
            $table->unsignedTinyInteger('requested_additional_slots')
                ->nullable()
                ->after('request_type');
            $table->index(
                ['request_type', 'status', 'created_at'],
                'parent_requests_request_type_status_created_at_index'
            );
        });

        DB::table('parent_requests')
            ->whereNull('request_type')
            ->update([
                'request_type' => 'parent_access',
            ]);
    }

    public function down(): void
    {
        Schema::table('parent_requests', function (Blueprint $table) {
            $table->dropIndex('parent_requests_request_type_status_created_at_index');
            $table->dropColumn(['request_type', 'requested_additional_slots']);
        });
    }
};
