<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Admin options screen.
 *
 * @package RM_PagBank/Admin/Settings
 */

use RM_PagBank\Connect\Gateway;
/** @var Gateway $this */
?>
<fieldset name="PagSeguro">
    <?php
    // WC_Admin_Settings::show_messages() already printed errors (or success) above the form.
    // It uses if/elseif, so when there are errors the success message is skipped — print
    // success only in that case. Do not re-print errors (that duplicated notices on save).
    // Closure::bind reads private statics without ReflectionProperty::setAccessible (deprecated in PHP 8.5).
    $wcSettingsNotices = \Closure::bind(
        static function (): array {
            return [
                'errors' => self::$errors,
                'messages' => self::$messages,
            ];
        },
        null,
        \WC_Admin_Settings::class
    );
    $wcSettingsNotices = is_callable($wcSettingsNotices) ? $wcSettingsNotices() : ['errors' => [], 'messages' => []];
    $errors = $wcSettingsNotices['errors'] ?? [];
    $messages = $wcSettingsNotices['messages'] ?? [];

    if (!empty($errors) && !empty($messages)) {
        foreach ($messages as $message) {
            echo '<div class="notice notice-success"><p><strong>' . esc_html($message) . '</strong></p></div>';
        }
    }
    ?>
    <div class="pslogo-container">
        <img src="<?php echo esc_url(plugins_url('public/images/pb-cart.svg', WC_PAGSEGURO_CONNECT_PLUGIN_FILE));?>" class="pslogo" alt="PB Integrações"/>
        <?php
        echo '<h2>' . esc_html( __('PB Integrações', 'pagbank-connect') );
        wc_back_link( __( 'Voltar para Pagamentos', 'pagbank-connect' ), admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
        ?>
    </div>
    <div class="ps-subtitle">
        <?php echo '<h4>' . esc_html( $this->get_method_description() ) . '</h4>'; ?>
    </div>
    <!-- navigation tabs-->
    <?php 
    $current_section = isset($_GET['section']) ? sanitize_text_field($_GET['section']) : 'rm-pagbank';
    $show_integrations = isset($_GET['show_integrations']) && $_GET['show_integrations'] === '1';
    $caps = new \RM_PagBank\Partner\Capabilities();
    $show_hosted_checkout_tab = $caps->hasHostedCheckout();
    $show_checkout_pb_tab = $caps->hasCheckoutPb();
    ?>
    <nav class="nav-tab-wrapper ">
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank' ) ?>#tab-general" class="nav-tab <?php echo ($current_section === 'rm-pagbank' && !$show_integrations) ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Geral', 'pagbank-connect') ?></a>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-cc' ) ?>#tab-credit-card" class="nav-tab <?php echo $current_section === 'rm-pagbank-cc' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Cartão de Crédito', 'pagbank-connect') ?></a>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-pix' ) ?>#tab-pix" class="nav-tab <?php echo $current_section === 'rm-pagbank-pix' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('PIX', 'pagbank-connect') ?></a>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-boleto' ) ?>#tab-boleto" class="nav-tab <?php echo $current_section === 'rm-pagbank-boleto' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Boleto', 'pagbank-connect') ?></a>
        <?php if ($show_hosted_checkout_tab): ?>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-redirect' ) ?>#tab-redirect" class="nav-tab <?php echo $current_section === 'rm-pagbank-redirect' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Checkout PagBank', 'pagbank-connect') ?></a>
        <?php endif; ?>
        <?php if ($show_checkout_pb_tab): ?>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-checkout-pb' ) ?>#tab-checkout-pb" class="nav-tab <?php echo $current_section === 'rm-pagbank-checkout-pb' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Checkout PB', 'pagbank-connect') ?></a>
        <?php endif; ?>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-recurring-settings' ) ?>#tab-recurring" class="nav-tab <?php echo $current_section === 'rm-pagbank-recurring' ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Recorrência', 'pagbank-connect') ?></a>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=checkout&section=rm-pagbank-integrations' ) ?>#tab-integrations" class="nav-tab <?php echo $show_integrations ? 'nav-tab-active' : '' ?>"><?php esc_html_e('Integrações', 'pagbank-connect') ?></a>
    </nav>
    <?php
    $canManageSensitive = \RM_PagBank\Helpers\AdminAccess::canManageSensitiveSettings();
    \RM_PagBank\Helpers\AdminAccess::sensitiveSettingsNotice();
    ?>
    <?php if (!$show_integrations && $this->id === 'rm-pagbank'): ?>
        <?php if ($canManageSensitive): ?>
        <h3><?php esc_html_e('Credenciais', 'pagbank-connect') ?></h3>
        <p><?php esc_html_e('Para utilizar o PB Integrações, você precisa obter (gratuitamente) suas credenciais connect.', 'pagbank-connect') ?></p>
        <a href="https://pbintegracoes.com/autorizar/?utm_source=wordpressadmin" onclick="window.open(this.href, '_blank'); return false;" class="button button-secondary"><?php esc_html_e('Obter Connect Key', 'pagbank-connect') ?></a>
        <a href="https://pbintegracoes.com/sandbox/?utm_source=wordpressadmin" onclick="window.open(this.href, '_blank'); return false;" class="button button-secondary"><?php esc_html_e('Obter Connect Key para Testes', 'pagbank-connect') ?></a>
        <?php endif; ?>
        <a href="https://ajuda.pbintegracoes.com/hc/pt-br/?utm_source=wordpressadmin" target="_blank" class="button button-secondary" title="<?php esc_html_e('Ir para central de ajuda. Lá você pode encontrar resposta para a maioria dos problemas e perguntas, ou entrar em contato conosco.', 'pagbank-connect');?>"><?php esc_html_e('Obter ajuda', 'pagbank-connect') ?></a>
        <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=shipping&section=rm_enviofacil' ) ?>" class="button button-secondary" title="<?php esc_html_e('Economize no Frete com Envio Fácil', 'pagbank-connect');?>"><?php esc_html_e('📦 Envio Fácil', 'pagbank-connect') ?></a>
    <?php endif; ?>
    
    <?php if ($show_integrations): ?>
        <!-- Integrations Settings -->
        <?php include WC_PAGSEGURO_CONNECT_BASE_DIR.'/admin/views/html-integrations-settings.php'; ?>
        
        <script type="text/javascript">
            jQuery(document).ready(function($) {
                // Load integrations.js for field visibility control
                <?php if (file_exists(WC_PAGSEGURO_CONNECT_BASE_DIR . '/public/js/admin/integrations.js')): ?>
                    $.getScript('<?php echo plugins_url('public/js/admin/integrations.js', WC_PAGSEGURO_CONNECT_PLUGIN_FILE); ?>');
                <?php endif; ?>
            });
        </script>
    <?php else: ?>
        <?php if ($this->id === 'rm-pagbank-checkout-pb'): ?>
            <?php include WC_PAGSEGURO_CONNECT_BASE_DIR . '/admin/views/settings/checkout-pb-hero.php'; ?>
        <?php endif; ?>
        <?php echo '<table class="form-table">' . $this->generate_settings_html( $this->get_form_fields(), false ) . '</table>'; // WPCS: XSS ok. ?>
    <?php endif; ?>
