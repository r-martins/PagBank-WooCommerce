<?php
/**
 * Recurring PIX - confirmation page opened from the payment link e-mail.
 *
 * Shown inside the active theme layout. Nothing is created until the customer clicks "Gerar Código PIX".
 *
 * This template can be overridden by copying it to yourtheme/rm-pagbank/recurring/pix-link-confirm.php.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package RM_PagBank\Templates
 * @version 5.2.0
 */

/** @var stdClass $subscription */
/** @var WC_Order|false $order */
/** @var string[] $items */
/** @var float $amount */
/** @var string $validity */
/** @var string $token */
/** @var string $error */
/** @var string $form_action */

use RM_PagBank\Connect\Recurring\RecurringPix;

defined( 'ABSPATH' ) || exit;

$dueDate = \RM_PagBank\Helpers\Recurring::formatGmt( $subscription->next_bill_at, 'd/m/Y' );
$isOverdue = $subscription->status === 'SUSPENDED';
$buttonClass = 'button alt' . ( function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' );
?>
<div class="woocommerce rm-pagbank-pix-link">
	<?php if ( $error ) : ?>
		<div class="woocommerce-error" role="alert"><?php echo esc_html( $error ); ?></div>
	<?php endif; ?>

	<?php if ( $order ) : ?>
		<p>
			<?php
			/* translators: %s: customer first name */
			printf( esc_html__( 'Olá %s,', 'pagbank-connect' ), esc_html( $order->get_billing_first_name() ) );
			?>
		</p>
	<?php endif; ?>

	<p>
		<?php
		echo $isOverdue
			? esc_html__( 'O pagamento da sua assinatura está pendente. Gere o código PIX abaixo para regularizá-la.', 'pagbank-connect' )
			: esc_html__( 'Gere o código PIX abaixo para pagar a próxima cobrança da sua assinatura.', 'pagbank-connect' );
		?>
	</p>

	<table class="shop_table shop_table_responsive rm-pagbank-pix-link-details">
		<tbody>
			<tr>
				<th><?php esc_html_e( 'Assinatura', 'pagbank-connect' ); ?></th>
				<td data-title="<?php esc_attr_e( 'Assinatura', 'pagbank-connect' ); ?>">#<?php echo esc_html( $subscription->id ); ?></td>
			</tr>
			<?php if ( ! empty( $items ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Itens', 'pagbank-connect' ); ?></th>
					<td data-title="<?php esc_attr_e( 'Itens', 'pagbank-connect' ); ?>"><?php echo esc_html( implode( ', ', $items ) ); ?></td>
				</tr>
			<?php endif; ?>
			<tr>
				<th><?php esc_html_e( 'Vencimento', 'pagbank-connect' ); ?></th>
				<td data-title="<?php esc_attr_e( 'Vencimento', 'pagbank-connect' ); ?>"><?php echo esc_html( $dueDate ); ?></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Valor', 'pagbank-connect' ); ?></th>
				<td data-title="<?php esc_attr_e( 'Valor', 'pagbank-connect' ); ?>"><?php echo wp_kses_post( wc_price( $amount ) ); ?></td>
			</tr>
		</tbody>
	</table>

	<p class="rm-pagbank-pix-link-validity">
		<?php
		/* translators: %s: human readable validity, e.g. "24 horas" */
		printf( esc_html__( 'O código PIX terá validade de %s após ser gerado.', 'pagbank-connect' ), esc_html( $validity ) );
		?>
	</p>

	<form method="post" action="<?php echo esc_url( $form_action ); ?>" class="rm-pagbank-pix-link-form">
		<input type="hidden" name="<?php echo esc_attr( RecurringPix::LINK_VAR ); ?>" value="1"/>
		<input type="hidden" name="sub" value="<?php echo esc_attr( $subscription->id ); ?>"/>
		<input type="hidden" name="t" value="<?php echo esc_attr( $token ); ?>"/>
		<?php wp_nonce_field( 'rm_pagbank_pix_link_' . (int) $subscription->id, '_wpnonce', false ); ?>
		<button type="submit" class="<?php echo esc_attr( $buttonClass ); ?>">
			<?php esc_html_e( 'Gerar Código PIX', 'pagbank-connect' ); ?>
		</button>
	</form>
</div>
