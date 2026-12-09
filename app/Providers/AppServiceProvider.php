<?php

namespace App\Providers;

use App\Models\Event;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Models\EventSession;
use App\Models\PlatformAdmin;
use App\Models\Setting;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\RoutingPaymentGateway;
use App\Services\Photos\Drive\DriveClient;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\PythonFaceDetector;
use App\Services\Photos\PhotoOriginalStore;
use App\Services\Photos\RoutingPhotoOriginalStore;
use App\Support\MailSettings;
use App\Support\MailUsage;
use App\Support\SessionOptionsCache;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, RoutingPaymentGateway::class);
        // Originais das fotos: o prefixo do original_ref escolhe entre a pasta local e o Google Drive.
        $this->app->singleton(DriveClient::class, fn (): DriveClient => DriveClient::fromConfig());
        $this->app->bind(PhotoOriginalStore::class, RoutingPhotoOriginalStore::class);
        // Reconhecimento facial: um processo Python por job (o modelo não fica preso na memória do worker).
        $this->app->bind(FaceDetector::class, fn (): FaceDetector => new PythonFaceDetector(
            config('kena.photos.faces.python'),
            base_path('scripts/faces/faces.py'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimits();
        $this->overrideMercadoPagoConfig();
        $this->invalidateSessionOptionsCache();
        MailSettings::apply();
        // Conta os e-mails do dia (cota do SMTP principal) — ver MailUsage.
        Events::listen(MessageSent::class, fn () => MailUsage::recordSent());
        $this->configureAlkio();
    }

    /**
     * Alkio (/alkio) é o superadmin: só contas PlatformAdmin entram, e todas
     * podem tudo (inclusive "entrar como" organizador).
     */
    protected function configureAlkio(): void
    {
        foreach (['alkio.access', 'alkio.editor', 'alkio.admin'] as $ability) {
            Gate::define($ability, fn ($user): bool => $user instanceof PlatformAdmin);
        }

        // Sair do Alkio também encerra o "entrar como" organizador.
        Events::listen(Logout::class, function (Logout $event): void {
            if ($event->guard === 'admin' && session()->pull(ImpersonationController::SESSION_KEY) !== null) {
                Auth::guard('painel')->logout();
            }
        });
    }

    /**
     * O seletor de sessões do painel de pedidos é cacheado, e seu label combina
     * título do evento + horário da sessão. Invalidar na escrita (em vez de
     * chamar forget() em cada controller) cobre também os caminhos futuros.
     */
    protected function invalidateSessionOptionsCache(): void
    {
        // O cache é por organização: invalida só o da organização do evento.
        $forSession = static function (EventSession $session): void {
            SessionOptionsCache::forget(Event::withoutGlobalScopes()->whereKey($session->event_id)->value('organization_id'));
        };
        $forEvent = static function (Event $event): void {
            SessionOptionsCache::forget($event->organization_id);
        };

        EventSession::saved($forSession);
        EventSession::deleted($forSession);

        // Event::deleted é necessário à parte: apagar o evento remove as sessões
        // por cascade no banco, o que não dispara EventSession::deleted.
        Event::saved($forEvent);
        Event::deleted($forEvent);
    }

    /**
     * Sobrescreve as credenciais do Mercado Pago (config/kena) com os valores
     * salvos no painel (settings encriptados), quando presentes. O .env continua
     * sendo o fallback.
     */
    protected function overrideMercadoPagoConfig(): void
    {
        // Sem banco/tabela mantém o fallback do .env.
        $settings = Setting::forBoot();
        if ($settings === null) {
            return;
        }

        $map = [
            'mp_access_token' => 'kena.mercadopago.access_token',
            'mp_public_key' => 'kena.mercadopago.public_key',
            'mp_webhook_secret' => 'kena.mercadopago.webhook_secret',
            'mp_statement_descriptor' => 'kena.mercadopago.statement_descriptor',
        ];

        foreach ($map as $key => $configKey) {
            if (! empty($settings[$key])) {
                config([$configKey => $settings[$key]]);
            }
        }

        if (! empty($settings['mp_pix_expiration'])) {
            config(['kena.mercadopago.pix_expiration_minutes' => (int) $settings['mp_pix_expiration']]);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);
        CarbonImmutable::setLocale('pt_BR');

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Padrão comum: 8 caracteres com letra e número, sem exigir símbolo nem maiúscula.
        // Em produção também recusa senhas que já vazaram (ex.: "senha123").
        Password::defaults(function (): Password {
            $rule = Password::min(8)->letters()->numbers();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /** Texto do limite estourado (o padrão do Laravel é "Too Many Attempts."). */
    public const RATE_LIMIT_MESSAGE = 'Muitas tentativas seguidas. Aguarde um minuto e tente de novo.';

    /**
     * Limites contados por PESSOA, não por IP: no celular a operadora põe muita
     * gente atrás do mesmo IP (CGNAT), e o Wi-Fi da escola também. Por IP, pais
     * diferentes se bloqueavam na abertura das vendas. O teto por IP fica alto,
     * só para segurar abuso.
     */
    private function configureRateLimits(): void
    {
        // Quem é: conta logada > e-mail do convidado > sessão do navegador.
        $person = function (Request $request): string {
            if ($request->user() !== null) {
                return 'user:'.$request->user()->getAuthIdentifier();
            }

            $email = $request->input('guest.email') ?? $request->input('email');
            if (is_string($email) && trim($email) !== '') {
                return 'email:'.hash('sha256', mb_strtolower(trim($email)));
            }

            return 'session:'.$request->session()->getId();
        };

        $tooMany = fn (Request $request) => $request->expectsJson()
            ? response()->json(['message' => self::RATE_LIMIT_MESSAGE], 429)
            : back()->withErrors(['seats' => self::RATE_LIMIT_MESSAGE]);

        RateLimiter::for('reserve', fn (Request $request): array => [
            Limit::perMinute(10)->by('reserve:'.$person($request))->response($tooMany),
            Limit::perMinute(300)->by('reserve-ip:'.$request->ip())->response($tooMany),
        ]);

        // O limite por e-mail (3 envios a cada 10 min) já fica no EmailVerificationCodeService.
        RateLimiter::for('email-code', fn (Request $request): array => [
            Limit::perMinute(6)->by('email-code:'.$person($request))->response($tooMany),
            Limit::perMinute(300)->by('email-code-ip:'.$request->ip())->response($tooMany),
        ]);

        // Código da galeria de fotos: curto de propósito (fácil de ditar), então o
        // tiro de adivinhação é barrado por pessoa e por IP+galeria.
        $photoTooMany = fn (Request $request) => back()->withErrors([
            'code' => 'Muitas tentativas seguidas. Aguarde um minuto e tente de novo.',
        ]);

        RateLimiter::for('photo-code', fn (Request $request): array => [
            Limit::perMinute(5)->by('photo-code:'.$person($request).'|'.$request->route('slug'))->response($photoTooMany),
            Limit::perMinute(30)->by('photo-code-ip:'.$request->ip().'|'.$request->route('slug'))->response($photoTooMany),
        ]);

        RateLimiter::for('photo-privacy', fn (Request $request): array => [
            Limit::perMinute(5)->by('photo-privacy:'.$person($request))->response($tooMany),
        ]);
    }
}
