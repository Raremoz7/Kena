<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subconta do Asaas de cada organizador. A apiKey só aparece uma vez na criação
 * da subconta: fica encriptada (APP_KEY) e nunca sai do servidor. O walletId é
 * o destino do split da taxa da plataforma e de transferências.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asaas_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('asaas_account_id')->unique();
            $table->string('wallet_id')->unique();
            $table->text('api_key'); // encriptado (cast)
            $table->text('webhook_token'); // encriptado (cast); confere o header asaas-access-token
            $table->string('environment', 12)->default('sandbox'); // sandbox | production
            $table->string('cpf_cnpj', 20);
            // pending | active | rejected (resumo do status geral do Asaas)
            $table->string('status', 20)->default('pending');
            // Status detalhado do Asaas: commercialInfo, bankAccountInfo, documentation, general.
            $table->json('status_detail')->nullable();
            // Personalização da fatura: AWAITING_APPROVAL | APPROVED | REJECTED (null = não aplicada).
            $table->string('checkout_branding_status', 20)->nullable();
            $table->dateTime('status_checked_at')->nullable();
            $table->dateTime('disconnected_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'disconnected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asaas_accounts');
    }
};
