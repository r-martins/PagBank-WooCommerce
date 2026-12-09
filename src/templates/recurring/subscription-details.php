<?php
/**
 * Subscription Details table (customer view)
 *
 * Shows subscription details
 *
 * This template can be overridden by copying it to yourtheme/rm-pagbank/recurring/subscription-details.php.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package RM_PagBank\Templates
 * @version 4.0.0
 */

/** @var stdClass $subscription */

use RM_PagBank\Helpers\Recurring;

defined( 'ABSPATH' ) || exit;
$dashboard = new RM_PagBank\Connect\Recurring\RecurringDashboard();

if ( ! isset($subscription->id) || ! $subscription->id ) {
    return;
}

wc_print_notices();

$paymentInfoDetails = Recurring::normalizePaymentInfo($subscription->payment_info ?? null);
if (!empty($paymentInfoDetails['needs_retoken'])) {
    $updateUrl = wc_get_endpoint_url('rm-pagbank-subscriptions-update', $subscription->id, wc_get_page_permalink('myaccount'));
    echo '<div class="woocommerce-info">';
    echo esc_html__(
        'Atualize o cartão para continuar esta assinatura (o processador de pagamento da loja mudou).',
        'pagbank-connect'
    );
    echo ' <a href="' . esc_url($updateUrl) . '">' . esc_html__('Atualizar cartão', 'pagbank-connect') . '</a>';
    echo '</div>';
}
?>
<section class="woocommerce-order-details">
    <?php do_action( 'rm_pagbank_recurring_details_before_subscription_table', $subscription ); ?>
   
    <h2 class="woocommerce-order-details__title"><?php esc_html_e( 'Detalhes da Assinatura', 'pagbank-connect' ); ?></h2>

    <table class="woocommerce-table woocommerce-table--order-details shop_table order_details">

        <thead>
        <tr>
            <th class="woocommerce-table__product-name product-name"><?php esc_html_e( 'Informações de Pagamento', 'pagbank-connect' ); ?></th>
            <th class="woocommerce-table__product-table product-total">&nbsp;</th>
        </tr>
        </thead>
        
        <tbody>
            <?php
            do_action( 'rm_pagbank_recurring_details_before_subscription_table_items', $subscription );
            do_action('rm_pagbank_recurring_details_subscription_table_payment_info', $subscription ); 
            ?>
        </tbody>
        
        <tfoot>
            <tr>
                <th scope="row"><?php _e('Valor da assinatura', 'pagbank-connect')?></th>
                <td><?php echo wc_price( $subscription->recurring_amount );?></td>
            </tr>
            <?php if ($subscription->recurring_trial_period): ?>
                <tr>
                    <th scope="row"><?php _e('Período de testes (dias)', 'pagbank-connect')?></th>
                    <td><?php echo esc_html((string) (int) $subscription->recurring_trial_period); ?></td>
                </tr>
            <?php endif;?>
            <?php if ((int)$subscription->recurring_discount_cycles && (float)$subscription->recurring_discount_amount): ?>
                <tr>
                    <th scope="row"><?php _e('Desconto', 'pagbank-connect')?></th>
                    <td>
                        <?php
                        $msg = __('%s por %s ciclos de cobrança.', 'pagbank-connect');
                        $msg = sprintf(
                            $msg,
                            wc_price($subscription->recurring_discount_amount),
                            (int) $subscription->recurring_discount_cycles
                        );
                        ?>
                        <?php echo wp_kses_post($msg); ?>
                    </td>
                </tr>
            <?php endif;?>
            <?php if ((int)$subscription->recurring_max_cycles): ?>
                <tr>
                    <th scope="row"><?php _e('Número de cobranças', 'pagbank-connect')?></th>
                    <td>
                        <?php echo esc_html((string) (int) $subscription->recurring_max_cycles); ?>
                    </td>
                </tr>
            <?php endif;?>
            <tr>
                <th scope="row"><?php _e('Status', 'pagbank-connect')?></th>
                <td><?php echo esc_html(Recurring::getFriendlyStatus($subscription->status)); ?></td>
            </tr>
            <tr>
                <th scope="row"><?php _e('Cobrança', 'pagbank-connect')?></th>
                <td><?php echo Recurring::getFriendlyType($subscription->recurring_type);?></td>
            </tr>
            <?php if ( in_array($subscription->status, ['ACTIVE', 'PENDING', 'SUSPENDED']) ): ?>
                <tr>
                    <th scope="row"><?php _e('Próxima Cobrança', 'pagbank-connect')?></th>
                    <td><?php echo wc_format_datetime(wc_string_to_datetime($subscription->next_bill_at));?></td>
                </tr>
            <?php endif;?>

            <?php if ( in_array($subscription->status, ['CANCELED']) ): ?>
                <tr>
                    <th scope="row"><?php _e('Cancelada em', 'pagbank-connect')?></th>
                    <td><?php echo wc_format_datetime(wc_string_to_datetime($subscription->canceled_at));?></td>
                </tr>
            <?php endif;?>

            <?php if ( in_array($subscription->status, ['PAUSED']) ): ?>
                <tr>
                    <th scope="row"><?php _e('Pausada em', 'pagbank-connect')?></th>
                    <td><?php echo wc_format_datetime(wc_string_to_datetime($subscription->paused_at));?></td>
                </tr>
            <?php endif;?>

            <?php if ( in_array($subscription->status, ['SUSPENDED']) ): ?>
                <tr>
                    <th scope="row"><?php _e('Suspensa em', 'pagbank-connect')?></th>
                    <td><?php echo wc_format_datetime(wc_string_to_datetime($subscription->suspended_at));?></td>
                </tr>
            <?php endif;?>

            <?php if ( ! empty($subscription->canceled_reason) ): ?>
                <tr>
                    <th scope="row"><?php _e('Razão do Cancelamento', 'pagbank-connect')?></th>
                    <td><?php echo esc_html($subscription->canceled_reason);?></td>
                </tr>
            <?php endif;?>

            <?php if ( $subscription->status == 'PENDING_CANCEL' ): ?>
                <tr>
                    <th scope="row"><?php _e('Assinatura será cancelada em', 'pagbank-connect')?></th>
                    <td><?php echo wc_format_datetime(wc_string_to_datetime($subscription->next_bill_at));?></td>
                </tr>
            <?php endif;?>

            <?php if ( ! empty($subscription->suspended_reason) && !in_array($subscription->status, ['ACTIVE', 'PENDING', 'PAUSED'])): ?>
                <tr>
                    <th scope="row"><?php _e('Razão da Suspensão', 'pagbank-connect')?></th>
                    <td><?php echo esc_html($subscription->suspended_reason);?></td>
                </tr>
            <?php endif;?>
        
            
        </tfoot>
        
    </table>
</section>
