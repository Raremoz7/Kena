<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AsaasAccountController;
use App\Http\Controllers\Admin\BuyerController as AdminBuyerController;
use App\Http\Controllers\Admin\CheckInController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CourtesyController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\LotController;
use App\Http\Controllers\Admin\MercadoPagoConnectController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PhotoFacesController as AdminPhotoFacesController;
use App\Http\Controllers\Admin\PhotoGalleryController as AdminPhotoGalleryController;
use App\Http\Controllers\Admin\SeatController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\Admin\VenueController;
use App\Http\Controllers\Admin\VenueSeatController;
use App\Http\Controllers\Api\AvailabilityController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\BuyerController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\Dev\MailPreviewController;
use App\Http\Controllers\EmailCodeController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\MagicLoginController;
use App\Http\Controllers\MyPhotosController;
use App\Http\Controllers\Painel\OrganizerSignupController;
use App\Http\Controllers\Painel\PanelLoginController;
use App\Http\Controllers\Painel\PasswordResetController as PanelPasswordResetController;
use App\Http\Controllers\PasswordSetupController;
use App\Http\Controllers\PhotoCheckoutController;
use App\Http\Controllers\PhotoGalleryController;
use App\Http\Controllers\PhotoImageController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\SuperAdmin\AuditLogController as SuperAdminAuditLogController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\EventController as SuperAdminEventController;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Http\Controllers\SuperAdmin\LoginController as SuperAdminLoginController;
use App\Http\Controllers\SuperAdmin\OrderController as SuperAdminOrderController;
use App\Http\Controllers\SuperAdmin\OrganizationController as SuperAdminOrganizationController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Público — descoberta e seleção
Route::get('/', [BuyerController::class, 'events'])->name('home');
Route::get('/eventos', [BuyerController::class, 'events'])->name('events.index');
Route::get('/ajuda', [LegalController::class, 'help'])->name('help');
Route::get('/termos', [LegalController::class, 'terms'])->name('terms');
Route::get('/termos/organizadores', [LegalController::class, 'organizerTerms'])->name('terms.organizers');
Route::get('/privacidade', [LegalController::class, 'privacy'])->name('privacy');
Route::redirect('/agenda', '/eventos');
Route::get('/e/{slug}', [BuyerController::class, 'event'])->name('events.show');
Route::get('/o/{slug}', [BuyerController::class, 'organizer'])->name('organizers.show');
Route::get('/e/{slug}/sessoes/{session}', [BuyerController::class, 'seats'])->name('sessions.seats');

// Fotos do espetáculo à venda
Route::get('/fotos', [PhotoGalleryController::class, 'index'])->name('photos.index');
Route::get('/fotos/{slug}', [PhotoGalleryController::class, 'show'])->name('photos.show');
// Carrinho de fotos vira pedido. Público: aceita convidado (código por e-mail), como a reserva.
Route::post('/fotos/{slug}/comprar', [PhotoCheckoutController::class, 'start'])
    ->middleware('throttle:reserve')
    ->name('photos.checkout.start');
Route::post('/fotos/{slug}/acesso', [PhotoGalleryController::class, 'unlock'])
    ->middleware('throttle:photo-code')->name('photos.unlock');
Route::post('/fotos/{slug}/privacidade', [PhotoGalleryController::class, 'privacyRequest'])
    ->middleware('throttle:photo-privacy')->name('photos.privacy');
// Imagens vêm de disco privado e só saem para quem tem acesso à galeria.
Route::get('/fotos/midia/rosto/{person}', [PhotoImageController::class, 'face'])
    ->whereNumber('person')->name('photos.face');
Route::get('/fotos/midia/{photo}/{variant}', [PhotoImageController::class, 'photo'])
    ->whereNumber('photo')->whereIn('variant', ['thumb', 'preview'])->name('photos.image');

// Disponibilidade (polling do mapa) — público
Route::get('/api/sessoes/{session}/disponibilidade', [AvailabilityController::class, 'show'])
    ->name('api.sessions.availability');

// Webhook do Mercado Pago (público, idempotente, isento de CSRF)
Route::post('/webhooks/mercadopago', [WebhookController::class, 'mercadopago'])
    ->middleware('throttle:120,1')
    ->name('webhooks.mercadopago');

