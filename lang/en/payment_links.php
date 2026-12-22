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

    'verifying_title' => 'We are checking your payment',
    'verifying' => 'We are checking whether your payment went through. Please do not pay again for now: if it did, you will receive the confirmation by email; if it did not, we will let you know so you can pay from this same link. Our team has been notified. If you are in a hurry, message us on WhatsApp.',
    'amount_changed' => 'The amount of this link changed while you had the page open. You have not been charged. Reload the page to see the current amount.',
    'duplicate_charge' => 'This booking was already paid and this payment was also processed, so we will refund this second charge. Our team has been notified. Please do not pay again and keep this reference: :reference',
    'booking_data_note' => 'We will use the details of your booking. If something is not right, please contact us.',
    'js_uncertain' => 'The connection was lost and we do not know if your payment went through. Please do not pay again yet: reload this page to see the status or message us on WhatsApp.',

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
    'difference_due_label' => 'Difference to pay',
    'balance_due_label' => 'Balance to pay',
    'deposit_due_label' => 'Deposit to pay now',
    'deposit_total_label' => 'Booking total',
    'deposit_note' => 'The balance of US$:balance is paid later with another link we will send you.',
    'balance_deadline_label' => 'Pay before',
    'balance_changed' => 'The amount of this booking changed or it was already paid. If you need a new payment link, contact us.',
    'balance_card_unavailable' => 'Card payment is not available right now. Message us on WhatsApp.',
];
