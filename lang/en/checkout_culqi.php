<?php

/*
| Card payment via Culqi (checkout, "Payment" step).
*/

return [
    'title' => 'Pay by card',
    'subtitle' => 'Visa, Mastercard, American Express and Diners. Secure payment processed by Culqi.',
    'pay_button' => 'Pay US$:amount by card',
    'processing' => 'Processing your payment…',
    'or_pay_with_paypal' => 'or pay with PayPal',
    'checkout_title' => 'Lima View Tours',
    'unavailable' => 'Card payment is not available right now. Reserve and pay later or message us on WhatsApp.',
    'token_missing' => 'We could not read your card details. Please try again.',
    'in_progress' => 'We are already processing your payment. Please wait a few seconds.',
    'too_many_attempts' => 'Too many payment attempts in a row. You were not charged for this attempt. Wait a few minutes or message us on WhatsApp.',
    'charge_failed' => 'We could not complete the card payment. You have not been charged. Please try again or message us on WhatsApp.',
    'verifying' => 'We are checking whether your payment went through. Please do not pay again for now: our team is checking it and will write to you to confirm your booking or, if the payment did not go through, to send you a payment link. If you are in a hurry, message us on WhatsApp. Reference: :reference',
    'js_uncertain' => 'The connection was lost and we do not know if your payment went through. Please do not pay again yet: reload this page to see the status or message us on WhatsApp.',
    'script_failed' => 'The card form could not be loaded. Check your connection and reload the page.',
    'token_error' => 'We could not validate your card. Check the details and try again.',
    'session_expired' => 'This page was open for too long and expired. You have not been charged. Reload it and try the payment again.',
    'three_ds_required' => 'Your bank needs to verify it is you. Follow the steps in the verification window.',
    'three_ds_starting' => 'Verifying with your bank…',
    'three_ds_failed' => 'We could not complete the verification with your bank and you have not been charged. Try again, use another card or message us on WhatsApp.',
    'three_ds_expired' => 'The verification with your bank expired or is no longer valid. You have not been charged. Please try the payment again.',
    'three_ds_cart_changed' => 'Your cart changed while you were verifying the card, so nothing was charged. Check the total and try the payment again.',
    'captured_booking_pending' => 'Your payment was processed, but we had a problem confirming your booking. Our team has been notified and will complete it manually; we will contact you shortly. Please do NOT try to pay again. Keep this reference for any inquiry: :reference',
    'declined' => [
        'generic' => 'Your card was declined and you have not been charged. Try another card or message us on WhatsApp.',
        'operation_denied' => 'Your bank did not authorise the payment and you have not been charged. Contact your bank, try another card or message us on WhatsApp.',
        'insufficient_funds' => 'Your card has insufficient funds. You have not been charged. Try another card or message us on WhatsApp.',
        'stolen_card' => 'Your bank declined this card. You have not been charged. Try another card or contact your bank.',
        'lost_card' => 'Your bank declined this card. You have not been charged. Try another card or contact your bank.',
        'contact_issuer' => 'Your bank did not authorize the payment. Contact them or try another card. You have not been charged.',
        'incorrect_cvv' => 'The security code (CVV) is incorrect. Check it and try again. You have not been charged.',
        'expired_card' => 'Your card has expired. Try another card. You have not been charged.',
        'invalid_card' => 'The card details are not valid. Check them or try another card. You have not been charged.',
        'fraudulent' => 'Your bank declined the payment for security reasons. Try another card or message us on WhatsApp. You have not been charged.',
        'issuer_not_available' => 'Your bank did not respond. Try again in a few minutes or use another card. You have not been charged.',
        'issuer_decline_operation' => 'Your bank does not allow this operation on the card. Try another one or message us on WhatsApp. You have not been charged.',
        'processing_error' => 'There was an error processing the card. Try again or message us on WhatsApp. You have not been charged.',
    ],
];
