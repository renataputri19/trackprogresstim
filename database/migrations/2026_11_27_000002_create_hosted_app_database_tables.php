<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App databases for hosted HTML apps: each app can keep its own tables, rows
 * and login accounts in RENTAK's database instead of an outside service such
 * as Supabase. The app reaches them through /{category}/{year}/{slug}/_db.
 *
 * Rows are stored as JSON documents (hosted_app_rows.data), so an app adding
 * a column or a table never needs a migration on the production database.
 *
 * Purely additive: five new tables plus two columns on hosted_apps (created
 * by the previous migration); no existing RENTAK table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosted_apps', function (Blueprint $table) {
            $table->boolean('db_enabled')->default(false)->after('is_active');
            // {"function_pack": "simpati", "role_source": "profiles.role"}
            $table->json('db_settings')->nullable()->after('db_enabled');
        });

        Schema::create('hosted_app_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            $table->string('name', 63)->collation('utf8mb4_bin');
            // Column(s) identifying a row; comma-separated when composite ("jenis,tahun").
            $table->string('primary_key', 191)->default('id');
            // How a missing key is filled on insert: bigint (counter), uuid, or manual.
            $table->string('id_type', 10)->default('bigint');
            $table->unsignedBigInteger('next_id')->default(1);
            $table->json('unique_keys')->nullable(); // [["nama"], ["jenis","tahun"]]
            $table->json('defaults')->nullable();    // {"dibuat_pada": "now()", "dibuat_oleh": "auth.uid()"}
            $table->json('access')->nullable();      // {"select": ["auth"], "update": ["role:admin", "owner:dibuat_oleh"], ...}
            $table->timestamps();

            $table->unique(['hosted_app_id', 'name']);
        });

        Schema::create('hosted_app_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            $table->string('table_name', 63)->collation('utf8mb4_bin');
            // The row's primary-key value as text; binary so "A" and "a" stay distinct.
            $table->string('row_key', 191)->collation('utf8mb4_bin');
            $table->longText('data'); // the row, as a JSON object
            $table->timestamps();

            $table->unique(['hosted_app_id', 'table_name', 'row_key']);
        });

        Schema::create('hosted_app_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            $table->char('uid', 36); // the id the app sees (auth.uid()), kept from Supabase on import
            $table->string('email', 191);
            $table->string('password', 255)->nullable(); // bcrypt, compatible with Supabase's hashes
            $table->string('role', 50)->nullable();
            $table->json('user_metadata')->nullable();
            $table->timestamp('last_sign_in_at')->nullable();
            $table->timestamps();

            $table->unique(['hosted_app_id', 'uid']);
            $table->unique(['hosted_app_id', 'email']);
        });

        Schema::create('hosted_app_refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            $table->char('user_uid', 36);
            $table->char('session_id', 36);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['hosted_app_id', 'user_uid']);
        });

        Schema::create('hosted_app_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosted_app_id')->constrained('hosted_apps')->cascadeOnDelete();
            $table->string('label', 150)->nullable();
            // manual | before_update | before_import | before_restore | before_clone | before_table_delete
            $table->string('reason', 30)->default('manual');
            $table->json('stats')->nullable(); // {"tables": {"register": 120}, "users": 15}
            $table->unsignedInteger('size');   // bytes of the compressed payload
            $table->longText('payload');       // base64(gzip(export JSON))
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['hosted_app_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_app_snapshots');
        Schema::dropIfExists('hosted_app_refresh_tokens');
        Schema::dropIfExists('hosted_app_users');
        Schema::dropIfExists('hosted_app_rows');
        Schema::dropIfExists('hosted_app_tables');
        Schema::table('hosted_apps', function (Blueprint $table) {
            $table->dropColumn(['db_enabled', 'db_settings']);
        });
    }
};
