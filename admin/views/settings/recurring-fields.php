<?php
if (!defined('ABSPATH')) {
    exit;
}

// PB-1114: PIX as a recurring method is available for Vindi only; credit card remains the (only) default.
$rmRecurringPaymentOptions = [
    'cc' => __('Cartão de Crédito', 'pagbank-connect'),
];
if (RM_PagBank\Connect\Recurring\RecurringPix::storeSupportsRecurringPix()) {
    $rmRecurringPaymentOptions['pix'] = __('PIX', 'pagbank-connect');
}

return array(
    [
        'title' => esc_html( __( 'Configurações de Recorrência', 'pagbank-connect' ) ),
        'type'  => 'title',
        'desc'  => '<h4>Aceite pagamentos recorrentes e crie um clube de assinaturas</h4>
        <p>Ao ativar a recorrência, você poderá definir as configurações da assinatura em cada produto.</p>
        <p>Nosso plugin não depende do uso do WooCommerce Subscriptions ou nenhum outro. Consulte a <a href="https://ajuda.pbintegracoes.com/hc/pt-br/sections/20410120690829-Recorr%C3%AAncia-e-Clube-de-Assinatura">documentação</a> para mais detalhes.</p>',
        'id'    => 'wc_pagseguro_connect_regurring_general_options',
    ],
    [
        'type'  => (
            \RM_PagBank\Helpers\AdminAccess::canManageSensitiveSettings()
            && RM_PagBank\Connect\Recurring::removeSandboxSubscriptions()
        ) ? 'title' : 'hidden',
        'desc'  => sprintf(
            '<div class="rm-sandbox-warning-box">
                <p><strong>%s</strong> %s</p>
                <p>%s</p>
                <a href="%s" class="rm-sandbox-clear-btn">
                    <span class="dashicons dashicons-trash"></span> %s
                </a>
            </div>',
            esc_html__('Atenção:', 'pagbank-connect'),
            esc_html__('Esta ação irá apagar todas as assinaturas de teste (sandbox).', 'pagbank-connect'),
            esc_html__('Use este recurso apenas se tiver certeza de que não precisa mais das assinaturas de teste.', 'pagbank-connect'),
            esc_url(wp_nonce_url(
                add_query_arg('remove_sandbox_recurring', 1),
                \RM_PagBank\Helpers\AdminAccess::SANDBOX_CLEAR_NONCE
            )),
            esc_html__('Excluir Assinaturas Sandbox', 'pagbank-connect')
        ),
        'id'    => 'woocommerce_rm-pagbank-recurring_sandbox_section',
    ],
	[
        'id'          => 'woocommerce_rm-pagbank-recurring_enabled',
        'title'       => __( 'Habilitar Recorrência', 'pagbank-connect'),
        'desc'       => __( 'Habilitar Recorrência', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => '',
        'default'     => 'no'
	],
	[
        'id'          => 'woocommerce_rm-pagbank-recurring_payments',
        'title'       => __( 'Meios de Pagamento Aceitos', 'pagbank-connect' ),
        'type'        => 'multiselect',
        'class' => 'recurring_attr wc-enhanced-select',
		'default' => 'cc',
		'options'	=> $rmRecurringPaymentOptions,
		'desc_tip'  => esc_html(__('Com PIX, o cliente recebe um e-mail com um link para gerar o código PIX antes de cada vencimento. Nenhum pedido é criado antes do clique.', 'pagbank-connect')),
	],
	[
		'id'          => 'woocommerce_rm-pagbank-recurring_notice_days',
		'title'       => __( 'Notificar X dias antes', 'pagbank-connect' ),
		'type'        => 'number',
		'class'       => 'rm-pagbank-recurring-pix-field',
		'desc_tip'    => esc_html(__( 'Quantos dias antes do vencimento da assinatura o cliente deve receber o e-mail com o link para gerar o código PIX.', 'pagbank-connect' )),
		'default'     => 3,
		'custom_attributes' => [
			'min' => 1,
			'max' => 30,
		],
	],
	[
		'id'          => 'woocommerce_rm-pagbank-recurring_pix_grace_days',
		'title'       => __( 'Dias de carência (PIX)', 'pagbank-connect' ),
		'type'        => 'number',
		'class'       => 'rm-pagbank-recurring-pix-field',
		'desc_tip'    => esc_html(__( 'Se o PIX não for pago até o vencimento, a assinatura fica suspensa. Passados estes dias sem pagamento, ela é cancelada.', 'pagbank-connect' )),
		'default'     => 3,
		'custom_attributes' => [
			'min' => 1,
			'max' => 30,
		],
	],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_process_frequency',
        'title'       => __( 'Frequência de Processamento', 'pagbank-connect' ),
        'type'        => 'select',
        'description' => __( 'Com que frequência o plugin deve verificar se há pagamentos recorrentes a serem processados?', 'pagbank-connect' ),
        'default'     => 'hourly',
        'options'     => [
            'hourly' => __( 'A cada hora', 'pagbank-connect' ),
            'twicedaily' => __( 'Duas vezes ao dia', 'pagbank-connect' ),
            'daily' => __( 'Diariamente', 'pagbank-connect' ),
        ],
    ],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_customer_can_cancel',
        'title'       => __( 'Permitir que o cliente cancele a assinatura?', 'pagbank-connect'),
        'label'       => __( 'Permitir', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => '',
        'default'     => 'yes'
    ],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_customer_can_pause',
        'title'       => __( 'Permitir que o cliente pause a assinatura?', 'pagbank-connect'),
        'label'       => __( 'Permitir', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => '',
        'default'     => 'yes'
    ],
    // PB-1126: customer may move next charge earlier / later (ACTIVE only).
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_customer_can_advance',
        'title'       => __( 'Permitir que o cliente antecipe a próxima cobrança?', 'pagbank-connect'),
        'label'       => __( 'Permitir', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => __( 'Na conta do cliente (assinatura ativa), permite escolher uma data entre hoje e o vencimento atual. Se escolher hoje, a cobrança pode ser processada na hora.', 'pagbank-connect' ),
        'default'     => 'no'
    ],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_customer_can_postpone',
        'title'       => __( 'Permitir que o cliente adie a próxima cobrança?', 'pagbank-connect'),
        'label'       => __( 'Permitir', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => __( 'Na conta do cliente (assinatura ativa), permite adiar o vencimento em até 365 dias (filtrável).', 'pagbank-connect' ),
        'default'     => 'no'
    ],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_clear_cart',
        'title'       => __( 'Ao adicionar um produto recorrente', 'pagbank-connect'),
        'label'       => __( 'Remover', 'pagbank-connect' ),
        'desc'        => __( 'Remover automaticamente outros produtos do carrinho', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'description' => '',
        'desc_tip'    => esc_html(__('Isso evitará que o plugin exiba a mensagem de que produtos recorrentes sejam comprados sozinhos', 'pagbank-connect')),
        'default'     => 'no'
    ],
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_retry_charge',
        'title'       => __( 'Tentar novamente?', 'pagbank-connect'),
        'label'       => __( 'Habilitar', 'pagbank-connect' ),
        'type'        => 'checkbox',
        'default'     => 'yes',
        'desc_tip'    => esc_html(
            __(
                'Se o pagamento recorrente falhar, o plugin tentará cobrar novamente.',
                'pagbank-connect'
            )),
    ],
    [
		'id'          => 'woocommerce_rm-pagbank-recurring_retry_attempts',
		'title'       => __( 'Número de tentativas', 'pagbank-connect' ),
		'type'        => 'number',
		'default'     => 3,
		'custom_attributes' => [
			'min' => 1,
			'max' => 4,
		],
        'desc_tip'    => esc_html(
            __(
                'Ocorrem com intervalos de 24 horas, exceto a última que ocorre após 3 dias da última tentativa.',
                'pagbank-connect'
            )),
	],
    // PB-1125: global calendar policy (retry recovery, unpause, successful renewals).
    [
        'id'          => 'woocommerce_rm-pagbank-recurring_billing_calendar',
        'title'       => __( 'Calendário da próxima cobrança', 'pagbank-connect' ),
        'type'        => 'select',
        'default'     => 'shift',
        'options'     => [
            'shift'       => __( 'A partir do pagamento ou da retomada (padrão)', 'pagbank-connect' ),
            'keep_anchor' => __( 'Manter a data original do ciclo (ex.: sempre dia 10)', 'pagbank-connect' ),
        ],
        'desc_tip'    => esc_html(
            __(
                'Define só a data da *próxima* cobrança após um pagamento com sucesso (retry ou cobrança ao despausar). Assinatura vencida ao despausar é sempre cobrada na hora — não fica ACTIVE sem pagar. “A partir do pagamento ou da retomada” conta o próximo ciclo desde esse sucesso. “Manter a data original” preserva o dia do calendário (ex.: sempre dia 10). Tentativas de retry não alteram a data oficial do ciclo.',
                'pagbank-connect'
            )
        ),
    ],
    [
        'type' => 'sectionend',
        'id' => 'rm-pagbank-recurring-settings'
    ]
);
