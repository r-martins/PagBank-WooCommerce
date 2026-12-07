<?php
/**
 * Recurring PIX payment link (E-mail com o link para gerar o código PIX da assinatura)
 *
 * Este e-mail pode ser sobrescrito pelo seu tema. Copie este arquivo para
 * seutema/rm-pagbank/emails/pix-payment-link.php.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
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

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php
	/* translators: %s: Customer first name */
	printf( esc_html__( 'Olá %s,', 'pagbank-connect' ), esc_html( $order ? $order->get_billing_first_name() : '' ) );
?></p>

<?php if ( $is_overdue ) : ?>
	<p><?php
		/* translators: %s: subscription id */
		printf( esc_html__( 'Não identificamos o pagamento da sua assinatura #%s e ela está suspensa.', 'pagbank-connect' ), esc_html( $subscription->id ) );
	?></p>
	<p><?php esc_html_e( 'Para reativá-la, gere um novo código PIX e faça o pagamento.', 'pagbank-connect' ); ?></p>
<?php else : ?>
	<p><?php
		/* translators: 1: subscription id, 2: due date */
		printf( esc_html__( 'A assinatura #%1$s vence em %2$s. Gere o código PIX para realizar o pagamento.', 'pagbank-connect' ), esc_html( $subscription->id ), esc_html( wp_date( 'd/m/Y', (int) strtotime( $subscription->next_bill_at . ' UTC' ) ) ) );
	?></p>
<?php endif; ?>

<p><?php
	/* translators: %s: amount */
	printf( wp_kses_post( __( 'Valor: %s', 'pagbank-connect' ) ), wp_kses_post( wc_price( $amount ) ) );
?></p>

<p>
	<a href="<?php echo esc_url( $payment_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
		<?php esc_html_e( 'Gerar Código PIX', 'pagbank-connect' ); ?>
	</a>
</p>

<p><?php
	/* translators: %s: human readable validity, e.g. "24 horas" */
	printf( esc_html__( 'O código PIX terá validade de %s após ser gerado.', 'pagbank-connect' ), esc_html( $validity ) );
?></p>

<p><?php esc_html_e( 'Este link é pessoal. Não o compartilhe com outras pessoas.', 'pagbank-connect' ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
