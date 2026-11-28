<?php

namespace App\Mail;

use App\Models\Booking;
use App\Support\BookingTracking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Horario y recojo confirmados": lo envía el operador desde el admin al
 * pulsar "Recojo y horario confirmados" con la casilla "avisar al turista".
 */
class BookingLogisticsConfirmed extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Booking $booking) {}

    private function mailLocale(): string
    {
        return BookingTracking::urlLocale($this->booking->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('tracking.logistics_mail_subject', ['reference' => $this->booking->reference], $this->mailLocale()));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.bookings.logistics-confirmed',
            with: [
                'booking' => $this->booking,
                'trackingUrl' => BookingTracking::url($this->booking, $this->mailLocale()),
                'locale' => $this->mailLocale(),
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
