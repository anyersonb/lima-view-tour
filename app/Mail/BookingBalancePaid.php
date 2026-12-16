<?php

namespace App\Mail;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Recibo al cliente cuando su reserva queda pagada al 100%. $fullPayment = true cuando no hubo
 * adelanto (era una reserva pendiente que pagó con su link): el texto habla de "pago", no de "saldo".
 */
class BookingBalancePaid extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Booking $booking, public readonly bool $fullPayment = false) {}

    public function envelope(): Envelope
    {
        $locale = $this->booking->locale ?? app()->getLocale();

        $subject = $this->fullPayment
            ? match ($locale) {
                'en' => 'Payment received — booking '.$this->booking->reference.' confirmed (Lima View Tours)',
                'pt' => 'Pagamento recebido — reserva '.$this->booking->reference.' confirmada (Lima View Tours)',
                default => 'Pago recibido — reserva '.$this->booking->reference.' confirmada (Lima View Tours)',
            }
            : match ($locale) {
                'en' => 'Balance received — booking '.$this->booking->reference.' paid in full (Lima View Tours)',
                'pt' => 'Saldo recebido — reserva '.$this->booking->reference.' paga integralmente (Lima View Tours)',
                default => 'Saldo recibido — reserva '.$this->booking->reference.' pagada al 100% (Lima View Tours)',
            };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.bookings.balance-paid',
            with: [
                'booking' => $this->booking,
                'fullPayment' => $this->fullPayment,
                'locale' => $this->booking->locale ?? app()->getLocale(),
                'trackingUrl' => \App\Support\BookingTracking::url($this->booking, $this->booking->locale),
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
