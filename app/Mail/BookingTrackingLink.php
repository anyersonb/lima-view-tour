<?php

namespace App\Mail;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Reenvío del enlace de seguimiento (formulario "Perdí mi enlace" y acción
 * "Reenviar enlace" del admin). El destino siempre es el correo de la reserva.
 */
class BookingTrackingLink extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Booking $booking,
        public readonly string $trackingUrl,
    ) {}

    private function mailLocale(): string
    {
        return in_array($this->booking->locale, ['es', 'en', 'pt'], true) ? $this->booking->locale : 'es';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('tracking.recover_mail_subject', [], $this->mailLocale()));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.bookings.tracking-link',
            with: [
                'booking' => $this->booking,
                'trackingUrl' => $this->trackingUrl,
                'locale' => $this->mailLocale(),
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
