<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_profile_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('school_name', 120)->default('Scholar');
            $table->timestamps();
        });

        DB::table('school_profile_settings')->insert([
            'id' => 1,
            'school_name' => 'Scholar',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('school_profile_settings');
    }
};
