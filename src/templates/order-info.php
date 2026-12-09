<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** @var WC_ORDER $order */

use RM_PagBank\Connect;
use RM_PagBank\Helpers\Functions;
use RM_PagBank\Helpers\OrderMeta;
use RM_PagBank\Helpers\Recurring;
use RM_PagBank\Helpers\TaxId;
use RM_PagBank\Partner\Branding;
use RM_PagBank\Partner\Partner;

if (OrderMeta::get($order, 'payment_method') == ''){
	return;
}
$charge_id = OrderMeta::get($order, 'charge_id');
$bill_id = OrderMeta::get($order, 'partner_bill_id');
$isRecurringOrder = OrderMeta::get($order, '_is_recurring') > 0 || $order->get_meta('_recurring_cycle') > 0;
$pbOrderId = OrderMeta::get($order, 'order_id');
// Checkout PB / redirect pending: only checkout session id until payment creates an order.
if (!$pbOrderId) {
	$pbOrderId = OrderMeta::get($order, 'checkout_id');
}
$isSandbox = (string) OrderMeta::get($order, 'is_sandbox') === '1';
$partner = (string) OrderMeta::readPartner($order);
if ($partner === '') {
	$partner = (string) OrderMeta::get($order, 'partner');
}
if ($partner === '') {
	// Soft-fail / pending Checkout PB may lack partner meta (set only after API success).
	// Match Branding::notePrefix: prefer settings over hardcoding PagBank.
	if ((int) OrderMeta::get($order, '_payment_profile_id') > 0) {
		$partner = Partner::VINDI;
	} else {
		$partner = \RM_PagBank\Partner\PartnerDetector::fromSettings()->getPartner();
	}
}
$branding = Branding::forOrderPartner($partner);
$partnerName = $branding->productName();
$logoRel = $branding->orderAdminLogo();

$paymentMethodMeta = (string) OrderMeta::get($order, 'payment_method');
$hostedOrigin = (string) OrderMeta::get($order, '_hosted_checkout_origin');
$checkoutSessionId = (string) OrderMeta::get($order, 'checkout_id');
$isHostedCheckout = in_array($paymentMethodMeta, ['checkout_pb', 'redirect'], true)
	|| in_array($hostedOrigin, ['checkout_pb', 'redirect'], true)
	|| (strpos($checkoutSessionId, 'chk_') === 0)
	|| (strpos($checkoutSessionId, 'CHEC') === 0);
$chargesMeta = OrderMeta::get($order, 'order_charges');
$chargePm = is_array($chargesMeta) && isset($chargesMeta[0]['payment_method']) && is_array($chargesMeta[0]['payment_method'])
	? $chargesMeta[0]['payment_method']
	: [];
$chargeType = (string) ($chargePm['type'] ?? '');
$isCreditCardMethod = in_array($paymentMethodMeta, ['credit_card', 'credit_card_token', 'cc'], true);
if (!$isCreditCardMethod && $isHostedCheckout) {
	$isCreditCardMethod = in_array($chargeType, ['CREDIT_CARD', 'CREDIT_CARD_3DS'], true);
}
$isBoletoMethod = $paymentMethodMeta === 'boleto'
	|| ($isHostedCheckout && ($chargeType === 'BOLETO' || OrderMeta::get($order, 'boleto_pdf')));
$isPixMethod = $paymentMethodMeta === 'pix'
	|| ($isHostedCheckout && (
		in_array($chargeType, ['PIX', 'BOLEPIX'], true)
		|| OrderMeta::get($order, 'pix_qrcode')
		|| OrderMeta::get($order, 'pix_qrcode_text')
	));
$hasSplit = (bool) OrderMeta::get($order, '_split_applied');

// Blocks (and classic when posted) store CPF/CNPJ here — not in Woo _billing_cpf.
$customerDocument = \RM_PagBank\Connect\OrderMetaBoxes::getCustomerDocument($order);
$customerDocumentDisplay = $customerDocument !== '' ? TaxId::formatForDisplay($customerDocument) : '';
$docType = $customerDocument !== '' ? TaxId::detectType($customerDocument) : '';
$docLabel = $docType === 'cnpj'
	? __('CNPJ', 'pagbank-connect')
	: __('CPF', 'pagbank-connect');

$actionsHtml = '';
$metaRows = [];

