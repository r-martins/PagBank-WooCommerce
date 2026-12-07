<?php

namespace RM_PagBank\Connect\Recurring;

use RM_PagBank\Helpers\Params;
use RM_PagBank\Helpers\Recurring as RecurringHelper;
use stdClass;
use WC_Order;

/**
 * Base class of the recurring PIX e-mails (PB-1114): the reminder sent before the due date and the "payment pending"
 * sent when the subscription is suspended. Both carry the link where the customer generates the PIX code.
 */
abstract class PixPaymentEmail extends RecurringEmails
{
    /** @var stdClass|null */
    public $subscription;

    /** @var string Link where the customer generates the PIX code */
    public $payment_url = '';

    /** @var bool */
    public $is_overdue = false;

    abstract protected function emailId(): string;

    abstract protected function emailTitle(): string;

    abstract protected function emailDescription(): string;

    abstract protected function triggerAction(): string;

    public function __construct()
    {
        $this->id             = $this->emailId();
        $this->title          = $this->emailTitle();
        $this->description    = $this->emailDescription();
        $this->template_base  = WC_PAGSEGURO_CONNECT_BASE_DIR . '/src/templates/';
        $this->template_html  = 'emails/pix-payment-link.php';
        $this->template_plain = 'emails/plain/pix-payment-link.php';
        $this->customer_email = true;
        $this->placeholders   = [
            '{next_bill_at}'            => '',
            '{subscription_id}'         => '',
            '{order_billing_full_name}' => '',
        ];

        add_action($this->triggerAction(), [$this, 'trigger'], 10, 2);

        parent::__construct();
    }

    public function get_default_additional_content()
    {
        return __('Obrigado pela preferência.', 'pagbank-connect');
    }

    /**
     * @param stdClass $subscription Subscription row
     * @param string   $paymentUrl   Link to generate the PIX code
     */
    public function trigger(stdClass $subscription, string $paymentUrl = '')
    {
        $this->setup_locale();

        $this->recipient = '';

        $order = wc_get_order($subscription->initial_order_id);
        if ($order instanceof WC_Order) {
            $this->object = $order;
            $this->placeholders['{order_billing_full_name}'] = $order->get_formatted_billing_full_name();
            // always the customer, never an arbitrary recipient: the e-mail carries a payment link
            $this->recipient = $order->get_billing_email();
        }

        $this->subscription = $subscription;
        $this->payment_url = $paymentUrl;
        $this->placeholders['{subscription_id}'] = $subscription->id;
        $this->placeholders['{next_bill_at}'] = wp_date('d/m/Y', (int) strtotime($subscription->next_bill_at . ' UTC'));

        if ($this->is_enabled() && $this->get_recipient() && $paymentUrl !== '') {
            $this->send(
                $this->get_recipient(),
                $this->get_subject(),
                $this->get_content(),
                $this->get_headers(),
                $this->get_attachments()
            );
        }

        $this->restore_locale();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getTemplateArgs(bool $plainText): array
    {
        $subscription = $this->get_subscription_for_email($this->subscription);
        $amount = (float) ($subscription->recurring_amount ?? 0);
        $recHelper = new RecurringHelper();
        if (
            !empty($subscription->initial_order_id)
            && isset($subscription->recurring_discount_amount, $subscription->recurring_discount_cycles)
            && $recHelper->hasSubscriptionDiscountRemaining($subscription)
        ) {
            $amount -= (float) $subscription->recurring_discount_amount;
        }

        return [
            'order'              => $this->object,
            'email_heading'      => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin'      => false,
            'plain_text'         => $plainText,
            'email'              => $this,
            'subscription'       => $subscription,
            'payment_url'        => $this->payment_url !== '' ? $this->payment_url : home_url('/'),
            'amount'             => max(0, $amount),
            'validity'           => Params::convertMinutesToHumanTime((int) Params::getPixConfig('pix_expiry_minutes', 1440)),
            'is_overdue'         => $this->is_overdue,
        ];
    }

    public function get_content_html()
    {
        return wc_get_template_html(
            $this->template_html,
            $this->getTemplateArgs(false),
            $this->template_base,
            $this->template_base
        );
    }

    public function get_content_plain()
    {
        return wc_get_template_html(
            $this->template_plain,
            $this->getTemplateArgs(true),
            $this->template_base,
            $this->template_base
        );
    }

    public function init_form_fields()
    {
        /* translators: %s: list of placeholders */
        $placeholder_text = sprintf(__('Available placeholders: %s', 'woocommerce'), '<code>' . esc_html(implode('</code>, <code>', array_keys($this->placeholders))) . '</code>');
        $this->form_fields = [
            'enabled'            => [
                'title'   => __('Enable/Disable', 'woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable this email notification', 'woocommerce'),
                'default' => 'yes',
            ],
            'subject'            => [
                'title'       => __('Subject', 'woocommerce'),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => $placeholder_text,
                'placeholder' => $this->get_default_subject(),
                'default'     => '',
            ],
            'heading'            => [
                'title'       => __('Email heading', 'woocommerce'),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => $placeholder_text,
                'placeholder' => $this->get_default_heading(),
                'default'     => '',
            ],
            'additional_content' => [
                'title'       => __('Additional content', 'woocommerce'),
                'description' => __('Text to appear below the main email content.', 'woocommerce') . ' ' . $placeholder_text,
                'css'         => 'width:400px; height: 75px;',
                'placeholder' => __('N/A', 'woocommerce'),
                'type'        => 'textarea',
                'default'     => $this->get_default_additional_content(),
                'desc_tip'    => true,
            ],
            'email_type'         => [
                'title'       => __('Email type', 'woocommerce'),
                'type'        => 'select',
                'description' => __('Choose which format of email to send.', 'woocommerce'),
                'default'     => 'html',
                'class'       => 'email_type wc-enhanced-select',
                'options'     => $this->get_email_type_options(),
                'desc_tip'    => true,
            ],
        ];
    }
}