// Style guide (referência de DS)
Route::get('/style-guide', [BuyerController::class, 'styleGuide'])->name('style-guide');

// Login social
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');

// Reserva (hold) — pública: aceita convidado (cria conta leve) ou usuário logado
// Código de confirmação do e-mail (convidado e cadastro com senha).
Route::post('/codigo-email', [EmailCodeController::class, 'send'])
    ->middleware('throttle:email-code')
    ->name('email-code.send');

Route::post('/e/{slug}/sessoes/{session}/reservar', [ReservationController::class, 'reserve'])
    ->middleware('throttle:reserve')
    ->name('sessions.reserve');

// Magic-link (login sem senha por e-mail, assinado)
Route::get('/entrar/{user}', [MagicLoginController::class, 'show'])->name('magic-login')->middleware('signed');
Route::post('/entrar/{user}', [MagicLoginController::class, 'login'])->name('magic-login.confirm')->middleware(['signed', 'throttle:10,1']);

// Autenticado como comprador — checkout / ingressos. O guard é explícito:
// com dois guards no sistema, 'auth' sozinho resolveria o padrão e deixaria
// uma conta de painel entrar aqui.
Route::middleware(['auth:web'])->group(function () {
    Route::delete('/reservas/{reservation}', [ReservationController::class, 'release'])
        ->name('reservations.release');

    Route::get('/checkout/{reservation}', [CheckoutController::class, 'show'])->name('checkout');
    // Cortesia é nome da criança + 3 caracteres: limita tentativas para não adivinharem o final.
    Route::post('/checkout/{reservation}/cupom', [CheckoutController::class, 'coupon'])
        ->middleware('throttle:10,1')
        ->name('checkout.coupon');
    Route::post('/checkout/{reservation}/pagar', [CheckoutController::class, 'pay'])
        ->middleware('throttle:20,1')
        ->name('checkout.pay');
    Route::post('/checkout/{reservation}/mais-tempo', [CheckoutController::class, 'extend'])->name('checkout.extend');
    Route::get('/checkout/{reservation}/status', [CheckoutController::class, 'status'])->name('checkout.status');

    Route::get('/meus-ingressos', [BuyerController::class, 'tickets'])->name('tickets.index');
    Route::get('/definir-senha', [PasswordSetupController::class, 'show'])->name('password.setup');
    Route::post('/definir-senha', [PasswordSetupController::class, 'store'])->name('password.setup.store');
    Route::post('/api/ingressos/{ticket}/transferir', [TicketController::class, 'transfer'])->name('tickets.transfer');
    Route::get('/ingressos/{ticket}/agenda.ics', [TicketController::class, 'calendar'])->name('tickets.calendar');
    Route::get('/ingressos/{ticket}/google-wallet', [TicketController::class, 'googleWallet'])->name('tickets.google-wallet');
    Route::post('/api/pedidos/{order}/reembolso', [TicketController::class, 'refund'])->name('orders.refund');

    // Fotos: pagamento do pedido e "Minhas fotos" (download sempre pelo servidor).
    Route::get('/fotos/pedido/{reference}', [PhotoCheckoutController::class, 'show'])->name('photos.checkout');
    Route::post('/fotos/pedido/{reference}/pagar', [PhotoCheckoutController::class, 'pay'])
        ->middleware('throttle:20,1')
        ->name('photos.checkout.pay');
    Route::get('/fotos/pedido/{reference}/status', [PhotoCheckoutController::class, 'status'])->name('photos.checkout.status');
    Route::get('/minhas-fotos', [MyPhotosController::class, 'index'])->name('photos.mine');
    Route::get('/minhas-fotos/{photo}/baixar', [MyPhotosController::class, 'download'])
        ->middleware('throttle:120,1')
        ->name('photos.mine.download');
    Route::get('/minhas-fotos/galeria/{gallery}/zip', [MyPhotosController::class, 'zip'])
        ->middleware('throttle:10,1')
        ->name('photos.mine.zip');
});

// Preview local dos e-mails transacionais (bloqueado fora de local/testing)
Route::get('/dev/mail-preview/{type}', [MailPreviewController::class, 'show'])
    ->name('dev.mail-preview');

