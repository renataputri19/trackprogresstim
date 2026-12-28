<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('selaras_pegawai', function (Blueprint $table) {
            $table->id();
            // The RENTAK account that may open this person's page.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->onDelete('set null');
            $table->string('nama');
            $table->string('nip', 18)->unique();
            $table->string('nip_bps', 20)->nullable();
            $table->string('jabatan', 40);
            $table->string('jenjang', 20);
            $table->date('tmt_jabatan')->nullable();
            $table->string('golongan', 5);
            $table->date('tmt_golongan');
            $table->string('pendidikan')->nullable();
            // Only needed on the printed PAK.
            $table->string('karpeg', 50)->nullable();
            $table->string('tempat_lahir', 100)->nullable();
            // Cumulative angka kredit up to and including the month in ak_per.
            $table->decimal('angka_kredit', 8, 3);
            $table->date('ak_per');
            $table->decimal('koefisien', 6, 3);
            $table->decimal('target_pangkat', 8, 3)->nullable();
            $table->decimal('target_jenjang', 8, 3)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();
        });

        Schema::create('selaras_pak', function (Blueprint $table) {
            $table->id();
            $table->foreignId('selaras_pegawai_id')->constrained('selaras_pegawai')->onDelete('cascade');
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan_awal');
            $table->unsignedTinyInteger('bulan_akhir');
            $table->string('predikat', 30);
            $table->unsignedSmallInteger('persentase');
            $table->decimal('koefisien', 6, 3);
            $table->decimal('ak_lama', 8, 3);
            $table->decimal('ak_konversi', 8, 3);
            $table->decimal('ak_total', 8, 3);
            $table->string('nomor', 100)->nullable();
            $table->string('nomor_konversi', 100)->nullable();
            $table->date('tanggal');
            $table->string('pejabat_nama');
            $table->string('pejabat_nip', 18)->nullable();
            $table->string('pejabat_jabatan')->nullable();
            // The employee's data when the PAK was made, so a later promotion
            // does not change an old document.
            $table->json('data');
            // The employee's AK before this PAK changed it (null = unchanged),
            // so deleting the PAK can put it back.
            $table->decimal('ak_sebelum', 8, 3)->nullable();
            $table->date('ak_per_sebelum')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();

            $table->unique(['selaras_pegawai_id', 'tahun', 'bulan_awal', 'bulan_akhir'], 'selaras_pak_periode_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('selaras_pak');
        Schema::dropIfExists('selaras_pegawai');
    }
};
