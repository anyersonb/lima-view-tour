<?php

return [
    'page_title' => 'Pagar :tour',
    'page_heading' => 'Completa tu pago',
    'meta_description' => 'Completa tu pago de forma segura con tarjeta.',
    'generic_tour_name' => 'Tour personalizado',
    'date_to_be_arranged' => 'Fecha por coordinar',

    'not_found_title' => 'Enlace no encontrado',
    'not_found' => 'Este enlace de pago no existe o ya no está disponible. Si crees que es un error, contáctanos.',

    'already_paid_title' => 'Este pago ya fue realizado',
    'already_paid' => 'Este enlace ya fue utilizado para completar un pago. Si tienes dudas sobre tu reserva, contáctanos.',

    'verifying_title' => 'Estamos verificando tu pago',
    'verifying' => 'Estamos verificando si tu pago se completó. No vuelvas a pagar por ahora: si entró, te llegará la confirmación por correo; si no entró, te avisaremos para que pagues desde este mismo enlace. Nuestro equipo ya está avisado. Si tienes prisa, escríbenos por WhatsApp.',
    'amount_changed' => 'El importe de este enlace cambió mientras tenías la página abierta. No se te ha cobrado. Recarga la página para ver el importe actual.',
    'duplicate_charge' => 'Esta reserva ya estaba pagada y este pago también se procesó, así que te devolveremos este segundo cobro. Nuestro equipo ya fue avisado. Por favor no vuelvas a pagar y guarda esta referencia: :reference',
    'booking_data_note' => 'Usaremos los datos de tu reserva. Si algo no es correcto, escríbenos.',
    'js_uncertain' => 'Se cortó la conexión y no sabemos si tu pago se completó. No vuelvas a pagar todavía: recarga esta página para ver el estado o escríbenos por WhatsApp.',

    'cancelled_title' => 'Enlace anulado',
    'cancelled' => 'Este enlace de pago fue anulado. Si necesitas uno nuevo, contáctanos.',

    'expired_title' => 'Enlace vencido',
    'expired' => 'Este enlace de pago venció. Si necesitas uno nuevo, contáctanos.',

    'not_available_title' => 'Enlace no disponible',
    'not_available' => 'Este enlace ya no sirve porque la reserva cambió o se canceló. Escríbenos y te enviamos el enlace actualizado.',

    'processing_wait' => 'Tu pago se está procesando. Por favor espera unos segundos y no cierres esta página.',

    'captured_booking_pending' => 'Tu pago se procesó correctamente, pero tuvimos un problema al confirmar tu reserva. '
        .'Nuestro equipo ya fue notificado y la completará de forma manual; te contactaremos en breve. '
        .'Por favor NO vuelvas a intentar el pago. Guarda esta referencia para cualquier consulta: :reference',

    // i18n fix 2026-10-08
    'adults_count' => '{1} :count adulto|[2,*] :count adultos',
    'children_count' => '{1} :count niño|[2,*] :count niños',
    'secure_payment' => 'Pago 100% seguro',
    'phone_label' => 'Teléfono',
    'js_create_failed' => 'No se pudo iniciar el pago.',
    'js_capture_failed' => 'No pudimos completar el pago.',
    'js_paypal_error' => 'Ocurrió un error con PayPal. Por favor recarga la página e inténtalo de nuevo.',

    // Link de pago del SALDO (2026-11-21)
    'balance_page_heading' => 'Paga el saldo de tu reserva',
    'balance_booking_label' => 'Reserva',
    'balance_paid_label' => 'Ya pagado',
    'difference_due_label' => 'Diferencia por pagar',
    'balance_due_label' => 'Saldo a pagar',
    'deposit_due_label' => 'Adelanto a pagar ahora',
    'deposit_total_label' => 'Total de la reserva',
    'deposit_note' => 'El saldo de US$:balance lo pagas después con otro enlace que te enviaremos.',
    'balance_deadline_label' => 'Pagar antes del',
    'balance_changed' => 'El importe de esta reserva cambió o ya fue pagado. Si necesitas un nuevo enlace de pago, contáctanos.',
    'balance_card_unavailable' => 'El pago con tarjeta no está disponible por ahora. Escríbenos por WhatsApp.',
];
