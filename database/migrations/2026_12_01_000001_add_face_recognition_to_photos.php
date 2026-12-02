<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reconhecimento facial no nosso servidor: cada rosto achado nas fotos vira
 * uma assinatura (embedding) e é comparado com a foto de referência de cada
 * criança. Também passa a aceitar várias pastas do Drive por galeria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_galleries', function (Blueprint $table) {
            // Lista de ids de pastas do Drive com as fotos (a primeira vem de drive_folder).
            $table->json('drive_folders')->nullable();
            // Pasta com uma foto por criança, o nome do arquivo é o nome dela.
            $table->string('faces_folder')->nullable();
            $table->string('faces_status')->nullable(); // queued | running | done | failed
            $table->json('faces_report')->nullable();
            $table->timestamp('faces_finished_at')->nullable();
        });

        Schema::table('photo_people', function (Blueprint $table) {
            $table->text('reference_embedding')->nullable();
            $table->string('reference_ref')->nullable();
        });

        Schema::table('photos', function (Blueprint $table) {
            $table->timestamp('faces_scanned_at')->nullable();
        });

        Schema::table('photo_person', function (Blueprint $table) {
            // xmp (Lightroom) | auto (reconhecimento) | manual (painel)
            $table->string('source', 10)->default('xmp');
            $table->float('score')->nullable();
        });

        Schema::create('photo_faces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('photo_id')->constrained()->cascadeOnDelete();
            // x, y, w, h em fração da imagem (canto superior esquerdo).
            $table->json('box');
            $table->text('embedding');
            $table->float('det_score');
            $table->foreignId('photo_person_id')->nullable()->constrained('photo_people')->nullOnDelete();
            $table->float('score')->nullable();
            // auto (marcado sozinho) | suggested (conferir) | rejected (a equipe tirou) | null
            $table->string('status', 10)->nullable();
            $table->timestamps();

            $table->index(['photo_person_id', 'status']);
        });

        DB::table('photo_galleries')->whereNotNull('drive_folder')->orderBy('id')->each(function ($g): void {
            DB::table('photo_galleries')->where('id', $g->id)->update(['drive_folders' => json_encode([$g->drive_folder])]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_faces');
        Schema::table('photo_person', fn (Blueprint $t) => $t->dropColumn(['source', 'score']));
        Schema::table('photos', fn (Blueprint $t) => $t->dropColumn('faces_scanned_at'));
        Schema::table('photo_people', fn (Blueprint $t) => $t->dropColumn(['reference_embedding', 'reference_ref']));
        Schema::table('photo_galleries', fn (Blueprint $t) => $t->dropColumn(['drive_folders', 'faces_folder', 'faces_status', 'faces_report', 'faces_finished_at']));
    }
};
