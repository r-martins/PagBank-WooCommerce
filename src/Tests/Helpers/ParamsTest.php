<?php

namespace RM_PagBank\Tests\Helpers;

use PHPUnit\Framework\TestCase;
use RM_PagBank\Helpers\Params;
use WC_Helper_Order;

/**
 * Class ParamsTest
 *
 * @author    Ricardo Martins <ricardo@magenteiro.com>
 * @copyright 2023 Magenteiro
 * @package   RM_PagBank\Tests\Helpers
 * @covers \RM_PagBank\Helpers\Params
 */
class ParamsTest extends \WP_UnitTestCase
{

    public function testConvertToCents()
    {
        $this->assertEquals('0', Params::convertToCents(null));
        $this->assertEquals('0', Params::convertToCents(''));
        $this->assertEquals('0', Params::convertToCents(0));
        $this->assertEquals('95', Params::convertToCents(0.95));
        $this->assertEquals('100', Params::convertToCents(1));
        $this->assertEquals('110', Params::convertToCents(1.1));
        $this->assertEquals('115', Params::convertToCents(1.15));
        $this->assertEquals('115013', Params::convertToCents(1150.13));
        $this->assertEquals('1215013', Params::convertToCents(12150.13));
    }

	public function testExtractPhone()
	{
		$order = WC_Helper_Order::create_order();

		$order->set_billing_phone('11 99999-9999');
		$phone = Params::extractPhone($order);
		$this->assertEquals($phone['area'], '11');
		$this->assertEquals($phone['number'], '999999999');
		$this->assertEquals($phone['type'], 'MOBILE');

		$order->set_billing_phone('12  31130011 ');
		$phone = Params::extractPhone($order);
		$this->assertEquals($phone['area'], '12');
		$this->assertEquals($phone['number'], '31130011');
		$this->assertEquals($phone['type'], 'HOME');
	}

	public function testGetCcConfigUsesFormDefaultWhenOptionMissing()
	{
		delete_option('woocommerce_rm-pagbank-cc_settings');
		$this->assertSame('yes', Params::getCcConfig('cc_3ds'));
		$this->assertSame(3, Params::getCcConfig('cc_installment_options_fixed'));
	}

	public function testGetCcConfigReturnsSavedValueIncludingEmptyString()
	{
		update_option(
			'woocommerce_rm-pagbank-cc_settings',
			[
				'cc_3ds'    => 'no',
				'title_api' => '',
			]
		);
		$this->assertSame('no', Params::getCcConfig('cc_3ds'));
		$this->assertSame('', Params::getCcConfig('title_api', 'should-not-use'));
	}

	public function testGetCcConfigFinalFallbackWhenNoFormDefault()
	{
		update_option('woocommerce_rm-pagbank-cc_settings', []);
		$this->assertSame(0, Params::getCcConfig('cc_discount', 0));
		$this->assertSame('custom-fallback', Params::getCcConfig('nonexistent_key_xyz', 'custom-fallback'));
	}

	/**
	 * @dataProvider interestFreeInstallmentsProvider
	 */
	public function testCalculateMaxInstallmentsNoInterest($total, $minInstallment, $cap, $hardMax, $expected)
	{
		$this->assertSame($expected, Params::calculateMaxInstallmentsNoInterest($total, $minInstallment, $cap, $hardMax));
	}

	public function interestFreeInstallmentsProvider(): array
	{
		return [
			'below one installment'        => [50, 100, 3, 18, 0],
			'only 1x fits (api rejects 1)' => [150, 100, 3, 18, 0],
			'199.99 still only 1x'         => [199.99, 100, 3, 18, 0],
			'exactly 2x'                   => [200, 100, 3, 18, 2],
			'250 => 2x'                    => [250, 100, 3, 18, 2],
			'299.99 => 2x (cents safe)'    => ['299.99', 100, 3, 18, 2],
			'300 => 3x'                    => [300, 100, 3, 18, 3],
			'800 capped at 3x'             => [800, 100, 3, 18, 3],
			'1000 capped at 3x'            => [1000, 100, 3, 18, 3],
			'no cap keeps old behavior'    => [1000, 100, 0, 18, 10],
			'old behavior hard max 18'     => [5000, 100, 0, 18, 18],
			'checkout pb hard max 12'      => [5000, 100, 0, 12, 12],
			'min below 5 is raised to 5'   => [100, 1, 0, 18, 18],
			'cap of 1 is not valid'        => [1000, 100, 1, 18, 0],
		];
	}