if ($isBoletoMethod) {
	$boletoPdf = OrderMeta::get($order, 'boleto_pdf');
	if ($boletoPdf) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url($boletoPdf) . '" title="' . esc_attr__('Baixar Boleto em PDF', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-download" aria-hidden="true"></span>'
			. esc_html__('Baixar Boleto', 'pagbank-connect')
			. '</a>';
	}
	if ($partner !== Partner::VINDI && OrderMeta::get($order, 'boleto_png')) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url(OrderMeta::get($order, 'boleto_png')) . '" title="' . esc_attr__('Ver imagem do boleto', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-format-image" aria-hidden="true"></span>'
			. esc_html__('Ver Boleto', 'pagbank-connect')
			. '</a>';
	}
	$boletoBarcode = (string) (
		OrderMeta::get($order, 'boleto_barcode_formatted')
		?: OrderMeta::get($order, 'boleto_barcode')
		?: ''
	);
	if ($boletoBarcode !== '') {
		$metaRows[] = [__('Boleto', 'pagbank-connect'), '<small style="word-break:break-all;">' . esc_html($boletoBarcode) . '</small>'];
	}
}

if ($isPixMethod) {
	if (OrderMeta::get($order, 'pix_qrcode') || OrderMeta::get($order, 'pix_qrcode_text')) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url(\RM_PagBank\Helpers\PixQr::getDisplayUrl($order)) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__('Abrir QrCode Pix em nova aba.', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-external" aria-hidden="true"></span>'
			. esc_html__('Ver QrCode Pix', 'pagbank-connect')
			. '</a>';
	}
	$pixText = (string) OrderMeta::get($order, 'pix_qrcode_text');
	if ($pixText !== '') {
		$metaRows[] = [__('PIX', 'pagbank-connect'), '<small style="word-break:break-all;">' . esc_html($pixText) . '</small>'];
	}
}

if ($isHostedCheckout) {
	$hostedLabel = ($hostedOrigin === 'redirect' || $paymentMethodMeta === 'redirect' || strpos($checkoutSessionId, 'CHEC') === 0)
		? __('Checkout PagBank', 'pagbank-connect')
		: __('Checkout PB', 'pagbank-connect');
	$hostedMethodHint = '';
	if (in_array($paymentMethodMeta, ['pix', 'boleto', 'credit_card', 'credit_card_token', 'cc'], true)) {
		$hostedMethodHint = [
			'pix' => __('PIX', 'pagbank-connect'),
			'boleto' => __('Boleto', 'pagbank-connect'),
			'credit_card' => __('Cartão de Crédito', 'pagbank-connect'),
			'credit_card_token' => __('Cartão de Crédito', 'pagbank-connect'),
			'cc' => __('Cartão de Crédito', 'pagbank-connect'),
		][ $paymentMethodMeta ] ?? '';
	} elseif (in_array($chargeType, ['PIX', 'BOLEPIX', 'BOLETO', 'CREDIT_CARD', 'CREDIT_CARD_3DS'], true)) {
		$hostedMethodHint = [
			'PIX' => __('PIX', 'pagbank-connect'),
			'BOLEPIX' => __('PIX', 'pagbank-connect'),
			'BOLETO' => __('Boleto', 'pagbank-connect'),
			'CREDIT_CARD' => __('Cartão de Crédito', 'pagbank-connect'),
			'CREDIT_CARD_3DS' => __('Cartão de Crédito', 'pagbank-connect'),
		][ $chargeType ] ?? '';
	}
	$hostedHtml = esc_html(
		$hostedMethodHint !== ''
			? sprintf('%s — %s', $hostedLabel, $hostedMethodHint)
			: $hostedLabel
	);
	if ($checkoutSessionId !== '') {
		$hostedHtml .= '<br/><small>' . esc_html(sprintf(
			/* translators: %s = checkout session id */
			__('Sessão: %s', 'pagbank-connect'),
			$checkoutSessionId
		)) . '</small>';
	}
	$payUrl = OrderMeta::get($order, 'redirect_url');
	if ($payUrl && !$order->is_paid() && in_array($order->get_status(), ['pending', 'on-hold'], true)) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url($payUrl) . '" target="_blank" rel="noopener noreferrer">'
			. '<span class="dashicons dashicons-external" aria-hidden="true"></span>'
			. esc_html__('Link de pagamento', 'pagbank-connect')
			. '</a>';
	}
	$metaRows[] = [__('Checkout', 'pagbank-connect'), $hostedHtml];
}

