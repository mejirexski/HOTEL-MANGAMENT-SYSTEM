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
        Schema::create('folio_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folio_id')->constrained()->restrictOnDelete();
            $table->string('outlet', 20);
            $table->string('line_type', 20)->default('manual');
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('unit_amount');   // kobo; negative for credits
            $table->bigInteger('amount');        // kobo; quantity x unit_amount
            $table->date('business_date')->index();
            $table->string('reference')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('reverses_item_id')->nullable()->unique()->constrained('folio_items')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['folio_id', 'business_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('folio_items');
    }
};
