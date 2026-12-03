<?php
if (!defined('ABSPATH')) {
    exit;
}

use RM_PagBank\Connect;

return array(
    'enabled'                                 => [
        'title'       => __('Habilitar', 'pagbank-connect'),
        'label'       => __('Habilitar', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => '',
        'default'     => 'yes',
    ],
    'title'                                   => [
        'title'       => __('Título Principal', 'pagbank-connect'),
        'type'        => 'safe_text',
        'description' => __('Nome do meio de pagamento que seu cliente irá ver no checkout.', 'pagbank-connect'),
        'default'     => __('Cartão de Crédito', 'pagbank-connect'),
        'desc_tip'    => true,
    ],
    'cc_installment_options'                     => [
        'title'       => __('Opções de Parcelamento', 'pagbank-connect'),
        'type'        => 'select',
        'description' => __(
            '<a href="https://ajuda.pbintegracoes.com/hc/pt-br/articles/19945359660173-'
            .'Op%C3%A7%C3%B5es-de-Parcelamento" target="_blank">Saiba mais</a>',
            'pagbank-connect'
        ),
        'desc_tip'    => false,
        'default'     => 'buyer',
        'options'     => [
            'buyer'     => __('Juros por conta do comprador (padrão)', 'pagbank-connect'),
            'fixed'     => __('Até X parcelas sem juros', 'pagbank-connect'),
            'min_total' => __('Até X parcelas sem juros dependendo do valor da parcela', 'pagbank-connect'),
        ],
    ],
    'cc_installment_options_fixed'               => [
        'title'             => __('Número de Parcelas sem Juros', 'pagbank-connect'),
        'type'              => 'number',
        'desc'              => '',
        'default'           => 3,
        'custom_attributes' => [
            'min' => 1,
            'max' => 18,
        ],
    ],
    'cc_installments_options_min_total'          => [
        'title'             => __('Valor Mínimo da Parcela sem Juros', 'pagbank-connect'),
        'type'              => 'number',
        'description'       => __(
            'Valor inteiro sem decimais. Exemplo: 10 para R$ 10,00 <br/><small>Neste exemplo, um pedido '
            .'de R$100 poderá ser parcelado em 10x sem juros.<br/>Taxa padrão de juros: '
            .'2,99% a.m (consulte valor atualizado).</small>',
            'pagbank-connect'
        ),
        //        'desc_tip' => true,
        'default'           => 50,
        'custom_attributes' => [
            'min' => 5,
            'max' => 99999,
        ],
    ],
    // PB-1084: cap for the "min_total" mode
    'cc_installments_options_max_no_interest'    => [
        'title'             => __('Máximo de parcelas sem juros', 'pagbank-connect'),
        'type'              => 'number',
        'description'       => __(
            'Opcional. Deixe vazio para não limitar.<br/><small>Exemplo: com valor mínimo da parcela de R$100 '
            .'e máximo de 3,<br/>um pedido de R$250 parcela em até 2x sem juros e um pedido de R$800 em até 3x '
            .'sem juros.<br/>Acima disso, o comprador paga os juros (respeitando o limite de parcelas '
            .'abaixo).</small>',
            'pagbank-connect'
        ),
        'default'           => '',
        'custom_attributes' => [
            'min' => 2,
            'max' => 18,
        ],
    ],
    'cc_installments_options_limit_installments' => [
        'title'       => __('Limitar parcelas?', 'pagbank-connect'),
        'type'        => 'select',
        'description' => __(
            '<a href="https://ajuda.pbintegracoes.com/hc/pt-br/articles/19945359660173'
            .'-Op%C3%A7%C3%B5es-de-Parcelamento#limitar-parcelas" target="_blank">Saiba mais</a>',
            'pagbank-connect'
        ),
        'options'     => [
            'no'  => __('Não (recomendável)', 'pagbank-connect'),
            'yes' => __('Sim', 'pagbank-connect'),
        ],
    ],

    'cc_installments_options_max_installments' => [
        'title'             => __('Número Máximo de Parcelas', 'pagbank-connect'),
        'type'              => 'number',
        'default'           => 18,
        'custom_attributes' => [
            'min' => 1,
            'max' => 18,
        ],
    ],
    'cc_installment_product_page'              => [
        'title'       => __('Informações de Parcelamento', 'pagbank-connect'),
        'label'       => __('Exibir informações de parcelamento na tela do produto?', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => 'Veja <a href="https://ajuda.pbintegracoes.com/hc/pt-br'
            .'/articles/26223028355597-Exibir-informa%C3%A7%C3%B5es-de-parcelamento-na-p%C3%A1gina-de-produt'
            .'o" target="_blank">como funciona</a>.',
        'default'     => 'no',
    ],
    'cc_installment_shortcode_enabled'              => [
        'title'       => __('Shortcode de parcelamento', 'pagbank-connect'),
        'label'       => __('Habilitar', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => 'Veja <a href="https://ajuda.pbintegracoes.com/hc/pt-br'
            .'/articles/26223028355597-Exibir-informa%C3%A7%C3%B5es-de-parcelamento-na-p%C3%A1gina-de-produt'
            .'o#shortcode" target="_blank">como usar</a>.',
        'default'     => 'no',
    ],
    'cc_installment_product_page_type'         => [
        'title'       => __('Formato das informações de parcelamento', 'pagbank-connect'),
        'type'        => 'select',
        'description' => __(
            '<a href="https://ajuda.pbintegracoes.com/hc/pt-br/articles/26223028355597'
            .'-Exibir-informa%C3%A7%C3%B5es-de-parcelamento-na-p%C3%A1gina-de-produto" target="_blank"'
            .'>Saiba mais </a>',
            'pagbank-connect'
        ),
        'options'     => [
            'table'                 => __('Tabela com todas as parcelas', 'pagbank-connect'),
            'text-installment-free' => __('Texto com parcela máxima sem juros', 'pagbank-connect'),
            'text-installment-max'  => __('Texto com parcela máxima', 'pagbank-connect'),
        ],
    ],
    'cc_soft_descriptor'                       => [
        'title'             => __('Identificador na Fatura', 'pagbank-connect'),
        'type'              => 'text',
        'default'           => 'CompraOnline',
        'description'       => __(
            'Nome que será exibido na fatura do Cliente. <a href="https://'
            .'ajuda.pbintegracoes.com/hc/pt-br/articles/19945038495629-Identificador-na-fatura" '
            .'target="_blank">Veja algumas dicas</a>.',
            'pagbank-connect'
        ),
        'desc_tip'          => false,
        'custom_attributes' => [
            'maxlength' => 17,
        ],
    ],
    'title_customer'                                   => [
        'title'       => __('Título para o cliente', 'pagbank-connect'),
        'type'        => 'safe_text',
        'description' => __('Texto exibido ao cliente (checkout concluído, e-mail, detalhes do pedido).<br><small><a target="_blank" href="https://ajuda.pbintegracoes.com/hc/pt-br/articles/45603209754893-T%C3%ADtulo-do-cart%C3%A3o-e-placeholders/?utm_source=wordpressadmin">Placeholders disponíveis.</a></small>', 'pagbank-connect'),
        'default'     => __('Cartão de Crédito — {installments}x de {installmentValueFormatted} ({yesNoInterest})', 'pagbank-connect'),
        'desc_tip'    => false,
    ],
    'title_api'                                   => [
        'title'       => __('Título na API (REST)', 'pagbank-connect'),
        'type'        => 'safe_text',
        'description' => __('Texto de payment_method_title na API WooCommerce.<br><small><a target="_blank" href="https://ajuda.pbintegracoes.com/hc/pt-br/articles/45603209754893-T%C3%ADtulo-do-cart%C3%A3o-e-placeholders/?utm_source=wordpressadmin">Placeholders disponíveis.</a></small>', 'pagbank-connect'),
        'default'     => __('Cartão de Crédito', 'pagbank-connect'),
        'desc_tip'    => false,
    ],
    'cc_3ds'                                   => [
        'title'       => __('Autenticação 3D', 'pagbank-connect'),
        'label'       => __('Habilitar', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => 'Habilita a autenticação <a href="https://ajuda.pbintegracoes.com/hc/pt-br/a'
            .'rticles/22375922278157-Autentica%C3%A7%C3%A3o-3DS-Sua-prote%C3%A7%C3%A3o-contra-Chargeback" '
            .'target="_blank">3D Secure</a> para compras com cartão de crédito. <br/>'
            .'A autenticação 3D Secure é um protocolo de segurança que adiciona uma camada extra de proteção '
            .'para compras online, <br/> e evita que chargebacks de compras não reconhecidas sejam '
            .'cobrados do lojista.',
        'default'     => 'no',
    ],
    'cc_3ds_allow_continue'                    => [
        'title'       => __('Quando 3D não for suportado', 'pagbank-connect'),
        'label'       => __('Permitir concluir', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => 'Alguns cartões não possuem suporte a autenticação 3D. <br/>'
            .'Ao marcar esta opção, o cliente poderá concluir a compra mesmo que o cartão não suporte tal recurso. <br/>'
            .'PagBank: também se a sessão 3D Secure falhar. Vindi: cartão fora do 3DS (veres_enrolled N/U). <br/>'
            .'Desmarcado (padrão): a compra é bloqueada — o cliente precisa de outro cartão ou método.',
        'default'     => 'no',
    ],
    'cc_3ds_retry' => [
        'title'       => __('Quando o pagamento for recusado', 'pagbank-connect'),
        'label'       => __('Permitir tentar novamente com validação 3DS', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => 'Permitir que o cliente tente finalizar o pedido usando 3DS quando a primeira tentativa for recusada. <br/>'
            .'Esta opção só será exibida se o motivo da recusa do pagamento pelo PagBank permitir uma nova tentativa. <br/>',
        'default'     => 'yes',
    ],
    'cc_allow_save_card' => [
        'title'       => __('Permitir salvar cartão', 'pagbank-connect'),
        'label'       => __('Habilitar opção de salvar cartão no checkout', 'pagbank-connect'),
        'type'        => 'checkbox',
        'description' => __('Quando habilitado, os clientes poderão salvar o cartão de crédito para compras futuras. <br/>'
            .'Para pedidos recorrentes (assinaturas), o cartão sempre será salvo automaticamente, independente desta configuração.', 'pagbank-connect'),
        'default'     => 'no',
    ],
);
