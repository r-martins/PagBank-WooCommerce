<?php
/**
 * Recurring PIX payment link (plain text)
 *
 * @version 5.2.0
 */

/** @var stdClass $subscription */
/** @var string $email_heading */
/** @var string $payment_url */
/** @var float $amount */
/** @var string $validity */
/** @var bool $is_overdue */
/** @var WC_Email $email */
/** @var WC_Order|false $order */
/** @var string $additional_content */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: Customer first name */
echo sprintf( esc_html__( 'Olá %s,', 'pagbank-connect' ), esc_html( $order ? $order->get_billing_first_name() : '' ) ) . "\n\n";

if ( $is_overdue ) {
	/* translators: %s: subscription id */
	echo sprintf( esc_html__( 'Não identificamos o pagamento da sua assinatura #%s e ela está suspensa.', 'pagbank-connect' ), esc_html( $subscription->id ) ) . "\n";
	echo esc_html__( 'Para reativá-la, gere um novo código PIX e faça o pagamento.', 'pagbank-connect' ) . "\n\n";
} else {
	/* translators: 1: subscription id, 2: due date */
	echo sprintf( esc_html__( 'A assinatura #%1$s vence em %2$s. Gere o código PIX para realizar o pagamento.', 'pagbank-connect' ), esc_html( $subscription->id ), esc_html( wp_date( 'd/m/Y', (int) strtotime( $subscription->next_bill_at . ' UTC' ) ) ) ) . "\n\n";
}

/* translators: %s: amount */
echo sprintf( esc_html__( 'Valor: %s', 'pagbank-connect' ), esc_html( wp_strip_all_tags( wc_price( $amount ) ) ) ) . "\n\n";

echo esc_html__( 'Gerar Código PIX', 'pagbank-connect' ) . ': ' . esc_url_raw( $payment_url ) . "\n\n";

/* translators: %s: human readable validity, e.g. "24 horas" */
echo sprintf( esc_html__( 'O código PIX terá validade de %s após ser gerado.', 'pagbank-connect' ), esc_html( $validity ) ) . "\n\n";

echo esc_html__( 'Este link é pessoal. Não o compartilhe com outras pessoas.', 'pagbank-connect' ) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo "\n----------------------------------------\n\n";

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
