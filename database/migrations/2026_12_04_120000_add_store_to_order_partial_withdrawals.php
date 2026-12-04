<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_partial_withdrawals', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_partial_withdrawals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
        });
    }
};
