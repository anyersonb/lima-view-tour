<?php

/*
| Seguimiento de la compra (/{locale}/mi-reserva/{token}), correos de logística
| y recuperación del enlace. ES/EN/PT completos (27-nov-2026).
*/

return [
    'page_title' => 'Seguimiento de tu reserva',
    'hello' => 'Gracias, :name',
    'lead' => 'Aquí puedes ver en qué paso está tu compra. Guarda este enlace: es personal y no necesitas iniciar sesión.',
    'purchase_total' => 'Total de tu compra',
    'bookings_count' => ':count reservas en esta compra',
    'booking_count_one' => '1 reserva en esta compra',
    'reference' => 'Referencia',
    'brand' => 'LIMA VIEW TOURS',

    // Estado actual (nota destacada)
    'status_title' => 'Estado actual',
    'now_payment_pending' => 'Estamos esperando tu pago para confirmar la reserva.',
    'now_operator' => 'Recibimos tu pago. Estamos revisando y confirmando tu reserva.',
    'now_logistics' => 'Tu reserva está confirmada. Estamos coordinando tu horario y tu recojo.',
    'now_logistics_pickup' => 'Estamos coordinando tu recojo. Te avisaremos por WhatsApp y correo.',
    'now_ready' => 'Todo listo. Te esperamos el día de tu tour.',
    'now_completed' => 'Tour realizado. Gracias por viajar con nosotros.',
    'now_cancelled' => 'Esta reserva fue cancelada.',

    // Línea de tiempo
    'timeline' => 'Línea de tiempo',
    'step_paid' => 'Pago recibido',
    'step_paid_pending' => 'Pago pendiente',
    'step_operator' => 'Reserva confirmada por el operador',
    'step_logistics' => 'Horario y recojo coordinados',
    'step_done' => 'Tour realizado',
    'step_cancelled' => 'Reserva cancelada',
    'step_done_state' => 'Listo',
    'step_current_state' => 'En curso',
    'step_waiting_state' => 'Pendiente',
    'step_logistics_wait' => 'Te avisamos por WhatsApp y correo apenas esté coordinado.',
    'cancel_refundable' => 'Cancelada con más de 24 horas de antelación: el pago es reembolsable según nuestra política. Escríbenos por WhatsApp para gestionarlo.',
    'cancel_not_refundable' => 'Cancelada con 24 horas o menos de antelación: según nuestra política el pago no es reembolsable. Escríbenos si tienes dudas.',
    'public_note' => 'Mensaje de nuestro equipo',

    // Resumen
    'summary' => 'Resumen',
    'tour' => 'Tour',
    'date' => 'Fecha del tour',
    'date_tbd' => 'Fecha por coordinar',
    'time' => 'Horario',
    'time_tbd' => 'Por confirmar',
    'passengers' => 'Pasajeros',
    'adults' => ':count adulto(s)',
    'children' => ':count niño(s)',
    'tour_language' => 'Idioma del tour',
    'pickup' => 'Recojo',
    'pickup_none' => 'Este tour no incluye recojo: el punto de encuentro te llegará con la confirmación.',
    'pickup_pending' => 'Recojo pendiente de coordinar',

    // Montos
    'money' => 'Pagos',
    'price_per_person' => 'Precio por persona',
    'extra' => 'Extra',
    'discount' => 'Descuento',
    'total' => 'Total',
    'paid' => 'Pagado',
    'balance' => 'Saldo pendiente',
    'pay_balance' => 'Pagar saldo',
    'pay_now' => 'Pagar ahora',
    'pending_amount' => 'Por pagar',
    'payment_status_paid' => 'Pagado',
    'payment_status_partial' => 'Adelanto pagado',
    'payment_status_increase' => 'Pagado · falta una diferencia',
    'increase_due' => 'Diferencia por pagar',
    'pay_difference' => 'Pagar diferencia',
    'payment_status_pending' => 'Pago pendiente',
    'payment_status_other' => 'Pago no completado',

    // Acciones
    'actions' => 'Qué puedes hacer',
    'whatsapp' => 'Escríbenos por WhatsApp',
    'whatsapp_text' => 'Hola, consulto por mi reserva :reference',
    'calendar' => 'Añadir al calendario',
    'print' => 'Imprimir / guardar PDF',
    'print_note' => 'Resumen de tu reserva. No es una boleta ni una factura electrónica.',
    'policy' => 'Cambios y cancelaciones: con más de 24 horas de antelación el pago es reembolsable. Para cancelar o reprogramar, escríbenos por WhatsApp.',
    'back_home' => 'Volver al inicio',

    // Recojo editable
    'pickup_form_title' => 'Completa tu hotel de recojo',
    'pickup_form_help' => 'Indícanos dónde te recogemos. Puedes cambiarlo hasta :hours horas antes del tour.',
    'pickup_point' => 'Hotel o punto de recojo',
    'pickup_detail' => 'Dirección o referencia (opcional)',
    'pickup_save' => 'Guardar mi recojo',
    'pickup_saved' => 'Recibimos tu hotel de recojo. Lo revisamos y te confirmamos por WhatsApp y correo.',
    'pickup_waiting_confirm' => 'Enviaste tu recojo. Estamos pendientes de confirmarlo.',
    'pickup_locked' => 'Ya no es posible cambiar el recojo desde aquí. Escríbenos por WhatsApp.',
    'pickup_error' => 'Revisa el hotel de recojo: es obligatorio y admite hasta 100 caracteres (la dirección, hasta 255).',

    // Recuperar enlace
    'recover_title' => 'Perdí mi enlace',
    'recover_help' => 'Escribe la referencia de tu reserva y el correo con el que reservaste. Si coinciden, te enviamos el enlace de seguimiento.',
    'recover_reference' => 'Referencia (LVT-XXXXXXXX)',
    'recover_email' => 'Correo de la reserva',
    'recover_submit' => 'Enviarme el enlace',
    'recover_done' => 'Si los datos coinciden con una reserva, te enviamos el enlace de seguimiento al correo. Revisa también la carpeta de spam.',
    'not_found_title' => 'No encontramos esa reserva',
    'not_found_text' => 'El enlace no es válido o fue reemplazado. Puedes pedir uno nuevo con tu referencia y correo.',

    // Datos del titular (enmascarados)
    'holder' => 'Titular',
    'holder_masked_note' => 'Por tu privacidad mostramos tus datos parcialmente.',

    // Botón en /checkout/gracias
    'thanks_button' => 'Guardar el seguimiento de mi reserva',
    'thanks_copy' => 'Copiar enlace',
    'thanks_copied' => 'Enlace copiado',

    // Correo: enlace de seguimiento (confirmación, cuenta, saldo)
    'mail_track_button' => 'Ver mi reserva',
    'mail_track_hint' => 'Sigue el estado de tu compra en cualquier momento con este enlace personal.',
    'mail_track_keep' => 'Es personal: no lo compartas.',

    // Correo: recuperar enlace
    'recover_mail_subject' => 'Tu enlace de seguimiento — Lima View Tours',
    'recover_mail_title' => 'Aquí está tu enlace',
    'recover_mail_text' => 'Pediste recibir el enlace para seguir tu reserva :reference. Úsalo para ver el estado de tu compra.',
    'recover_mail_ignore' => 'Si no lo pediste tú, ignora este correo: nadie accede a tu reserva sin este enlace.',

    // Correo: logística confirmada
    'logistics_mail_subject' => 'Horario y recojo confirmados — :reference',
    'logistics_mail_badge' => 'HORARIO Y RECOJO CONFIRMADOS',
    'logistics_mail_title' => 'Todo coordinado, :name',
    'logistics_mail_text' => 'Confirmamos el horario y el recojo de tu tour. Estos son los datos:',
    'logistics_mail_footer' => 'Si algo no coincide, escríbenos por WhatsApp lo antes posible.',

    // Correo: credenciales
    'account_set_password' => 'Crea tu contraseña',
    'account_set_password_text' => 'Creamos una cuenta con tu correo para que gestiones tus reservas. Elige tu propia contraseña con este botón (el enlace caduca).',
    'account_set_password_expire' => 'Este enlace vence en :minutes minutos. Si caduca, usa "Olvidé mi contraseña" en la página de ingreso.',

    // Estado global (chip de la cabecera) y paso "operador" pendiente
    'overall_payment' => 'Pago pendiente',
    'overall_progress' => 'En coordinación',
    'overall_ready' => 'Todo listo',
    'overall_completed' => 'Tour realizado',
    'overall_cancelled' => 'Cancelada',
    'step_operator_wait' => 'Revisamos tu reserva y la confirmamos.',
    'pay_box_title' => 'Falta pagar tu reserva',
    'pay_box_title_balance' => 'Paga el saldo de tu reserva',
    'pay_box_text' => 'Tu reserva y tus datos ya están registrados: solo ingresas los datos de tu tarjeta. No necesitas volver a reservar.',
    'pay_box_secure' => 'Pago seguro con tarjeta de crédito o débito.',
];
