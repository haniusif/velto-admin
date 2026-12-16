<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            // Set when captured money could not buy what it was meant for and
            // went to the customer's wallet instead. A later card refund must
            // take that credit back, or the customer is repaid twice.
            $table->string('settlement', 24)->nullable()->after('status');

            // Back-off for payments:reconcile.
            $table->unsignedSmallInteger('check_count')->default(0);
            $table->timestamp('next_check_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropColumn(['settlement', 'check_count', 'next_check_at']);
        });
    }
};
