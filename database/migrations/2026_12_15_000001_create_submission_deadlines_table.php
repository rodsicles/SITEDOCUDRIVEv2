<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('submission_deadlines')) {
            return;
        }

        Schema::create('submission_deadlines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_year_id')->constrained()->cascadeOnDelete();
            $table->string('semester', 10);
            // tg | lb | prelims | midterms | finals (an EQ term covers its TOS and TOQ)
            $table->string('item', 20);
            $table->dateTime('due_at');
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['school_year_id', 'semester', 'item'], 'submission_deadlines_term_item');
            $table->index('due_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_deadlines');
    }
};
