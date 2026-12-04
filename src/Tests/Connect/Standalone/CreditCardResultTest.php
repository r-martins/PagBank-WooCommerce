<?php

namespace RM_PagBank\Tests\Connect\Standalone;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Legacy;
use Automattic\WooCommerce\StoreApi\Payments\PaymentContext;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use WC_Helper_Order;
use WC_Payment_Gateway;

/**
 * PB-1116: a declined card must reach the Blocks checkout with the decline reason.
 *
 * The Store API (StoreApi/Legacy.php) only throws the gateway message when the result is exactly 'failure';
 * any other value (e.g. the old 'fail' typo) clears the notices and the shopper sees a generic error.
 *
 * @covers \RM_PagBank\Connect\Standalone\CreditCard
 */
class CreditCardResultTest extends \WP_UnitTestCase
{
    public function testProcessPaymentNeverReturnsInvalidFailResult()
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/Connect/Standalone/CreditCard.php');

        $this->assertStringNotContainsString("'result' => 'fail',", $source);
        $this->assertStringNotContainsString("'result' => \"fail\",", $source);
    }

    public function testStoreApiThrowsGatewayMessageOnlyForFailureResult()
    {
        $message = 'Pagamento Recusado. Transação não processada. (20001).';

        $gateway = new class extends WC_Payment_Gateway {
            public $id = 'pb1116_gateway';
            public $result = [];

            public function process_payment($order_id)
            {
                return $this->result;
            }
        };
        WC()->payment_gateways()->payment_gateways[$gateway->id] = $gateway;

        $order = WC_Helper_Order::create_order();
        $context = new PaymentContext();
        $context->set_payment_method($gateway->id);
        $context->set_payment_data([]);
        $context->set_order($order);

        // 'failure' + message: the Store API surfaces the decline reason to the shopper.
        $gateway->result = ['result' => 'failure', 'redirect' => '', 'message' => $message];
        try {
            (new Legacy())->process_legacy_payment($context, new PaymentResult());
            $this->fail('Expected RouteException with the decline reason.');
        } catch (RouteException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        // 'fail' (invalid value): message is lost — this is the bug the plugin must not trigger.
        $gateway->result = ['result' => 'fail', 'redirect' => '', 'message' => $message];
        $result = new PaymentResult();
        (new Legacy())->process_legacy_payment($context, $result);
        $this->assertSame('failure', $result->status);
    }
}
