<?php
/**
 * Class PixPaymentOverdue file.
 *
 * PB-1114: e-mail sent when a recurring PIX subscription is suspended for not being paid on time. Carries a new link.
 */
use RM_PagBank\Connect\Recurring\PixPaymentEmail;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'PixPaymentOverdue', false ) ) :

    class PixPaymentOverdue extends PixPaymentEmail {

        public $is_overdue = true;

        protected function emailId(): string {
            return 'pagbank_pix_payment_overdue';
        }

        protected function emailTitle(): string {
            return __( 'PB Integrações - Pagamento PIX pendente (assinatura suspensa)', 'pagbank-connect' );
        }

        protected function emailDescription(): string {
            return __( 'E-mail enviado quando uma assinatura paga via PIX é suspensa por falta de pagamento, com um novo link para gerar o código PIX.', 'pagbank-connect' );
        }

        protected function triggerAction(): string {
            return 'pagbank_recurring_pix_overdue_notification';
        }

        public function get_default_subject() {
            return $this->format_string( __( '[{site_title}]: Pagamento pendente da assinatura #{subscription_id}', 'pagbank-connect' ) );
        }

        public function get_default_heading() {
            return __( 'Assinatura suspensa: pagamento pendente', 'pagbank-connect' );
        }
    }

endif;

return new PixPaymentOverdue();
