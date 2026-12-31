<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Apps from Kelola Aplikasi appear by themselves as tiles on the RENTAK
 * dashboard (/welcome) for everyone allowed to open them. IT can hide one
 * (e.g. a test copy) and give it a short line under its name, because
 * `description` stays visible to IT staff only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosted_apps', function (Blueprint $table) {
            $table->string('dashboard_subtitle', 120)->nullable()->after('description');
            $table->boolean('show_on_dashboard')->default(true)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('hosted_apps', function (Blueprint $table) {
            $table->dropColumn('show_on_dashboard');
            $table->dropColumn('dashboard_subtitle');
        });
    }
};
