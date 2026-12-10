<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_catalog_subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('name_key')->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_catalog_subjects');
    }
};