	public function testGetMaxInstallmentsNoInterestMinTotalWithCap()
	{
		update_option('woocommerce_rm-pagbank-cc_settings', [
			'cc_installment_options'                  => 'min_total',
			'cc_installments_options_min_total'       => 100,
			'cc_installments_options_max_no_interest' => 3,
		]);

		$this->assertSame(0, Params::getMaxInstallmentsNoInterest(150));
		$this->assertSame(2, Params::getMaxInstallmentsNoInterest(250));
		$this->assertSame(3, Params::getMaxInstallmentsNoInterest(800));

		update_option('woocommerce_rm-pagbank-cc_settings', [
			'cc_installment_options'                  => 'min_total',
			'cc_installments_options_min_total'       => 100,
			'cc_installments_options_max_no_interest' => '',
		]);
		$this->assertSame(10, Params::getMaxInstallmentsNoInterest(1000));
	}

	public function testGetMaxInstallmentsNoInterestIsLimitedByMaxInstallments()
	{
		update_option('woocommerce_rm-pagbank-cc_settings', [
			'cc_installment_options'                      => 'fixed',
			'cc_installment_options_fixed'                => 6,
			'cc_installments_options_limit_installments'  => 'yes',
			'cc_installments_options_max_installments'    => 4,
		]);
		$this->assertSame(4, Params::getMaxInstallmentsNoInterest(1000));
	}

	public function testGetMaxInstallmentsNoInterestFilter()
	{
		update_option('woocommerce_rm-pagbank-cc_settings', ['cc_installment_options' => 'buyer']);
		$seen = [];
		$callback = static function ($value, $total, $context) use (&$seen) {
			$seen = [$value, $total, $context];
			return 5;
		};
		add_filter('pagbank_max_installments_no_interest', $callback, 10, 3);
		$this->assertSame(5, Params::getMaxInstallmentsNoInterest(1000));
		$this->assertSame([0, 1000, 'cc'], $seen);

		// invalid values from the filter are sanitized
		add_filter('pagbank_max_installments_no_interest', static function () { return 1; }, 20);
		$this->assertSame(0, Params::getMaxInstallmentsNoInterest(1000));
		remove_all_filters('pagbank_max_installments_no_interest');
	}

	public function testGetCheckoutPbMaxInstallmentsNoInterestMinTotalWithCap()
	{
		update_option('woocommerce_rm-pagbank-checkout-pb_settings', [
			'checkout_pb_installment_options'                  => 'min_total',
			'checkout_pb_installments_options_min_total'       => 100,
			'checkout_pb_installments_options_max_no_interest' => 3,
		]);

		$this->assertSame(0, Params::getCheckoutPbMaxInstallmentsNoInterest(150));
		$this->assertSame(2, Params::getCheckoutPbMaxInstallmentsNoInterest(250));
		$this->assertSame(3, Params::getCheckoutPbMaxInstallmentsNoInterest(800));
	}

	public function testGetMaxInstallments()
	{
		//TODO find a way to mock wp_options or change its value OR convert to non-static method and use normal Mocks
//		global $wpdb;
//		$wpdb->insert($wpdb->options, [
//			'option_name' => 'woocommerce_rm-pagbank_settings',
//			'option_value' => serialize(['cc_installments_options_max_installments' => 15]),
//			'autoload' => 'yes'
//		]);
//
//		$this->assertEquals(15, Params::getMaxInstallments());
	}
}
