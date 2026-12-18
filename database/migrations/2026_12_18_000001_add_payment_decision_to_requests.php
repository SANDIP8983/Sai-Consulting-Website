<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requests', function (Blueprint $table): void {
            // Null preserves pre-existing requests and distinguishes a decision still to be made.
            $table->boolean('payment_required')->nullable();
            $table->timestamp('payment_received_at')->nullable();
            $table->foreignId('payment_received_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payment_received_by');
            $table->dropColumn(['payment_required', 'payment_received_at']);
        });
    }
};
