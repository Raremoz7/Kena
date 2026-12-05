<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Libera holds de assentos vencidos a cada minuto.
Schedule::command('kena:expire-reservations')->everyMinute()->withoutOverlapping();

// Rede de segurança do pagamento: reconcilia pendentes com o MP e expira Pix vencido.
Schedule::command('kena:reconcile-payments')->everyMinute()->withoutOverlapping();

// Lembrete D-1 aos titulares (uma vez por dia).
Schedule::command('kena:send-reminders')->dailyAt('09:00')->withoutOverlapping();

// Lembrete no dia do evento ("É hoje"), de manhã, horário de Brasília.
Schedule::command('kena:send-day-of-reminders')->dailyAt('08:00')->withoutOverlapping();

// Cache local dos originais de fotos: apaga o que não é usado há mais de 60 dias.
Schedule::command('kena:prune-originals-cache')->dailyAt('03:30')->withoutOverlapping();

// OAuth do Mercado Pago: renova tokens perto do vencimento (no-op com o OAuth desligado).
Schedule::command('kena:refresh-mp-tokens')->dailyAt('04:00')->withoutOverlapping();
