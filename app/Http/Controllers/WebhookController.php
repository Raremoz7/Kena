<?php

namespace App\Http\Controllers;

use App\Models\AsaasAccount;
use App\Services\Payments\MercadoPagoSignature;
use App\Services\WebhookService;
use App\Support\MercadoPagoSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function __construct(private readonly WebhookService $webhooks) {}

    /** Recebe a notificação do Mercado Pago (assinatura verificada + idempotente). */
    public function mercadopago(Request $request): Response
    {
        // Formato antigo (IPN / "Feed v2.0"): chega sem x-signature, só com
        // ?id=<pagamento>&topic=payment. A segurança não depende da notificação:
        // o id só serve para consultar o pagamento direto na API do Mercado Pago
        // e só age sobre Payment já existente. Por isso dispensa assinatura.
        if ($this->isUnsignedIpn($request)) {
            if ($request->query('topic') === 'payment') {
                $this->webhooks->handleMercadoPagoIpn((string) $request->query('id'));
            }

            // Outros tópicos (ex.: merchant_order): 204 para o MP parar de reenviar.
            return response()->noContent();
        }

        $secrets = MercadoPagoSettings::webhookSecrets();

        // Em produção a verificação de assinatura é obrigatória: sem segredo,
        // não há como distinguir uma notificação legítima de uma forjada.
        if ($secrets === [] && app()->isProduction()) {
            Log::error('Webhook do Mercado Pago recebido sem MP_WEBHOOK_SECRET configurado.');
            abort(403, 'Webhook não configurado.');
        }

        // Se há segredo configurado, rejeita notificações com assinatura inválida.
        // Vale o segredo da aplicação principal ou o da aplicação do OAuth.
        $valid = collect($secrets)->contains(fn (string $secret): bool => MercadoPagoSignature::verify($request, $secret));
        if ($secrets !== [] && ! $valid) {
            abort(401, 'Assinatura do webhook inválida.');
        }

        $this->webhooks->handleMercadoPago($request->all());

        return response()->noContent();
    }

    /**
     * Webhook do Asaas. Cada subconta tem o próprio token (header asaas-access-token)
     * e o payload traz account.id: o token precisa ser o da conta que mandou o evento.
     */
    public function asaas(Request $request): Response
    {
        $accountId = (string) data_get($request->all(), 'account.id', '');
        $account = $accountId === '' ? null : AsaasAccount::withoutGlobalScopes()
            ->where('asaas_account_id', $accountId)
            ->latest('id')
            ->first();
        $token = (string) $request->header('asaas-access-token', '');

        if ($account === null || $token === '' || ! hash_equals($account->webhook_token, $token)) {
            abort(401, 'Webhook do Asaas inválido.');
        }

        $this->webhooks->handleAsaas($account, $request->all());

        return response()->noContent();
    }

    /** IPN antiga: query `topic` + `id` numérico e nenhum x-signature. */
    private function isUnsignedIpn(Request $request): bool
    {
        if ($request->hasHeader('x-signature')) {
            return false;
        }

        $id = $request->query('id');

        return is_string($request->query('topic')) && is_string($id) && ctype_digit($id);
    }
}
