<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rostos que não batem com nenhuma criança da lista são agrupados por
 * semelhança: cada grupo é uma pessoa sem nome, que a equipe nomeia ou ignora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->unsignedInteger('cluster')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->dropIndex(['cluster']);
            $table->dropColumn('cluster');
        });
    }
};