</fieldset>

<?php
//current user first name and last name
try{
    $adminName = wp_get_current_user()->first_name . ' ' . wp_get_current_user()->last_name;
    $adminEmail = wp_get_current_user()->user_email;
    $siteUrl = get_site_url();
    ?>
    <?php if ($canManageSensitive): ?>
    <script type="text/javascript">
        // Listen for messages from the new window so we may help you to pre-fill the form
        window.addEventListener('message', (event) => {
            // Returns admin data to the new window
            if (event.data === 'requestAdminData' && event.origin.indexOf('pbintegracoes.com') !== -1) {
                event.source.postMessage(
                    {
                        adminName: '<?php echo esc_js($adminName); ?>',
                        adminEmail: '<?php echo esc_js($adminEmail); ?>',
                        siteUrl: '<?php echo esc_js($siteUrl); ?>'
                    },
                    event.origin // Use the origin of the request
                );
            }
            
            // Fill connect key
            if (event.data && event.data.connectKey && event.origin.indexOf('pbintegracoes.com') !== -1) {
                const connectKeyField = document.querySelector('input[name="woocommerce_rm-pagbank_connect_key"]');
                if (connectKeyField) {
                    // connectKeyField.value = event.data.connectKey;
                    connectKeyField.setAttribute('value', event.data.connectKey);
                    jQuery(connectKeyField).trigger("change");
                    connectKeyField.focus();
                    window.focus();
                    if(confirm('Já preenchemos a Connect Key pra você. Deseja salvar agora?')){
                        document.querySelector('button[name="save"]').click();
                    }
                }
            }
        });
    </script>
    <?php endif; ?>
    <?php if ($this->id === 'rm-pagbank'): ?>
        <script>
         const connect_key_status =  `<?php echo $this->connectKeyStatus() ?>`
        </script>
    <?php endif; ?>
<?php
} catch (Exception $e) {
    // nothing to do here
}