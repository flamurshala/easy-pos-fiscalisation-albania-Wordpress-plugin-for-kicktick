<?php
/**
 * Plugin Name:  EasyPos
 * Description: Sends WooCommerce orders to easyPos demo/live API for fiscalization, controlled per WooCommerce product, with admin settings page.
 * Version: 0.8.1
 * Author: Flamur Shala
 */

if (!defined('ABSPATH')) {
    exit;
}

class KickTick_EasyPos_Demo {
    private $settings_key = 'kt_easypos_settings';
    private $product_enabled_meta_key = '_kt_easypos_enabled_product';
    private $debug_meta_key = '_kt_easypos_debug_trace';

    public function __construct() {
        add_action('admin_menu', array($this, 'register_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));

        add_action('woocommerce_payment_complete', array($this, 'maybe_handle_order_payment_complete'), 1);
		add_action('woocommerce_order_status_processing', array($this, 'maybe_handle_order_processing'), 1);
		add_action('woocommerce_order_status_completed', array($this, 'maybe_handle_order_completed'), 1);

        add_action('add_meta_boxes', array($this, 'add_order_meta_box'));

        add_action('woocommerce_product_options_general_product_data', array($this, 'render_product_easypos_fields'));
        add_action('woocommerce_process_product_meta', array($this, 'save_product_easypos_fields'));

        add_action('woocommerce_email_after_order_table', array($this, 'render_easypos_email_data'), 50, 4);
    }

    private function get_default_settings() {
        return array(
            'mode'                     => 'demo',
            'demo_api_base'            => '',
            'demo_api_token'           => '',
            'live_api_base'            => '',
            'live_api_token'           => '',
            'app_name'                 => 'Kick-Tick',
			'issuer_nipt'              => '',
            'vat_code'                 => 'B',
            'default_payment_type'     => 'CARD',
            'sold_unit'                => 'cope',
            'request_timeout'          => '30',
            'debug_logging'            => 'no',
            'trigger_payment_complete' => 'yes',
            'trigger_processing'       => 'yes',
            'trigger_completed'        => 'yes',
        );
    }

    private function get_settings() {
        $saved = get_option($this->settings_key, array());
        if (!is_array($saved)) {
            $saved = array();
        }

        return wp_parse_args($saved, $this->get_default_settings());
    }

    private function get_setting($key, $default = '') {
        $settings = $this->get_settings();
        return isset($settings[$key]) ? $settings[$key] : $default;
    }

    private function get_active_api_config() {
        $mode = (string) $this->get_setting('mode', 'demo');

        if ($mode === 'live') {
            return array(
                'mode'  => 'live',
                'base'  => rtrim((string) $this->get_setting('live_api_base', ''), '/'),
                'token' => (string) $this->get_setting('live_api_token', ''),
            );
        }

        return array(
            'mode'  => 'demo',
            'base'  => rtrim((string) $this->get_setting('demo_api_base', ''), '/'),
            'token' => (string) $this->get_setting('demo_api_token', ''),
        );
    }

   private function build_request_url($base) {
    $base = rtrim($base, '/');

    if ($base === '') {
        return '';
    }

    if (preg_match('#/invoice/register$#', $base)) {
        return $base;
    }

    return $base . '/invoice/register';
}

    private function generate_doc_id() {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }

        $data = md5(uniqid(mt_rand(), true));
        return sprintf(
            '%08s-%04s-%04s-%04s-%12s',
            substr($data, 0, 8),
            substr($data, 8, 4),
            substr($data, 12, 4),
            substr($data, 16, 4),
            substr($data, 20, 12)
        );
    }

    public function register_admin_menu() {
        add_menu_page(
            'EasyPos',
            'EasyPos',
            'manage_options',
            'kt-easypos-settings',
            array($this, 'render_settings_page'),
            'dashicons-media-spreadsheet',
            56
        );
    }

    public function register_settings() {
        register_setting(
            'kt_easypos_settings_group',
            $this->settings_key,
            array($this, 'sanitize_settings')
        );

        add_settings_section(
            'kt_easypos_main_section',
            'EasyPos API Settings',
            function () {
                echo '<p>Vendosi kredencialet dhe konfigurimet për easyPos integration.</p>';
            },
            'kt-easypos-settings'
        );

        $fields = array(
            array(
                'key' => 'mode',
                'title' => 'Mode',
                'type' => 'select',
                'options' => array(
                    'demo' => 'Demo',
                    'live' => 'Live',
                ),
                'description' => 'Zgjedh nëse plugin do përdorë kredencialet demo apo live.',
            ),
            array(
                'key' => 'demo_api_base',
                'title' => 'Demo API Base URL',
                'type' => 'text',
                'placeholder' => 'https://demo.example.com/v1',
                'description' => 'Base URL për easyPos Public Cloud API në demo mode. Nëse nuk e përfshin endpoint-in, plugin shton automatikisht /invoices/new.',
            ),
            array(
                'key' => 'demo_api_token',
                'title' => 'Demo API Token',
                'type' => 'password',
                'placeholder' => 'Vendos demo API token',
                'description' => 'Token për easyPos demo environment.',
            ),
            array(
                'key' => 'live_api_base',
                'title' => 'Live API Base URL',
                'type' => 'text',
                'placeholder' => 'https://live.example.com/v1',
                'description' => 'Base URL për easyPos Public Cloud API në live mode. Nëse nuk e përfshin endpoint-in, plugin shton automatikisht /invoices/new.',
            ),
            array(
                'key' => 'live_api_token',
                'title' => 'Live API Token',
                'type' => 'password',
                'placeholder' => 'Vendos live API token',
                'description' => 'Token për easyPos live environment.',
            ),
            array(
                'key' => 'app_name',
                'title' => 'App Name',
                'type' => 'text',
                'placeholder' => 'Kick-Tick',
                'description' => 'Vlera që do të dërgohet te fusha "app".',
            ),
			array(
    'key' => 'issuer_nipt',
    'title' => 'Issuer NIPT',
    'type' => 'text',
    'placeholder' => 'Vendos NIPT-in e lëshuesit',
    'description' => 'NIPT i subjektit që lëshon faturën fiskale.',
),
            array(
                'key' => 'vat_code',
                'title' => 'VAT Code',
                'type' => 'text',
                'placeholder' => 'B',
                'description' => 'Kodi i TVSH-së për easyPos. P.sh. B.',
            ),
            array(
                'key' => 'default_payment_type',
                'title' => 'Default Payment Type',
                'type' => 'select',
                'options' => array(
                    'CARD'    => 'CARD',
                    'OTHER'   => 'OTHER',
                    'CASH'    => 'CASH',
                    'ACCOUNT' => 'ACCOUNT',
                    'CHECK'   => 'CHECK',
                ),
                'description' => 'Po e mbanim për kompatibilitet, por payload-i dërgohet si CARD.',
            ),
            array(
                'key' => 'sold_unit',
                'title' => 'Sold Unit',
                'type' => 'text',
                'placeholder' => 'XPP',
                'description' => 'Vlera që dërgohet te fusha "soldIn" shembull XPP(cope).',
            ),
            array(
                'key' => 'request_timeout',
                'title' => 'Request Timeout',
                'type' => 'number',
                'placeholder' => '30',
                'description' => 'Timeout i kërkesës HTTP në sekonda.',
            ),
            array(
                'key' => 'debug_logging',
                'title' => 'Debug Logging',
                'type' => 'checkbox',
                'description' => 'Ruaj debug trace në order meta dhe shfaqe te order metabox.',
            ),
            array(
                'key' => 'trigger_payment_complete',
                'title' => 'Trigger on Payment Complete',
                'type' => 'checkbox',
                'description' => 'Dërgo në easyPos kur thirret woocommerce_payment_complete.',
            ),
            array(
                'key' => 'trigger_processing',
                'title' => 'Trigger on Processing',
                'type' => 'checkbox',
                'description' => 'Dërgo në easyPos kur order kalon në processing.',
            ),
            array(
                'key' => 'trigger_completed',
                'title' => 'Trigger on Completed',
                'type' => 'checkbox',
                'description' => 'Dërgo në easyPos kur order kalon në completed.',
            ),
        );

        foreach ($fields as $field) {
            add_settings_field(
                $field['key'],
                $field['title'],
                array($this, 'render_field'),
                'kt-easypos-settings',
                'kt_easypos_main_section',
                $field
            );
        }
    }

    public function sanitize_settings($input) {
        $defaults = $this->get_default_settings();

        $output = array();
        $output['mode']                     = isset($input['mode']) && in_array($input['mode'], array('demo', 'live'), true) ? $input['mode'] : $defaults['mode'];
        $output['demo_api_base']            = isset($input['demo_api_base']) ? esc_url_raw(trim($input['demo_api_base'])) : $defaults['demo_api_base'];
        $output['demo_api_token']           = isset($input['demo_api_token']) ? sanitize_text_field(trim($input['demo_api_token'])) : $defaults['demo_api_token'];
        $output['live_api_base']            = isset($input['live_api_base']) ? esc_url_raw(trim($input['live_api_base'])) : $defaults['live_api_base'];
        $output['live_api_token']           = isset($input['live_api_token']) ? sanitize_text_field(trim($input['live_api_token'])) : $defaults['live_api_token'];
        $output['app_name']                 = isset($input['app_name']) ? sanitize_text_field(trim($input['app_name'])) : $defaults['app_name'];
        $output['issuer_nipt']              = isset($input['issuer_nipt']) ? sanitize_text_field(trim($input['issuer_nipt'])) : $defaults['issuer_nipt'];
		$output['vat_code']                 = isset($input['vat_code']) ? sanitize_text_field(trim($input['vat_code'])) : $defaults['vat_code'];
        $output['default_payment_type']     = isset($input['default_payment_type']) && in_array($input['default_payment_type'], array('OTHER', 'CARD', 'CASH', 'ACCOUNT', 'CHECK'), true) ? $input['default_payment_type'] : $defaults['default_payment_type'];
        $output['sold_unit']                = isset($input['sold_unit']) ? sanitize_text_field(trim($input['sold_unit'])) : $defaults['sold_unit'];
        $output['request_timeout']          = isset($input['request_timeout']) ? (string) max(1, (int) $input['request_timeout']) : $defaults['request_timeout'];
        $output['debug_logging']            = isset($input['debug_logging']) ? 'yes' : 'no';
        $output['trigger_payment_complete'] = isset($input['trigger_payment_complete']) ? 'yes' : 'no';
        $output['trigger_processing']       = isset($input['trigger_processing']) ? 'yes' : 'no';
        $output['trigger_completed']        = isset($input['trigger_completed']) ? 'yes' : 'no';

        return $output;
    }

    public function render_field($args) {
        $key         = $args['key'];
        $type        = isset($args['type']) ? $args['type'] : 'text';
        $value       = $this->get_setting($key, '');
        $placeholder = isset($args['placeholder']) ? $args['placeholder'] : '';
        $description = isset($args['description']) ? $args['description'] : '';
        $name        = $this->settings_key . '[' . $key . ']';

        if ($type === 'text' || $type === 'number' || $type === 'password') {
            echo '<input type="' . esc_attr($type) . '" id="' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" class="regular-text" placeholder="' . esc_attr($placeholder) . '">';
        } elseif ($type === 'checkbox') {
            echo '<label><input type="checkbox" id="' . esc_attr($key) . '" name="' . esc_attr($name) . '" value="1" ' . checked($value, 'yes', false) . '> Yes</label>';
        } elseif ($type === 'select') {
            echo '<select id="' . esc_attr($key) . '" name="' . esc_attr($name) . '">';
            foreach ((isset($args['options']) ? $args['options'] : array()) as $option_value => $option_label) {
                echo '<option value="' . esc_attr($option_value) . '" ' . selected($value, $option_value, false) . '>' . esc_html($option_label) . '</option>';
            }
            echo '</select>';
        }

        if ($description) {
            echo '<p class="description">' . esc_html($description) . '</p>';
        }
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        echo '<div class="wrap">';
        echo '<h1>EasyPos Settings</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields('kt_easypos_settings_group');
        do_settings_sections('kt-easypos-settings');
        submit_button('Save Settings');
        echo '</form>';
        echo '</div>';
    }

    public function maybe_handle_order_payment_complete($order_id) {
        if ($this->get_setting('trigger_payment_complete', 'yes') !== 'yes') {
            return;
        }
        $this->handle_order($order_id, 'payment_complete');
    }

    public function maybe_handle_order_processing($order_id) {
        if ($this->get_setting('trigger_processing', 'yes') !== 'yes') {
            return;
        }
        $this->handle_order($order_id, 'processing');
    }

    public function maybe_handle_order_completed($order_id) {
        if ($this->get_setting('trigger_completed', 'yes') !== 'yes') {
            return;
        }
        $this->handle_order($order_id, 'completed');
    }

    private function should_debug() {
        return $this->get_setting('debug_logging', 'no') === 'yes';
    }

    private function normalize_debug_trace($trace) {
        return is_array($trace) ? $trace : array();
    }

    private function reset_debug_trace($order) {
        $order->update_meta_data($this->debug_meta_key, array());
    }

    private function add_debug($order, $step, $data = null) {
        if (!$this->should_debug()) {
            return;
        }

        $trace = $this->normalize_debug_trace($order->get_meta($this->debug_meta_key, true));

        $entry = array(
            'time' => current_time('mysql'),
            'step' => $step,
        );

        if ($data !== null) {
            $entry['data'] = $this->sanitize_debug_data($data);
        }

        $trace[] = $entry;
        $order->update_meta_data($this->debug_meta_key, $trace);
    }

    private function sanitize_debug_data($data) {
        if (is_array($data)) {
            $sanitized = array();
            foreach ($data as $key => $value) {
                $key_string = is_string($key) ? strtolower($key) : $key;

                if (in_array($key_string, array('authorization', 'api_token', 'token', 'password', 'secret'), true)) {
                    $sanitized[$key] = '[REDACTED]';
                    continue;
                }

                $sanitized[$key] = $this->sanitize_debug_data($value);
            }
            return $sanitized;
        }

        if (is_object($data)) {
            return $this->sanitize_debug_data((array) $data);
        }

        return $data;
    }

    private function format_debug_trace_for_display($trace) {
        if (!is_array($trace) || empty($trace)) {
            return 'No debug trace available.';
        }

        $output = array();

        foreach ($trace as $index => $entry) {
            $time = isset($entry['time']) ? $entry['time'] : '';
            $step = isset($entry['step']) ? $entry['step'] : 'unknown_step';
            $data = isset($entry['data']) ? $entry['data'] : null;

            $line = '[' . ($index + 1) . '] ' . $time . ' | ' . $step;

            if ($data !== null) {
                $json = wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $line .= "\n" . $json;
            }

            $output[] = $line;
        }

        return implode("\n\n", $output);
    }

    public function handle_order($order_id, $trigger = '') {
        $order = wc_get_order($order_id);
        if (!$order || !is_a($order, 'WC_Order')) {
            return;
        }

        if ($this->should_debug()) {
            $this->reset_debug_trace($order);
            $this->add_debug($order, 'handle_order_started', array(
                'order_id'       => $order->get_id(),
                'trigger'        => $trigger,
                'order_status'   => $order->get_status(),
                'order_total'    => (float) $order->get_total(),
                'payment_method' => $order->get_payment_method(),
            ));
        }

        if ($order->get_meta('_kt_easypos_sent') === 'yes') {
            $this->add_debug($order, 'already_sent_stopping');
            $order->save();
            return;
        }

        $config  = $this->get_active_api_config();
        $timeout = (int) $this->get_setting('request_timeout', '30');

        $this->add_debug($order, 'active_api_config_loaded', array(
            'mode'        => $config['mode'],
            'api_base'    => $config['base'],
            'token_set'   => $config['token'] !== '',
            'timeout'     => $timeout,
        ));

        if ($config['base'] === '' || $config['token'] === '') {
            $this->add_debug($order, 'missing_active_api_credentials', array(
                'mode'        => $config['mode'],
                'base_empty'  => $config['base'] === '',
                'token_empty' => $config['token'] === '',
            ));
            $order->update_meta_data('_kt_easypos_error', 'EasyPos active mode credentials are incomplete.');
            $order->save();
            return;
        }

        $payload = $this->build_payload($order);

        $this->add_debug($order, 'payload_built', $payload);

        if (empty($payload['articles'])) {
            $this->add_debug($order, 'payload_has_no_articles');
            $order->update_meta_data('_kt_easypos_error', 'Payload has no articles. Check product checkbox for fiscalization.');
            $order->save();
            return;
        }

        $request_url = $this->build_request_url($config['base']);

        $this->add_debug($order, 'sending_request', array(
            'mode'    => $config['mode'],
            'url'     => $request_url,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => '[REDACTED]',
            ),
            'timeout' => $timeout,
        ));

        $response = wp_remote_post($request_url, array(
    'timeout' => $timeout,
    'headers' => array(
        'Content-Type'  => 'application/json',
        'Authorization' => 'Bearer ' . trim($config['token']),
    ),
    'body' => wp_json_encode($payload),
));

        if (is_wp_error($response)) {
            $this->add_debug($order, 'wp_remote_post_error', array(
                'message' => $response->get_error_message(),
            ));
            $order->update_meta_data('_kt_easypos_error', $response->get_error_message());
            $order->add_order_note('easyPos error: ' . $response->get_error_message());
            $order->save();
            return;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = wp_remote_retrieve_body($response);
        $data        = json_decode($body, true);

        $this->add_debug($order, 'response_received', array(
            'http_code' => $status_code,
            'raw_body'  => $body,
            'json_ok'   => is_array($data),
        ));

        $order->update_meta_data('_kt_easypos_mode_used', $config['mode']);
        $order->update_meta_data('_kt_easypos_http_code', $status_code);
        $order->update_meta_data('_kt_easypos_raw_response', $body);
        $order->update_meta_data('_kt_easypos_request_payload', wp_json_encode($payload));

                      if (is_array($data) && isset($data['status'])) {
            $order->update_meta_data('_kt_easypos_status', $data['status']);

            if (!empty($data['response']['nslf'])) {
                $order->update_meta_data('_kt_easypos_nslf', $data['response']['nslf']);
            }

            if (!empty($data['response']['nivf'])) {
                $order->update_meta_data('_kt_easypos_nivf', $data['response']['nivf']);
            }

            if (!empty($data['response']['link'])) {
                $clean_link = esc_url_raw($data['response']['link']);
                $order->update_meta_data('_kt_easypos_link', $clean_link);
                $order->update_meta_data('_kt_easypos_receipt_url', $clean_link);
            }

            if ((int) $data['status'] === 0) {
                $this->add_debug($order, 'fiscalization_success', array(
                    'status' => $data['status'],
                    'nslf'   => isset($data['response']['nslf']) ? $data['response']['nslf'] : '',
                    'nivf'   => isset($data['response']['nivf']) ? $data['response']['nivf'] : '',
                    'link'   => isset($data['response']['link']) ? $data['response']['link'] : '',
                ));

                $order->update_meta_data('_kt_easypos_sent', 'yes');
                $order->delete_meta_data('_kt_easypos_error');
                $order->add_order_note('easyPos fiscalization success (' . $config['mode'] . ' mode).');
            } else {
                $error_text = !empty($data['response']['text']) ? $data['response']['text'] : 'Unknown easyPos error';

                $this->add_debug($order, 'fiscalization_failed', array(
                    'status' => $data['status'],
                    'error'  => $error_text,
                    'data'   => $data,
                ));

                $order->update_meta_data('_kt_easypos_error', $error_text);
                $order->add_order_note('easyPos fiscalization failed: ' . $error_text);
            }

        } elseif (
            is_array($data) &&
            $status_code === 200 &&
            (!empty($data['iic']) || !empty($data['invoiceNumber']) || !empty($data['link']))
        ) {
            $verification_link = !empty($data['link']) ? esc_url_raw($data['link']) : '';
            $iic               = !empty($data['iic']) ? $data['iic'] : '';
            $invoice_number    = !empty($data['invoiceNumber']) ? $data['invoiceNumber'] : '';
            $order_id_remote   = !empty($data['orderId']) ? $data['orderId'] : '';
            $other_error       = !empty($data['error']['otherError']) ? $data['error']['otherError'] : '';

//             $order->update_meta_data('_kt_easypos_sent', 'yes');
//             $order->update_meta_data('_kt_easypos_status', 'accepted');
//             $order->update_meta_data('_kt_easypos_nivf', $iic);
//             $order->update_meta_data('_kt_easypos_invoice_number', $invoice_number);
//             $order->update_meta_data('_kt_easypos_remote_order_id', $order_id_remote);

			$fic = '';

			if (!empty($data['fic'])) {
				$fic = $data['fic'];
			} elseif (!empty($data['nivf'])) {
				$fic = $data['nivf'];
			} elseif (!empty($data['fiscCode'])) {
				$fic = $data['fiscCode'];
			}

			$order->update_meta_data('_kt_easypos_sent', 'yes');
			$order->update_meta_data('_kt_easypos_status', 'accepted');
			$order->update_meta_data('_kt_easypos_nslf', $iic); // NSLF = IIC
			$order->update_meta_data('_kt_easypos_nivf', $fic); // NIVF = FIC, nëse API e kthen
			$order->update_meta_data('_kt_easypos_invoice_number', $invoice_number);
			$order->update_meta_data('_kt_easypos_remote_order_id', $order_id_remote);			  

            if ($verification_link !== '') {
                $order->update_meta_data('_kt_easypos_link', $verification_link);
                $order->update_meta_data('_kt_easypos_receipt_url', $verification_link);
            }

            if ($other_error !== '') {
                $order->update_meta_data('_kt_easypos_error', $other_error);
                $order->add_order_note('easyPos accepted the invoice but returned notice: ' . $other_error);
            } else {
                $order->delete_meta_data('_kt_easypos_error');
                $order->add_order_note('easyPos fiscalization success (' . $config['mode'] . ' mode).');
            }

            $this->add_debug($order, 'fiscalization_success_alt_schema', array(
                'http_code'       => $status_code,
                'iic'             => $iic,
                'invoice_number'  => $invoice_number,
                'remote_order_id' => $order_id_remote,
                'link'            => $verification_link,
                'notice'          => $other_error,
                'data'            => $data,
            ));

        } elseif (is_array($data)) {
            $error_text = !empty($data['message']) ? $data['message'] : 'Unexpected API response';

            $this->add_debug($order, 'api_error_response', array(
                'http_code' => $status_code,
                'data'      => $data,
                'error'     => $error_text,
            ));

            $order->update_meta_data('_kt_easypos_error', $error_text);
            $order->add_order_note('easyPos API error: ' . $error_text);
        } else {
            $this->add_debug($order, 'invalid_json_response', array(
                'raw_body' => $body,
            ));

            $order->update_meta_data('_kt_easypos_error', 'Invalid JSON response from easyPos');
            $order->add_order_note('easyPos returned invalid JSON response.');
        }

        $order->save();
    } 

    public function add_order_meta_box() {
        add_meta_box(
            'kt_easypos_order_meta',
            'easyPos Fiscalization',
            array($this, 'render_order_meta_box'),
            'shop_order',
            'side',
            'default'
        );
    }

    public function render_order_meta_box($post) {
        $order = wc_get_order($post->ID);
        if (!$order || !is_a($order, 'WC_Order')) {
            echo '<p>No order found.</p>';
            return;
        }

        $sent        = $order->get_meta('_kt_easypos_sent');
        $mode_used   = $order->get_meta('_kt_easypos_mode_used');
        $status      = $order->get_meta('_kt_easypos_status');
        $nslf        = $order->get_meta('_kt_easypos_nslf');
        $nivf        = $order->get_meta('_kt_easypos_nivf');
        $link        = $order->get_meta('_kt_easypos_link');
        $receipt_url = $order->get_meta('_kt_easypos_receipt_url');
        $error       = $order->get_meta('_kt_easypos_error');
        $trace       = $order->get_meta($this->debug_meta_key, true);

        echo '<p><strong>Sent:</strong> ' . esc_html($sent ? $sent : 'no') . '</p>';
        echo '<p><strong>Mode Used:</strong> ' . esc_html((string) $mode_used) . '</p>';
        echo '<p><strong>Status:</strong> ' . esc_html((string) $status) . '</p>';
        echo '<p><strong>NSLF:</strong> ' . esc_html((string) $nslf) . '</p>';
        echo '<p><strong>NIVF:</strong> ' . esc_html((string) $nivf) . '</p>';

        if (!empty($link)) {
            echo '<p><a href="' . esc_url($link) . '" target="_blank" rel="noopener noreferrer">Open verification link</a></p>';
        }

        if (!empty($receipt_url)) {
            echo '<p><a href="' . esc_url($receipt_url) . '" target="_blank" rel="noopener noreferrer">Open receipt link</a></p>';
        }

        if (!empty($error)) {
            echo '<p><strong>Error:</strong> ' . esc_html((string) $error) . '</p>';
        }

        if ($this->should_debug()) {
            $formatted_trace = $this->format_debug_trace_for_display($trace);

            echo '<hr>';
            echo '<p><strong>Debug Trace</strong></p>';
            echo '<textarea readonly style="width:100%;min-height:260px;font-family:monospace;font-size:12px;">' . esc_textarea($formatted_trace) . '</textarea>';
        }
    }

    public function render_product_easypos_fields() {
        global $post;

        if (!$post || $post->post_type !== 'product') {
            return;
        }

        echo '<div class="options_group">';

        woocommerce_wp_checkbox(array(
            'id'          => $this->product_enabled_meta_key,
            'label'       => 'Enable easyPos fiscalization for this product',
            'description' => 'Kur aktivizohet, ky produkt do të dërgohet në easyPos gjatë porosisë.',
        ));

        echo '</div>';
    }

    public function save_product_easypos_fields($product_id) {
        $enabled = isset($_POST[$this->product_enabled_meta_key]) ? 'yes' : 'no';
        update_post_meta($product_id, $this->product_enabled_meta_key, $enabled);
    }

private function build_payload($order) {
    $articles  = array();
    $vat_code  = (string) $this->get_setting('vat_code', 'B');
    $sold_unit = (string) $this->get_setting('sold_unit', 'cope');

    $this->add_debug($order, 'build_payload_started', array(
        'product_item_count' => count($order->get_items()),
        'fee_item_count'     => count($order->get_fees()),
        'vat_code'           => $vat_code,
        'sold_unit'          => $sold_unit,
        'order_total'        => (float) $order->get_total(),
        'discount_total'     => (float) $order->get_discount_total(),
        'discount_tax'       => (float) $order->get_discount_tax(),
    ));

    /*
     * 1. Product lines
     * WooCommerce item total is already after coupon discount.
     * We add item tax so the amount matches checkout gross total.
     */
    foreach ($order->get_items() as $item_id => $item) {
        if (!is_a($item, 'WC_Order_Item_Product')) {
            $this->add_debug($order, 'order_item_skipped_non_product', array(
                'item_id' => $item_id,
                'type'    => is_object($item) ? get_class($item) : gettype($item),
            ));
            continue;
        }

        $product_id = (int) $item->get_product_id();
        $qty        = (float) $item->get_quantity();
        $enabled    = get_post_meta($product_id, $this->product_enabled_meta_key, true);

        $line_total_ex_tax  = (float) $item->get_total();
        $line_tax           = (float) $item->get_total_tax();
        $line_total_inc_tax = $line_total_ex_tax + $line_tax;

        $this->add_debug($order, 'product_item_inspected', array(
            'item_id'                 => $item_id,
            'item_name'               => $item->get_name(),
            'product_id'              => $product_id,
            'qty'                     => $qty,
            'line_total_ex_tax'       => $line_total_ex_tax,
            'line_tax'                => $line_tax,
            'line_total_inc_tax'      => $line_total_inc_tax,
            'easypos_enabled_product' => $enabled,
        ));

        if ($enabled !== 'yes') {
            $this->add_debug($order, 'product_item_skipped_disabled', array(
                'item_id'    => $item_id,
                'item_name'  => $item->get_name(),
                'product_id' => $product_id,
            ));
            continue;
        }

        if ($qty <= 0) {
            $this->add_debug($order, 'product_item_skipped_invalid_qty', array(
                'item_id' => $item_id,
                'qty'     => $qty,
            ));
            continue;
        }

        $unit_price = round($line_total_inc_tax / $qty, 2);

        $article = array(
            'articleId' => (string) $product_id,
            'vatCode'   => $vat_code,
            'name'      => $item->get_name(),
            'soldIn'    => $sold_unit,
            'price'     => $unit_price,
            'units'     => $qty,
        );

        $articles[] = $article;

        $this->add_debug($order, 'product_article_added', $article);
    }

    /*
     * 2. Fee lines
     * This includes Booking fee / service fee / gateway fee.
     * Fees are usually qty 1.
     */
    foreach ($order->get_fees() as $fee_id => $fee) {
        if (!is_a($fee, 'WC_Order_Item_Fee')) {
            continue;
        }

        $fee_total_ex_tax  = (float) $fee->get_total();
        $fee_tax           = (float) $fee->get_total_tax();
        $fee_total_inc_tax = $fee_total_ex_tax + $fee_tax;

        $this->add_debug($order, 'fee_item_inspected', array(
            'fee_id'             => $fee_id,
            'fee_name'           => $fee->get_name(),
            'fee_total_ex_tax'   => $fee_total_ex_tax,
            'fee_tax'            => $fee_tax,
            'fee_total_inc_tax'  => $fee_total_inc_tax,
        ));

        if ($fee_total_inc_tax == 0.0) {
            $this->add_debug($order, 'fee_item_skipped_zero_total', array(
                'fee_id'   => $fee_id,
                'fee_name' => $fee->get_name(),
            ));
            continue;
        }

        /*
         * Negative fees can break some fiscal APIs.
         * Coupon discounts should already be reflected in product totals,
         * so this mainly protects against custom negative fee plugins.
         */
        if ($fee_total_inc_tax < 0) {
            $this->add_debug($order, 'fee_item_skipped_negative_total', array(
                'fee_id'   => $fee_id,
                'fee_name' => $fee->get_name(),
                'amount'   => $fee_total_inc_tax,
            ));
            continue;
        }

        $fee_article = array(
            'articleId' => 'fee-' . (string) $fee_id,
            'vatCode'   => $vat_code,
            'name'      => $fee->get_name(),
            'soldIn'    => $sold_unit,
            'price'     => round($fee_total_inc_tax, 2),
            'units'     => 1,
        );

        $articles[] = $fee_article;

        $this->add_debug($order, 'fee_article_added', $fee_article);
    }

    /*
     * 3. Shipping, if ever used.
     * For ticket sales this may usually be 0, but this keeps the totals correct.
     */
    $shipping_total_inc_tax = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();

    if ($shipping_total_inc_tax > 0) {
        $shipping_article = array(
            'articleId' => 'shipping',
            'vatCode'   => $vat_code,
            'name'      => 'Shipping',
            'soldIn'    => $sold_unit,
            'price'     => round($shipping_total_inc_tax, 2),
            'units'     => 1,
        );

        $articles[] = $shipping_article;

        $this->add_debug($order, 'shipping_article_added', $shipping_article);
    }

    /*
     * 4. Calculate articles total.
     */
    $articles_total = 0.0;

    foreach ($articles as $article) {
        $articles_total += ((float) $article['price'] * (float) $article['units']);
    }

    $articles_total = round($articles_total, 2);
    $checkout_total = round((float) $order->get_total(), 2);

    /*
     * 5. If there is a small difference, add adjustment line.
     * This protects against rounding, tax display mode, or extra fee plugins.
     */
    $difference = round($checkout_total - $articles_total, 2);

    if (abs($difference) > 0 && abs($difference) <= 0.05) {
        $adjustment_article = array(
            'articleId' => 'rounding-adjustment',
            'vatCode'   => $vat_code,
            'name'      => 'Rounding adjustment',
            'soldIn'    => $sold_unit,
            'price'     => $difference,
            'units'     => 1,
        );

        $articles[] = $adjustment_article;
        $articles_total = round($articles_total + $difference, 2);

        $this->add_debug($order, 'rounding_adjustment_added', $adjustment_article);
    }

    /*
     * 6. Payment amount must match the fiscal invoice total.
     * This should now match checkout total because fees/shipping are included.
     */
    $payment_type = $this->map_payment_type($order);
    $doc_id       = $this->generate_doc_id();

    $this->add_debug($order, 'payment_type_mapped', array(
        'checkout_total'    => $checkout_total,
        'articles_total'    => $articles_total,
        'difference'        => $difference,
        'woocommerce_gate'  => (string) $order->get_payment_method(),
        'payment_type'      => $payment_type,
        'doc_id'            => $doc_id,
    ));

    return array(
        'docId'    => $doc_id,
        'articles' => $articles,
        'payment'  => array(
            array(
                'type'   => $payment_type,
                'amount' => $checkout_total,
            ),
        ),
    );
}

    private function map_payment_type($order) {
        return 'CARD';
    }

   public function render_easypos_email_data($order, $sent_to_admin, $plain_text, $email) {
    if (!$order || !is_a($order, 'WC_Order')) {
        return;
    }

    if ($sent_to_admin) {
        return;
    }

    $sent = $order->get_meta('_kt_easypos_sent');
    if ($sent !== 'yes') {
        return;
    }

    $status         = $order->get_meta('_kt_easypos_status');
    $nslf           = $order->get_meta('_kt_easypos_nslf');
    $nivf           = $order->get_meta('_kt_easypos_nivf');
    $invoice_number = $order->get_meta('_kt_easypos_invoice_number');
    $issuer_nipt    = (string) $this->get_setting('issuer_nipt', '');

   $created_date = $order->get_date_created();

$date = '';
$time = '';

if ($created_date) {
    $timestamp = $created_date->getTimestamp();
    $tirana_timezone = new DateTimeZone('Europe/Tirane');

    $date = wp_date('d.m.Y', $timestamp, $tirana_timezone);
    $time = wp_date('H:i:s', $timestamp, $tirana_timezone);
}

    if ($plain_text) {
        echo "\n====================================\n";
        echo "DETAJET FISKALE\n";
        echo "====================================\n";

        echo "NIPT i lëshuesit: " . ($issuer_nipt !== '' ? $issuer_nipt : 'Nuk është vendosur') . "\n";
        echo "Data: " . ($date !== '' ? $date : 'N/A') . "\n";
        echo "Ora: " . ($time !== '' ? $time : 'N/A') . "\n";

        if ($status !== '') {
            echo "Statusi: " . $status . "\n";
        }

        echo "NSLF: " . ($nslf !== '' ? $nslf : 'Nuk është kthyer nga API') . "\n";
        echo "NIVF: " . ($nivf !== '' ? $nivf : 'Nuk është kthyer nga API') . "\n";

        if ($invoice_number !== '') {
            echo "Numri i faturës: " . $invoice_number . "\n";
        }

        echo "\n";
        return;
    }

    echo '<div style="margin:24px 0;padding:20px;border:1px solid #e5e5e5;border-radius:8px;background:#fafafa;">';
    echo '<h2 style="margin:0 0 14px;font-size:20px;line-height:1.3;color:#111;">Detajet Fiskale</h2>';
    echo '<table cellspacing="0" cellpadding="6" style="width:100%;border-collapse:collapse;font-family:Arial,sans-serif;font-size:14px;">';

    echo '<tr>';
    echo '<td style="width:160px;"><strong>NIPT i lëshuesit</strong></td>';
    echo '<td>' . esc_html($issuer_nipt !== '' ? $issuer_nipt : 'Nuk është vendosur') . '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td><strong>Data</strong></td>';
    echo '<td>' . esc_html($date !== '' ? $date : 'N/A') . '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td><strong>Ora</strong></td>';
    echo '<td>' . esc_html($time !== '' ? $time : 'N/A') . '</td>';
    echo '</tr>';

    if ($status !== '') {
        echo '<tr>';
        echo '<td><strong>Statusi</strong></td>';
        echo '<td>' . esc_html((string) $status) . '</td>';
        echo '</tr>';
    }

    echo '<tr>';
    echo '<td><strong>NSLF</strong></td>';
    echo '<td>' . esc_html($nslf !== '' ? $nslf : 'Nuk është kthyer nga API') . '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td><strong>NIVF</strong></td>';
    echo '<td>' . esc_html($nivf !== '' ? $nivf : 'Nuk është kthyer nga API') . '</td>';
    echo '</tr>';

    if ($invoice_number !== '') {
        echo '<tr>';
        echo '<td><strong>Numri i faturës</strong></td>';
        echo '<td>' . esc_html($invoice_number) . '</td>';
        echo '</tr>';
    }

    echo '</table>';
    echo '</div>';
}
}

new KickTick_EasyPos_Demo();