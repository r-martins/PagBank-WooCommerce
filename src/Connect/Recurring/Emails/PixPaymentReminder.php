<?php
/**
 * Class PixPaymentReminder file.
 *
 * PB-1114: e-mail sent X days before the due date of a recurring PIX subscription, with the link to generate the code.
 */
use RM_PagBank\Connect\Recurring\PixPaymentEmail;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'PixPaymentReminder', false ) ) :

    class PixPaymentReminder extends PixPaymentEmail {

        protected function emailId(): string {
            return 'pagbank_pix_payment_reminder';
        }

        protected function emailTitle(): string {
            return __( 'PB Integrações - Lembrete de pagamento PIX da assinatura', 'pagbank-connect' );
        }

        protected function emailDescription(): string {
            return __( 'E-mail enviado alguns dias antes do vencimento de uma assinatura paga via PIX, com o link para gerar o código PIX.', 'pagbank-connect' );
        }

        protected function triggerAction(): string {
            return 'pagbank_recurring_pix_reminder_notification';
        }

        public function get_default_subject() {
            return $this->format_string( __( '[{site_title}]: Gere o PIX da assinatura #{subscription_id} (vence em {next_bill_at})', 'pagbank-connect' ) );
        }

        public function get_default_heading() {
            return __( 'Sua assinatura vence em {next_bill_at}', 'pagbank-connect' );
        }
    }

endif;

return new PixPaymentReminder();