// Login do painel — guard próprio, independente do login do comprador.
Route::middleware('guest:painel')->group(function () {
    Route::get('/painel/login', [PanelLoginController::class, 'show'])->name('painel.login');
    Route::post('/painel/login', [PanelLoginController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('painel.login.store');
    // Esqueci minha senha (painel).
    Route::get('/painel/esqueci-senha', [PanelPasswordResetController::class, 'request'])->name('painel.password.request');
    Route::post('/painel/esqueci-senha', [PanelPasswordResetController::class, 'send'])
        ->middleware('throttle:5,1')
        ->name('painel.password.email');
    Route::get('/painel/redefinir-senha/{token}', [PanelPasswordResetController::class, 'edit'])->name('painel.password.reset');
    Route::post('/painel/redefinir-senha', [PanelPasswordResetController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('painel.password.update');
});
Route::post('/painel/logout', [PanelLoginController::class, 'destroy'])->name('painel.logout');

// Cadastro aberto de organizador (404 enquanto KENA_ORGANIZER_SIGNUP_ENABLED estiver desligado).
Route::middleware('guest:painel')->group(function () {
    Route::get('/organizador/cadastro', [OrganizerSignupController::class, 'show'])->name('organizador.cadastro');
    Route::post('/organizador/cadastro', [OrganizerSignupController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('organizador.cadastro.store');
});
Route::get('/organizador/verificar/{panelUser}', [OrganizerSignupController::class, 'verify'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('organizador.verificar');

// Super admin da plataforma (Somo): conta e login próprios, fora de qualquer
// organização. Vê todos os organizadores; não passa pelo filtro do painel.
Route::middleware('guest:admin')->group(function () {
    Route::get('/admin/login', [SuperAdminLoginController::class, 'show'])->name('super.login');
    Route::post('/admin/login', [SuperAdminLoginController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('super.login.store');
});
Route::post('/admin/logout', [SuperAdminLoginController::class, 'destroy'])->name('super.logout');

// auth.session: trocar a senha encerra as outras sessões abertas dessa conta.
Route::middleware(['auth:admin', 'auth.session'])->prefix('admin')->name('super.')->group(function () {
    Route::get('/', SuperAdminDashboardController::class)->name('dashboard');
    Route::get('/organizacoes', [SuperAdminOrganizationController::class, 'index'])->name('organizations');
    Route::post('/organizacoes', [SuperAdminOrganizationController::class, 'store'])->name('organizations.store');
    Route::get('/registro', [SuperAdminAuditLogController::class, 'index'])->name('audit');
    Route::post('/organizacoes/{organization}/suspender', [SuperAdminOrganizationController::class, 'suspend'])->name('organizations.suspend');
    Route::post('/organizacoes/{organization}/reativar', [SuperAdminOrganizationController::class, 'reactivate'])->name('organizations.reactivate');
    Route::put('/organizacoes/{organization}/taxa', [SuperAdminOrganizationController::class, 'fee'])->name('organizations.fee');
    Route::post('/organizacoes/{organization}/entrar', [ImpersonationController::class, 'start'])->name('organizations.impersonate');
    Route::get('/eventos', [SuperAdminEventController::class, 'index'])->name('events');
    Route::get('/pedidos', [SuperAdminOrderController::class, 'index'])->name('orders');
    Route::get('/config', [SettingsController::class, 'showPlatform'])->name('settings');
    Route::post('/config', [SettingsController::class, 'updatePlatform'])->name('settings.update');
    Route::post('/config/testar-email', [SettingsController::class, 'testMail'])->name('settings.test-mail');
    Route::post('/config/testar-mercadopago', [SettingsController::class, 'testMercadoPago'])->name('settings.test-mp');
});

// Painel — shell acessível a organizer/staff. Staff só alcança o check-in.
// auth.session: trocar ou redefinir a senha encerra as outras sessões abertas
// dessa conta (outros navegadores e "lembrar de mim").
Route::middleware(['auth:painel', 'auth.session', 'can-manage'])->group(function () {
    Route::get('/painel', [AdminController::class, 'overview'])->name('painel');
    // Minha conta (organizador e staff): nome e senha.
    Route::get('/painel/conta', [AccountController::class, 'show'])->name('admin.account');
    Route::put('/painel/conta', [AccountController::class, 'update'])->name('admin.account.update');
    Route::put('/painel/conta/senha', [AccountController::class, 'password'])
        ->middleware('throttle:10,1')
        ->name('admin.account.password');
    // Super admin "dentro" de um organizador: volta para o /admin.
    Route::post('/painel/sair-do-modo-admin', [ImpersonationController::class, 'stop'])->name('painel.impersonation.stop');

    // Check-in scanner (staff + organizer)
    Route::get('/painel/checkin', [CheckInController::class, 'show'])->name('admin.checkin');
    Route::post('/api/checkin', [CheckInController::class, 'scan'])->name('admin.checkin.scan');
    Route::post('/api/checkin/conferir', [CheckInController::class, 'preview'])->name('admin.checkin.preview');
    Route::post('/api/checkin/buscar', [CheckInController::class, 'lookup'])->name('admin.checkin.lookup');
    Route::post('/api/checkin/admitir', [CheckInController::class, 'admit'])->name('admin.checkin.admit');
    Route::get('/api/checkin/mapa', [CheckInController::class, 'map'])->name('admin.checkin.map');

    // Gestão sensível — só organizer/admin (staff recebe 403).
    Route::middleware('can-organize')->group(function () {
        Route::get('/painel/eventos', [AdminController::class, 'events'])->name('admin.events');
        Route::get('/painel/eventos/novo', [EventController::class, 'create'])->name('admin.events.create');
        Route::post('/painel/eventos', [EventController::class, 'store'])->name('admin.events.store');
        Route::get('/painel/eventos/{event}/editar', [EventController::class, 'edit'])->name('admin.events.edit');
        Route::put('/painel/eventos/{event}', [EventController::class, 'update'])->name('admin.events.update');
        Route::delete('/painel/eventos/{event}', [EventController::class, 'destroy'])->name('admin.events.destroy');

        // Fotos do espetáculo: galeria por evento, pessoas e conferência da importação
        Route::get('/painel/fotos', [AdminPhotoGalleryController::class, 'index'])->name('admin.photos');
        Route::get('/painel/fotos/{event}', [AdminPhotoGalleryController::class, 'edit'])->name('admin.photos.edit');
        Route::put('/painel/fotos/{event}', [AdminPhotoGalleryController::class, 'save'])->name('admin.photos.save');
        Route::post('/painel/fotos/{event}/importar-drive', [AdminPhotoGalleryController::class, 'importDrive'])->name('admin.photos.import-drive');
        Route::post('/painel/fotos/{event}/publicar', [AdminPhotoGalleryController::class, 'publish'])->name('admin.photos.publish');
        Route::get('/painel/fotos/{event}/avisar-compradores/previa', [AdminPhotoGalleryController::class, 'notifyPreview'])->name('admin.photos.notify-preview');
        Route::post('/painel/fotos/{event}/avisar-compradores', [AdminPhotoGalleryController::class, 'notifyBuyers'])->name('admin.photos.notify-buyers');
        Route::post('/painel/fotos/{event}/despublicar', [AdminPhotoGalleryController::class, 'unpublish'])->name('admin.photos.unpublish');
        Route::get('/painel/fotos/{event}/pessoas', [AdminPhotoGalleryController::class, 'people'])->name('admin.photos.people');
        Route::put('/painel/fotos/foto/{photo}/venda', [AdminPhotoGalleryController::class, 'toggleSale'])->whereNumber('photo')->name('admin.photos.sale');
        Route::put('/painel/fotos/{event}/outras-fotos', [AdminPhotoGalleryController::class, 'hideUntagged'])->name('admin.photos.hide-untagged');
        Route::get('/painel/fotos/{event}/galeria', [AdminPhotoGalleryController::class, 'photos'])->name('admin.photos.photos');
        Route::put('/painel/fotos/pessoas/{person}', [AdminPhotoGalleryController::class, 'renamePerson'])->name('admin.photos.people.rename');
        Route::post('/painel/fotos/pessoas/{person}/unir', [AdminPhotoGalleryController::class, 'mergePerson'])->name('admin.photos.people.merge');
        Route::get('/painel/fotos/{event}/privacidade', [AdminPhotoGalleryController::class, 'privacy'])->name('admin.photos.privacy');
        Route::put('/painel/fotos/privacidade/{privacyRequest}', [AdminPhotoGalleryController::class, 'resolvePrivacy'])->whereNumber('privacyRequest')->name('admin.photos.privacy.resolve');
        Route::put('/painel/fotos/pessoas/{person}/filtro', [AdminPhotoGalleryController::class, 'togglePerson'])->name('admin.photos.people.toggle');
        // Reconhecimento facial e conferência por criança
        Route::post('/painel/fotos/{event}/reconhecer-rostos', [AdminPhotoFacesController::class, 'recognize'])->name('admin.photos.faces.recognize');
        Route::get('/painel/fotos/{event}/pessoas/{person}', [AdminPhotoFacesController::class, 'person'])->name('admin.photos.person');
        Route::post('/painel/fotos/{event}/desconhecidos/{cluster}/nomear', [AdminPhotoFacesController::class, 'nameGroup'])->whereNumber('cluster')->name('admin.photos.unknown.name');
        Route::post('/painel/fotos/{event}/desconhecidos/{cluster}/ignorar', [AdminPhotoFacesController::class, 'ignoreGroup'])->whereNumber('cluster')->name('admin.photos.unknown.ignore');
        Route::post('/painel/fotos/{event}/marcar-varias', [AdminPhotoFacesController::class, 'addMany'])->name('admin.photos.people.add-many');
        Route::post('/painel/fotos/{event}/marcar-pares', [AdminPhotoFacesController::class, 'addPairs'])->name('admin.photos.pairs.add');
        Route::post('/painel/fotos/{event}/desfazer-pares', [AdminPhotoFacesController::class, 'removePairs'])->name('admin.photos.pairs.remove');
        Route::post('/painel/fotos/pessoas/{person}/fotos', [AdminPhotoFacesController::class, 'addPhotos'])->name('admin.photos.person.add');
        Route::delete('/painel/fotos/pessoas/{person}/fotos/{photo}', [AdminPhotoFacesController::class, 'removePhoto'])->name('admin.photos.person.remove');
        Route::post('/painel/fotos/rostos/{face}/confirmar', [AdminPhotoFacesController::class, 'confirmSuggestion'])->name('admin.photos.face.confirm');
        Route::post('/painel/fotos/rostos/{face}/recusar', [AdminPhotoFacesController::class, 'rejectSuggestion'])->name('admin.photos.face.reject');

        // Pedidos + export de participantes + reembolso pelo organizador
        Route::get('/painel/pedidos', [OrderController::class, 'index'])->name('admin.orders');
        Route::get('/painel/pedidos/export', [OrderController::class, 'exportAttendees'])->name('admin.orders.export');
        Route::post('/painel/pedidos/{order}/reembolso', [OrderController::class, 'refund'])->name('admin.orders.refund');
        Route::post('/painel/pedidos/{order}/reembolso-ingressos', [OrderController::class, 'refundTickets'])->name('admin.orders.refund-tickets');
        Route::post('/painel/sessoes/{session}/cancelar', [OrderController::class, 'cancelSession'])->name('admin.sessions.cancel');

        // Cupons de desconto
        Route::get('/painel/cortesias', [CourtesyController::class, 'index'])->name('admin.courtesies');
        Route::post('/painel/cortesias', [CourtesyController::class, 'store'])->name('admin.courtesies.store');
        Route::get('/painel/cortesias/exportar', [CourtesyController::class, 'export'])->name('admin.courtesies.export');
        Route::get('/painel/cupons', [CouponController::class, 'index'])->name('admin.coupons');
        Route::get('/painel/cupons/novo', [CouponController::class, 'create'])->name('admin.coupons.create');
        Route::post('/painel/cupons', [CouponController::class, 'store'])->name('admin.coupons.store');
        Route::get('/painel/cupons/{coupon}/editar', [CouponController::class, 'edit'])->name('admin.coupons.edit');
        Route::put('/painel/cupons/{coupon}', [CouponController::class, 'update'])->name('admin.coupons.update');
        Route::delete('/painel/cupons/{coupon}', [CouponController::class, 'destroy'])->name('admin.coupons.destroy');

        // Locais (venues)
        Route::get('/painel/locais', [VenueController::class, 'index'])->name('admin.venues');
        Route::get('/painel/locais/novo', [VenueController::class, 'create'])->name('admin.venues.create');
        Route::post('/painel/locais', [VenueController::class, 'store'])->name('admin.venues.store');
        Route::get('/painel/locais/{venue}/editar', [VenueController::class, 'edit'])->name('admin.venues.edit');
        Route::put('/painel/locais/{venue}', [VenueController::class, 'update'])->name('admin.venues.update');
        Route::delete('/painel/locais/{venue}', [VenueController::class, 'destroy'])->name('admin.venues.destroy');
        Route::post('/painel/locais/{venue}/assentos/importar', [VenueSeatController::class, 'import'])->name('admin.venues.seats.import');
        Route::post('/painel/locais/{venue}/assentos/gerar', [VenueSeatController::class, 'generateGrid'])->name('admin.venues.seats.generate');

        // Gestão de assentos (bloquear/liberar cortesias e lugares interditados)
        Route::get('/painel/sessoes/{session}/assentos', [SeatController::class, 'show'])->name('admin.seats');
        Route::get('/painel/sessoes/{session}/lotes', [LotController::class, 'index'])->name('admin.lots');
        Route::post('/painel/sessoes/{session}/lotes', [LotController::class, 'store'])->name('admin.lots.store');
        Route::put('/painel/lotes/{lot}', [LotController::class, 'update'])->name('admin.lots.update');
        Route::delete('/painel/lotes/{lot}', [LotController::class, 'destroy'])->name('admin.lots.destroy');
        Route::put('/painel/sessoes/{session}/cota-cortesia', [LotController::class, 'reserve'])->name('admin.lots.reserve');
        Route::post('/painel/assentos/toggle', [SeatController::class, 'toggle'])->name('admin.seats.toggle');
        Route::post('/painel/sessoes/{session}/assentos/varios', [SeatController::class, 'bulk'])->name('admin.seats.bulk');
        Route::post('/painel/sessoes/{session}/assentos/emitir', [SeatController::class, 'issue'])->name('admin.seats.issue');

        // Compradores: cadastros e liberação de CPF preso em conta errada
        Route::get('/painel/compradores', [AdminBuyerController::class, 'index'])->name('admin.buyers');
        Route::delete('/painel/compradores/{user}/cpf', [AdminBuyerController::class, 'unlinkCpf'])->name('admin.buyers.unlink-cpf');

        // Equipe (organizadores e staff)
        Route::get('/painel/equipe', [TeamController::class, 'index'])->name('admin.team');
        Route::post('/painel/equipe', [TeamController::class, 'store'])->name('admin.team.store');
        Route::put('/painel/equipe/{panelUser}', [TeamController::class, 'update'])->name('admin.team.update');
        Route::delete('/painel/equipe/{panelUser}', [TeamController::class, 'destroy'])->name('admin.team.destroy');

        Route::get('/painel/config', [SettingsController::class, 'show'])->name('admin.settings');
        Route::post('/painel/config', [SettingsController::class, 'update'])->name('admin.settings.update');
        Route::post('/painel/config/testar-mercadopago', [SettingsController::class, 'testMercadoPago'])->name('admin.settings.test-mp');
        // Conectar com Mercado Pago (OAuth). 404 enquanto KENA_MP_OAUTH_ENABLED estiver desligado.
        Route::get('/painel/config/mercadopago/conectar', [MercadoPagoConnectController::class, 'connect'])->name('admin.settings.mp.connect');
        Route::get('/painel/config/mercadopago/callback', [MercadoPagoConnectController::class, 'callback'])->name('admin.settings.mp.callback');
        Route::post('/painel/config/mercadopago/desconectar', [MercadoPagoConnectController::class, 'disconnect'])->name('admin.settings.mp.disconnect');
        // Conta de pagamento Asaas do organizador. 404 enquanto KENA_ASAAS_ENABLED estiver desligado.
        Route::post('/painel/config/asaas', [AsaasAccountController::class, 'store'])->name('admin.settings.asaas.store');
        Route::post('/painel/config/asaas/atualizar', [AsaasAccountController::class, 'refresh'])->name('admin.settings.asaas.refresh');

    });
});

require __DIR__.'/settings.php';
