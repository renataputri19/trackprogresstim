<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hosted HTML apps ("Aplikasi Web"): HTML files uploaded by IT staff and served
 * at /{category}/{year}/{slug}/.
 *
 * Purely additive: two new tables, no change to any existing table. The files
 * are kept in the database rather than on disk because only storage/app/public
 * survives a redeploy, and that folder is publicly served at /storage — files
 * there could be opened without passing the access check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('category', 50);
            $table->unsignedSmallInteger('year');
            $table->string('slug', 100);
            $table->text('description')->nullable();
            // public | auth (any logged-in user) | roles (see allowed_roles)
            $table->string('visibility', 20)->default('public');
            $table->json('allowed_roles')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One app per URL: the same slug may repeat in another year or category.
            $table->unique(['category', 'year', 'slug']);
            $table->index(['year', 'category']);
        });

        Schema::create('hosted_app_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            // Path inside the app: "index.html", "logo-bps.png", "img/peta.svg".
            $table->string('path', 191);
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->char('hash', 40); // sha1 of the raw bytes, used as the ETag
            $table->longText('content'); // base64 of the raw bytes
            $table->timestamps();

            $table->unique(['hosted_app_id', 'path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_app_files');
        Schema::dropIfExists('hosted_apps');
    }
};