if ($customerDocument !== '') {
	$docValueHtml = '<span class="pagbank-order-info__doc-value">'
		. esc_html($customerDocumentDisplay !== '' ? $customerDocumentDisplay : $customerDocument);
	if ($docType === 'cnpj') {
		$docValueHtml .= '<a href="#"'
			. ' class="pagbank-order-info__cnpj-btn pagbank-view-cnpj-details"'
			. ' data-order-id="' . esc_attr((string) $order->get_id()) . '"'
			. ' data-cnpj="' . esc_attr($customerDocument) . '"'
			. ' title="' . esc_attr__('Mais Informações', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-media-document" aria-hidden="true"></span>'
			. '<span class="screen-reader-text">' . esc_html__('Mais Informações', 'pagbank-connect') . '</span>'
			. '</a>';
	}
	$docValueHtml .= '</span>';
	$metaRows[] = [$docLabel, $docValueHtml];
}

if ($isCreditCardMethod) {
	$cardBrand = Functions::sanitizeCcBrand((string) (
		OrderMeta::get($order, '_card_brand')
		?: OrderMeta::get($order, '_payment_company_code')
		?: ''
	));
	$cardFirst = Functions::sanitizeCcDigits((string) (
		OrderMeta::get($order, '_card_first_digits')
		?: ''
	), 8);
	$cardLast = Functions::sanitizeCcDigits((string) (
		OrderMeta::get($order, '_card_last_digits')
		?: OrderMeta::get($order, 'card_last4')
		?: ''
	), 4);
	$cardHolder = Functions::sanitizePersonName((string) (
		OrderMeta::get($order, '_card_holder')
		?: OrderMeta::get($order, '_card_holder_name')
		?: ''
	));
	$cardInstallments = (int) (
		OrderMeta::get($order, 'card_installments')
		?: OrderMeta::get($order, '_card_installments')
		?: 0
	);
	// Fallback from persisted charge (webhook / force update / Checkout PB).
	if (is_array($chargePm['card'] ?? null)) {
		$c = $chargePm['card'];
		if ($cardBrand === '' && !empty($c['brand'])) {
			$cardBrand = Functions::sanitizeCcBrand((string) ($c['brand'] ?? ($c['payment_company']['code'] ?? '')));
		}
		if ($cardBrand === '' && !empty($c['payment_company']['code'])) {
			$cardBrand = Functions::sanitizeCcBrand((string) $c['payment_company']['code']);
		}
		if ($cardFirst === '' && !empty($c['first_digits'])) {
			$cardFirst = Functions::sanitizeCcDigits((string) $c['first_digits'], 8);
		}
		if ($cardLast === '' && !empty($c['last_digits'])) {
			$cardLast = Functions::sanitizeCcDigits((string) $c['last_digits'], 4);
		}
		if ($cardHolder === '' && !empty($c['holder']['name'])) {
			$cardHolder = Functions::sanitizePersonName((string) $c['holder']['name']);
		}
	}
	if ($cardInstallments < 1 && !empty($chargePm['installments'])) {
		$cardInstallments = max(1, (int) $chargePm['installments']);
	}
	// Trial token response stored on the order
	$recurringCard = OrderMeta::get($order, 'order_recurring_card');
	if (is_array($recurringCard)) {
		if ($cardBrand === '' && !empty($recurringCard['brand'])) {
			$cardBrand = Functions::sanitizeCcBrand((string) $recurringCard['brand']);
		}
		if ($cardFirst === '' && !empty($recurringCard['first_digits'])) {
			$cardFirst = Functions::sanitizeCcDigits((string) $recurringCard['first_digits'], 8);
		}
		if ($cardLast === '' && !empty($recurringCard['last_digits'])) {
			$cardLast = Functions::sanitizeCcDigits((string) $recurringCard['last_digits'], 4);
		}
		if ($cardHolder === '' && !empty($recurringCard['holder']['name'])) {
			$cardHolder = Functions::sanitizePersonName((string) $recurringCard['holder']['name']);
		}
	}

	$installments = $cardInstallments > 0 ? $cardInstallments : OrderMeta::get($order, 'card_installments');
	$methodLabel = $installments
		? sprintf(
			/* translators: %s = installment count */
			__('Cartão de Crédito em %sx', 'pagbank-connect'),
			esc_html((string) $installments)
		)
		: __('Cartão de Crédito', 'pagbank-connect');

	$_3dsst = Functions::sanitizeGatewayToken((string) OrderMeta::get($order, '_card_3ds_status'), 64);
	$_3dsid = Functions::sanitizeGatewayToken((string) OrderMeta::get($order, '_card_3ds_id'), 128);
	if ($_3dsst === '') {
		$payloadRaw = OrderMeta::get($order, '_card_3ds_payload');
		$payload = is_string($payloadRaw) ? json_decode($payloadRaw, true) : null;
		if (is_array($payload) && !empty($payload['status'])) {
			$_3dsst = Functions::sanitizeGatewayToken((string) $payload['status'], 64);
		}
		if ($_3dsid === '' && is_array($payload) && !empty($payload['authentication_transaction_id'])) {
			$_3dsid = Functions::sanitizeGatewayToken((string) $payload['authentication_transaction_id'], 128);
		}
		if ($_3dsst === '') {
			$chargesMeta = OrderMeta::get($order, 'order_charges');
			$chargeType = is_array($chargesMeta) && isset($chargesMeta[0]['payment_method']['type'])
				? (string) $chargesMeta[0]['payment_method']['type']
				: '';
			if ($chargeType === 'CREDIT_CARD_3DS') {
				$_3dsst = 'AUTHENTICATED';
			}
		}
	}

	$cardHtml = esc_html($methodLabel);
	if ($_3dsst !== '') {
		$cardHtml .= ' <span class="pagbank-order-info__3ds" title="' . esc_attr(
			$_3dsid !== ''
				? sprintf('Status Autenticação 3D (id: %s)', $_3dsid)
				: 'Status Autenticação 3D'
		) . '">(3DS: ' . esc_html($_3dsst) . ')</span>';
	}

	if ($cardBrand !== '' || $cardLast !== '') {
		$brand_url = Functions::getCcFlagUrl($cardBrand);
		$brandLabel = $cardBrand !== ''
			? esc_html(wc_strtoupper(str_replace('_', ' ', $cardBrand))) . ' - '
			: '';
		if ($brand_url) {
			$brandLabel = '<img class="pagbank-order-info__card-brand" src="' . esc_url($brand_url) . '" alt="' . esc_attr($cardBrand) . '"/>';
		}
		$masked = ($cardFirst !== '' ? $cardFirst : '******') . 'xx xxxx' . ($cardLast !== '' ? $cardLast : '****');
		$cardHtml .= '<br/>' . $brandLabel . esc_html($masked);
		if ($cardHolder !== '') {
			$cardHtml .= '<br/>' . esc_html(sprintf(
				/* translators: %s = card holder name */
				__('Titular: %s', 'pagbank-connect'),
				$cardHolder
			));
		}
	}

	$metaRows[] = [__('Pagamento', 'pagbank-connect'), $cardHtml];
}

if ($charge_id || $bill_id) {
	$portalUrl = $branding->adminPortalUrl(
		$bill_id ? (string) $bill_id : null,
		$charge_id ? (string) $charge_id : null,
		$isSandbox
	);
	$viewLabel = sprintf(
		/* translators: %s = PagBank or Vindi */
		__('Ver na %s', 'pagbank-connect'),
		$partnerName
	);
	// Keep legacy PagBank wording ("Ver no PagBank") for that partner.
	if ($partner !== Partner::VINDI) {
		$viewLabel = __('Ver no PagBank', 'pagbank-connect');
	}

	if ($portalUrl) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url($portalUrl) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__('Segure Ctrl ou Cmd para abrir em outra aba.', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-external" aria-hidden="true"></span>'
			. esc_html($viewLabel)
			. '</a>';
	} else {
		$disabledTitle = __('Pedidos feitos em ambiente de testes não estão disponíveis no painel do PagBank.', 'pagbank-connect');
		$actionsHtml .= '<span class="pagbank-order-info__action is-disabled" title="' . esc_attr($disabledTitle) . '">'
			. '<span class="dashicons dashicons-external" aria-hidden="true"></span>'
			. esc_html($viewLabel)
			. '</span>';
	}

	$yapayTxn = trim((string) OrderMeta::get($order, 'yapay_transaction_id'));
	$yapayUrl = $branding->yapaySaleUrl($yapayTxn, $isSandbox);
	if ($yapayUrl) {
		$actionsHtml .= '<a class="pagbank-order-info__action" href="' . esc_url($yapayUrl) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__('Segure Ctrl ou Cmd para abrir em outra aba.', 'pagbank-connect') . '">'
			. '<span class="dashicons dashicons-external" aria-hidden="true"></span>'
			. esc_html__('Ver na Yapay', 'pagbank-connect')
			. '</a>';
	}

	if ($charge_id) {
		$metaRows[] = [__('Charge ID', 'pagbank-connect'), esc_html((string) $charge_id)];
	}
	if ($bill_id) {
		$metaRows[] = [__('Bill ID', 'pagbank-connect'), esc_html((string) $bill_id)];
	}
}
?>
<div class="pagbank-order-info">
	<div class="pagbank-order-info__header">
		<img
			class="pagbank-order-info__logo"
			src="<?php echo esc_url(plugins_url('public/images/' . $logoRel, WC_PAGSEGURO_CONNECT_PLUGIN_FILE)); ?>"
			alt="<?php echo esc_attr($branding->orderAdminLogoAlt()); ?>"
		/>
		<div class="pagbank-order-info__badges">
			<?php if ($isSandbox): ?>
				<span class="sandbox-label">
					<span class="sandbox-icon"></span>
					<span class="sandbox" title="<?php esc_attr_e('Ambiente de Testes', 'pagbank-connect'); ?>"><?php esc_html_e('Sandbox', 'pagbank-connect'); ?></span>
				</span>
			<?php endif; ?>

			<?php if ($hasSplit): ?>
				<a href="#pagbank_split_details" class="split-label" title="<?php esc_attr_e('Pedido com Divisão de Pagamento', 'pagbank-connect'); ?>">
					<span class="dashicons dashicons-share split-icon"></span>
					<span class="split-text"><?php esc_html_e('Divisão de Pagamento', 'pagbank-connect'); ?></span>
				</a>
			<?php endif; ?>

			<?php if ($isRecurringOrder): ?>
				<a href="<?php echo esc_url(Recurring::getAdminSubscriptionDetailsUrl($order)); ?>" class="recurring-label">
					<span class="recurring-icon"></span>
					<span class="recurring"><?php echo esc_html__('Pedido Recorrente', 'pagbank-connect'); ?></span>
				</a>
			<?php endif; ?>
		</div>
	</div>

	<div class="pagbank-order-info__body">
		<?php if ($actionsHtml !== ''): ?>
			<div class="pagbank-order-info__actions">
				<?php echo $actionsHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* above ?>
			</div>
		<?php endif; ?>

		<?php if ($metaRows !== []): ?>
			<dl class="pagbank-order-info__meta">
				<?php foreach ($metaRows as [$label, $valueHtml]): ?>
					<div class="pagbank-order-info__row">
						<dt><?php echo esc_html($label); ?></dt>
						<dd><?php echo $valueHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* above ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		<?php endif; ?>

		<?php if ($pbOrderId):
			$forceLabel = sprintf(
				/* translators: %s = PagBank or Vindi */
				__('Forçar atualização %s', 'pagbank-connect'),
				$partnerName
			);
			$forceTitle = sprintf(
				/* translators: %s = PagBank or Vindi */
				__('Irá buscar mudanças no pedido e processá-las se houver. Use somente se tiver dificuldades em receber as notificações da %s por conta de bloqueios ou indisponibilidade.', 'pagbank-connect'),
				$partnerName
			);
			?>
			<div class="pagbank-order-info__footer">
				<a
					class="pagbank-order-info__force"
					href="<?php echo esc_url(get_site_url() . '/?wc-api=pagbank_force_order_update&order_id=' . (int) $order->get_id() . '&pagbank_order_id=' . rawurlencode((string) $pbOrderId)); ?>"
					title="<?php echo esc_attr($forceTitle); ?>"
				>
					<span class="dashicons dashicons-update" aria-hidden="true"></span>
					<?php echo esc_html($forceLabel); ?>
				</a>
			</div>
		<?php endif; ?>
	</div>
</div>
