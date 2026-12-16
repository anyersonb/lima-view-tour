<?php

return [
    'page_title' => 'Pay :tour',
    'page_heading' => 'Complete your payment',
    'meta_description' => 'Complete your payment securely by card.',
    'generic_tour_name' => 'Custom tour',
    'date_to_be_arranged' => 'Date to be arranged',

    'not_found_title' => 'Link not found',
    'not_found' => 'This payment link does not exist or is no longer available. If you think this is a mistake, please contact us.',

    'already_paid_title' => 'This payment was already made',
    'already_paid' => 'This link was already used to complete a payment. If you have questions about your booking, please contact us.',

    'cancelled_title' => 'Link cancelled',
    'cancelled' => 'This payment link was cancelled. If you need a new one, please contact us.',

    'expired_title' => 'Link expired',
    'expired' => 'This payment link has expired. If you need a new one, please contact us.',

    'not_available_title' => 'Link not available',
    'not_available' => 'This link no longer works because the booking changed or was cancelled. Message us and we will send you the updated link.',

    'processing_wait' => 'Your payment is being processed. Please wait a few seconds and do not close this page.',

    'captured_booking_pending' => 'Your payment was processed successfully, but we had a problem confirming your booking. '
        .'Our team has been notified and will complete it manually; we will contact you shortly. '
        .'Please do NOT try to pay again. Keep this reference for any inquiry: :reference',

    // i18n fix 2026-10-08
    'adults_count' => '{1} :count Adult|[2,*] :count Adults',
    'children_count' => '{1} :count Child|[2,*] :count Children',
    'secure_payment' => '100% secure payment',
    'phone_label' => 'Phone',
    'js_create_failed' => 'We could not start the payment.',
    'js_capture_failed' => 'We could not complete the payment.',
    'js_paypal_error' => 'There was an error with PayPal. Please reload the page and try again.',

    // Link de pago del SALDO (2026-11-21)
    'balance_page_heading' => 'Pay the balance of your booking',
    'balance_booking_label' => 'Booking',
    'balance_paid_label' => 'Already paid',
    'balance_due_label' => 'Balance to pay',
    'balance_deadline_label' => 'Pay before',
    'balance_changed' => 'The amount of this booking changed or it was already paid. If you need a new payment link, contact us.',
    'balance_card_unavailable' => 'Card payment is not available right now. Message us on WhatsApp.',
];
