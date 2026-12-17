<?php

/*
| Pagamento com cartão via Culqi (checkout, etapa "Pagamento").
*/

return [
    'title' => 'Pagar com cartão',
    'subtitle' => 'Visa, Mastercard, American Express e Diners. Pagamento seguro processado pela Culqi.',
    'pay_button' => 'Pagar US$:amount com cartão',
    'processing' => 'Processando seu pagamento…',
    'or_pay_with_paypal' => 'ou pague com PayPal',
    'checkout_title' => 'Lima View Tours',
    'unavailable' => 'O pagamento com cartão não está disponível no momento. Reserve e pague depois ou fale conosco pelo WhatsApp.',
    'token_missing' => 'Não foi possível ler os dados do seu cartão. Tente novamente.',
    'in_progress' => 'Já estamos processando seu pagamento. Aguarde alguns segundos.',
    'too_many_attempts' => 'Muitas tentativas de pagamento seguidas. Você não foi cobrado por esta tentativa. Aguarde alguns minutos ou fale conosco pelo WhatsApp.',
    'charge_failed' => 'Não foi possível concluir o pagamento com cartão. Você não foi cobrado. Tente novamente ou fale conosco pelo WhatsApp.',
    'verifying' => 'Estamos verificando se o seu pagamento foi concluído. Por favor, não pague novamente por enquanto: nossa equipe está verificando e vai escrever para confirmar sua reserva ou, se o pagamento não entrou, para enviar um link de pagamento. Se tiver pressa, fale conosco pelo WhatsApp. Referência: :reference',
    'js_uncertain' => 'A conexão caiu e não sabemos se o seu pagamento foi concluído. Não pague novamente ainda: recarregue esta página para ver o status ou fale conosco pelo WhatsApp.',
    'script_failed' => 'Não foi possível carregar o formulário do cartão. Verifique sua conexão e recarregue a página.',
    'token_error' => 'Não foi possível validar seu cartão. Confira os dados e tente novamente.',
    'session_expired' => 'A página ficou aberta por muito tempo e expirou. Nada foi cobrado. Recarregue-a e tente o pagamento novamente.',
    'three_ds_required' => 'Seu banco precisa confirmar que é você. Siga as etapas da janela de verificação.',
    'three_ds_starting' => 'Verificando com seu banco…',
    'three_ds_failed' => 'Não foi possível concluir a verificação com seu banco e você não foi cobrado. Tente novamente, use outro cartão ou fale conosco pelo WhatsApp.',
    'three_ds_expired' => 'A verificação com seu banco expirou ou não é mais válida. Você não foi cobrado. Tente o pagamento novamente.',
    'three_ds_cart_changed' => 'Seu carrinho mudou durante a verificação do cartão e nada foi cobrado. Confira o total e tente o pagamento novamente.',
    'captured_booking_pending' => 'Seu pagamento foi processado, mas tivemos um problema ao confirmar sua reserva. Nossa equipe foi notificada e vai concluí-la manualmente; entraremos em contato em breve. Por favor, NÃO tente pagar novamente. Guarde esta referência para qualquer consulta: :reference',
    'declined' => [
        'generic' => 'Seu cartão foi recusado e você não foi cobrado. Tente outro cartão ou fale conosco pelo WhatsApp.',
        'operation_denied' => 'Seu banco não autorizou o pagamento e você não foi cobrado. Fale com seu banco, tente outro cartão ou fale conosco pelo WhatsApp.',
        'insufficient_funds' => 'Seu cartão não tem saldo suficiente. Você não foi cobrado. Tente outro cartão ou fale conosco pelo WhatsApp.',
        'stolen_card' => 'Seu banco recusou este cartão. Você não foi cobrado. Tente outro cartão ou fale com seu banco.',
        'lost_card' => 'Seu banco recusou este cartão. Você não foi cobrado. Tente outro cartão ou fale com seu banco.',
        'contact_issuer' => 'Seu banco não autorizou o pagamento. Entre em contato com ele ou tente outro cartão. Você não foi cobrado.',
        'incorrect_cvv' => 'O código de segurança (CVV) está incorreto. Confira e tente novamente. Você não foi cobrado.',
        'expired_card' => 'Seu cartão está vencido. Tente outro cartão. Você não foi cobrado.',
        'invalid_card' => 'Os dados do cartão não são válidos. Confira ou tente outro cartão. Você não foi cobrado.',
        'fraudulent' => 'Seu banco recusou o pagamento por segurança. Tente outro cartão ou fale conosco pelo WhatsApp. Você não foi cobrado.',
        'issuer_not_available' => 'Seu banco não respondeu. Tente novamente em alguns minutos ou use outro cartão. Você não foi cobrado.',
        'issuer_decline_operation' => 'Seu banco não permite esta operação com o cartão. Tente outro ou fale conosco pelo WhatsApp. Você não foi cobrado.',
        'processing_error' => 'Ocorreu um erro ao processar o cartão. Tente novamente ou fale conosco pelo WhatsApp. Você não foi cobrado.',
    ],
];
