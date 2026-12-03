<?php
namespace RM_PagBank\Connect\Recurring;

use stdClass;
use WC_Email;

class RecurringEmails extends WC_Email
{
    /**
     * Destinatário do e-mail de assinatura.
     *
     * Usa o campo "Recipient(s)" quando preenchido; senão, o e-mail de cobrança do pedido.
     * Não grava o fallback em $this->settings: WC_Settings_API::get_option() faz isso na
     * primeira chamada e, numa mesma requisição (loop do cron), as chamadas seguintes
     * reutilizariam o e-mail do primeiro cliente.
     *
     * @param mixed $order Pedido da assinatura.
     * @return string
     */
    protected function resolveRecipient($order): string
    {
        // PB-1115: nunca reaproveitar o destinatário de um disparo anterior na mesma requisição.
        $configured = trim((string) $this->get_option('recipient'));
        if ($configured !== '') {
            return $configured;
        }

        return $order instanceof \WC_Order ? (string) $order->get_billing_email() : '';
    }

    public function mergePlaceholders(stdClass $subscription)
    {
        foreach ($subscription as $key => $value)
        {
            $this->placeholders['{'.$key.'}'] = $value;
        }
    }

    /**
     * Dummy subscription for WooCommerce email preview/settings screens,
     * where trigger() has not run and $subscription is unset.
     */
    protected function get_dummy_subscription(): stdClass
    {
        $subscription = new stdClass();
        $subscription->id = 12345;
        $subscription->initial_order_id = $this->object instanceof \WC_Order ? $this->object->get_id() : 0;
        $subscription->next_bill_at = gmdate('Y-m-d H:i:s', strtotime('+7 days'));
        $subscription->paused_at = gmdate('Y-m-d H:i:s');
        $subscription->canceled_at = null;
        $subscription->suspended_reason = __('Falha no pagamento (prévia)', 'pagbank-connect');
        $subscription->canceled_reason = __('Cancelada pelo cliente (prévia)', 'pagbank-connect');

        return $subscription;
    }

    /**
     * Returns the real subscription or a dummy one for email preview.
     *
     * @param stdClass|null $subscription
     */
    protected function get_subscription_for_email($subscription): stdClass
    {
        return $subscription instanceof stdClass ? $subscription : $this->get_dummy_subscription();
    }
}
