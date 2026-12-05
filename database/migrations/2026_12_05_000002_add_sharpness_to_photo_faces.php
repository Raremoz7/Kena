<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nitidez do recorte do rosto (variância do laplaciano). Entra na regra que separa
 * "em destaque" de "também aparece" na galeria. Nulo até ser medida; medir não
 * refaz o reconhecimento nem mexe em marcações ou revisões.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->float('sharpness')->nullable()->after('det_score');
        });
    }

    public function down(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->dropColumn('sharpness');
        });
    }
};
