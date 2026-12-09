<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provedor de pagamento de cada organização. Todas começam no Mercado Pago
 * (a principal segue pela credencial do servidor, nada muda para ela); as demais
 * poderão ser trocadas para o Asaas quando a integração for ligada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('payment_provider', 20)->default('mercadopago')->after('contact_email');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('payment_provider');
        });
    }
};
