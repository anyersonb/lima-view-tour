<?php

return [
    'page_title' => 'Pagar :tour',
    'page_heading' => 'Complete seu pagamento',
    'meta_description' => 'Complete seu pagamento com segurança por cartão.',
    'generic_tour_name' => 'Tour personalizado',
    'date_to_be_arranged' => 'Data a combinar',

    'not_found_title' => 'Link não encontrado',
    'not_found' => 'Este link de pagamento não existe ou não está mais disponível. Se você acha que isso é um erro, entre em contato conosco.',

    'already_paid_title' => 'Este pagamento já foi realizado',
    'already_paid' => 'Este link já foi usado para concluir um pagamento. Se tiver dúvidas sobre sua reserva, entre em contato conosco.',

    'verifying_title' => 'Estamos verificando seu pagamento',
    'verifying' => 'Estamos verificando se o seu pagamento foi concluído. Por favor, não pague novamente por enquanto: se foi, você receberá a confirmação por e-mail; se não foi, avisaremos para que pague por este mesmo link. Nossa equipe já foi avisada. Se tiver pressa, fale conosco pelo WhatsApp.',
    'amount_changed' => 'O valor deste link mudou enquanto a página estava aberta. Você não foi cobrado. Recarregue a página para ver o valor atual.',
    'duplicate_charge' => 'Esta reserva já estava paga e este pagamento também foi processado, por isso vamos devolver esta segunda cobrança. Nossa equipe já foi avisada. Por favor, não pague novamente e guarde esta referência: :reference',
    'booking_data_note' => 'Usaremos os dados da sua reserva. Se algo não estiver correto, fale conosco.',
    'js_uncertain' => 'A conexão caiu e não sabemos se o seu pagamento foi concluído. Não pague novamente ainda: recarregue esta página para ver o status ou fale conosco pelo WhatsApp.',

    'cancelled_title' => 'Link cancelado',
    'cancelled' => 'Este link de pagamento foi cancelado. Se precisar de um novo, entre em contato conosco.',

    'expired_title' => 'Link expirado',
    'expired' => 'Este link de pagamento expirou. Se precisar de um novo, entre em contato conosco.',

    'not_available_title' => 'Link não disponível',
    'not_available' => 'Este link não funciona mais porque a reserva mudou ou foi cancelada. Fale conosco e enviaremos o link atualizado.',

    'processing_wait' => 'Seu pagamento está sendo processado. Aguarde alguns segundos e não feche esta página.',

    'captured_booking_pending' => 'Seu pagamento foi processado com sucesso, mas tivemos um problema ao confirmar sua reserva. '
        .'Nossa equipe já foi notificada e irá concluí-la manualmente; entraremos em contato em breve. '
        .'Por favor, NÃO tente pagar novamente. Guarde esta referência para qualquer consulta: :reference',

    // i18n fix 2026-10-08
    'adults_count' => '{1} :count Adulto|[2,*] :count Adultos',
    'children_count' => '{1} :count Criança|[2,*] :count Crianças',
    'secure_payment' => 'Pagamento 100% seguro',
    'phone_label' => 'Telefone',
    'js_create_failed' => 'Não foi possível iniciar o pagamento.',
    'js_capture_failed' => 'Não conseguimos concluir o pagamento.',
    'js_paypal_error' => 'Ocorreu um erro com o PayPal. Por favor, recarregue a página e tente novamente.',

    // Link de pago del SALDO (2026-11-21)
    'balance_page_heading' => 'Pague o saldo da sua reserva',
    'balance_booking_label' => 'Reserva',
    'balance_paid_label' => 'Já pago',
    'difference_due_label' => 'Diferença a pagar',
    'balance_due_label' => 'Saldo a pagar',
    'deposit_due_label' => 'Sinal a pagar agora',
    'deposit_total_label' => 'Total da reserva',
    'deposit_note' => 'O saldo de US$:balance você paga depois com outro link que enviaremos.',
    'balance_deadline_label' => 'Pagar antes de',
    'balance_changed' => 'O valor desta reserva mudou ou ela já foi paga. Se precisar de um novo link de pagamento, entre em contato.',
    'balance_card_unavailable' => 'O pagamento com cartão não está disponível no momento. Fale conosco pelo WhatsApp.',
];
