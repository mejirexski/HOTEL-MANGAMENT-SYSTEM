<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folio_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount');                 // kobo; negative for refunds and reversals
            $table->string('method', 20);
            $table->string('type', 20)->default('payment');
            $table->string('reference')->nullable();      // receipt, bank or POS slip number
            $table->string('gateway_reference')->nullable()->unique();
            $table->foreignId('original_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->string('reason')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('shift_id')->nullable()->index();   // FR-08
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->index(['folio_id', 'paid_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
