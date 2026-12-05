<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Alerta operacional ao administrador da plataforma (sem dados sensíveis). */
class OpsAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $lines  rótulo => valor
     */
    public function __construct(
        public string $alertSubject,
        public string $heading,
        public string $intro,
        public array $lines,
        public string $action,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[Kena] '.$this->alertSubject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.ops-alert',
            with: [
                'heading' => $this->heading,
                'intro' => $this->intro,
                'lines' => $this->lines,
                'action' => $this->action,
            ],
        );
    }
}
