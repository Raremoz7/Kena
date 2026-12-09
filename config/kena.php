<?php

return [
    /** Minutos que uma reserva (hold) segura os assentos. */
    'hold_minutes' => (int) env('KENA_HOLD_MINUTES', 10),

    /**
     * Máximo de ingressos por CPF em uma sessão (reserva atual + já emitidos,
     * cortesias incluídas). O CPF é único por conta, então contar pela conta é
     * contar pelo CPF. Impede que uma pessoa (ou robô) segure a plateia inteira.
     */
    'max_tickets_per_buyer' => (int) env('KENA_MAX_TICKETS_PER_BUYER', 8),

    /**
     * Taxa da plataforma nos ingressos (% sobre o valor pago, já com desconto).
     * Interna: não soma no preço do comprador; sai do que o organizador recebe.
     */
    'service_fee_percent' => (float) env('KENA_SERVICE_FEE_PERCENT', 6),

    /**
     * Taxa da plataforma nas fotos (% sobre o valor das fotos), independente da
     * do ingresso e também interna. Cada organização pode ter a sua (/admin).
     */
    'photo_fee_percent' => (float) env('KENA_PHOTO_FEE_PERCENT', 6),

    /** Prazo (horas antes da sessão) até quando o comprador pode pedir reembolso sozinho. */
    'refund_deadline_hours' => (int) env('KENA_REFUND_DEADLINE_HOURS', 48),

    /** Segredo HMAC dos tokens de QR dos ingressos (fallback: APP_KEY). */
    'qr_secret' => env('KENA_QR_SECRET'),

    /** Admin inicial criado pelo seeder (defina no .env, rode o seed, remova a senha). */
    'admin' => [
        'name' => env('ADMIN_NAME', 'Administrador'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    'mercadopago' => [
        'access_token' => env('MP_ACCESS_TOKEN'),
        'public_key' => env('MP_PUBLIC_KEY'),
        'base_url' => env('MP_BASE_URL', 'https://api.mercadopago.com'),
        'webhook_secret' => env('MP_WEBHOOK_SECRET'),
        'pix_expiration_minutes' => (int) env('MP_PIX_EXPIRATION_MINUTES', 30),
        'statement_descriptor' => env('MP_STATEMENT_DESCRIPTOR', 'KENA INGRESSOS'),

        /**
         * "Conectar com Mercado Pago" (OAuth): a venda cai na conta do
         * organizador e a taxa de serviço vai para a plataforma como
         * application_fee. DESLIGADO por padrão: ligar só com aprovação formal.
         * Ligado, o token e a Public Key do painel/.env valem só para a
         * organização principal, enquanto ela não conectar conta própria.
         */
        'oauth' => [
            'enabled' => (bool) env('KENA_MP_OAUTH_ENABLED', false),
            'client_id' => env('MP_OAUTH_CLIENT_ID'),
            'client_secret' => env('MP_OAUTH_CLIENT_SECRET'),
            // Vazio = rota do callback do painel (precisa estar cadastrada igual na aplicação do MP).
            'redirect_uri' => env('MP_OAUTH_REDIRECT_URI'),
            'auth_url' => env('MP_OAUTH_AUTH_URL', 'https://auth.mercadopago.com/authorization'),
            // Exige "PKCE" habilitado nos detalhes da aplicação do MP.
            'pkce' => (bool) env('MP_OAUTH_PKCE', true),
            // true = credenciais de teste (sandbox) na troca do code.
            'test_token' => (bool) env('MP_OAUTH_TEST_TOKEN', false),
            // Renova o token quando faltar menos que isso para vencer (validade: 180 dias).
            'refresh_before_days' => (int) env('MP_OAUTH_REFRESH_BEFORE_DAYS', 30),
            // Segredo de assinatura dos webhooks da aplicação do OAuth, se ela
            // não for a mesma aplicação do MP_WEBHOOK_SECRET (vazio = só o principal).
            'webhook_secret' => env('MP_OAUTH_WEBHOOK_SECRET'),
        ],
    ],

    /**
     * Asaas: pagamentos dos organizadores (cada um tem uma subconta e o Kena
     * fica com a taxa por split). DESLIGADO por padrão. A chave da conta-pai
     * nunca vai para o navegador nem para o git. Sandbox e produção têm chaves
     * separadas (ASAAS_SANDBOX_API_KEY e ASAAS_API_KEY).
     */
    'asaas' => [
        'enabled' => (bool) env('KENA_ASAAS_ENABLED', false),
        // sandbox | production
        'environment' => env('ASAAS_ENV', 'sandbox'),
        'api_key' => env('ASAAS_ENV', 'sandbox') === 'production' ? env('ASAAS_API_KEY') : env('ASAAS_SANDBOX_API_KEY'),
        'base_url' => env('ASAAS_ENV', 'sandbox') === 'production' ? 'https://api.asaas.com' : 'https://api-sandbox.asaas.com',
        // walletId da conta-pai da Somo: destino do split da taxa. Vazio = busca na API (GET /v3/wallets/).
        'platform_wallet_id' => env('ASAAS_PLATFORM_WALLET_ID'),
        // Vazio = /webhooks/asaas deste servidor.
        'webhook_url' => env('ASAAS_WEBHOOK_URL'),
        // E-mail que o Asaas avisa se a fila do webhook parar.
        'webhook_alert_email' => env('ASAAS_WEBHOOK_ALERT_EMAIL', env('MAIL_FROM_ADDRESS')),
        // Aparência da página de pagamento (fatura) de toda subconta nova. O Asaas aprova antes de publicar.
        'brand' => [
            'logo' => env('ASAAS_BRAND_LOGO', public_path('apple-touch-icon.png')),
            'logo_background' => env('ASAAS_BRAND_LOGO_BACKGROUND', '#f9f6f2'),
            'info_background' => env('ASAAS_BRAND_INFO_BACKGROUND', '#ac2f3b'),
            'font_color' => env('ASAAS_BRAND_FONT_COLOR', '#ffffff'),
        ],
    ],

    /**
     * Fotos do espetáculo. Prévias, miniaturas e rostos ficam em disco privado
     * (só saem para quem tem acesso à galeria). Os originais em alta ficam fora
     * da pasta pública: o download passa pelo servidor, que confere a compra.
     */
    'photos' => [
        'disk' => env('PHOTOS_DISK', 'photos'),
        // Titular do direito autoral no aviso das prévias quando a galeria não define um.
        'copyright_holder' => env('KENA_PHOTOS_COPYRIGHT_HOLDER', 'Kena'),
        // Pasta local dos originais (o `original_ref` da foto é o caminho dentro dela).
        'originals_path' => env('KENA_PHOTOS_ORIGINALS_PATH', storage_path('app/private/fotos-originais')),
        // Cache em disco dos originais baixados do Drive (descartável: o Drive continua sendo a fonte).
        'originals_cache_path' => env('KENA_PHOTOS_ORIGINALS_CACHE_PATH', storage_path('app/private/originals-cache')),
        // Google Drive: JSON da conta de serviço (caminho absoluto ou relativo à raiz do projeto), fora do git.
        'drive' => [
            'credentials' => env('GOOGLE_DRIVE_CREDENTIALS'),
        ],
        // Fila dos jobs longos de fotos (config/queue.php "photos"). Nos testes, a padrão.
        'queue_connection' => env('PHOTOS_QUEUE_CONNECTION', env('QUEUE_CONNECTION') === 'sync' ? 'sync' : 'photos'),
        // Foto do agradecimento (todo mundo no palco): quantas crianças marcadas ela precisa ter.
        'finale_min' => (int) env('KENA_PHOTOS_FINALE_MIN', 8),

        // "Em destaque" x "também aparece" (galeria publica, ao filtrar por crianca): um rosto
        // marcado so conta como destaque se for grande, nitido e bem detectado. Marcacao manual
        // sempre conta. Area e fracao da imagem (0,0025 = 0,25%). Sem min_sharpness, nitidez nao conta.
        'prominence' => [
            'min_area' => (float) env('KENA_PROMINENCE_MIN_AREA', 0.0025),
            'min_det' => (float) env('KENA_PROMINENCE_MIN_DET', 0.6),
            'min_sharpness' => env('KENA_PROMINENCE_MIN_SHARPNESS') !== null ? (float) env('KENA_PROMINENCE_MIN_SHARPNESS') : null,
        ],
        // Reconhecimento facial local (scripts/faces). Sem o Python configurado, a importação só não marca rostos.
        'faces' => [
            'python' => env('KENA_FACES_PYTHON'),
            // Semelhança (cosseno) para marcar sozinho, folga sobre a 2ª candidata e mínimo para sugerir.
            'auto_threshold' => (float) env('KENA_FACES_AUTO', 0.45),
            'auto_margin' => (float) env('KENA_FACES_MARGIN', 0.10),
            'suggest_threshold' => (float) env('KENA_FACES_SUGGEST', 0.32),
            // Rostos já certos viram referências extras da criança: semelhança mínima de um rosto
            // automático para valer como referência, quantas por criança e máximo de rodadas.
            'trust_threshold' => (float) env('KENA_FACES_TRUST', 0.55),
            'max_extra_refs' => (int) env('KENA_FACES_EXTRA_REFS', 8),
            'rounds' => (int) env('KENA_FACES_ROUNDS', 3),
            // Rostos sem criança da lista: semelhança para cair no mesmo grupo, largura mínima
            // do rosto (fração da foto, corta a plateia ao fundo) e fotos mínimas por grupo.
            'cluster_threshold' => (float) env('KENA_FACES_CLUSTER', 0.5),
            'cluster_min_width' => (float) env('KENA_FACES_CLUSTER_MIN_WIDTH', 0.02),
            'cluster_min_photos' => (int) env('KENA_FACES_CLUSTER_MIN_PHOTOS', 2),
        ],
    ],

    /**
     * Cadastro aberto de organizadores (multi-tenant). DESLIGADO por padrão:
     * ligar só com aprovação formal. Também exige o OAuth do Mercado Pago ligado.
     */
    'organizer_signup' => [
        'enabled' => (bool) env('KENA_ORGANIZER_SIGNUP_ENABLED', false),
    ],

    /**
     * E-mail da conta do painel dona da organização principal (id 1, com os
     * dados de antes do multi-tenant). Usado uma vez, na migration que dá nome a ela.
     */
    'principal_owner_email' => env('KENA_PRINCIPAL_OWNER_EMAIL'),

    /** Canal de atendimento exibido em Ajuda, Termos e Privacidade. */
    /**
     * Alertas operacionais por e-mail (estorno que falhou, pagamento em
     * duplicidade, Drive fora). Destinatários: KENA_ALERTS_EMAIL (vários
     * separados por vírgula); sem ele, os super admins (PlatformAdmin).
     */
    'alerts' => [
        'email' => env('KENA_ALERTS_EMAIL'),
        // Falhas do Drive: alerta ao chegar em N falhas dentro da janela, no máximo 1 por hora.
        'drive_failures' => (int) env('KENA_ALERTS_DRIVE_FAILURES', 5),
        'drive_window_minutes' => (int) env('KENA_ALERTS_DRIVE_WINDOW_MINUTES', 15),
    ],

    'support' => [
        'email' => env('KENA_SUPPORT_EMAIL'),
        'whatsapp' => env('KENA_SUPPORT_WHATSAPP'), // com DDI e DDD, ex.: 5561999999999
    ],

    /** Quem opera a plataforma (controlador dos dados na LGPD). */
    'legal' => [
        'name' => env('KENA_LEGAL_NAME', 'Somo'),
        'document' => env('KENA_LEGAL_DOCUMENT'), // CNPJ ou CPF
        // Endereço físico do fornecedor: o Decreto 7.962/2013 (comércio
        // eletrônico) pede nome, CNPJ/CPF e endereço em local de destaque.
        'address' => env('KENA_LEGAL_ADDRESS'),
        // Encarregado de dados (LGPD art. 41): identidade e contato públicos.
        'dpo_name' => env('KENA_DPO_NAME'),
        'dpo_email' => env('KENA_DPO_EMAIL'),
        'updated_at' => env('KENA_LEGAL_UPDATED_AT', '22/10/2026'),
    ],
];
