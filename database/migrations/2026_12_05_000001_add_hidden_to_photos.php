<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto fora da venda por escolha da equipe: some da galeria pública e não
 * pode ser comprada, mas continua guardada e visível no painel. Reversível.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            $table->boolean('hidden')->default(false)->after('photo_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            $table->dropColumn('hidden');
        });
    }
};
