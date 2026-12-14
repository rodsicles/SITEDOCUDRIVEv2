<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compliance_snapshots')) {
            return;
        }

        // One row per day × school year × semester × program × section (all | prelims | midterms | finals | guides).
        // Written by `compliance:snapshot` so Analytics can chart progress over time.
        Schema::create('compliance_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date');
            $table->foreignId('school_year_id')->constrained()->cascadeOnDelete();
            $table->string('semester', 10);
            $table->string('program', 20);
            $table->string('section', 20);
            $table->unsignedInteger('required')->default(0);
            $table->unsignedInteger('on_time')->default(0);
            $table->unsignedInteger('late')->default(0);
            $table->unsignedInteger('not_submitted')->default(0);
            $table->unsignedInteger('not_yet_due')->default(0);
            $table->timestamps();
            $table->unique(['snapshot_date', 'school_year_id', 'semester', 'program', 'section'], 'compliance_snapshots_day_key');
            $table->index(['school_year_id', 'semester', 'section']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_snapshots');
    }
};
