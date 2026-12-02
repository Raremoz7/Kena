<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Outras fotos" fora da venda: com a opção ligada, as fotos sem criança
 * marcada somem da galeria pública. Reversível: as fotos continuam guardadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_galleries', function (Blueprint $table) {
            $table->boolean('hide_untagged')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('photo_galleries', function (Blueprint $table) {
            $table->dropColumn('hide_untagged');
        });
    }
};
