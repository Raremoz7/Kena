<?php

namespace App\Mail;

use App\Models\Order;
use App\Support\Money;
use App\Support\Presenters\CatalogPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso ao comprador: um pagamento em duplicidade foi devolvido e a compra
 * continua válida (diferente do RefundConfirmedMail, que encerra o acesso).
 */
class DuplicatePaymentRefundedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public int $amountCents) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pagamento em duplicidade devolvido: '.$this->order->event()?->title);
    }

    public function content(): Content
    {
        $this->order->loadMissing('user');
        $photos = $this->order->isPhotos();

        return new Content(
            view: 'mail.duplicate-payment-refunded',
            with: [
                'order' => $this->order,
                'event' => $this->order->event(),
                'sessionLabel' => $photos
                    ? 'Fotos do espetáculo'
                    : CatalogPresenter::sessionLabel($this->order->session),
                'amount' => Money::toReais($this->amountCents),
            ],
        );
    }
}
