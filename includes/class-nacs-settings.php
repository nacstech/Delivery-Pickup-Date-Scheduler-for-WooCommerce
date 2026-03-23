<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

class NACS_Settings
{
    private const NACS_OPTION_KEY = 'nacs_ddts_settings';
    private const NACS_CALENDAR_TOKEN_OPTION = 'nacs_ddts_calendar_feed_token';
    private const NACS_SMS_TEST_RESULT_TRANSIENT = 'nacs_ddts_sms_test_result_';
    public function NACS_init(): void
    {
        add_action('admin_menu', [$this, 'NACS_register_submenu'], 99);
        add_action('admin_init', [$this, 'NACS_register_settings']);
        add_action('init', [$this, 'NACS_handle_calendar_feed_request']);
        add_action('init', [$this, 'NACS_ensure_reminder_cron']);
        add_filter('cron_schedules', [$this, 'NACS_add_cron_schedules']);
        add_action('nacs_ddts_process_reminders', [$this, 'NACS_process_customer_reminders']);
        add_action('admin_post_nacs_export_schedules_csv', [$this, 'NACS_handle_export_schedules_csv']);
        add_action('admin_post_nacs_download_calendar_ics', [$this, 'NACS_handle_admin_ics_download']);
        add_action('admin_enqueue_scripts', [$this, 'NACS_enqueue_admin_assets']);
        add_action('wp_ajax_nacs_save_delivery_settings', [$this, 'NACS_handle_ajax_save_settings']);
        add_action('wp_ajax_nacs_send_help_email', [$this, 'NACS_handle_ajax_help_email']);
    }

    public function NACS_register_submenu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('Delivery & Pickup Date Scheduler', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            __('Delivery & Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manage_woocommerce',
            'nacs-delivery-settings',
            [$this, 'NACS_render_settings_page']
        );
    }

    public function NACS_register_settings(): void
    {
        register_setting(
            'nacs_ddts_settings_group',
            self::NACS_OPTION_KEY,
            [
                'type'              => 'array',
                'sanitize_callback' => [$this, 'NACS_sanitize_settings'],
                'default'           => $this->NACS_get_default_settings(),
            ]
        );
    }

    public function NACS_enqueue_admin_assets(string $hook): void
    {
        if ('woocommerce_page_nacs-delivery-settings' !== $hook) {
            return;
        }

        $admin_css_path = NACS_DDTS_DIR . 'assets/css/admin-settings.css';
        $admin_js_path = NACS_DDTS_DIR . 'assets/js/admin-settings.js';
        $admin_css_version = file_exists($admin_css_path) ? (string) filemtime($admin_css_path) : NACS_DDTS_VERSION;
        $admin_js_version = file_exists($admin_js_path) ? (string) filemtime($admin_js_path) : NACS_DDTS_VERSION;

        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_script('jquery-tiptip');
        wp_enqueue_media();

        if (wp_style_is('woocommerce_admin_styles', 'registered')) {
            wp_enqueue_style('woocommerce_admin_styles');
        }

        wp_enqueue_style(
            'nacs-ddts-admin',
            NACS_DDTS_URL . 'assets/css/admin-settings.css',
            [],
            $admin_css_version
        );

        $admin_js_deps = ['jquery', 'jquery-tiptip'];

        wp_enqueue_script(
            'nacs-ddts-admin',
            NACS_DDTS_URL . 'assets/js/admin-settings.js',
            $admin_js_deps,
            $admin_js_version,
            true
        );

        wp_localize_script(
            'nacs-ddts-admin',
            'NACSDDTSAdmin',
            [
                'ajaxUrl'     => admin_url('admin-ajax.php'),
                'nonce'       => wp_create_nonce('nacs_ddts_save_settings'),
                'helpNonce'   => wp_create_nonce('nacs_ddts_help_email'),
                'rowTemplate' => $this->NACS_get_row_template(esc_attr(self::NACS_OPTION_KEY)),
                'messages'    => [
                    'saving' => __('Saving...', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'  => __('Unable to save settings.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                ],
                'helpMessages' => [
                    'sending' => __('Sending...', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'success' => __('Your message has been sent successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'   => __('Unable to send your message right now.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                ],
            ]
        );
    }

    public function NACS_handle_ajax_save_settings(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 403);
        }

        check_ajax_referer('nacs_ddts_save_settings', 'nonce');

        $active_tab = isset($_POST['active_tab']) ? sanitize_key(wp_unslash($_POST['active_tab'])) : '';
        if ('' === $active_tab) {
            $active_tab = 'delivery-settings';
        }

        $payload = isset($_POST['nacs_settings_payload']) ? sanitize_text_field(wp_unslash($_POST['nacs_settings_payload'])) : '';
        $raw_settings = [];
        if ('' !== $payload) {
            $decoded_payload = base64_decode($payload, true);
            if (is_string($decoded_payload) && '' !== $decoded_payload) {
                $parsed_form = [];
                parse_str($decoded_payload, $parsed_form);
                if (is_array($parsed_form)) {
                    $parsed_settings = $parsed_form[self::NACS_OPTION_KEY] ?? [];
                    if (is_array($parsed_settings)) {
                        $raw_settings = map_deep(
                            $parsed_settings,
                            static function ($item): string {
                                return is_scalar($item) ? self::NACS_filter_input_text_value((string) $item) : '';
                            }
                        );
                    }
                }
            }
        }

        $current_settings = $this->NACS_get_settings();
        $raw_settings = $this->NACS_merge_settings_by_active_tab($raw_settings, $current_settings, $active_tab);

        $sanitized = $this->NACS_sanitize_settings($raw_settings);
        update_option(self::NACS_OPTION_KEY, $sanitized);

        wp_send_json_success(['message' => __('Settings saved successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler')]);
    }

    public function NACS_handle_ajax_help_email(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 403);
        }

        check_ajax_referer('nacs_ddts_help_email', 'nonce');

        $subject = isset($_POST['subject']) ? sanitize_text_field(wp_unslash($_POST['subject'])) : '';
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $message = isset($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';

        if ('' === trim($subject) || '' === trim($email) || '' === trim($message)) {
            wp_send_json_error(['message' => __('Subject, email, and message are required.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 400);
        }

        if (! is_email($email)) {
            wp_send_json_error(['message' => __('Please enter a valid email address.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 400);
        }

        $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $site_url = home_url('/');
        $wc_version = defined('WC_VERSION') ? (string) WC_VERSION : 'N/A';

        $mail_subject = sprintf('[NACS DDTS Help] %s', $subject);
        $mail_body = "A new help request was submitted from Delivery & Pickup Date Scheduler for WooCommerce.\n\n";
        $mail_body .= "Site: {$site_name}\n";
        $mail_body .= "Site URL: {$site_url}\n";
        $mail_body .= "WordPress Version: " . get_bloginfo('version') . "\n";
        $mail_body .= "WooCommerce Version: {$wc_version}\n\n";
        $mail_body .= "Sender Email: {$email}\n";
        $mail_body .= "Subject: {$subject}\n\n";
        $mail_body .= "Message:\n{$message}\n";

        $headers = [
            'Content-Type: text/plain; charset=UTF-8',
            'Reply-To: ' . $email,
        ];

        $mail_sent = wp_mail('info@nacstech.in', $mail_subject, $mail_body, $headers);

        if (! $mail_sent) {
            wp_send_json_error(['message' => __('Unable to send your message by email. Please check WordPress mail/SMTP configuration.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 500);
        }

        wp_send_json_success(['message' => __('Your message has been sent to info@nacstech.in.', 'nacstech-delivery-and-pickup-date-time-scheduler')]);
    }

    /**
     * @param array<string, array<string, int|string>> $schedules
     * @return array<string, array<string, int|string>>
     */
    public function NACS_add_cron_schedules(array $schedules): array
    {
        if (! isset($schedules['nacs_fifteen_minutes'])) {
            $schedules['nacs_fifteen_minutes'] = [
                'interval' => 15 * MINUTE_IN_SECONDS,
                'display' => __('Every 15 Minutes (NACS DDTS)', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            ];
        }

        return $schedules;
    }

    public function NACS_ensure_reminder_cron(): void
    {
        if (! wp_next_scheduled('nacs_ddts_process_reminders')) {
            wp_schedule_event(time() + (5 * MINUTE_IN_SECONDS), 'nacs_fifteen_minutes', 'nacs_ddts_process_reminders');
        }
    }

    public function NACS_process_customer_reminders(): void
    {
        if (! function_exists('wc_get_orders')) {
            return;
        }

        $email_templates = array_values(
            array_filter(
                $this->NACS_get_reminder_templates(),
                static function (array $template): bool {
                    return 'yes' === (string) ($template['status'] ?? '');
                }
            )
        );
        $sms_templates = array_values(
            array_filter(
                $this->NACS_get_sms_templates(),
                static function (array $template): bool {
                    return 'yes' === (string) ($template['status'] ?? '');
                }
            )
        );
        $run_sms_auto = $this->NACS_is_sms_auto_notifications_enabled() && $this->NACS_is_sms_notifications_enabled();
        if (empty($email_templates) && (! $run_sms_auto || empty($sms_templates))) {
            return;
        }

        $window_templates = $email_templates;
        if ($run_sms_auto && ! empty($sms_templates)) {
            $window_templates = array_merge($window_templates, $sms_templates);
        }

        $window = $this->NACS_get_reminder_scan_window($window_templates);
        $orders = $this->NACS_get_filtered_scheduled_orders(
            [
                'from' => $window['from'],
                'to' => $window['to'],
                'type' => 'all',
                'status' => 'all',
                'category_id' => 0,
                'shipping_method' => 'all',
            ]
        );
        if (empty($orders)) {
            return;
        }

        $now = current_time('timestamp');
        $run_window = (15 * MINUTE_IN_SECONDS) + 90;

        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }
            if (! in_array((string) $order->get_status(), ['pending', 'processing', 'on-hold', 'completed'], true)) {
                continue;
            }
            $recipient = $this->NACS_get_order_recipient_email($order);
            $phone = $this->NACS_get_order_recipient_phone($order);
            $schedule_ts = $this->NACS_get_order_schedule_timestamp($order);
            if ($schedule_ts <= 0) {
                continue;
            }

            foreach ($email_templates as $template) {
                $meta_key = $this->NACS_get_reminder_sent_meta_key((string) $template['id']);
                $already_sent = (string) $order->get_meta($meta_key, true);
                if ('' !== $already_sent) {
                    continue;
                }
                if (! is_email($recipient)) {
                    continue;
                }

                $offset_seconds = $this->NACS_get_template_offset_seconds($template);
                $order_type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
                if (! in_array($order_type, ['delivery', 'pickup'], true)) {
                    $order_type = 'delivery';
                }
                $target_type = $this->NACS_get_trigger_timing_target_type((string) ($template['trigger_timing'] ?? 'before_delivery'));
                if ($target_type !== $order_type) {
                    continue;
                }
                $trigger_ts = $this->NACS_is_trigger_timing_after((string) ($template['trigger_timing'] ?? 'before_delivery')) ? $schedule_ts + $offset_seconds : $schedule_ts - $offset_seconds;
                if ($trigger_ts > $now || $trigger_ts < ($now - $run_window)) {
                    continue;
                }

                $subject = $this->NACS_replace_reminder_tags((string) $template['email_subject'], $order);
                $heading = $this->NACS_replace_reminder_tags((string) $template['email_heading'], $order);
                $content = $this->NACS_replace_reminder_tags((string) $template['email_content'], $order);
                $message = '<h2>' . esc_html($heading) . '</h2>' . wpautop($content);
                $headers = ['Content-Type: text/html; charset=UTF-8'];
                $email_sent = wp_mail($recipient, $subject, $message, $headers);
                if ($email_sent) {
                    $order->update_meta_data($meta_key, gmdate('c'));
                    $order->save();
                }
            }

            if (! $run_sms_auto || empty($sms_templates) || '' === trim($phone)) {
                continue;
            }

            foreach ($sms_templates as $template) {
                $meta_key = $this->NACS_get_sms_sent_meta_key((string) $template['id']);
                $already_sent = (string) $order->get_meta($meta_key, true);
                if ('' !== $already_sent) {
                    continue;
                }

                $offset_seconds = $this->NACS_get_template_offset_seconds($template);
                $order_type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
                if (! in_array($order_type, ['delivery', 'pickup'], true)) {
                    $order_type = 'delivery';
                }
                $target_type = $this->NACS_get_trigger_timing_target_type((string) ($template['trigger_timing'] ?? 'before_delivery'));
                if ($target_type !== $order_type) {
                    continue;
                }
                $trigger_ts = $this->NACS_is_trigger_timing_after((string) ($template['trigger_timing'] ?? 'before_delivery')) ? $schedule_ts + $offset_seconds : $schedule_ts - $offset_seconds;
                if ($trigger_ts > $now || $trigger_ts < ($now - $run_window)) {
                    continue;
                }

                $sms_text = $this->NACS_replace_reminder_tags((string) $template['sms_content'], $order);
                $sms_sent = $this->NACS_send_generic_sms($phone, wp_strip_all_tags($sms_text));
                if ($sms_sent) {
                    $order->update_meta_data($meta_key, gmdate('c'));
                    $order->save();
                }
            }
        }
    }

    /**
     * @param mixed[] $input
     *
     * @return mixed[]
     */
    public function NACS_sanitize_settings(array $input): array
    {
        $defaults = $this->NACS_get_default_settings();

        $enabled = $this->NACS_sanitize_checkbox_value($input['enabled'] ?? '');
        $pickup_enabled = $this->NACS_sanitize_checkbox_value($input['pickup_enabled'] ?? '');
        $cutoff_raw = isset($input['cutoff_time']) ? (string) $input['cutoff_time'] : $defaults['cutoff_time'];
        $delivery_daywise_cutoff_raw = $input['delivery_daywise_cutoff'] ?? $defaults['delivery_daywise_cutoff'];
        $pickup_daywise_cutoff_raw = $input['pickup_daywise_cutoff'] ?? $defaults['pickup_daywise_cutoff'];
        $holidays_raw = $input['holidays'] ?? $defaults['holidays'];
        $pickup_holidays_raw = $input['pickup_holidays'] ?? $defaults['pickup_holidays'];
        $slot_rows_raw = $input['slot_rows'] ?? [];
        $delivery_date_format = isset($input['delivery_date_format']) ? sanitize_text_field((string) $input['delivery_date_format']) : $defaults['delivery_date_format'];
        $delivery_date_label = isset($input['delivery_date_label']) ? sanitize_text_field((string) $input['delivery_date_label']) : $defaults['delivery_date_label'];
        $delivery_time_label = isset($input['delivery_time_label']) ? sanitize_text_field((string) $input['delivery_time_label']) : $defaults['delivery_time_label'];
        $delivery_display_pages = isset($input['delivery_display_pages']) ? sanitize_key((string) $input['delivery_display_pages']) : $defaults['delivery_display_pages'];
        $slot_fee_label = isset($input['slot_fee_label']) ? sanitize_text_field((string) $input['slot_fee_label']) : $defaults['slot_fee_label'];
        $slot_discount_label = isset($input['slot_discount_label']) ? sanitize_text_field((string) $input['slot_discount_label']) : $defaults['slot_discount_label'];
        $delivery_date_required = $this->NACS_sanitize_checkbox_value($input['delivery_date_required'] ?? '');
        $delivery_time_required = $this->NACS_sanitize_checkbox_value($input['delivery_time_required'] ?? '');
        $delivery_instruction_enabled = $this->NACS_sanitize_checkbox_value($input['delivery_instruction_enabled'] ?? '');
        $delivery_instruction_label = isset($input['delivery_instruction_label']) ? sanitize_text_field((string) $input['delivery_instruction_label']) : $defaults['delivery_instruction_label'];
        $delivery_instruction_required = $this->NACS_sanitize_checkbox_value($input['delivery_instruction_required'] ?? '');
        $show_schedule_heading = $this->NACS_sanitize_checkbox_value($input['show_schedule_heading'] ?? '');
        $schedule_heading_text = isset($input['schedule_heading_text']) ? sanitize_text_field((string) $input['schedule_heading_text']) : $defaults['schedule_heading_text'];
        $show_pickup_schedule_heading = $this->NACS_sanitize_checkbox_value($input['show_pickup_schedule_heading'] ?? '');
        $pickup_schedule_heading_text = isset($input['pickup_schedule_heading_text']) ? sanitize_text_field((string) $input['pickup_schedule_heading_text']) : $defaults['pickup_schedule_heading_text'];
        $pickup_date_label = isset($input['pickup_date_label']) ? sanitize_text_field((string) $input['pickup_date_label']) : $defaults['pickup_date_label'];
        $pickup_time_label = isset($input['pickup_time_label']) ? sanitize_text_field((string) $input['pickup_time_label']) : $defaults['pickup_time_label'];
        $pickup_display_pages = isset($input['pickup_display_pages']) ? sanitize_key((string) $input['pickup_display_pages']) : $defaults['pickup_display_pages'];
        $pickup_slot_fee_label = isset($input['pickup_slot_fee_label']) ? sanitize_text_field((string) $input['pickup_slot_fee_label']) : $defaults['pickup_slot_fee_label'];
        $pickup_slot_discount_label = isset($input['pickup_slot_discount_label']) ? sanitize_text_field((string) $input['pickup_slot_discount_label']) : $defaults['pickup_slot_discount_label'];
        $pickup_date_required = $this->NACS_sanitize_checkbox_value($input['pickup_date_required'] ?? '');
        $pickup_time_required = $this->NACS_sanitize_checkbox_value($input['pickup_time_required'] ?? '');
        $pickup_instruction_enabled = $this->NACS_sanitize_checkbox_value($input['pickup_instruction_enabled'] ?? '');
        $pickup_instruction_label = isset($input['pickup_instruction_label']) ? sanitize_text_field((string) $input['pickup_instruction_label']) : $defaults['pickup_instruction_label'];
        $pickup_instruction_required = $this->NACS_sanitize_checkbox_value($input['pickup_instruction_required'] ?? '');
        $schedule_type_label = isset($input['schedule_type_label']) ? sanitize_text_field((string) $input['schedule_type_label']) : $defaults['schedule_type_label'];
        $advanced_rules_enabled = $this->NACS_sanitize_checkbox_value($input['advanced_rules_enabled'] ?? '');
        $delivery_lead_days = isset($input['delivery_lead_days']) ? absint($input['delivery_lead_days']) : (int) $defaults['delivery_lead_days'];
        $delivery_max_days = isset($input['delivery_max_days']) ? absint($input['delivery_max_days']) : (int) $defaults['delivery_max_days'];
        $pickup_lead_days = isset($input['pickup_lead_days']) ? absint($input['pickup_lead_days']) : (int) $defaults['pickup_lead_days'];
        $pickup_max_days = isset($input['pickup_max_days']) ? absint($input['pickup_max_days']) : (int) $defaults['pickup_max_days'];
        $delivery_recurring_holiday_days = $this->NACS_sanitize_weekday_list($input['delivery_recurring_holiday_days'] ?? []);
        $pickup_recurring_holiday_days = $this->NACS_sanitize_weekday_list($input['pickup_recurring_holiday_days'] ?? []);
        $delivery_allowed_shipping_methods = $this->NACS_sanitize_shipping_method_list($input['delivery_allowed_shipping_methods'] ?? []);
        $pickup_allowed_shipping_methods = $this->NACS_sanitize_shipping_method_list($input['pickup_allowed_shipping_methods'] ?? []);
        $delivery_allowed_zones = $this->NACS_sanitize_zone_id_list($input['delivery_allowed_zones'] ?? []);
        $pickup_allowed_zones = $this->NACS_sanitize_zone_id_list($input['pickup_allowed_zones'] ?? []);
        $delivery_blackout_ranges = $this->NACS_sanitize_blackout_ranges($input['delivery_blackout_ranges'] ?? []);
        $pickup_blackout_ranges = $this->NACS_sanitize_blackout_ranges($input['pickup_blackout_ranges'] ?? []);
        $delivery_rule_product_ids = $this->NACS_sanitize_id_list($input['delivery_rule_product_ids'] ?? []);
        $pickup_rule_product_ids = $this->NACS_sanitize_id_list($input['pickup_rule_product_ids'] ?? []);
        $delivery_rule_category_ids = $this->NACS_sanitize_id_list($input['delivery_rule_category_ids'] ?? []);
        $pickup_rule_category_ids = $this->NACS_sanitize_id_list($input['pickup_rule_category_ids'] ?? []);
        $customer_reschedule_enabled = $this->NACS_sanitize_checkbox_value($input['customer_reschedule_enabled'] ?? '');
        $customer_reschedule_statuses = $this->NACS_sanitize_reschedule_status_list($input['customer_reschedule_statuses'] ?? []);
        $reschedule_pricing_mode = sanitize_key((string) ($input['reschedule_pricing_mode'] ?? $defaults['reschedule_pricing_mode']));
        $reminder_templates = $this->NACS_sanitize_reminder_templates($input['reminder_templates'] ?? $defaults['reminder_templates']);
        $sms_templates = $this->NACS_sanitize_sms_templates($input['sms_templates'] ?? $defaults['sms_templates']);
        $admin_reminder_enabled = $this->NACS_sanitize_checkbox_value($input['admin_reminder_enabled'] ?? '');
        $admin_reminder_include_same_day = $this->NACS_sanitize_checkbox_value($input['admin_reminder_include_same_day'] ?? '');
        $manual_reminder_subject = isset($input['manual_reminder_subject']) ? sanitize_text_field((string) $input['manual_reminder_subject']) : $defaults['manual_reminder_subject'];
        $manual_reminder_message = isset($input['manual_reminder_message']) ? wp_kses_post((string) $input['manual_reminder_message']) : $defaults['manual_reminder_message'];
        $sms_notifications_enabled = $this->NACS_sanitize_checkbox_value($input['sms_notifications_enabled'] ?? '');
        $sms_auto_notifications_enabled = $this->NACS_sanitize_checkbox_value($input['sms_auto_notifications_enabled'] ?? '');
        $sms_gateway_method = sanitize_key((string) ($input['sms_gateway_method'] ?? $defaults['sms_gateway_method']));
        $sms_gateway_url = esc_url_raw((string) ($input['sms_gateway_url'] ?? $defaults['sms_gateway_url']));
        $sms_gateway_headers = isset($input['sms_gateway_headers']) ? sanitize_textarea_field((string) $input['sms_gateway_headers']) : $defaults['sms_gateway_headers'];
        $sms_gateway_query_template = isset($input['sms_gateway_query_template']) ? sanitize_text_field((string) $input['sms_gateway_query_template']) : $defaults['sms_gateway_query_template'];
        $sms_gateway_body_template = isset($input['sms_gateway_body_template']) ? sanitize_textarea_field((string) $input['sms_gateway_body_template']) : $defaults['sms_gateway_body_template'];
        $sms_success_keyword = isset($input['sms_success_keyword']) ? sanitize_text_field((string) $input['sms_success_keyword']) : $defaults['sms_success_keyword'];
        $sms_phone_placeholder = isset($input['sms_phone_placeholder']) ? sanitize_key((string) $input['sms_phone_placeholder']) : $defaults['sms_phone_placeholder'];
        $sms_message_placeholder = isset($input['sms_message_placeholder']) ? sanitize_key((string) $input['sms_message_placeholder']) : $defaults['sms_message_placeholder'];
        if (! in_array($reschedule_pricing_mode, ['keep', 'recalculate'], true)) {
            $reschedule_pricing_mode = (string) $defaults['reschedule_pricing_mode'];
        }
        if (! in_array($sms_gateway_method, ['post', 'get'], true)) {
            $sms_gateway_method = 'post';
        }
        if ('' === trim($sms_phone_placeholder)) {
            $sms_phone_placeholder = (string) $defaults['sms_phone_placeholder'];
        }
        if ('' === trim($sms_message_placeholder)) {
            $sms_message_placeholder = (string) $defaults['sms_message_placeholder'];
        }

        $slot_rows = $this->NACS_sanitize_slot_rows($slot_rows_raw);
        if (empty($slot_rows)) {
            $slot_rows = $defaults['slot_rows'];
        }
        $delivery_daywise_cutoff = $this->NACS_sanitize_daywise_cutoff($delivery_daywise_cutoff_raw);
        $pickup_daywise_cutoff = $this->NACS_sanitize_daywise_cutoff($pickup_daywise_cutoff_raw);

        $cutoff_time = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $cutoff_raw) ? $cutoff_raw : $defaults['cutoff_time'];
        $allowed_formats = $this->NACS_get_delivery_date_formats();
        if (! isset($allowed_formats[$delivery_date_format])) {
            $delivery_date_format = $defaults['delivery_date_format'];
        }
        if (! in_array($delivery_display_pages, ['checkout', 'cart', 'both'], true)) {
            $delivery_display_pages = (string) $defaults['delivery_display_pages'];
        }
        if (! in_array($pickup_display_pages, ['checkout', 'cart', 'both'], true)) {
            $pickup_display_pages = (string) $defaults['pickup_display_pages'];
        }
        if ('' === trim($delivery_date_label)) {
            $delivery_date_label = $defaults['delivery_date_label'];
        }
        if ('' === trim($delivery_time_label)) {
            $delivery_time_label = $defaults['delivery_time_label'];
        }
        if ('' === trim($slot_fee_label)) {
            $slot_fee_label = $defaults['slot_fee_label'];
        }
        if ('' === trim($slot_discount_label)) {
            $slot_discount_label = $defaults['slot_discount_label'];
        }
        if ('' === trim($delivery_instruction_label)) {
            $delivery_instruction_label = $defaults['delivery_instruction_label'];
        }
        if ('' === trim($schedule_heading_text)) {
            $schedule_heading_text = $defaults['schedule_heading_text'];
        }
        if ('' === trim($pickup_schedule_heading_text)) {
            $pickup_schedule_heading_text = $defaults['pickup_schedule_heading_text'];
        }
        if ('' === trim($pickup_date_label)) {
            $pickup_date_label = $defaults['pickup_date_label'];
        }
        if ('' === trim($pickup_time_label)) {
            $pickup_time_label = $defaults['pickup_time_label'];
        }
        if ('' === trim($pickup_slot_fee_label)) {
            $pickup_slot_fee_label = $defaults['pickup_slot_fee_label'];
        }
        if ('' === trim($pickup_slot_discount_label)) {
            $pickup_slot_discount_label = $defaults['pickup_slot_discount_label'];
        }
        if ('' === trim($pickup_instruction_label)) {
            $pickup_instruction_label = $defaults['pickup_instruction_label'];
        }
        if ('' === trim($schedule_type_label)) {
            $schedule_type_label = $defaults['schedule_type_label'];
        }
        if ('' === trim($manual_reminder_subject)) {
            $manual_reminder_subject = $defaults['manual_reminder_subject'];
        }
        if ('' === trim(wp_strip_all_tags($manual_reminder_message))) {
            $manual_reminder_message = $defaults['manual_reminder_message'];
        }

        $holidays = $this->NACS_normalize_holidays($holidays_raw);
        $pickup_holidays = $this->NACS_normalize_holidays($pickup_holidays_raw);
        $delivery_max_days = max(1, $delivery_max_days);
        $pickup_max_days = max(1, $pickup_max_days);
        $delivery_lead_days = min($delivery_lead_days, $delivery_max_days);
        $pickup_lead_days = min($pickup_lead_days, $pickup_max_days);

        return [
            'enabled'     => $enabled,
            'pickup_enabled' => $pickup_enabled,
            'slot_rows'   => $slot_rows,
            'cutoff_time' => $cutoff_time,
            'delivery_daywise_cutoff' => $delivery_daywise_cutoff,
            'pickup_daywise_cutoff' => $pickup_daywise_cutoff,
            'holidays'    => implode("\n", $holidays),
            'delivery_date_format' => $delivery_date_format,
            'delivery_date_label' => $delivery_date_label,
            'delivery_time_label' => $delivery_time_label,
            'delivery_display_pages' => $delivery_display_pages,
            'slot_fee_label' => $slot_fee_label,
            'slot_discount_label' => $slot_discount_label,
            'delivery_date_required' => $delivery_date_required,
            'delivery_time_required' => $delivery_time_required,
            'delivery_instruction_enabled' => $delivery_instruction_enabled,
            'delivery_instruction_label' => $delivery_instruction_label,
            'delivery_instruction_required' => $delivery_instruction_required,
            'show_schedule_heading' => $show_schedule_heading,
            'schedule_heading_text' => $schedule_heading_text,
            'show_pickup_schedule_heading' => $show_pickup_schedule_heading,
            'pickup_schedule_heading_text' => $pickup_schedule_heading_text,
            'pickup_date_label' => $pickup_date_label,
            'pickup_time_label' => $pickup_time_label,
            'pickup_display_pages' => $pickup_display_pages,
            'pickup_slot_fee_label' => $pickup_slot_fee_label,
            'pickup_slot_discount_label' => $pickup_slot_discount_label,
            'pickup_date_required' => $pickup_date_required,
            'pickup_time_required' => $pickup_time_required,
            'pickup_instruction_enabled' => $pickup_instruction_enabled,
            'pickup_instruction_label' => $pickup_instruction_label,
            'pickup_instruction_required' => $pickup_instruction_required,
            'schedule_type_label' => $schedule_type_label,
            'pickup_holidays' => implode("\n", $pickup_holidays),
            'advanced_rules_enabled' => $advanced_rules_enabled,
            'delivery_lead_days' => $delivery_lead_days,
            'delivery_max_days' => $delivery_max_days,
            'pickup_lead_days' => $pickup_lead_days,
            'pickup_max_days' => $pickup_max_days,
            'delivery_recurring_holiday_days' => $delivery_recurring_holiday_days,
            'pickup_recurring_holiday_days' => $pickup_recurring_holiday_days,
            'delivery_allowed_shipping_methods' => $delivery_allowed_shipping_methods,
            'pickup_allowed_shipping_methods' => $pickup_allowed_shipping_methods,
            'delivery_allowed_zones' => $delivery_allowed_zones,
            'pickup_allowed_zones' => $pickup_allowed_zones,
            'delivery_blackout_ranges' => $delivery_blackout_ranges,
            'pickup_blackout_ranges' => $pickup_blackout_ranges,
            'delivery_rule_product_ids' => $delivery_rule_product_ids,
            'pickup_rule_product_ids' => $pickup_rule_product_ids,
            'delivery_rule_category_ids' => $delivery_rule_category_ids,
            'pickup_rule_category_ids' => $pickup_rule_category_ids,
            'customer_reschedule_enabled' => $customer_reschedule_enabled,
            'customer_reschedule_statuses' => $customer_reschedule_statuses,
            'reschedule_pricing_mode' => $reschedule_pricing_mode,
            'reminder_templates' => $reminder_templates,
            'sms_templates' => $sms_templates,
            'admin_reminder_enabled' => $admin_reminder_enabled,
            'admin_reminder_include_same_day' => $admin_reminder_include_same_day,
            'manual_reminder_subject' => $manual_reminder_subject,
            'manual_reminder_message' => $manual_reminder_message,
            'sms_notifications_enabled' => $sms_notifications_enabled,
            'sms_auto_notifications_enabled' => $sms_auto_notifications_enabled,
            'sms_gateway_method' => $sms_gateway_method,
            'sms_gateway_url' => $sms_gateway_url,
            'sms_gateway_headers' => $sms_gateway_headers,
            'sms_gateway_query_template' => $sms_gateway_query_template,
            'sms_gateway_body_template' => $sms_gateway_body_template,
            'sms_success_keyword' => $sms_success_keyword,
            'sms_phone_placeholder' => $sms_phone_placeholder,
            'sms_message_placeholder' => $sms_message_placeholder,
        ];
    }

    public function NACS_render_settings_page(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $this->NACS_handle_non_ajax_save();
        $this->NACS_handle_calendar_sync_actions();
        $this->NACS_handle_reminders_actions();

        $view_tab = '';
        $saved_notice = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
            $view_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
            $saved_notice = isset($_GET['nacs_saved']) ? sanitize_text_field(wp_unslash($_GET['nacs_saved'])) : '';
        }

        if ('slots' === $view_tab) {
            $redirect_url = add_query_arg(
                [
                    'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                    'tab'  => 'time-slots',
                ],
                admin_url('admin.php')
            );
            wp_safe_redirect($redirect_url);
            exit;
        }
        if ('advanced-rules' === $view_tab) {
            $redirect_url = add_query_arg(
                [
                    'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                    'tab'  => 'delivery-settings',
                ],
                admin_url('admin.php')
            );
            wp_safe_redirect($redirect_url);
            exit;
        }

        $active_tab = $this->NACS_get_active_tab();
        $tabs = $this->NACS_get_tabs();

        echo '<div class="wrap nacs-ddts-settings-wrap">';
        echo '<h1>' . esc_html__('Delivery & Pickup Date Scheduler', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h1>';
        echo '<p>' . esc_html__('Configure delivery/pickup schedule type, slots, cut-off time, and holiday dates.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        if ('1' === $saved_notice) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p></div>';
        }

        echo '<h2 class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            $url = add_query_arg(
                [
                    'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                    'tab'  => $key,
                ],
                admin_url('admin.php')
            );

            $class = 'nav-tab' . ($key === $active_tab ? ' nav-tab-active' : '');
            printf('<a href="%1$s" class="%2$s">%3$s</a>', esc_url($url), esc_attr($class), esc_html($label));
        }
        echo '</h2>';

        $is_save_tab = ! in_array($active_tab, $this->NACS_get_no_save_tabs(), true);

        if ($is_save_tab) {
            echo '<form id="nacs-ddts-settings-form" method="post" data-nacs-use-ajax="0">';
            wp_nonce_field('nacs_ddts_settings_form', 'nacs_ddts_settings_form_nonce');
            printf('<input type="hidden" id="nacs_active_tab" name="nacs_active_tab" value="%s" />', esc_attr($active_tab));
            echo '<input type="hidden" id="nacs_settings_payload" name="nacs_settings_payload" value="" />';
        }

        echo '<div class="nacs-ddts-tab-panel">';
        if ('delivery-settings' === $active_tab) {
            $this->NACS_render_delivery_settings_tab();
        } elseif ('pickup-settings' === $active_tab) {
            $this->NACS_render_pickup_settings_tab();
        } elseif ('time-slots' === $active_tab) {
            $this->NACS_render_slots_tab();
        } elseif ('holidays' === $active_tab) {
            $this->NACS_render_holidays_tab();
        } elseif ('help' === $active_tab) {
            $this->NACS_render_help_tab();
        } elseif ('calendar-sync' === $active_tab) {
            $this->NACS_render_calendar_sync_tab();
        } elseif ('analytics' === $active_tab) {
            $this->NACS_render_analytics_tab();
        } elseif ('exports' === $active_tab) {
            $this->NACS_render_exports_tab();
        } elseif ('reminders' === $active_tab) {
            $this->NACS_render_reminders_tab();
        } else {
            $this->NACS_render_documentation_tab();
        }
        echo '</div>';

        if ($is_save_tab) {
            echo '<p class="submit">';
            echo '<button type="submit" class="button button-primary" id="nacs-ddts-save-btn">' . esc_html__('Save Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button> ';
            echo '<span class="spinner" id="nacs-ddts-save-spinner"></span>';
            echo '</p>';
            echo '<div id="nacs-ddts-save-notice" class="notice" style="display:none;"><p></p></div>';
            echo '</form>';
        }
        echo '</div>';
    }

    private function NACS_handle_non_ajax_save(): void
    {
        if ('POST' !== strtoupper($this->NACS_get_server_scalar('REQUEST_METHOD'))) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = isset($_POST['nacs_ddts_settings_form_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_ddts_settings_form_nonce'])) : '';
        if ('' === $nonce) {
            return;
        }
        if (! wp_verify_nonce($nonce, 'nacs_ddts_settings_form')) {
            return;
        }

        $active_tab = isset($_POST['nacs_active_tab']) ? sanitize_key(wp_unslash($_POST['nacs_active_tab'])) : '';
        if ('' === $active_tab) {
            $active_tab = 'delivery-settings';
        }
        if (in_array($active_tab, $this->NACS_get_no_save_tabs(), true)) {
            return;
        }

        $payload = isset($_POST['nacs_settings_payload']) ? sanitize_text_field(wp_unslash($_POST['nacs_settings_payload'])) : '';
        $raw_settings = [];
        if ('' !== $payload) {
            $decoded_payload = base64_decode($payload, true);
            if (is_string($decoded_payload) && '' !== $decoded_payload) {
                $parsed_form = [];
                parse_str($decoded_payload, $parsed_form);
                if (is_array($parsed_form)) {
                    $parsed_settings = $parsed_form[self::NACS_OPTION_KEY] ?? [];
                    if (is_array($parsed_settings)) {
                        $raw_settings = map_deep(
                            $parsed_settings,
                            static function ($item): string {
                                return is_scalar($item) ? self::NACS_filter_input_text_value((string) $item) : '';
                            }
                        );
                    }
                }
            }
        }
        $current_settings = $this->NACS_get_settings();
        $raw_settings = $this->NACS_merge_settings_by_active_tab($raw_settings, $current_settings, $active_tab);

        $sanitized = $this->NACS_sanitize_settings($raw_settings);
        update_option(self::NACS_OPTION_KEY, $sanitized);

        $redirect_url = add_query_arg(
            [
                'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                'tab' => $active_tab,
                'nacs_saved' => '1',
            ],
            admin_url('admin.php')
        );
        wp_safe_redirect($redirect_url);
        exit;
    }

    private function NACS_handle_calendar_sync_actions(): void
    {
        if ('POST' !== strtoupper($this->NACS_get_server_scalar('REQUEST_METHOD'))) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = isset($_POST['nacs_calendar_sync_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_calendar_sync_nonce'])) : '';
        if ('' === $nonce) {
            return;
        }
        if (! wp_verify_nonce($nonce, 'nacs_calendar_sync_action')) {
            return;
        }

        $action = isset($_POST['nacs_calendar_sync_action']) ? sanitize_key(wp_unslash($_POST['nacs_calendar_sync_action'])) : '';
        if ('regenerate-token' !== $action) {
            return;
        }

        update_option(self::NACS_CALENDAR_TOKEN_OPTION, $this->NACS_generate_calendar_feed_token(), false);
        $redirect_url = add_query_arg(
            [
                'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                'tab' => 'calendar-sync',
                'nacs_token_regenerated' => '1',
            ],
            admin_url('admin.php')
        );
        wp_safe_redirect($redirect_url);
        exit;
    }

    private function NACS_handle_reminders_actions(): void
    {
        if ('POST' !== strtoupper($this->NACS_get_server_scalar('REQUEST_METHOD'))) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = isset($_POST['nacs_ddts_reminders_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_ddts_reminders_nonce'])) : '';
        if ('' === $nonce) {
            return;
        }
        if (! wp_verify_nonce($nonce, 'nacs_ddts_reminders_action')) {
            return;
        }

        $action = isset($_POST['nacs_reminder_action']) ? sanitize_key(wp_unslash($_POST['nacs_reminder_action'])) : '';
        if ('' === $action) {
            return;
        }

        $settings = $this->NACS_get_settings();
        $reminder_tab = isset($_POST['nacs_reminder_tab']) ? sanitize_key(wp_unslash($_POST['nacs_reminder_tab'])) : '';
        if (! in_array($reminder_tab, ['customer-templates', 'sms-templates', 'admin-reminder', 'sms-gateway', 'manual-reminder'], true)) {
            $reminder_tab = 'customer-templates';
        }

        if ('save_template' === $action) {
            $template_id = isset($_POST['template_id']) ? sanitize_text_field(wp_unslash($_POST['template_id'])) : '';
            $status = isset($_POST['template_status']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['template_status']))) : 'no';
            $title = isset($_POST['template_title']) ? sanitize_text_field(wp_unslash($_POST['template_title'])) : '';
            $email_subject = isset($_POST['template_email_subject']) ? sanitize_text_field(wp_unslash($_POST['template_email_subject'])) : '';
            $email_heading = isset($_POST['template_email_heading']) ? sanitize_text_field(wp_unslash($_POST['template_email_heading'])) : '';
            $email_content = isset($_POST['template_email_content']) ? wp_kses_post(wp_unslash($_POST['template_email_content'])) : '';
            $trigger_value = isset($_POST['template_trigger_value']) ? absint(sanitize_text_field(wp_unslash($_POST['template_trigger_value']))) : 0;
            $trigger_unit = isset($_POST['template_trigger_unit']) ? sanitize_key(wp_unslash($_POST['template_trigger_unit'])) : '';
            $trigger_timing = isset($_POST['template_trigger_timing']) ? $this->NACS_normalize_trigger_timing(sanitize_key(wp_unslash($_POST['template_trigger_timing']))) : '';

            if ($trigger_value < 1) {
                $trigger_value = 1;
            }
            if (! in_array($trigger_unit, ['hours', 'days', 'weeks'], true)) {
                $trigger_unit = 'hours';
            }
            if ('' === trim($title)) {
                $unit_label = 'hours' === $trigger_unit ? __('hour(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : ('days' === $trigger_unit ? __('day(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('week(s)', 'nacstech-delivery-and-pickup-date-time-scheduler'));
                /* translators: 1: timing label, 2: trigger numeric value, 3: trigger unit label. */
                $title = sprintf(__('Send alert %1$s %2$d %3$s', 'nacstech-delivery-and-pickup-date-time-scheduler'), strtolower($this->NACS_get_trigger_timing_label($trigger_timing)), $trigger_value, $unit_label);
            }
            if ('' === trim($email_subject)) {
                $email_subject = '[{blogname}] Delivery/Pickup Alert';
            }
            if ('' === trim($email_heading)) {
                $email_heading = __('Delivery Alert', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
            if ('' === trim(wp_strip_all_tags($email_content))) {
                $email_content = '<p>{delivery_date}</p>';
            }

            $templates = $this->NACS_get_reminder_templates();
            $updated = false;
            foreach ($templates as $index => $template) {
                if ($template['id'] === $template_id && '' !== $template_id) {
                    $templates[$index] = [
                        'id' => $template_id,
                        'status' => $status,
                        'title' => $title,
                        'email_subject' => $email_subject,
                        'email_heading' => $email_heading,
                        'email_content' => $email_content,
                        'trigger_value' => $trigger_value,
                        'trigger_unit' => $trigger_unit,
                        'trigger_timing' => $trigger_timing,
                    ];
                    $updated = true;
                    break;
                }
            }

            if (! $updated) {
                $templates[] = [
                    'id' => $this->NACS_generate_reminder_template_id(),
                    'status' => $status,
                    'title' => $title,
                    'email_subject' => $email_subject,
                    'email_heading' => $email_heading,
                    'email_content' => $email_content,
                    'trigger_value' => $trigger_value,
                    'trigger_unit' => $trigger_unit,
                    'trigger_timing' => $trigger_timing,
                ];
            }

            $settings['reminder_templates'] = $this->NACS_sanitize_reminder_templates($templates);
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders($reminder_tab, 'template_saved');
        }

        if ('save_sms_template' === $action) {
            $template_id = isset($_POST['template_id']) ? sanitize_text_field(wp_unslash($_POST['template_id'])) : '';
            $status = isset($_POST['template_status']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['template_status']))) : 'no';
            $title = isset($_POST['template_title']) ? sanitize_text_field(wp_unslash($_POST['template_title'])) : '';
            $sms_content = isset($_POST['template_sms_content']) ? sanitize_textarea_field(wp_unslash($_POST['template_sms_content'])) : '';
            $trigger_value = isset($_POST['template_trigger_value']) ? absint(sanitize_text_field(wp_unslash($_POST['template_trigger_value']))) : 0;
            $trigger_unit = isset($_POST['template_trigger_unit']) ? sanitize_key(wp_unslash($_POST['template_trigger_unit'])) : '';
            $trigger_timing = isset($_POST['template_trigger_timing']) ? $this->NACS_normalize_trigger_timing(sanitize_key(wp_unslash($_POST['template_trigger_timing']))) : '';

            if ($trigger_value < 1) {
                $trigger_value = 1;
            }
            if (! in_array($trigger_unit, ['hours', 'days', 'weeks'], true)) {
                $trigger_unit = 'hours';
            }
            if ('' === trim($title)) {
                $unit_label = 'hours' === $trigger_unit ? __('hour(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : ('days' === $trigger_unit ? __('day(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('week(s)', 'nacstech-delivery-and-pickup-date-time-scheduler'));
                /* translators: 1: timing label, 2: trigger numeric value, 3: trigger unit label. */
                $title = sprintf(__('Send SMS %1$s %2$d %3$s', 'nacstech-delivery-and-pickup-date-time-scheduler'), strtolower($this->NACS_get_trigger_timing_label($trigger_timing)), $trigger_value, $unit_label);
            }
            if ('' === trim($sms_content)) {
                $sms_content = 'Order {order_number} is scheduled on {delivery_date} at {delivery_time}.';
            }

            $templates = $this->NACS_get_sms_templates();
            $updated = false;
            foreach ($templates as $index => $template) {
                if ($template['id'] === $template_id && '' !== $template_id) {
                    $templates[$index] = [
                        'id' => $template_id,
                        'status' => $status,
                        'title' => $title,
                        'sms_content' => $sms_content,
                        'trigger_value' => $trigger_value,
                        'trigger_unit' => $trigger_unit,
                        'trigger_timing' => $trigger_timing,
                    ];
                    $updated = true;
                    break;
                }
            }

            if (! $updated) {
                $templates[] = [
                    'id' => $this->NACS_generate_sms_template_id(),
                    'status' => $status,
                    'title' => $title,
                    'sms_content' => $sms_content,
                    'trigger_value' => $trigger_value,
                    'trigger_unit' => $trigger_unit,
                    'trigger_timing' => $trigger_timing,
                ];
            }

            $settings['sms_templates'] = $this->NACS_sanitize_sms_templates($templates);
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders('sms-templates', 'sms_template_saved');
        }

        if ('send_sms_template_test' === $action) {
            $test_number_raw = isset($_POST['template_test_phone']) ? sanitize_text_field(wp_unslash($_POST['template_test_phone'])) : '';
            $test_number = preg_replace('/[^0-9+]/', '', $test_number_raw);
            $sms_content = isset($_POST['template_sms_content']) ? sanitize_textarea_field(wp_unslash($_POST['template_sms_content'])) : '';
            if (! is_string($test_number)) {
                $test_number = '';
            }
            if ('' === trim($test_number)) {
                $this->NACS_store_sms_test_result([
                    'success' => false,
                    'code' => 0,
                    'body' => '',
                    'error' => 'Missing test phone number.',
                ]);
                $this->NACS_redirect_reminders('sms-templates', 'sms_test_failed', 'error');
            }
            if ('' === trim($sms_content)) {
                $this->NACS_store_sms_test_result([
                    'success' => false,
                    'code' => 0,
                    'body' => '',
                    'error' => 'Missing SMS content.',
                ]);
                $this->NACS_redirect_reminders('sms-templates', 'sms_test_failed', 'error');
            }

            $response = $this->NACS_send_generic_sms_with_response($test_number, wp_strip_all_tags($sms_content));
            $this->NACS_store_sms_test_result($response);

            if (! empty($response['success'])) {
                $this->NACS_redirect_reminders('sms-templates', 'sms_test_sent');
            }
            $this->NACS_redirect_reminders('sms-templates', 'sms_test_failed', 'error');
        }

        if ('delete_template' === $action) {
            $delete_id = isset($_POST['template_id']) ? sanitize_text_field(wp_unslash($_POST['template_id'])) : '';
            $templates = array_values(
                array_filter(
                    $this->NACS_get_reminder_templates(),
                    static function (array $template) use ($delete_id): bool {
                        return $template['id'] !== $delete_id;
                    }
                )
            );
            $settings['reminder_templates'] = $this->NACS_sanitize_reminder_templates($templates);
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders($reminder_tab, 'template_deleted');
        }

        if ('delete_sms_template' === $action) {
            $delete_id = isset($_POST['template_id']) ? sanitize_text_field(wp_unslash($_POST['template_id'])) : '';
            $templates = array_values(
                array_filter(
                    $this->NACS_get_sms_templates(),
                    static function (array $template) use ($delete_id): bool {
                        return $template['id'] !== $delete_id;
                    }
                )
            );
            $settings['sms_templates'] = $this->NACS_sanitize_sms_templates($templates);
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders('sms-templates', 'sms_template_deleted');
        }

        if ('bulk_templates' === $action) {
            $bulk = isset($_POST['bulk_action']) ? sanitize_key(wp_unslash($_POST['bulk_action'])) : '';
            $selected_ids = [];
            if (isset($_POST['selected_templates']) && is_array($_POST['selected_templates'])) {
                $selected_raw = map_deep(wp_unslash($_POST['selected_templates']), 'sanitize_text_field');
                if (is_array($selected_raw)) {
                    $selected_ids = array_values(array_filter(array_map('sanitize_text_field', $selected_raw), static function (string $value): bool {
                        return '' !== $value;
                    }));
                }
            }
            $selected_map = array_fill_keys($selected_ids, true);
            $templates = $this->NACS_get_reminder_templates();

            if (! empty($selected_ids) && in_array($bulk, ['delete', 'enable', 'disable'], true)) {
                if ('delete' === $bulk) {
                    $templates = array_values(
                        array_filter(
                            $templates,
                            static function (array $template) use ($selected_map): bool {
                                return ! isset($selected_map[$template['id']]);
                            }
                        )
                    );
                } else {
                    foreach ($templates as $index => $template) {
                        if (isset($selected_map[$template['id']])) {
                            $templates[$index]['status'] = 'enable' === $bulk ? 'yes' : '';
                        }
                    }
                }
                $settings['reminder_templates'] = $this->NACS_sanitize_reminder_templates($templates);
                update_option(self::NACS_OPTION_KEY, $settings);
                $this->NACS_redirect_reminders($reminder_tab, 'bulk_updated');
            }
            $this->NACS_redirect_reminders($reminder_tab, 'bulk_skipped', 'warning');
        }

        if ('bulk_sms_templates' === $action) {
            $bulk = isset($_POST['bulk_action']) ? sanitize_key(wp_unslash($_POST['bulk_action'])) : '';
            $selected_ids = [];
            if (isset($_POST['selected_templates']) && is_array($_POST['selected_templates'])) {
                $selected_raw = map_deep(wp_unslash($_POST['selected_templates']), 'sanitize_text_field');
                if (is_array($selected_raw)) {
                    $selected_ids = array_values(array_filter(array_map('sanitize_text_field', $selected_raw), static function (string $value): bool {
                        return '' !== $value;
                    }));
                }
            }
            $selected_map = array_fill_keys($selected_ids, true);
            $templates = $this->NACS_get_sms_templates();

            if (! empty($selected_ids) && in_array($bulk, ['delete', 'enable', 'disable'], true)) {
                if ('delete' === $bulk) {
                    $templates = array_values(
                        array_filter(
                            $templates,
                            static function (array $template) use ($selected_map): bool {
                                return ! isset($selected_map[$template['id']]);
                            }
                        )
                    );
                } else {
                    foreach ($templates as $index => $template) {
                        if (isset($selected_map[$template['id']])) {
                            $templates[$index]['status'] = 'enable' === $bulk ? 'yes' : '';
                        }
                    }
                }
                $settings['sms_templates'] = $this->NACS_sanitize_sms_templates($templates);
                update_option(self::NACS_OPTION_KEY, $settings);
                $this->NACS_redirect_reminders('sms-templates', 'bulk_updated');
            }
            $this->NACS_redirect_reminders('sms-templates', 'bulk_skipped', 'warning');
        }

        if ('save_admin_reminder' === $action) {
            $settings['admin_reminder_enabled'] = isset($_POST['admin_reminder_enabled']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['admin_reminder_enabled']))) : 'no';
            $settings['admin_reminder_include_same_day'] = isset($_POST['admin_reminder_include_same_day']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['admin_reminder_include_same_day']))) : 'no';
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders('admin-reminder', 'admin_saved');
        }

        if ('save_sms_gateway' === $action) {
            $settings['sms_notifications_enabled'] = isset($_POST['sms_notifications_enabled']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['sms_notifications_enabled']))) : 'no';
            $settings['sms_auto_notifications_enabled'] = isset($_POST['sms_auto_notifications_enabled']) ? $this->NACS_sanitize_checkbox_value(sanitize_text_field(wp_unslash($_POST['sms_auto_notifications_enabled']))) : 'no';
            $settings['sms_gateway_method'] = isset($_POST['sms_gateway_method']) ? sanitize_key(wp_unslash($_POST['sms_gateway_method'])) : 'post';
            $settings['sms_gateway_url'] = isset($_POST['sms_gateway_url']) ? esc_url_raw(wp_unslash($_POST['sms_gateway_url'])) : '';
            $settings['sms_gateway_headers'] = isset($_POST['sms_gateway_headers']) ? sanitize_textarea_field(wp_unslash($_POST['sms_gateway_headers'])) : '';
            $settings['sms_gateway_query_template'] = isset($_POST['sms_gateway_query_template']) ? sanitize_text_field(wp_unslash($_POST['sms_gateway_query_template'])) : '';
            $settings['sms_gateway_body_template'] = isset($_POST['sms_gateway_body_template']) ? sanitize_textarea_field(wp_unslash($_POST['sms_gateway_body_template'])) : '';
            $settings['sms_success_keyword'] = isset($_POST['sms_success_keyword']) ? sanitize_text_field(wp_unslash($_POST['sms_success_keyword'])) : '';
            if (! in_array((string) $settings['sms_gateway_method'], ['post', 'get'], true)) {
                $settings['sms_gateway_method'] = 'post';
            }

            if ('get' === (string) $settings['sms_gateway_method']) {
                $query_template = (string) $settings['sms_gateway_query_template'];
                $has_phone = false !== stripos($query_template, '{phone}');
                $has_message = false !== stripos($query_template, '{message}');
                if (! $has_phone || ! $has_message) {
                    $this->NACS_redirect_reminders('sms-gateway', 'sms_placeholder_missing_get', 'error');
                }
            } else {
                $body_template = (string) $settings['sms_gateway_body_template'];
                $has_phone = (false !== stripos($body_template, '{phone}')) || (false !== stripos($body_template, '{phone_json}'));
                $has_message = (false !== stripos($body_template, '{message}')) || (false !== stripos($body_template, '{message_json}'));
                if (! $has_phone || ! $has_message) {
                    $this->NACS_redirect_reminders('sms-gateway', 'sms_placeholder_missing_post', 'error');
                }
            }

            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders('sms-gateway', 'sms_saved');
        }

        if ('save_manual_draft' === $action) {
            $settings['manual_reminder_subject'] = isset($_POST['manual_subject']) ? sanitize_text_field(wp_unslash($_POST['manual_subject'])) : '';
            $settings['manual_reminder_message'] = isset($_POST['manual_message']) ? wp_kses_post(wp_unslash($_POST['manual_message'])) : '';
            update_option(self::NACS_OPTION_KEY, $settings);
            $this->NACS_redirect_reminders('manual-reminder', 'manual_saved');
        }

        if ('send_manual_reminder' === $action) {
            $subject_template = isset($_POST['manual_subject']) ? sanitize_text_field(wp_unslash($_POST['manual_subject'])) : '';
            $message_template = isset($_POST['manual_message']) ? wp_kses_post(wp_unslash($_POST['manual_message'])) : '';
            $order_ids_raw = isset($_POST['manual_order_ids']) ? sanitize_text_field(wp_unslash($_POST['manual_order_ids'])) : '';
            $order_ids = $this->NACS_extract_manual_order_ids($order_ids_raw);
            if (empty($order_ids)) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_no_orders', 'error');
            }

            $sent_count = 0;
            $resolved_count = 0;
            $missing_email_count = 0;
            $mail_failed_count = 0;
            foreach ($order_ids as $order_id) {
                $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
                if (! is_a($order, 'WC_Order')) {
                    continue;
                }
                $resolved_count++;
                $to = $this->NACS_get_order_recipient_email($order);
                $email_sent = false;
                if (! is_email($to)) {
                    $missing_email_count++;
                } else {
                    $subject = $this->NACS_replace_reminder_tags($subject_template, $order);
                    $message = $this->NACS_replace_reminder_tags($message_template, $order);
                    $headers = ['Content-Type: text/html; charset=UTF-8'];
                    if (wp_mail($to, $subject, $message, $headers)) {
                        $email_sent = true;
                    } else {
                        $mail_failed_count++;
                    }
                }

                if ($email_sent) {
                    $sent_count++;
                }
            }

            $settings['manual_reminder_subject'] = $subject_template;
            $settings['manual_reminder_message'] = $message_template;
            update_option(self::NACS_OPTION_KEY, $settings);

            if ($sent_count > 0) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_sent_' . $sent_count);
            }
            if ($resolved_count < 1) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_no_orders', 'error');
            }
            if ($missing_email_count > 0 && 0 === $mail_failed_count) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_no_valid_email', 'error');
            }
            if ($mail_failed_count > 0) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_mail_transport_failed', 'error');
            }
            $this->NACS_redirect_reminders('manual-reminder', 'manual_send_failed', 'error');
        }

        if ('send_manual_sms' === $action) {
            $message_template = isset($_POST['manual_message']) ? wp_kses_post(wp_unslash($_POST['manual_message'])) : '';
            $order_ids_raw = isset($_POST['manual_order_ids']) ? sanitize_text_field(wp_unslash($_POST['manual_order_ids'])) : '';
            $order_ids = $this->NACS_extract_manual_order_ids($order_ids_raw);
            if (empty($order_ids)) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_no_orders', 'error');
            }

            $sent_count = 0;
            $resolved_count = 0;
            $sms_failed_count = 0;
            foreach ($order_ids as $order_id) {
                $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
                if (! is_a($order, 'WC_Order')) {
                    continue;
                }
                $resolved_count++;
                $sms_message = $this->NACS_replace_reminder_tags(wp_strip_all_tags($message_template), $order);
                $sms_sent = $this->NACS_send_generic_sms($this->NACS_get_order_recipient_phone($order), $sms_message);
                if ($sms_sent) {
                    $sent_count++;
                } else {
                    $sms_failed_count++;
                }
            }

            if ($sent_count > 0) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_sms_sent_' . $sent_count);
            }
            if ($resolved_count < 1) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_no_orders', 'error');
            }
            if (! $this->NACS_is_sms_notifications_enabled() || '' === $this->NACS_get_sms_gateway_url()) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_sms_not_configured', 'error');
            }
            if ($sms_failed_count > 0) {
                $this->NACS_redirect_reminders('manual-reminder', 'manual_sms_transport_failed', 'error');
            }
            $this->NACS_redirect_reminders('manual-reminder', 'manual_sms_send_failed', 'error');
        }
    }

    private function NACS_redirect_reminders(string $sub_tab, string $notice, string $type = 'success'): void
    {
        $url = add_query_arg(
            [
                'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                'tab' => 'reminders',
                'nacs_reminder_tab' => $sub_tab,
                'nacs_reminder_notice' => $notice,
                'nacs_reminder_notice_type' => $type,
            ],
            admin_url('admin.php')
        );
        wp_safe_redirect($url);
        exit;
    }

    /**
     * @param mixed[] $raw_settings
     * @param mixed[] $current_settings
     *
     * @return mixed[]
     */
    private function NACS_merge_settings_by_active_tab(array $raw_settings, array $current_settings, string $active_tab): array
    {
        if (in_array($active_tab, $this->NACS_get_no_save_tabs(), true)) {
            $raw_settings = $current_settings;
            return $raw_settings;
        }

        $delivery_keys = [
            'enabled',
            'cutoff_time',
            'delivery_daywise_cutoff',
            'delivery_date_format',
            'delivery_date_label',
            'delivery_time_label',
            'delivery_display_pages',
            'slot_fee_label',
            'slot_discount_label',
            'delivery_date_required',
            'delivery_time_required',
            'delivery_instruction_enabled',
            'delivery_instruction_label',
            'delivery_instruction_required',
            'show_schedule_heading',
            'schedule_heading_text',
            'schedule_type_label',
        ];
        $pickup_keys = [
            'pickup_enabled',
            'pickup_daywise_cutoff',
            'pickup_schedule_heading_text',
            'pickup_date_label',
            'pickup_time_label',
            'pickup_display_pages',
            'pickup_slot_fee_label',
            'pickup_slot_discount_label',
            'pickup_date_required',
            'pickup_time_required',
            'pickup_instruction_enabled',
            'pickup_instruction_label',
            'pickup_instruction_required',
            'show_pickup_schedule_heading',
        ];
        $advanced_keys = [
            'advanced_rules_enabled',
            'delivery_lead_days',
            'delivery_max_days',
            'pickup_lead_days',
            'pickup_max_days',
            'delivery_recurring_holiday_days',
            'pickup_recurring_holiday_days',
            'delivery_allowed_shipping_methods',
            'pickup_allowed_shipping_methods',
            'delivery_allowed_zones',
            'pickup_allowed_zones',
            'delivery_blackout_ranges',
            'pickup_blackout_ranges',
            'delivery_rule_product_ids',
            'pickup_rule_product_ids',
            'delivery_rule_category_ids',
            'pickup_rule_category_ids',
            'customer_reschedule_enabled',
            'customer_reschedule_statuses',
            'reschedule_pricing_mode',
        ];
        $reminder_keys = [
            'reminder_templates',
            'sms_templates',
            'admin_reminder_enabled',
            'admin_reminder_include_same_day',
            'manual_reminder_subject',
            'manual_reminder_message',
            'sms_notifications_enabled',
            'sms_auto_notifications_enabled',
            'sms_gateway_method',
            'sms_gateway_url',
            'sms_gateway_headers',
            'sms_gateway_query_template',
            'sms_gateway_body_template',
            'sms_success_keyword',
            'sms_phone_placeholder',
            'sms_message_placeholder',
        ];

        $preserve = [];
        if ('delivery-settings' === $active_tab || 'general' === $active_tab) {
            $preserve = array_merge(
                $pickup_keys,
                [
                    'pickup_lead_days',
                    'pickup_max_days',
                    'pickup_recurring_holiday_days',
                    'pickup_allowed_shipping_methods',
                    'pickup_allowed_zones',
                    'pickup_blackout_ranges',
                    'pickup_rule_product_ids',
                    'pickup_rule_category_ids',
                ],
                ['slot_rows', 'holidays', 'pickup_holidays'],
                $reminder_keys
            );
        } elseif ('pickup-settings' === $active_tab) {
            $preserve = array_merge(
                $delivery_keys,
                [
                    'advanced_rules_enabled',
                    'delivery_lead_days',
                    'delivery_max_days',
                    'delivery_recurring_holiday_days',
                    'delivery_allowed_shipping_methods',
                    'delivery_allowed_zones',
                    'delivery_blackout_ranges',
                    'delivery_rule_product_ids',
                    'delivery_rule_category_ids',
                    'customer_reschedule_enabled',
                    'customer_reschedule_statuses',
                    'reschedule_pricing_mode',
                ],
                ['slot_rows', 'holidays', 'pickup_holidays'],
                $reminder_keys
            );
        } elseif ('time-slots' === $active_tab || 'slots' === $active_tab) {
            $preserve = array_merge($delivery_keys, $pickup_keys, $advanced_keys, ['holidays', 'pickup_holidays'], $reminder_keys);
        } elseif ('holidays' === $active_tab) {
            $preserve = array_merge($delivery_keys, $pickup_keys, $advanced_keys, ['slot_rows'], $reminder_keys);
        } elseif (in_array($active_tab, ['calendar-sync', 'analytics', 'exports'], true)) {
            $preserve = array_merge($delivery_keys, $pickup_keys, $advanced_keys, ['slot_rows', 'holidays', 'pickup_holidays'], $reminder_keys);
        }

        foreach ($preserve as $key) {
            $raw_settings[$key] = $current_settings[$key];
        }

        return $raw_settings;
    }

    public function NACS_render_enabled_field(): void
    {
        $is_enabled = $this->NACS_is_delivery_enabled();

        printf('<input type="hidden" name="%1$s[enabled]" value="" />', esc_attr(self::NACS_OPTION_KEY));

        printf(
            '<label><input type="checkbox" name="%1$s[enabled]" value="yes" %2$s /> %3$s</label>',
            esc_attr(self::NACS_OPTION_KEY),
            checked($is_enabled, true, false),
            esc_html__('Enable delivery date and time slots on checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_delivery_display_pages_field(): void
    {
        $current = $this->NACS_get_delivery_display_pages();
        printf('<select name="%1$s[delivery_display_pages]">', esc_attr(self::NACS_OPTION_KEY));
        printf('<option value="checkout" %1$s>%2$s</option>', selected($current, 'checkout', false), esc_html__('Checkout Page', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        printf('<option value="cart" %1$s>%2$s</option>', selected($current, 'cart', false), esc_html__('Cart Page', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        printf('<option value="both" %1$s>%2$s</option>', selected($current, 'both', false), esc_html__('Cart + Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</select>';
        echo '<p class="description">' . esc_html__('Choose where delivery scheduling fields should be shown.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    public function NACS_render_pickup_enabled_field(): void
    {
        $is_enabled = $this->NACS_is_pickup_enabled();

        printf('<input type="hidden" name="%1$s[pickup_enabled]" value="" />', esc_attr(self::NACS_OPTION_KEY));

        printf(
            '<label><input type="checkbox" name="%1$s[pickup_enabled]" value="yes" %2$s /> %3$s</label>',
            esc_attr(self::NACS_OPTION_KEY),
            checked($is_enabled, true, false),
            esc_html__('Enable pickup date and time slots on checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_pickup_display_pages_field(): void
    {
        $current = $this->NACS_get_pickup_display_pages();
        printf('<select name="%1$s[pickup_display_pages]">', esc_attr(self::NACS_OPTION_KEY));
        printf('<option value="checkout" %1$s>%2$s</option>', selected($current, 'checkout', false), esc_html__('Checkout Page', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        printf('<option value="cart" %1$s>%2$s</option>', selected($current, 'cart', false), esc_html__('Cart Page', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        printf('<option value="both" %1$s>%2$s</option>', selected($current, 'both', false), esc_html__('Cart + Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</select>';
        echo '<p class="description">' . esc_html__('Choose where pickup scheduling fields should be shown.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    public function NACS_render_slots_field(): void
    {
        $rows = $this->NACS_get_slot_rows();
        $option_key = esc_attr(self::NACS_OPTION_KEY);
        $show_extended_slot_pricing = true;

        echo '<table class="widefat nacs-slots-table" style="width:100%;">';
        echo '<thead><tr>';
        echo '<th>' . esc_html__('Name', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Start', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('End', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        if ($show_extended_slot_pricing) {
            echo '<th>' . esc_html__('For', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
            echo '<th>' . esc_html__('Day', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
            echo '<th>' . esc_html__('Max Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
            echo '<th>' . esc_html__('Price Adjustment', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        }
        echo '<th>' . esc_html__('Action', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead>';
        echo '<tbody id="nacs-slot-rows">';

        foreach (array_values($rows) as $index => $row) {
            $this->NACS_render_slot_row($option_key, (int) $index, $row);
        }

        echo '</tbody>';
        echo '</table>';
        echo '<p><button type="button" class="button" id="nacs-add-slot-row">' . esc_html__('Add Slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></p>';
        if ($show_extended_slot_pricing) {
            echo '<p class="description">' . esc_html__('Create slot name, start/end time, max orders, and optional price adjustment. Use negative value for discount.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        } else {
            echo '<p class="description">' . esc_html__('Create slot name, start time, and end time.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        }
    }

    public function NACS_render_cutoff_field(): void
    {
        $value = $this->NACS_get_settings()['cutoff_time'];

        printf(
            '<input type="time" name="%1$s[cutoff_time]" value="%2$s" /> <p class="description">%3$s</p>',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($value),
            esc_html__('If current time is past cut-off, same-day delivery cannot be selected.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    public function NACS_render_daywise_cutoff_field(string $type = 'delivery'): void
    {
        $type = 'pickup' === $type ? 'pickup' : 'delivery';
        $values = 'pickup' === $type ? $this->NACS_get_pickup_daywise_cutoff() : $this->NACS_get_delivery_daywise_cutoff();
        $field_key = 'pickup' === $type ? 'pickup_daywise_cutoff' : 'delivery_daywise_cutoff';
        $days = [];
        foreach ($this->NACS_get_day_options() as $day_key => $day_label) {
            if ('all' === $day_key) {
                continue;
            }
            $days[] = [
                'key' => $day_key,
                'label' => $day_label,
            ];
        }

        echo '<div class="nacs-daywise-cutoff-wrap nacs-daywise-cutoff-horizontal">';
        echo '<div class="nacs-daywise-cutoff-head">';
        foreach ($days as $day) {
            echo '<span>' . esc_html((string) $day['label']) . '</span>';
        }
        echo '</div>';
        echo '<div class="nacs-daywise-cutoff-inputs">';
        foreach ($days as $day) {
            printf(
                '<span><input type="time" name="%1$s[%2$s][%3$s]" value="%4$s" /></span>',
                esc_attr(self::NACS_OPTION_KEY),
                esc_attr($field_key),
                esc_attr((string) $day['key']),
                esc_attr((string) ($values[(string) $day['key']] ?? ''))
            );
        }
        echo '</div>';
        echo '<p class="description">' . esc_html__('Optional. If a day time is empty, no same-day cut-off will be applied for that day.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</div>';
    }

    public function NACS_render_holidays_field(): void
    {
        $holidays = $this->NACS_get_holidays_array();
        $pickup_holidays = $this->NACS_get_pickup_holidays_array();
        $option_key = esc_attr(self::NACS_OPTION_KEY);

        echo '<h4>' . esc_html__('Delivery Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h4>';
        echo '<div class="nacs-holiday-picker-wrap">';
        printf(
            '<input type="text" id="nacs_holiday_date_picker_delivery" class="nacs-holiday-date-picker" placeholder="%s" autocomplete="off" />',
            esc_attr__('Select holiday date', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        echo ' <button type="button" class="button nacs-add-holiday-date" data-target="delivery">' . esc_html__('Add Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</div>';

        echo '<div class="nacs-holiday-tags-box">';
        echo '<div id="nacs-holiday-tags-delivery" class="nacs-holiday-tags">';
        foreach ($holidays as $holiday) {
            printf(
                '<span class="nacs-holiday-tag" data-date="%1$s">%2$s <button type="button" class="nacs-holiday-tag-remove" aria-label="%3$s">×</button><input type="hidden" name="%4$s[holidays][]" value="%1$s" /></span>',
                esc_attr($holiday),
                esc_html($this->NACS_format_date_display($holiday)),
                esc_attr__('Remove holiday date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                esc_attr($option_key)
            );
        }
        echo '</div>';
        echo '</div>';

        echo '<h4 style="margin-top:16px;">' . esc_html__('Pickup Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h4>';
        echo '<div class="nacs-holiday-picker-wrap">';
        printf(
            '<input type="text" id="nacs_holiday_date_picker_pickup" class="nacs-holiday-date-picker" placeholder="%s" autocomplete="off" />',
            esc_attr__('Select pickup holiday date', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        echo ' <button type="button" class="button nacs-add-holiday-date" data-target="pickup">' . esc_html__('Add Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</div>';

        echo '<div class="nacs-holiday-tags-box">';
        echo '<div id="nacs-holiday-tags-pickup" class="nacs-holiday-tags">';
        foreach ($pickup_holidays as $holiday) {
            printf(
                '<span class="nacs-holiday-tag" data-date="%1$s">%2$s <button type="button" class="nacs-holiday-tag-remove" aria-label="%3$s">×</button><input type="hidden" name="%4$s[pickup_holidays][]" value="%1$s" /></span>',
                esc_attr($holiday),
                esc_html($this->NACS_format_date_display($holiday)),
                esc_attr__('Remove holiday date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                esc_attr($option_key)
            );
        }
        echo '</div>';
        echo '</div>';

        echo '<p class="description">' . esc_html__('Pick dates in DD-MM-YYYY. Delivery and Pickup holidays are managed separately.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    /**
     * @return mixed[]
     */
    public function NACS_get_settings(): array
    {
        $settings = get_option(self::NACS_OPTION_KEY, []);
        if (! is_array($settings)) {
            $settings = [];
        }

        $original_settings = $settings;
        $settings = wp_parse_args($settings, $this->NACS_get_default_settings());

        $checkbox_keys = [
            'enabled',
            'pickup_enabled',
            'delivery_date_required',
            'delivery_time_required',
            'delivery_instruction_enabled',
            'delivery_instruction_required',
            'show_schedule_heading',
            'show_pickup_schedule_heading',
            'pickup_date_required',
            'pickup_time_required',
            'pickup_instruction_enabled',
            'pickup_instruction_required',
            'advanced_rules_enabled',
            'customer_reschedule_enabled',
            'admin_reminder_enabled',
            'admin_reminder_include_same_day',
            'sms_notifications_enabled',
            'sms_auto_notifications_enabled',
        ];
        foreach ($checkbox_keys as $key) {
            $settings[$key] = $this->NACS_sanitize_checkbox_value($settings[$key] ?? '');
        }

        if (! isset($settings['slot_rows']) || ! is_array($settings['slot_rows'])) {
            $settings['slot_rows'] = $this->NACS_migrate_legacy_slots($settings['slots'] ?? '');
        }
        $settings['delivery_recurring_holiday_days'] = $this->NACS_sanitize_weekday_list($settings['delivery_recurring_holiday_days'] ?? []);
        $settings['pickup_recurring_holiday_days'] = $this->NACS_sanitize_weekday_list($settings['pickup_recurring_holiday_days'] ?? []);
        $settings['delivery_daywise_cutoff'] = $this->NACS_sanitize_daywise_cutoff($settings['delivery_daywise_cutoff'] ?? []);
        $settings['pickup_daywise_cutoff'] = $this->NACS_sanitize_daywise_cutoff($settings['pickup_daywise_cutoff'] ?? []);
        $settings['delivery_allowed_shipping_methods'] = $this->NACS_sanitize_shipping_method_list($settings['delivery_allowed_shipping_methods'] ?? []);
        $settings['pickup_allowed_shipping_methods'] = $this->NACS_sanitize_shipping_method_list($settings['pickup_allowed_shipping_methods'] ?? []);
        $settings['delivery_display_pages'] = sanitize_key((string) ($settings['delivery_display_pages'] ?? 'checkout'));
        if (! in_array($settings['delivery_display_pages'], ['checkout', 'cart', 'both'], true)) {
            $settings['delivery_display_pages'] = 'checkout';
        }
        $settings['pickup_display_pages'] = sanitize_key((string) ($settings['pickup_display_pages'] ?? 'checkout'));
        if (! in_array($settings['pickup_display_pages'], ['checkout', 'cart', 'both'], true)) {
            $settings['pickup_display_pages'] = 'checkout';
        }
        $settings['delivery_allowed_zones'] = $this->NACS_sanitize_zone_id_list($settings['delivery_allowed_zones'] ?? []);
        $settings['pickup_allowed_zones'] = $this->NACS_sanitize_zone_id_list($settings['pickup_allowed_zones'] ?? []);
        $settings['delivery_blackout_ranges'] = $this->NACS_sanitize_blackout_ranges($settings['delivery_blackout_ranges'] ?? []);
        $settings['pickup_blackout_ranges'] = $this->NACS_sanitize_blackout_ranges($settings['pickup_blackout_ranges'] ?? []);
        $settings['delivery_rule_product_ids'] = $this->NACS_sanitize_id_list($settings['delivery_rule_product_ids'] ?? []);
        $settings['pickup_rule_product_ids'] = $this->NACS_sanitize_id_list($settings['pickup_rule_product_ids'] ?? []);
        $settings['delivery_rule_category_ids'] = $this->NACS_sanitize_id_list($settings['delivery_rule_category_ids'] ?? []);
        $settings['pickup_rule_category_ids'] = $this->NACS_sanitize_id_list($settings['pickup_rule_category_ids'] ?? []);
        $settings['customer_reschedule_statuses'] = $this->NACS_sanitize_reschedule_status_list($settings['customer_reschedule_statuses'] ?? []);
        $pricing_mode = sanitize_key((string) ($settings['reschedule_pricing_mode'] ?? 'keep'));
        $settings['reschedule_pricing_mode'] = in_array($pricing_mode, ['keep', 'recalculate'], true) ? $pricing_mode : 'keep';
        $settings['reminder_templates'] = $this->NACS_sanitize_reminder_templates($settings['reminder_templates'] ?? []);
        $settings['sms_templates'] = $this->NACS_sanitize_sms_templates($settings['sms_templates'] ?? []);
        $settings['manual_reminder_subject'] = sanitize_text_field((string) ($settings['manual_reminder_subject'] ?? ''));
        $settings['manual_reminder_message'] = wp_kses_post((string) ($settings['manual_reminder_message'] ?? ''));
        $settings['sms_auto_notifications_enabled'] = $this->NACS_sanitize_checkbox_value($settings['sms_auto_notifications_enabled'] ?? '');
        $settings['sms_gateway_method'] = in_array(sanitize_key((string) ($settings['sms_gateway_method'] ?? 'post')), ['post', 'get'], true) ? sanitize_key((string) ($settings['sms_gateway_method'] ?? 'post')) : 'post';
        $settings['sms_gateway_url'] = esc_url_raw((string) ($settings['sms_gateway_url'] ?? ''));
        $settings['sms_gateway_headers'] = sanitize_textarea_field((string) ($settings['sms_gateway_headers'] ?? ''));
        $settings['sms_gateway_query_template'] = sanitize_text_field((string) ($settings['sms_gateway_query_template'] ?? 'phone={phone}&message={message}'));
        $settings['sms_gateway_body_template'] = sanitize_textarea_field((string) ($settings['sms_gateway_body_template'] ?? 'phone={phone}&message={message}'));
        $settings['sms_success_keyword'] = sanitize_text_field((string) ($settings['sms_success_keyword'] ?? ''));
        $settings['sms_phone_placeholder'] = sanitize_key((string) ($settings['sms_phone_placeholder'] ?? 'NACS_TECH_MOBILE'));
        $settings['sms_message_placeholder'] = sanitize_key((string) ($settings['sms_message_placeholder'] ?? 'NACS_TECH_TEXT'));
        $settings['delivery_lead_days'] = absint($settings['delivery_lead_days'] ?? 0);
        $settings['delivery_max_days'] = max(1, absint($settings['delivery_max_days'] ?? 30));
        $settings['pickup_lead_days'] = absint($settings['pickup_lead_days'] ?? 0);
        $settings['pickup_max_days'] = max(1, absint($settings['pickup_max_days'] ?? 30));
        $settings['delivery_lead_days'] = min($settings['delivery_lead_days'], $settings['delivery_max_days']);
        $settings['pickup_lead_days'] = min($settings['pickup_lead_days'], $settings['pickup_max_days']);
        if ('' === trim($settings['manual_reminder_subject'])) {
            $settings['manual_reminder_subject'] = (string) $this->NACS_get_default_settings()['manual_reminder_subject'];
        }
        if ('' === trim(wp_strip_all_tags($settings['manual_reminder_message']))) {
            $settings['manual_reminder_message'] = (string) $this->NACS_get_default_settings()['manual_reminder_message'];
        }
        if ('' === trim($settings['sms_gateway_query_template'])) {
            $settings['sms_gateway_query_template'] = (string) $this->NACS_get_default_settings()['sms_gateway_query_template'];
        }
        if ('' === trim($settings['sms_gateway_body_template'])) {
            $settings['sms_gateway_body_template'] = (string) $this->NACS_get_default_settings()['sms_gateway_body_template'];
        }
        if ('' === trim($settings['sms_phone_placeholder'])) {
            $settings['sms_phone_placeholder'] = (string) $this->NACS_get_default_settings()['sms_phone_placeholder'];
        }
        if ('' === trim($settings['sms_message_placeholder'])) {
            $settings['sms_message_placeholder'] = (string) $this->NACS_get_default_settings()['sms_message_placeholder'];
        }

        if ($settings !== $original_settings) {
            update_option(self::NACS_OPTION_KEY, $settings);
        }

        return $settings;
    }

    /**
     * @return string[]
     */
    public function NACS_get_slots_array(): array
    {
        $slots = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $slots[] = $this->NACS_get_slot_label($row);
        }

        return array_values(array_unique($slots));
    }

    /**
     * @return array<string, string[]>
     */
    public function NACS_get_slots_by_weekday(): array
    {
        $slots = [
            '0' => [],
            '1' => [],
            '2' => [],
            '3' => [],
            '4' => [],
            '5' => [],
            '6' => [],
        ];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $label = $this->NACS_get_slot_label($row);
            $day = (string) ($row['day'] ?? 'all');

            if ('all' === $day) {
                foreach (array_keys($slots) as $weekday) {
                    $slots[$weekday][] = $label;
                }
            } else {
                $weekday = (string) $this->NACS_day_key_to_weekday($day);
                $slots[$weekday][] = $label;
            }
        }

        foreach ($slots as $weekday => $values) {
            $slots[$weekday] = array_values(array_unique($values));
        }

        return $slots;
    }

    /**
     * @return string[]
     */
    public function NACS_get_slots_for_date(string $date): array
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        if (null === $weekday) {
            return $this->NACS_get_slots_array();
        }

        $slots_by_day = $this->NACS_get_slots_by_weekday();
        return $slots_by_day[(string) $weekday] ?? [];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function NACS_get_slot_rows_for_checkout(): array
    {
        $allow_price_adjustment = true;
        $rows = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $rows[] = [
                'label'      => $this->NACS_get_slot_label($row),
                'day'        => (string) ($row['day'] ?? 'all'),
                'applies_to' => (string) ($row['applies_to'] ?? 'all'),
                'price_adjustment' => $allow_price_adjustment ? (float) ($row['price_adjustment'] ?? 0) : 0.0,
            ];
        }

        return $rows;
    }

    /**
     * @return string[]
     */
    public function NACS_get_slots_for_date_and_type(string $date, string $type): array
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        $type = in_array($type, ['delivery', 'pickup'], true) ? $type : 'delivery';
        $slots = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $row_day = (string) ($row['day'] ?? 'all');
            $row_type = (string) ($row['applies_to'] ?? 'all');

            if ('all' !== $row_type && $row_type !== $type) {
                continue;
            }
            if (null !== $weekday && 'all' !== $row_day && $this->NACS_day_key_to_weekday($row_day) !== $weekday) {
                continue;
            }

            $slots[] = $this->NACS_get_slot_label($row);
        }

        return array_values(array_unique($slots));
    }

    /**
     * @return int[]
     */
    public function NACS_get_slot_limits(): array
    {
        $limits = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $label = $this->NACS_get_slot_label($row);
            $limits[$label] = (int) $row['max_orders'];
        }

        return $limits;
    }

    /**
     * @return int[]
     */
    public function NACS_get_slot_limits_for_date(string $date): array
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        if (null === $weekday) {
            return $this->NACS_get_slot_limits();
        }

        $limits = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $day = (string) ($row['day'] ?? 'all');
            if ('all' !== $day && $this->NACS_day_key_to_weekday($day) !== $weekday) {
                continue;
            }

            $label = $this->NACS_get_slot_label($row);
            $limits[$label] = (int) $row['max_orders'];
        }

        return $limits;
    }

    /**
     * @return int[]
     */
    public function NACS_get_slot_limits_for_date_and_type(string $date, string $type): array
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        $type = in_array($type, ['delivery', 'pickup'], true) ? $type : 'delivery';
        $limits = [];

        foreach ($this->NACS_get_slot_rows() as $row) {
            $row_day = (string) ($row['day'] ?? 'all');
            $row_type = (string) ($row['applies_to'] ?? 'all');
            if ('all' !== $row_type && $row_type !== $type) {
                continue;
            }
            if (null !== $weekday && 'all' !== $row_day && $this->NACS_day_key_to_weekday($row_day) !== $weekday) {
                continue;
            }

            $limits[$this->NACS_get_slot_label($row)] = (int) ($row['max_orders'] ?? 1);
        }

        return $limits;
    }

    /**
     * @return string[]
     */
    public function NACS_get_holidays_array(): array
    {
        $settings = $this->NACS_get_settings();
        return $this->NACS_normalize_holidays($settings['holidays'] ?? []);
    }

    /**
     * @return string[]
     */
    public function NACS_get_pickup_holidays_array(): array
    {
        $settings = $this->NACS_get_settings();
        return $this->NACS_normalize_holidays($settings['pickup_holidays'] ?? []);
    }

    /**
     * @return string[]
     */
    public function NACS_get_holidays_by_type(string $type): array
    {
        return 'pickup' === $type ? $this->NACS_get_pickup_holidays_array() : $this->NACS_get_holidays_array();
    }

    /**
     * @return array<int, array{start:string,end:string}>
     */
    public function NACS_get_blackout_ranges_by_type(string $type): array
    {
        $key = 'pickup' === $type ? 'pickup_blackout_ranges' : 'delivery_blackout_ranges';
        return $this->NACS_sanitize_blackout_ranges($this->NACS_get_settings()[$key] ?? []);
    }

    public function NACS_is_date_in_blackout_range(string $date, string $type): bool
    {
        if (! $this->NACS_is_valid_date($date)) {
            return false;
        }

        foreach ($this->NACS_get_blackout_ranges_by_type($type) as $range) {
            $start = (string) ($range['start'] ?? '');
            $end = (string) ($range['end'] ?? '');
            if ($this->NACS_is_valid_date($start) && $this->NACS_is_valid_date($end) && $date >= $start && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return int[]
     */
    public function NACS_get_rule_product_ids_by_type(string $type): array
    {
        $key = 'pickup' === $type ? 'pickup_rule_product_ids' : 'delivery_rule_product_ids';
        return $this->NACS_sanitize_id_list($this->NACS_get_settings()[$key] ?? []);
    }

    /**
     * @return int[]
     */
    public function NACS_get_rule_category_ids_by_type(string $type): array
    {
        $key = 'pickup' === $type ? 'pickup_rule_category_ids' : 'delivery_rule_category_ids';
        return $this->NACS_sanitize_id_list($this->NACS_get_settings()[$key] ?? []);
    }

    /**
     * @param int[] $cart_product_ids
     * @param int[] $cart_category_ids
     */
    public function NACS_is_type_allowed_for_cart_context(string $type, array $cart_product_ids, array $cart_category_ids): bool
    {
        if (! $this->NACS_is_advanced_rules_enabled()) {
            return true;
        }

        $required_products = $this->NACS_get_rule_product_ids_by_type($type);
        $required_categories = $this->NACS_get_rule_category_ids_by_type($type);
        if (empty($required_products) && empty($required_categories)) {
            return true;
        }

        $cart_product_ids = array_values(array_unique(array_map('absint', $cart_product_ids)));
        $cart_category_ids = array_values(array_unique(array_map('absint', $cart_category_ids)));

        $product_match = empty($required_products) || ! empty(array_intersect($required_products, $cart_product_ids));
        $category_match = empty($required_categories) || ! empty(array_intersect($required_categories, $cart_category_ids));

        return $product_match && $category_match;
    }

    public function NACS_get_slot_price_adjustment_for_selection(string $date, string $type, string $slot_label): float
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        $type = in_array($type, ['delivery', 'pickup'], true) ? $type : 'delivery';
        $slot_label = sanitize_text_field($slot_label);
        if ('' === $slot_label) {
            return 0.0;
        }

        foreach ($this->NACS_get_slot_rows() as $row) {
            $row_day = (string) ($row['day'] ?? 'all');
            $row_type = (string) ($row['applies_to'] ?? 'all');
            if ('all' !== $row_type && $row_type !== $type) {
                continue;
            }
            if (null !== $weekday && 'all' !== $row_day && $this->NACS_day_key_to_weekday($row_day) !== $weekday) {
                continue;
            }
            if ($this->NACS_get_slot_label($row) !== $slot_label) {
                continue;
            }

            return (float) ($row['price_adjustment'] ?? 0);
        }

        return 0.0;
    }

    public function NACS_get_cutoff_time(): string
    {
        return (string) $this->NACS_get_settings()['cutoff_time'];
    }

    /**
     * @return array<string, string>
     */
    public function NACS_get_delivery_daywise_cutoff(): array
    {
        return $this->NACS_sanitize_daywise_cutoff($this->NACS_get_settings()['delivery_daywise_cutoff'] ?? []);
    }

    /**
     * @return array<string, string>
     */
    public function NACS_get_pickup_daywise_cutoff(): array
    {
        return $this->NACS_sanitize_daywise_cutoff($this->NACS_get_settings()['pickup_daywise_cutoff'] ?? []);
    }

    public function NACS_get_cutoff_time_for_date_and_type(string $date, string $type): string
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        if (null === $weekday) {
            return '';
        }

        $day_key = $this->NACS_weekday_to_day_key($weekday);
        $daywise = 'pickup' === $type ? $this->NACS_get_pickup_daywise_cutoff() : $this->NACS_get_delivery_daywise_cutoff();
        $day_cutoff = (string) ($daywise[$day_key] ?? '');

        if ((bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $day_cutoff)) {
            return $day_cutoff;
        }

        return '';
    }

    public function NACS_is_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['enabled'] ?? '') === 'yes';
    }

    public function NACS_is_delivery_enabled(): bool
    {
        return $this->NACS_is_enabled();
    }

    public function NACS_get_delivery_display_pages(): string
    {
        $value = sanitize_key((string) ($this->NACS_get_settings()['delivery_display_pages'] ?? 'checkout'));
        return in_array($value, ['checkout', 'cart', 'both'], true) ? $value : 'checkout';
    }

    public function NACS_get_pickup_display_pages(): string
    {
        $value = sanitize_key((string) ($this->NACS_get_settings()['pickup_display_pages'] ?? 'checkout'));
        return in_array($value, ['checkout', 'cart', 'both'], true) ? $value : 'checkout';
    }

    public function NACS_is_delivery_visible_on_context(string $context): bool
    {
        $context = in_array($context, ['checkout', 'cart'], true) ? $context : 'checkout';
        $value = $this->NACS_get_delivery_display_pages();
        return 'both' === $value || $value === $context;
    }

    public function NACS_is_pickup_visible_on_context(string $context): bool
    {
        $context = in_array($context, ['checkout', 'cart'], true) ? $context : 'checkout';
        $value = $this->NACS_get_pickup_display_pages();
        return 'both' === $value || $value === $context;
    }

    public function NACS_is_pickup_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['pickup_enabled'] ?? '') === 'yes';
    }

    public function NACS_has_schedule_enabled(): bool
    {
        return $this->NACS_is_delivery_enabled() || $this->NACS_is_pickup_enabled();
    }

    public function NACS_get_option_key(): string
    {
        return self::NACS_OPTION_KEY;
    }

    public function NACS_get_delivery_date_format(): string
    {
        return (string) $this->NACS_get_settings()['delivery_date_format'];
    }

    public function NACS_get_delivery_date_label(): string
    {
        return (string) $this->NACS_get_settings()['delivery_date_label'];
    }

    public function NACS_get_delivery_time_label(): string
    {
        return (string) $this->NACS_get_settings()['delivery_time_label'];
    }

    public function NACS_get_slot_fee_label(): string
    {
        return (string) $this->NACS_get_settings()['slot_fee_label'];
    }

    public function NACS_get_slot_discount_label(): string
    {
        return (string) $this->NACS_get_settings()['slot_discount_label'];
    }

    public function NACS_is_delivery_instruction_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['delivery_instruction_enabled'] ?? '') === 'yes';
    }

    public function NACS_get_delivery_instruction_label(): string
    {
        return (string) $this->NACS_get_settings()['delivery_instruction_label'];
    }

    public function NACS_is_delivery_instruction_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['delivery_instruction_required'] ?? '') === 'yes';
    }

    public function NACS_get_pickup_date_label(): string
    {
        return (string) $this->NACS_get_settings()['pickup_date_label'];
    }

    public function NACS_get_pickup_time_label(): string
    {
        return (string) $this->NACS_get_settings()['pickup_time_label'];
    }

    public function NACS_get_pickup_slot_fee_label(): string
    {
        return (string) $this->NACS_get_settings()['pickup_slot_fee_label'];
    }

    public function NACS_get_pickup_slot_discount_label(): string
    {
        return (string) $this->NACS_get_settings()['pickup_slot_discount_label'];
    }

    public function NACS_is_pickup_instruction_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['pickup_instruction_enabled'] ?? '') === 'yes';
    }

    public function NACS_get_pickup_instruction_label(): string
    {
        return (string) $this->NACS_get_settings()['pickup_instruction_label'];
    }

    public function NACS_is_pickup_instruction_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['pickup_instruction_required'] ?? '') === 'yes';
    }

    public function NACS_is_pickup_date_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['pickup_date_required'] ?? '') === 'yes';
    }

    public function NACS_is_pickup_time_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['pickup_time_required'] ?? '') === 'yes';
    }

    public function NACS_get_schedule_type_label(): string
    {
        return (string) $this->NACS_get_settings()['schedule_type_label'];
    }

    public function NACS_is_delivery_date_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['delivery_date_required'] ?? '') === 'yes';
    }

    public function NACS_is_delivery_time_required(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['delivery_time_required'] ?? '') === 'yes';
    }

    public function NACS_show_schedule_heading(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['show_schedule_heading'] ?? '') === 'yes';
    }

    public function NACS_get_schedule_heading_text(): string
    {
        return (string) $this->NACS_get_settings()['schedule_heading_text'];
    }

    public function NACS_show_pickup_schedule_heading(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['show_pickup_schedule_heading'] ?? '') === 'yes';
    }

    public function NACS_get_pickup_schedule_heading_text(): string
    {
        return (string) $this->NACS_get_settings()['pickup_schedule_heading_text'];
    }

    public function NACS_is_advanced_rules_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['advanced_rules_enabled'] ?? '') === 'yes';
    }

    public function NACS_get_delivery_lead_days(): int
    {
        return absint($this->NACS_get_settings()['delivery_lead_days'] ?? 0);
    }

    public function NACS_get_delivery_max_days(): int
    {
        return max(1, absint($this->NACS_get_settings()['delivery_max_days'] ?? 30));
    }

    public function NACS_get_pickup_lead_days(): int
    {
        return absint($this->NACS_get_settings()['pickup_lead_days'] ?? 0);
    }

    public function NACS_get_pickup_max_days(): int
    {
        return max(1, absint($this->NACS_get_settings()['pickup_max_days'] ?? 30));
    }

    public function NACS_is_customer_reschedule_enabled(): bool
    {
        return $this->NACS_sanitize_checkbox_value($this->NACS_get_settings()['customer_reschedule_enabled'] ?? '') === 'yes';
    }

    /**
     * @return string[]
     */
    public function NACS_get_customer_reschedule_statuses(): array
    {
        return $this->NACS_sanitize_reschedule_status_list($this->NACS_get_settings()['customer_reschedule_statuses'] ?? []);
    }

    public function NACS_get_reschedule_pricing_mode(): string
    {
        $mode = sanitize_key((string) ($this->NACS_get_settings()['reschedule_pricing_mode'] ?? 'keep'));
        return in_array($mode, ['keep', 'recalculate'], true) ? $mode : 'keep';
    }

    /**
     * @return string[]
     */
    public function NACS_get_delivery_recurring_holiday_days(): array
    {
        return $this->NACS_sanitize_weekday_list($this->NACS_get_settings()['delivery_recurring_holiday_days'] ?? []);
    }

    /**
     * @return string[]
     */
    public function NACS_get_pickup_recurring_holiday_days(): array
    {
        return $this->NACS_sanitize_weekday_list($this->NACS_get_settings()['pickup_recurring_holiday_days'] ?? []);
    }

    /**
     * @return int[]
     */
    public function NACS_get_recurring_holiday_weekdays_by_type(string $type): array
    {
        $days = 'pickup' === $type ? $this->NACS_get_pickup_recurring_holiday_days() : $this->NACS_get_delivery_recurring_holiday_days();
        $weekdays = [];
        foreach ($days as $day_key) {
            $weekdays[] = $this->NACS_day_key_to_weekday($day_key);
        }

        return array_values(array_unique($weekdays));
    }

    public function NACS_is_recurring_holiday_for_date(string $date, string $type): bool
    {
        $weekday = $this->NACS_get_weekday_from_date($date);
        if (null === $weekday) {
            return false;
        }

        return in_array($weekday, $this->NACS_get_recurring_holiday_weekdays_by_type($type), true);
    }

    /**
     * @return string[]
     */
    public function NACS_get_delivery_allowed_shipping_methods(): array
    {
        return $this->NACS_sanitize_shipping_method_list($this->NACS_get_settings()['delivery_allowed_shipping_methods'] ?? []);
    }

    /**
     * @return string[]
     */
    public function NACS_get_pickup_allowed_shipping_methods(): array
    {
        return $this->NACS_sanitize_shipping_method_list($this->NACS_get_settings()['pickup_allowed_shipping_methods'] ?? []);
    }

    /**
     * @return int[]
     */
    public function NACS_get_delivery_allowed_zones(): array
    {
        return $this->NACS_sanitize_zone_id_list($this->NACS_get_settings()['delivery_allowed_zones'] ?? []);
    }

    /**
     * @return int[]
     */
    public function NACS_get_pickup_allowed_zones(): array
    {
        return $this->NACS_sanitize_zone_id_list($this->NACS_get_settings()['pickup_allowed_zones'] ?? []);
    }

    public function NACS_is_type_allowed_for_shipping(string $type, string $shipping_method): bool
    {
        if (! $this->NACS_is_advanced_rules_enabled()) {
            return true;
        }

        $shipping_method = sanitize_key($shipping_method);
        $allowed = 'pickup' === $type ? $this->NACS_get_pickup_allowed_shipping_methods() : $this->NACS_get_delivery_allowed_shipping_methods();
        if (empty($allowed) || '' === $shipping_method) {
            return true;
        }

        return in_array($shipping_method, $allowed, true);
    }

    public function NACS_is_type_allowed_for_zone(string $type, ?int $zone_id): bool
    {
        if (! $this->NACS_is_advanced_rules_enabled()) {
            return true;
        }

        if (null === $zone_id) {
            return true;
        }

        $allowed = 'pickup' === $type ? $this->NACS_get_pickup_allowed_zones() : $this->NACS_get_delivery_allowed_zones();
        if (empty($allowed)) {
            return true;
        }

        return in_array((int) $zone_id, $allowed, true);
    }

    private function NACS_render_delivery_settings_tab(): void
    {
        $show_advanced_fields = true;
        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Delivery Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<table class="form-table" role="presentation">';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Enable Delivery Scheduling', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Turn this on to allow delivery date and time slot selection.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_enabled_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Show Delivery Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Choose where delivery fields should appear for customers.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_delivery_display_pages_field();
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Day Wise Delivery Cut-off', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('If current time is past the selected day cut-off, same-day delivery is blocked.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_daywise_cutoff_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Configure delivery date label, required behavior, and date format.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_date_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-required-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_date_required_field(false);
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Format', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_date_format_field();
        echo '</div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Configure delivery time slot label and required behavior.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-2 nacs-inline-settings-grid-delivery-time">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_time_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-required-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_time_required_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-spacer-item" aria-hidden="true"></div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Instructions', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Optional notes field shown to customers for delivery-specific instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_delivery_instruction_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-required-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_delivery_instruction_required_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_delivery_instruction_enabled_field();
        echo '</div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Schedule Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Heading text displayed above delivery schedule fields.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_schedule_heading_text_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_show_schedule_heading_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-spacer-item" aria-hidden="true"></div>';
        echo '</div>';
        echo '</td></tr>';

        if ($show_advanced_fields) {
            echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Adjustment Fee', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Set labels used when slot price adjustment adds fee or discount.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
            echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-2 nacs-inline-settings-grid-half">';
            echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Fee Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
            $this->NACS_render_slot_fee_label_field();
            echo '</div>';
            echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Discount Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
            $this->NACS_render_slot_discount_label_field();
            echo '</div>';
            echo '</div>';
            echo '</td></tr>';

            echo '<tr><th colspan="2"><h3 style="margin:14px 0 0;">' . esc_html__('Delivery Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3></th></tr>';
            echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Enable Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Master switch for lead time, max booking days, shipping/zone/product/category filters, and blackout logic.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
            $this->NACS_render_advanced_rules_enabled_field();
            echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Lead Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Minimum number of days from today before delivery can be selected.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_delivery_lead_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Maximum future days customers can book delivery for.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_delivery_max_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_recurring_holiday_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_allowed_shipping_methods_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_allowed_zones_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_blackout_ranges_field('delivery_blackout_ranges');
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_product_select_field('delivery_rule_product_ids', __('Select products. Keep empty to allow all products.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_category_multiselect_field('delivery_rule_category_ids', __('Select categories. Keep empty to allow all categories.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

        echo '<tr><th colspan="2"><h3 style="margin:14px 0 0;">' . esc_html__('Reschedule Controls', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3></th></tr>';
        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Enable Customer Reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_customer_reschedule_enabled_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Customer Reschedule Allowed Statuses', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_customer_reschedule_statuses_field();
        echo '</td></tr>';

            echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Reschedule Pricing Mode', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
            $this->NACS_render_reschedule_pricing_mode_field();
            echo '</td></tr>';
        }
        echo '</table>';
        echo '</div>';
    }

    private function NACS_render_pickup_settings_tab(): void
    {
        $show_advanced_fields = true;
        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Pickup Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Enable Pickup Scheduling', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Turn this on to allow pickup date and time slot selection.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_pickup_enabled_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Show Pickup Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Choose where pickup fields should appear for customers.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_pickup_display_pages_field();
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Day Wise Pickup Cut-off', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('If current time is past the selected day cut-off, same-day pickup is blocked.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_daywise_cutoff_field('pickup');
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Configure pickup date label and required behavior.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_date_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_date_required_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-spacer-item" aria-hidden="true"></div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Configure pickup time slot label and required behavior.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-time">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_time_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_time_required_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-spacer-item" aria-hidden="true"></div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Instructions', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Optional notes field shown to customers for pickup-specific instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_instruction_label_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_instruction_required_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_instruction_enabled_field();
        echo '</div>';
        echo '</div>';
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Schedule Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Heading text displayed above pickup schedule fields.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-delivery-date">';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_pickup_schedule_heading_text_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
        $this->NACS_render_show_pickup_schedule_heading_field();
        echo '</div>';
        echo '<div class="nacs-inline-setting-item nacs-inline-spacer-item" aria-hidden="true"></div>';
        echo '</div>';
        echo '</td></tr>';

        if ($show_advanced_fields) {
            echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Adjustment Fee', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Set labels used when pickup slot price adjustment adds fee or discount.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
            echo '<div class="nacs-inline-settings-grid nacs-inline-settings-grid-2 nacs-inline-settings-grid-half">';
            echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Fee Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
            $this->NACS_render_pickup_slot_fee_label_field();
            echo '</div>';
            echo '<div class="nacs-inline-setting-item"><label><strong>' . esc_html__('Discount Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label>';
            $this->NACS_render_pickup_slot_discount_label_field();
            echo '</div>';
            echo '</div>';
            echo '</td></tr>';

            echo '<tr><th colspan="2"><h3 style="margin:14px 0 0;">' . esc_html__('Pickup Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3></th></tr>';

            echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Lead Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Minimum number of days from today before pickup can be selected.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
            $this->NACS_render_pickup_lead_days_field();
            echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . wp_kses_post($this->NACS_get_help_tip_html(__('Maximum future days customers can book pickup for.', 'nacstech-delivery-and-pickup-date-time-scheduler'))) . '</th><td>';
        $this->NACS_render_pickup_max_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_recurring_holiday_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_allowed_shipping_methods_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_allowed_zones_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_blackout_ranges_field('pickup_blackout_ranges');
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_product_select_field('pickup_rule_product_ids', __('Select products. Keep empty to allow all products.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

            echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
            $this->NACS_render_category_multiselect_field('pickup_rule_category_ids', __('Select categories. Keep empty to allow all categories.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
            echo '</td></tr>';
        }
        echo '</table>';
        echo '</div>';
    }

    private function NACS_render_advanced_rules_tab(): void
    {
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th colspan="2"><h3 style="margin:0;">' . esc_html__('Advanced Scheduling Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3></th></tr>';
        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Enable Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_advanced_rules_enabled_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Lead Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_lead_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_max_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Lead Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_lead_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_max_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_recurring_holiday_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_recurring_holiday_days_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_allowed_shipping_methods_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_allowed_shipping_methods_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_delivery_allowed_zones_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_pickup_allowed_zones_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Enable Customer Reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_customer_reschedule_enabled_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Customer Reschedule Allowed Statuses', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_customer_reschedule_statuses_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Reschedule Pricing Mode', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_reschedule_pricing_mode_field();
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_blackout_ranges_field('delivery_blackout_ranges');
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_blackout_ranges_field('pickup_blackout_ranges');
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Delivery Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_product_select_field('delivery_rule_product_ids', __('Select products. Keep empty to allow all products.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-odd"><th scope="row">' . esc_html__('Pickup Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_product_select_field('pickup_rule_product_ids', __('Select products. Keep empty to allow all products.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Delivery Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_category_multiselect_field('delivery_rule_category_ids', __('Select categories. Keep empty to allow all categories.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';

        echo '<tr class="nacs-row-group-even"><th scope="row">' . esc_html__('Pickup Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        $this->NACS_render_category_multiselect_field('pickup_rule_category_ids', __('Select categories. Keep empty to allow all categories.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</td></tr>';
        echo '</table>';
    }

    private function NACS_render_slots_tab(): void
    {
        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Time Slots', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p class="description">' . esc_html__('Manage schedule windows and max orders for each slot.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        $this->NACS_render_slots_field();
        echo '</div>';
    }

    private function NACS_render_holidays_tab(): void
    {
        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Holiday Dates', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p class="description">' . esc_html__('Select holiday dates and manage them as tags.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        $this->NACS_render_holidays_field();
        echo '</div>';
    }

    private function NACS_render_documentation_tab(): void
    {
        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Documentation', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p>' . esc_html__('Tab-wise reference for all plugin settings and checkout behavior.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<h3 id="nacs-doc-index">' . esc_html__('Quick Index', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li><a href="#nacs-doc-delivery">' . esc_html__('1. Delivery Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-pickup">' . esc_html__('2. Pickup Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-advanced">' . esc_html__('3. Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-slots">' . esc_html__('4. Time Slots', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-holidays">' . esc_html__('5. Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-calendar-sync">' . esc_html__('6. Calendar Sync', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-analytics">' . esc_html__('7. Analytics', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-exports">' . esc_html__('8. Exports', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-notifications">' . esc_html__('9. Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-sms-gateway">' . esc_html__('SMS Gateway Setup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-help">' . esc_html__('10. Help', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-checkout-flow">' . esc_html__('11. Checkout and Validation Flow', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-orders-reschedule">' . esc_html__('12. Orders, Reschedule, and Cron', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-quick-examples">' . esc_html__('13. Quick Setup Examples', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '<li><a href="#nacs-doc-troubleshooting">' . esc_html__('14. Troubleshooting Checklist', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-delivery">' . esc_html__('1. Tab: Delivery Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Enable Delivery Scheduling: Turns delivery date/time selection on or off at checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Show Delivery Schedule On: Choose where delivery fields appear (Checkout, Cart, or both).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Cart placement: on Cart page, schedule box is rendered in Cart totals area (right column / totals block section).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Day Wise Delivery Cut-off: Set weekday-specific same-day cut-off times.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Delivery Date row: Label, Required (Yes/No), and Format.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Delivery Time row: Label and Required (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Delivery Instructions row: Label, Required (Yes/No), and Enable (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Delivery Schedule Title row: Label and Enable (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Adjustment Fee row: Fee Label and Discount Label used on order totals.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';
        echo '<p><strong>' . esc_html__('Delivery Date row detailed meaning', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:20%;">' . esc_html__('Field', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:28%;">' . esc_html__('Set in Admin', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:22%;">' . esc_html__('Shown on Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:30%;">' . esc_html__('What it does', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery Settings > Delivery Date > Label', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Field title above delivery date input', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Changes only the visible field text (example: Delivery Date, Delivery Day, Preferred Delivery Date).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Show Delivery Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery Settings > Show Delivery Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Controls field placement on Cart/Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Lets you show delivery fields on Checkout only, Cart only, or both pages.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Required (Yes/No)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery Settings > Delivery Date > Required', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Delivery date field validation on place order', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Yes = customer must select delivery date before placing order. No = customer can place order without date (if your flow allows).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Format', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery Settings > Delivery Date > Format', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Date value shown in date input and order meta display', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Controls output format (for example DD/MM/YYYY). Calendar logic remains date-safe; only display format changes.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('Where this appears: based on "Show Delivery Schedule On" setting (Checkout, Cart, or both), when Delivery type is selected.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<h3 id="nacs-doc-pickup">' . esc_html__('2. Tab: Pickup Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Enable Pickup Scheduling: Turns pickup date/time selection on or off at checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Show Pickup Schedule On: Choose where pickup fields appear (Checkout, Cart, or both).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Cart placement: on Cart page, pickup schedule appears in the same Cart totals area when enabled for Cart.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Day Wise Pickup Cut-off: Set weekday-specific same-day cut-off times for pickup.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Pickup Date row: Label and Required (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Pickup Time row: Label and Required (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Pickup Instructions row: Label, Required (Yes/No), and Enable (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Pickup Schedule Title row: Label and Enable (Yes/No).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Adjustment Fee row: Fee Label and Discount Label for pickup slot pricing.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';
        echo '<p><strong>' . esc_html__('Pickup rows detailed meaning', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:20%;">' . esc_html__('Field Group', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:28%;">' . esc_html__('Set in Admin', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:22%;">' . esc_html__('Shown on Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:30%;">' . esc_html__('What it does', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup Settings > Pickup Date (Label + Required)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Pickup date input when Pickup type is selected', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Label changes display text; Required controls mandatory validation.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup Settings > Pickup Time (Label + Required)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Pickup time slot selector', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Controls text and required validation for pickup slot selection.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Instructions', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup Settings > Pickup Instructions (Label + Required + Enable)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Textarea below pickup date/time fields', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Enable shows/hides field, Label changes title, Required controls validation.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Schedule Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup Settings > Pickup Schedule Title (Label + Enable)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Heading above pickup fields', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Enable shows/hides heading and Label sets the heading text.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Show Pickup Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup Settings > Show Pickup Schedule On', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Controls field placement on Cart/Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Lets you show pickup fields on Checkout only, Cart only, or both pages.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';

        echo '<h3 id="nacs-doc-advanced">' . esc_html__('3. Advanced Rules (inside Delivery/Pickup tabs)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p>' . esc_html__('There is no separate Advanced Rules tab. These controls are part of Delivery Settings and Pickup Settings.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:28%;">' . esc_html__('Field', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:42%;">' . esc_html__('What it controls', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:30%;">' . esc_html__('Example', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Enable Advanced Rules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Master switch for all advanced controls below.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Disabled = lead/max/filters/blackouts are ignored', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Lead Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Minimum number of days from today before delivery date can be selected.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('2 = today and tomorrow blocked', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Maximum future booking window for delivery.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('15 = only next 15 days allowed', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Lead Days / Pickup Max Booking Days', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Same behavior as delivery lead/max, but for pickup schedule.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Lead 1, Max 10 for pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Block selected weekdays every week for delivery.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Sunday selected = all Sundays blocked', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Recurring Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Block selected weekdays every week for pickup.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Saturday selected = all Saturdays blocked for pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Show Delivery type only for selected shipping methods. Leave empty to allow all.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Flat rate only', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Shipping Methods', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Show Pickup type only for selected shipping methods. Leave empty to allow all.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Local pickup only', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Show Delivery type only for selected shipping zones. Leave empty to allow all zones.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Only India zone', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Zones', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Show Pickup type only for selected shipping zones. Leave empty to allow all zones.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Only local city zone', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Enable Customer Reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Global switch for customer-side reschedule on My Account. Admin can always reschedule from order edit.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Enabled + order-level allow = customer can reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Customer Reschedule Allowed Statuses', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Customer can reschedule only when order is in selected statuses.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('pending, processing, on-hold', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Reschedule Pricing Mode', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Keep original pricing blocks reschedule when selected slot changes amount. Recalculate mode applies amount delta to order.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Keep original pricing (recommended)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Block complete date periods for delivery. Customer cannot select any date in that range.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('24-12-2026 to 31-12-2026 for holiday closure', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Blackout Date Ranges', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Same as delivery blackout ranges, but for pickup.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('01-01-2027 single-day pickup block', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery option appears only when cart contains at least one selected product.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Select Product A + Product B, cart must contain either', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Allowed Products', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup option appears only when cart contains at least one selected product.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Only fresh items can be pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Delivery Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Delivery option appears only when cart contains product(s) from selected WooCommerce categories.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Frozen Foods category required for delivery', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Allowed Categories', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Pickup option appears only when cart contains product(s) from selected categories.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td><code>' . esc_html__('Ready to Eat category available for pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code></td></tr>';
        echo '</tbody></table>';

        echo '<div class="nacs-doc-note">';
        echo '<p><strong>' . esc_html__('Important behavior', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> ' . esc_html__('If a filter field is empty, that specific filter is not applied. Checkout always validates these rules server-side, so blocked selections cannot be bypassed.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</div>';

        echo '<h3 id="nacs-doc-slots">' . esc_html__('4. Tab: Time Slots', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Create slots with Name, For (All/Delivery/Pickup), Day, Start, End, Max Orders, and Price Adjustment.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('If Name is empty, checkout shows only the time range (example: 9:00 AM - 12:00 PM).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Positive adjustment adds fee, negative adjustment applies discount.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Max Orders limits slot capacity per date and per schedule type.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';
        echo '<p><strong>' . esc_html__('Time Slots field-by-field meaning', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:16%;">' . esc_html__('Field', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:24%;">' . esc_html__('Set in Admin', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:24%;">' . esc_html__('Shown on Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:36%;">' . esc_html__('Meaning and behavior', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Name', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Name column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Before time range in slot dropdown', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Optional display title for slot. If empty, checkout shows only time range.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('For', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > For column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Determines slot visibility by selected schedule type', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('All = slot visible for both Delivery and Pickup. Delivery = only Delivery. Pickup = only Pickup.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Day', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Day column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Slot list updates after date selection', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('All Days = available every day. Specific day = available only when selected date is that weekday.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Start', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Start column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Part of displayed slot time range', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Start time of slot window in 12-hour format selection.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('End', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > End column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Part of displayed slot time range', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('End time of slot window. Should be later than Start for clear display and scheduling logic.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Max Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Max Orders column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Controls slot availability per date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Per-slot daily capacity. When reached for a date/type, that slot is blocked for new orders on that date.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Price Adjustment', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Price Adjustment column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Affects order total when slot selected', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Positive amount adds fee, negative amount adds discount. Label text is controlled from Delivery/Pickup settings.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Action', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Time Slots table > Action column', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Not shown to customer', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Remove deletes slot row from configuration after Save Settings.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';
        echo '<p><strong>' . esc_html__('How slot text is shown on checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<ul>';
        echo '<li>' . esc_html__('If Name is set: Example "Afternoon (12:00 PM - 4:00 PM)".', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('If Name is empty: Example "9:00 AM - 12:00 PM".', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('If schedule type is Pickup, only Pickup or All slots are listed (same rule for Delivery).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-holidays">' . esc_html__('5. Tab: Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Manage delivery and pickup holidays with datepicker and removable date tags.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Holiday dates are blocked in calendar UI and validated again on checkout submit.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Holiday block works per schedule type, so delivery holidays and pickup holidays can be configured differently.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';
        echo '<p><strong>' . esc_html__('Holidays field-by-field meaning', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:20%;">' . esc_html__('Field', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:30%;">' . esc_html__('Set in Admin', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:20%;">' . esc_html__('Shown on Checkout', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:30%;">' . esc_html__('Meaning and behavior', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Delivery Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Holidays tab > Delivery holiday picker + tags list', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Delivery calendar only', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Selected dates are disabled/blocked only when customer chooses Delivery on checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Pickup Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Holidays tab > Pickup holiday picker + tags list', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Pickup calendar only', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Selected dates are disabled/blocked only when customer chooses Pickup on checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Date Picker', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Holiday date input with calendar popup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Not shown to customer', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Used by admin to choose holiday date quickly in configured date format.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Add Date button', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Next to each holiday picker', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Not shown to customer', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Adds selected date into holiday tags list (saved after Save Settings).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Holiday tags', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Holidays tab > tags container', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Blocked/disabled date in frontend calendar', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Each tag is one blocked date. Remove icon deletes that holiday date from list.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('Important: Holidays are also server-side validated at checkout submission, so blocked dates cannot be bypassed using browser/manual requests.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<h3 id="nacs-doc-calendar-sync">' . esc_html__('6. Tab: Calendar Sync', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Public ICS Feed URL: Share this URL in Google Calendar, Apple Calendar, Outlook, or any iCal-compatible app.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Download ICS Now: Exports the current schedule events as a .ics file for manual import.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Regenerate Feed Token: Invalidates previously shared feed links and generates a new secure URL.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-analytics">' . esc_html__('7. Tab: Analytics', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('View modes: Summary and Order Calendar.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Summary: Uses date range + filters (Type, Order Status, Category, Shipping Method) and shows KPIs/tables.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Order Calendar: Uses month navigation with the same operational filters (except date range), and displays orders day-wise.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Calendar popup shows order details including schedule type, date, time slot, and instructions when available.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-exports">' . esc_html__('8. Tab: Exports', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Export CSV by date range and filters to download schedule-level reporting data.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Export includes order number, customer details, delivery/pickup type, date, slot, instructions, and amounts.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-notifications">' . esc_html__('9. Tab: Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p>' . esc_html__('Notifications tab contains 5 sub-tabs: Email Notifications, Admin Alerts, Send Alerts, SMS Notifications, and SMS Gateway.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:22%;">' . esc_html__('Sub-tab', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:38%;">' . esc_html__('Purpose', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:40%;">' . esc_html__('Key fields and behavior', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('Email Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Create automatic customer email templates.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Template status, title, subject, heading, content, and trigger rules (before/after, unit, value, delivery/pickup scope).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('SMS Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Create automatic customer SMS templates.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Template status, title, SMS content, trigger rules, and per-template test SMS with gateway response output.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Admin Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Configure automatic summary emails to store admin.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Enable next-day alert, include same-day orders, and cron guidance. Alerts run through WordPress cron.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('Send Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Manually send alerts for selected orders.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Input order IDs/order numbers, subject, and content. Send Email and Send SMS buttons are separate actions.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('SMS Gateway', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Configure generic provider API for SMS delivery.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td><td>' . esc_html__('Supports GET/POST, custom headers, query/body templates, success keyword matching, and placeholder-based payload generation.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';

        echo '<p><strong>' . esc_html__('SMS Gateway placeholders', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<ul>';
        echo '<li>' . esc_html__('Standard placeholders: {phone}, {message}, {phone_json}, {message_json}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Custom aliases: {NACS_TECH_MOBILE}, {NACS_TECH_TEXT}, {NACS_TECH_MOBILE_JSON}, {NACS_TECH_TEXT_JSON}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('GET validation: query template must contain {phone} and {message}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('POST validation: body template must contain {phone}/{message} or {phone_json}/{message_json}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';
        echo '<h4 id="nacs-doc-sms-gateway">' . esc_html__('SMS Gateway Setup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h4>';
        echo '<table class="widefat striped nacs-doc-table">';
        echo '<thead><tr>';
        echo '<th style="width:18%;">' . esc_html__('Step', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:82%;">' . esc_html__('What to set and why', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr><td><strong>' . esc_html__('1) Enable SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Turn on "Enable SMS Notifications". Without this, no automatic or manual SMS will be sent.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('2) Auto SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Turn on "Enable Automatic SMS" only when you want cron-based SMS from active SMS templates.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('3) HTTP Method', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Choose GET or POST exactly as required by your SMS provider API.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('4) Gateway URL', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Enter the base endpoint URL provided by your SMS gateway service.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('5) Headers', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Optional. Add one header per line. Example: Content-Type: application/json', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('6) Query/Body Template', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('If method is GET, fill GET Query Template. If method is POST, fill POST Body Template. Use placeholders so plugin can inject phone/message dynamically.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('7) Success Keyword', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Optional safety check. If set, response body must contain this keyword for SMS to be marked as success.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '<tr><td><strong>' . esc_html__('8) Test SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></td><td>' . esc_html__('Use "Send Test SMS" in SMS Notifications template form. It returns HTTP code, response body, and transport error (if any).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        echo '</tbody></table>';
        echo '<p><strong>' . esc_html__('Template examples', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<ul>';
        echo '<li><code>' . esc_html__('GET Query Template', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code>: <code>User=abc&Password=xyz&Number={phone}&Text={message}</code></li>';
        echo '<li><code>' . esc_html__('POST form-urlencoded', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code>: <code>phone={phone}&message={message}</code></li>';
        echo '<li><code>' . esc_html__('POST JSON', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</code>: <code>{"Number":{phone_json},"Text":{message_json}}</code></li>';
        echo '</ul>';
        echo '<p class="description">' . esc_html__('Validation rules: GET requires {phone} + {message}. POST requires {phone}/{message} OR {phone_json}/{message_json}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<p><a href="#nacs-doc-index">' . esc_html__('Back to Quick Index', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a></p>';

        echo '<h3 id="nacs-doc-documentation">' . esc_html__('10. Tab: Documentation', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p>' . esc_html__('This tab is the built-in reference for store admins. Use it as a settings guide before enabling schedules on live checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<h3 id="nacs-doc-help">' . esc_html__('11. Tab: Help', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Use Subject, Email, and Message to contact support directly from plugin settings.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Messages are sent to info@nacstech.in by WordPress mail.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('If you are on localhost and email fails, configure SMTP first.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-checkout-flow">' . esc_html__('12. Checkout and Validation Flow', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('If both Delivery and Pickup are enabled and allowed by rules, customer can switch between both schedule types on checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Cart to checkout carry-forward: selections made on Cart are saved and prefilled automatically on Checkout.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Block pages support: Checkout Block uses checkout fallback rendering; Cart Block injects schedule fields into cart totals block (no full cart layout replacement).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Field labels, required rules, instructions, and slots change instantly based on selected type.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Validation runs both in UI and server-side. Invalid date/slot submissions are rejected even if someone bypasses browser controls.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Date blocking can come from holidays, recurring holidays, blackout ranges, lead/max rules, day-wise cut-off, shipping filters, zone filters, and product/category filters.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-orders-reschedule">' . esc_html__('13. Orders, Reschedule, and Cron', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Order admin list and order detail show combined schedule data: Type, Date, Time Slot, and Instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Admin can reschedule from order edit. Customer reschedule requires global enable, order permission, and matching order status.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Reschedule pricing mode controls whether slot price changes are allowed (Keep Original Pricing or Recalculate).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Automatic email/SMS notifications and admin alerts run through WordPress cron. On low-traffic sites, configure a real server cron for reliable scheduling.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '<h3 id="nacs-doc-quick-examples">' . esc_html__('14. Quick Setup Examples', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ol>';
        echo '<li><strong>' . esc_html__('Festival shutdown', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> ' . esc_html__('Add both delivery and pickup blackout range from 24-12-2026 to 31-12-2026.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li><strong>' . esc_html__('Pickup only for specific catalog', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> ' . esc_html__('Set Pickup Allowed Categories/Products and leave Delivery Allowed Categories/Products empty or stricter.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li><strong>' . esc_html__('Rush fee slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> ' . esc_html__('Create one slot with positive Price Adjustment and a clear slot name like Express.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ol>';

        echo '<h3 id="nacs-doc-troubleshooting">' . esc_html__('15. Troubleshooting Checklist', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<ul>';
        echo '<li>' . esc_html__('Date unexpectedly blocked: check Holidays, Recurring Holidays, Blackout Ranges, Lead/Max limits, and Day-wise Cut-off.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Delivery or Pickup option not showing: check enable switch + shipping method + zone + product/category filters + advanced rules switch.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('SMS not sent: verify SMS Gateway URL, method, headers, placeholder format, and success keyword conditions.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '<li>' . esc_html__('Automatic alerts not sent on time: ensure WordPress cron is running regularly (or set server cron).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</li>';
        echo '</ul>';

        echo '</div>';
    }

    private function NACS_render_help_tab(): void
    {
        $default_email = (string) get_option('woocommerce_email_from_address', '');
        if (! is_email($default_email)) {
            $default_email = (string) get_option('admin_email', '');
        }

        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Help', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p>' . esc_html__('If you find any bug or want to improve any functionality, send details from this form.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<p>' . esc_html__('Your message will be sent to: info@nacstech.in', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row"><label for="nacs-help-subject">' . esc_html__('Subject', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th><td>';
        echo '<input type="text" id="nacs-help-subject" class="regular-text nacs-help-full" maxlength="150" />';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="nacs-help-email">' . esc_html__('Email', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th><td>';
        printf(
            '<input type="email" id="nacs-help-email" class="regular-text nacs-help-full" value="%1$s" placeholder="you@example.com" />',
            esc_attr($default_email)
        );
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="nacs-help-message">' . esc_html__('Message', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th><td>';
        echo '<textarea id="nacs-help-message" class="large-text" rows="8" placeholder="' . esc_attr__('Write bug details, steps to reproduce, or feature improvement request.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '"></textarea>';
        echo '</td></tr>';
        echo '</table>';

        echo '<p>';
        echo '<button type="button" class="button button-primary" id="nacs-help-send-btn">' . esc_html__('Send to Support', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button> ';
        echo '<span class="spinner" id="nacs-help-send-spinner"></span>';
        echo '</p>';
        echo '<p class="description"><em>' . esc_html__('If sending fails on localhost, configure SMTP/plugin mail settings in WordPress first.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</em></p>';
        echo '<div id="nacs-ddts-help-notice" class="notice" style="display:none;"><p></p></div>';
        echo '</div>';
    }

    private function NACS_render_calendar_sync_tab(): void
    {
        $token_regenerated = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $token_regenerated = isset($_GET['nacs_token_regenerated']) ? sanitize_text_field(wp_unslash($_GET['nacs_token_regenerated'])) : '';
            }
        }
        $feed_url = $this->NACS_get_calendar_feed_url();
        $download_url = wp_nonce_url(
            add_query_arg(['action' => 'nacs_download_calendar_ics'], admin_url('admin-post.php')),
            'nacs_download_calendar_ics',
            '_wpnonce'
        );
        $webcal_url = preg_replace('#^https?://#', 'webcal://', $feed_url);

        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Calendar Sync', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p>' . esc_html__('Use the ICS feed URL to subscribe in Google Calendar, Apple Calendar, Outlook, or any calendar app that supports iCal feeds.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        if ('1' === $token_regenerated) {
            echo '<div class="notice notice-success"><p>' . esc_html__('Calendar sync token regenerated successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p></div>';
        }

        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row">' . esc_html__('Public ICS Feed URL', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        printf('<input type="text" class="regular-text nacs-help-full" readonly value="%s" />', esc_attr($feed_url));
        echo '<p class="description">' . esc_html__('Keep this URL private. Anyone with this token URL can access scheduled events.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Webcal URL', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><td>';
        printf('<input type="text" class="regular-text nacs-help-full" readonly value="%s" />', esc_attr((string) $webcal_url));
        echo '<p class="description">' . esc_html__('For clients that require webcal:// subscription links.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</td></tr>';
        echo '</table>';

        echo '<p>';
        printf('<a href="%1$s" class="button button-primary">%2$s</a> ', esc_url($download_url), esc_html__('Download ICS Now', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</p>';

        echo '<form method="post" style="margin-top:12px;">';
        wp_nonce_field('nacs_calendar_sync_action', 'nacs_calendar_sync_nonce');
        echo '<input type="hidden" name="nacs_calendar_sync_action" value="regenerate-token" />';
        echo '<button type="submit" class="button">' . esc_html__('Regenerate Feed Token', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '<p class="description">' . esc_html__('Regenerating token invalidates old feed URLs immediately.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</form>';
        echo '</div>';
    }

    private function NACS_render_analytics_tab(): void
    {
        $view = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view = isset($_GET['nacs_analytics_view']) ? sanitize_key(wp_unslash($_GET['nacs_analytics_view'])) : '';
            }
        }
        if (! in_array($view, ['summary', 'calendar'], true)) {
            $view = 'summary';
        }

        $filters = $this->NACS_get_reporting_filters('analytics');
        $calendar_month = current_time('Y-m');
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $requested_month = isset($_GET['nacs_analytics_month']) ? sanitize_text_field(wp_unslash($_GET['nacs_analytics_month'])) : '';
                if (preg_match('/^\d{4}-\d{2}$/', $requested_month)) {
                    $calendar_month = $requested_month;
                }
            }
        }
        $month_date = \DateTimeImmutable::createFromFormat('Y-m-d', $calendar_month . '-01', wp_timezone());
        if ('calendar' === $view && $month_date) {
            $filters['from'] = $month_date->format('Y-m-d');
            $filters['to'] = $month_date->modify('last day of this month')->format('Y-m-d');
        }
        $orders = $this->NACS_get_filtered_scheduled_orders($filters);

        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Analytics', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p class="description">' . esc_html__('Track scheduled order volume, type split, and top-performing time slots for the selected date window.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        $base_tab_args = [
            'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
            'tab' => 'analytics',
            'nacs_schedule_type_filter' => $filters['type'],
            'nacs_order_status_filter' => $filters['status'],
            'nacs_category_filter' => (string) $filters['category_id'],
            'nacs_shipping_method_filter' => $filters['shipping_method'],
        ];
        $summary_tab_url = add_query_arg(
            [
                'nacs_analytics_view' => 'summary',
                'nacs_from_date' => $filters['from'],
                'nacs_to_date' => $filters['to'],
            ],
            add_query_arg($base_tab_args, admin_url('admin.php'))
        );
        $calendar_tab_url = add_query_arg(
            [
                'nacs_analytics_view' => 'calendar',
                'nacs_analytics_month' => $calendar_month,
            ],
            add_query_arg($base_tab_args, admin_url('admin.php'))
        );
        $base_url = add_query_arg(
            [
                'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                'tab' => 'analytics',
                'nacs_analytics_view' => $view,
            ],
            admin_url('admin.php')
        );

        echo '<h2 class="nav-tab-wrapper" style="margin-bottom:12px;">';
        printf(
            '<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
            esc_url($summary_tab_url),
            esc_attr('summary' === $view ? 'nav-tab-active' : ''),
            esc_html__('Summary', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf(
            '<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
            esc_url($calendar_tab_url),
            esc_attr('calendar' === $view ? 'nav-tab-active' : ''),
            esc_html__('Order Calendar', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        echo '</h2>';

        echo '<form method="get" class="nacs-analytics-filter-form">';
        echo '<input type="hidden" name="page" value="nacs-delivery-settings" />';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('nacs_ddts_view_settings')) . '" />';
        echo '<input type="hidden" name="tab" value="analytics" />';
        echo '<input type="hidden" name="nacs_analytics_view" value="' . esc_attr($view) . '" />';
        if ('summary' === $view) {
            echo '<label>' . esc_html__('From', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <input type="date" name="nacs_from_date" value="' . esc_attr($filters['from']) . '" /></label>';
            echo '<label>' . esc_html__('To', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <input type="date" name="nacs_to_date" value="' . esc_attr($filters['to']) . '" /></label>';
        } else {
            echo '<input type="hidden" name="nacs_analytics_month" value="' . esc_attr($calendar_month) . '" />';
        }
        echo '<label>' . esc_html__('Type', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <select name="nacs_schedule_type_filter">';
        $type_options = [
            'all' => __('All', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'delivery' => __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'pickup' => __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];
        foreach ($type_options as $key => $label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($key), selected($filters['type'], $key, false), esc_html($label));
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <select name="nacs_order_status_filter">';
        foreach ($this->NACS_get_order_status_filter_options() as $status_key => $status_label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($status_key), selected($filters['status'], $status_key, false), esc_html($status_label));
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Category', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <select name="nacs_category_filter">';
        foreach ($this->NACS_get_category_filter_options() as $category_id => $category_label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr((string) $category_id), selected((string) $filters['category_id'], (string) $category_id, false), esc_html($category_label));
        }
        echo '</select></label>';
        echo '<label>' . esc_html__('Shipping Method', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <select name="nacs_shipping_method_filter">';
        foreach ($this->NACS_get_shipping_method_filter_options() as $method_id => $method_label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr((string) $method_id), selected((string) $filters['shipping_method'], (string) $method_id, false), esc_html($method_label));
        }
        echo '</select></label>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Apply', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button> ';
        printf('<a href="%s" class="button">%s</a>', esc_url($base_url), esc_html__('Reset', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        echo '</form>';

        if ('summary' === $view) {
            $summary = $this->NACS_build_analytics_summary($orders);

            echo '<div class="nacs-analytics-kpis">';
            echo '<div class="nacs-kpi-card"><span>' . esc_html__('Total Scheduled Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</span><strong>' . esc_html((string) $summary['total']) . '</strong></div>';
            echo '<div class="nacs-kpi-card"><span>' . esc_html__('Delivery Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</span><strong>' . esc_html((string) $summary['delivery']) . '</strong></div>';
            echo '<div class="nacs-kpi-card"><span>' . esc_html__('Pickup Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</span><strong>' . esc_html((string) $summary['pickup']) . '</strong></div>';
            echo '<div class="nacs-kpi-card"><span>' . esc_html__('Unique Slots Used', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</span><strong>' . esc_html((string) $summary['unique_slots']) . '</strong></div>';
            echo '</div>';

            echo '<h3>' . esc_html__('Top Time Slots', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
            echo '<table class="widefat striped nacs-doc-table"><thead><tr><th>' . esc_html__('Slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><th style="width:180px;">' . esc_html__('Order Count', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th></tr></thead><tbody>';
            if (empty($summary['slot_counts'])) {
                echo '<tr><td colspan="2">' . esc_html__('No slot data for selected filters.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
            } else {
                $printed = 0;
                foreach ($summary['slot_counts'] as $slot => $count) {
                    echo '<tr><td>' . esc_html((string) $slot) . '</td><td><strong>' . esc_html((string) $count) . '</strong></td></tr>';
                    $printed++;
                    if ($printed >= 10) {
                        break;
                    }
                }
            }
            echo '</tbody></table>';

            echo '<h3>' . esc_html__('Daily Schedule Volume', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
            echo '<table class="widefat striped nacs-doc-table"><thead><tr><th>' . esc_html__('Schedule Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th><th style="width:180px;">' . esc_html__('Order Count', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th></tr></thead><tbody>';
            if (empty($summary['date_counts'])) {
                echo '<tr><td colspan="2">' . esc_html__('No schedule dates found for selected filters.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
            } else {
                foreach ($summary['date_counts'] as $date => $count) {
                    echo '<tr><td>' . esc_html($this->NACS_format_date_display((string) $date)) . '</td><td><strong>' . esc_html((string) $count) . '</strong></td></tr>';
                }
            }
            echo '</tbody></table>';
        } else {
            $calendar = $this->NACS_build_analytics_calendar($orders, $calendar_month);
            $prev_month = $month_date ? $month_date->modify('-1 month')->format('Y-m') : $calendar_month;
            $next_month = $month_date ? $month_date->modify('+1 month')->format('Y-m') : $calendar_month;
            $common_args = [
                'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                'tab' => 'analytics',
                'nacs_analytics_view' => 'calendar',
                'nacs_schedule_type_filter' => $filters['type'],
                'nacs_order_status_filter' => $filters['status'],
                'nacs_category_filter' => (string) $filters['category_id'],
                'nacs_shipping_method_filter' => $filters['shipping_method'],
            ];
            $prev_url = add_query_arg(array_merge($common_args, ['nacs_analytics_month' => $prev_month]), admin_url('admin.php'));
            $next_url = add_query_arg(array_merge($common_args, ['nacs_analytics_month' => $next_month]), admin_url('admin.php'));

            echo '<h3>' . esc_html__('Calendar View', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
            echo '<div class="nacs-analytics-calendar-wrap">';
            echo '<div class="nacs-analytics-calendar-toolbar">';
            printf('<a href="%1$s" class="button button-secondary nacs-calendar-nav-btn nacs-calendar-nav-prev">%2$s</a>', esc_url($prev_url), esc_html__('Prev', 'nacstech-delivery-and-pickup-date-time-scheduler'));
            echo '<h3 class="nacs-analytics-calendar-title">' . esc_html((string) $calendar['month_label']) . '</h3>';
            printf('<a href="%1$s" class="button button-secondary nacs-calendar-nav-btn nacs-calendar-nav-next">%2$s</a>', esc_url($next_url), esc_html__('Next', 'nacstech-delivery-and-pickup-date-time-scheduler'));
            echo '</div>';
            echo '<table class="widefat nacs-analytics-calendar-table"><thead><tr>';
            $day_headers = [__('Sun', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Mon', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Tue', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Wed', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Thu', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Fri', 'nacstech-delivery-and-pickup-date-time-scheduler'), __('Sat', 'nacstech-delivery-and-pickup-date-time-scheduler')];
            $today_date = current_time('Y-m-d');
            foreach ($day_headers as $header) {
                echo '<th>' . esc_html($header) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ((array) $calendar['weeks'] as $week) {
                echo '<tr>';
                foreach ((array) $week as $cell) {
                    $is_current = ! empty($cell['is_current_month']);
                    $is_today = isset($cell['date']) && $cell['date'] === $today_date;
                    $cell_class = $is_current ? 'nacs-calendar-day' : 'nacs-calendar-day nacs-calendar-day-muted';
                    if ($is_today) {
                        $cell_class .= ' nacs-calendar-day-today';
                    }
                    echo '<td class="' . esc_attr($cell_class) . '">';
                    echo '<div class="nacs-calendar-day-card">';
                    echo '<div class="nacs-calendar-day-head">';
                    echo '<span class="nacs-calendar-date">' . esc_html((string) $cell['day']) . '</span>';
                    if ($is_today) {
                        echo '<span class="nacs-calendar-today-pill">' . esc_html__('Today', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</span>';
                    }
                    echo '</div>';
                    if (! empty($cell['events']) && is_array($cell['events'])) {
                        $shown = 0;
                        foreach ($cell['events'] as $event) {
                            if (! is_array($event)) {
                                continue;
                            }
                            echo '<button type="button" class="nacs-calendar-event"';
                            echo ' data-order-id="' . esc_attr((string) ($event['order_id'] ?? '')) . '"';
                            echo ' data-order-number="' . esc_attr((string) ($event['order_number'] ?? '')) . '"';
                            echo ' data-product-label="' . esc_attr((string) ($event['product_label'] ?? '')) . '"';
                            echo ' data-customer="' . esc_attr((string) ($event['customer'] ?? '')) . '"';
                            echo ' data-schedule-type="' . esc_attr((string) ($event['schedule_type_label'] ?? '')) . '"';
                            echo ' data-date-label="' . esc_attr((string) ($event['date_label'] ?? '')) . '"';
                            echo ' data-time-slot="' . esc_attr((string) ($event['time_slot'] ?? '')) . '"';
                            echo ' data-instructions="' . esc_attr((string) ($event['instructions'] ?? '')) . '"';
                            echo ' data-order-url="' . esc_url((string) ($event['order_url'] ?? '')) . '"';
                            echo ' data-image-url="' . esc_url((string) ($event['image_url'] ?? '')) . '"';
                            echo '>';
                            echo esc_html((string) ($event['event_label'] ?? ''));
                            echo '</button>';
                            $shown++;
                            if ($shown >= 3) {
                                break;
                            }
                        }
                        if (count($cell['events']) > 3) {
                            /* translators: %d: number of additional hidden calendar events in a day cell. */
                            printf('<div class="nacs-calendar-more">%s</div>', esc_html(sprintf(__('+%d more', 'nacstech-delivery-and-pickup-date-time-scheduler'), count($cell['events']) - 3)));
                        }
                    }
                    echo '</div>';
                    echo '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
            echo '</div>';
        }

        echo '<div class="nacs-calendar-modal" id="nacs-calendar-order-modal" aria-hidden="true">';
        echo '<div class="nacs-calendar-modal-backdrop"></div>';
        echo '<div class="nacs-calendar-modal-card" role="dialog" aria-modal="true" aria-labelledby="nacs-calendar-modal-title">';
        echo '<div class="nacs-calendar-modal-head">';
        echo '<h3 id="nacs-calendar-modal-title" class="nacs-calendar-modal-title">' . esc_html__('Order', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <span id="nacs-calendar-modal-order-number">#0</span></h3>';
        echo '<button type="button" class="nacs-calendar-modal-close" aria-label="' . esc_attr__('Close', 'nacstech-delivery-and-pickup-date-time-scheduler') . '">×</button>';
        echo '</div>';
        echo '<div class="nacs-calendar-modal-body">';
        echo '<div class="nacs-calendar-modal-media"><img id="nacs-calendar-modal-image" src="" alt="" /></div>';
        echo '<div class="nacs-calendar-modal-meta">';
        echo '<p><strong>' . esc_html__('Product', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-product"></span></p>';
        echo '<p><strong>' . esc_html__('Customer', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-customer"></span></p>';
        echo '<p><strong>' . esc_html__('Type', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-type"></span></p>';
        echo '<p><strong>' . esc_html__('Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-date"></span></p>';
        echo '<p><strong>' . esc_html__('Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-time-slot"></span></p>';
        echo '<p><strong>' . esc_html__('Instructions', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> <span id="nacs-calendar-modal-instructions"></span></p>';
        echo '</div>';
        echo '</div>';
        echo '<div class="nacs-calendar-modal-footer">';
        echo '<a href="#" target="_blank" rel="noopener noreferrer" class="button button-primary button-large" id="nacs-calendar-modal-view-order">' . esc_html__('View Order', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</a>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }

    private function NACS_render_reminders_tab(): void
    {
        $sub_tab = '';
        $notice = '';
        $notice_type = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $sub_tab = isset($_GET['nacs_reminder_tab']) ? sanitize_key(wp_unslash($_GET['nacs_reminder_tab'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $notice = isset($_GET['nacs_reminder_notice']) ? sanitize_text_field(wp_unslash($_GET['nacs_reminder_notice'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $notice_type = isset($_GET['nacs_reminder_notice_type']) ? sanitize_key(wp_unslash($_GET['nacs_reminder_notice_type'])) : '';
            }
        }
        if (! in_array($sub_tab, ['customer-templates', 'sms-templates', 'admin-reminder', 'sms-gateway', 'manual-reminder'], true)) {
            $sub_tab = 'customer-templates';
        }

        $tabs = [
            'customer-templates' => __('Email Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'admin-reminder' => __('Admin Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual-reminder' => __('Send Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms-templates' => __('SMS Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms-gateway' => __('SMS Gateway', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];

        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p class="description">' . esc_html__('Configure email notifications, SMS notifications, admin alerts, and manual alerts for scheduled delivery/pickup orders.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        if ('' !== $notice) {
            if (! in_array($notice_type, ['success', 'error', 'warning'], true)) {
                $notice_type = 'success';
            }
            $notice_class = 'notice-success';
            if ('error' === $notice_type) {
                $notice_class = 'notice-error';
            } elseif ('warning' === $notice_type) {
                $notice_class = 'notice-warning';
            }
            $notice_text = $this->NACS_get_reminder_notice_text($notice);
            if (in_array($notice, ['sms_test_sent', 'sms_test_failed'], true)) {
                $test_result = $this->NACS_get_sms_test_result();
                if (is_array($test_result) && ! empty($test_result)) {
                    $status_code = isset($test_result['code']) ? absint((int) $test_result['code']) : 0;
                    $error_text = isset($test_result['error']) ? sanitize_text_field((string) $test_result['error']) : '';
                    $body_text = isset($test_result['body']) ? sanitize_textarea_field((string) $test_result['body']) : '';
                    if (strlen($body_text) > 500) {
                        $body_text = substr($body_text, 0, 500) . '...';
                    }
                    $notice_text .= ' | HTTP: ' . $status_code;
                    if ('' !== $error_text) {
                        $notice_text .= ' | Error: ' . $error_text;
                    }
                    if ('' !== trim($body_text)) {
                        $notice_text .= ' | Response: ' . $body_text;
                    }
                }
            }
            echo '<div class="notice ' . esc_attr($notice_class) . ' is-dismissible"><p>' . esc_html($notice_text) . '</p></div>';
        }

        echo '<h2 class="nav-tab-wrapper nacs-inner-tab-nav">';
        foreach ($tabs as $key => $label) {
            $url = add_query_arg(
                [
                    'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                    'tab' => 'reminders',
                    'nacs_reminder_tab' => $key,
                ],
                admin_url('admin.php')
            );
            $class = 'nav-tab' . ($key === $sub_tab ? ' nav-tab-active' : '');
            printf('<a href="%1$s" class="%2$s">%3$s</a>', esc_url($url), esc_attr($class), esc_html($label));
        }
        echo '</h2>';

        if ('customer-templates' === $sub_tab) {
            $this->NACS_render_customer_templates_sub_tab();
        } elseif ('sms-templates' === $sub_tab) {
            $this->NACS_render_sms_templates_sub_tab();
        } elseif ('admin-reminder' === $sub_tab) {
            $this->NACS_render_admin_reminder_sub_tab();
        } elseif ('sms-gateway' === $sub_tab) {
            $this->NACS_render_sms_gateway_sub_tab();
        } else {
            $this->NACS_render_manual_reminder_sub_tab();
        }

        echo '</div>';
    }

    private function NACS_render_customer_templates_sub_tab(): void
    {
        $templates = $this->NACS_get_reminder_templates();
        $edit_id = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $edit_id = isset($_GET['nacs_edit_template']) ? sanitize_text_field(wp_unslash($_GET['nacs_edit_template'])) : '';
            }
        }
        $edit_template = null;
        foreach ($templates as $template) {
            if ((string) $template['id'] === $edit_id) {
                $edit_template = $template;
                break;
            }
        }
        if (! is_array($edit_template)) {
            $edit_template = [
                'id' => '',
                'status' => 'yes',
                'title' => '',
                'email_subject' => '[{blogname}] Delivery/Pickup alert for {delivery_date}',
                'email_heading' => 'Delivery Alert',
                'email_content' => '<p>Hi {customer_first_name}, this is an alert for your order {order_number} scheduled on {delivery_date} at {delivery_time}.</p><p>{order_details}</p>',
                'trigger_value' => 1,
                'trigger_unit' => 'hours',
                'trigger_timing' => 'before_delivery',
            ];
        }

        echo '<div class="nacs-reminder-card">';
        echo '<h3>' . esc_html__('Email Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p class="description">' . esc_html__('Manage automated notification templates and trigger timing for delivery/pickup schedules.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post" class="nacs-reminder-list-form">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="bulk_templates" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="customer-templates" />';
        echo '<table class="widefat striped nacs-reminder-table"><thead><tr>';
        echo '<th style="width:44px;"><input type="checkbox" id="nacs-select-all-reminders" /></th>';
        echo '<th style="width:120px;">' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Notification Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:280px;">' . esc_html__('Send Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:130px;">' . esc_html__('Actions', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        if (empty($templates)) {
            echo '<tr><td colspan="5">' . esc_html__('No notification templates found.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        } else {
            foreach ($templates as $template) {
                $edit_url = add_query_arg(
                    [
                        'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                        'tab' => 'reminders',
                        'nacs_reminder_tab' => 'customer-templates',
                        'nacs_edit_template' => $template['id'],
                    ],
                    admin_url('admin.php')
                );
                echo '<tr>';
                echo '<td><input type="checkbox" name="selected_templates[]" value="' . esc_attr((string) $template['id']) . '" class="nacs-reminder-select-row" /></td>';
                echo '<td>';
                echo '<span class="nacs-reminder-status ' . esc_attr('yes' === (string) $template['status'] ? 'is-on' : 'is-off') . '">' . esc_html('yes' === (string) $template['status'] ? __('Active', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Inactive', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '</span>';
                echo '</td>';
                echo '<td>' . esc_html((string) $template['title']) . '</td>';
                echo '<td>' . esc_html($this->NACS_get_reminder_timing_label($template)) . '</td>';
                echo '<td>';
                printf('<a href="%1$s" class="button button-small">%2$s</a> ', esc_url($edit_url), esc_html__('Edit', 'nacstech-delivery-and-pickup-date-time-scheduler'));
                echo '<button type="submit" name="nacs_reminder_action" value="delete_template" class="button button-small nacs-danger-button" onclick="this.form.template_id.value=\'' . esc_js((string) $template['id']) . '\';return confirm(\'' . esc_js(__('Delete this notification template?', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '\');">' . esc_html__('Delete', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
                echo '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';
        echo '<input type="hidden" name="template_id" value="" />';
        echo '<div class="nacs-reminder-bulk-row">';
        echo '<select name="bulk_action"><option value="">' . esc_html__('Bulk Action', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="enable">' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="disable">' . esc_html__('Disable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="delete">' . esc_html__('Delete', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select> ';
        echo '<button type="submit" class="button">' . esc_html__('Apply', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</div>';
        echo '</form>';

        echo '<hr />';
        echo '<h3>' . esc_html('' !== (string) $edit_template['id'] ? __('Edit Notification Template', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Add New Notification', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '</h3>';
        echo '<form method="post" class="nacs-reminder-template-form">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="save_template" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="customer-templates" />';
        echo '<input type="hidden" name="template_id" value="' . esc_attr((string) $edit_template['id']) . '" />';

        echo '<div class="nacs-reminder-grid">';
        echo '<p><label>' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><select name="template_status"><option value="yes" ' . selected((string) $edit_template['status'], 'yes', false) . '>' . esc_html__('Enabled', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) $edit_template['status'], '', false) . '>' . esc_html__('Disabled', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select></p>';
        echo '<p><label>' . esc_html__('Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><input type="text" name="template_title" value="' . esc_attr((string) $edit_template['title']) . '" class="regular-text" /></p>';
        echo '<p><label>' . esc_html__('Email Subject', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><input type="text" name="template_email_subject" value="' . esc_attr((string) $edit_template['email_subject']) . '" class="regular-text" /></p>';
        echo '<p><label>' . esc_html__('Email Heading', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><input type="text" name="template_email_heading" value="' . esc_attr((string) $edit_template['email_heading']) . '" class="regular-text" /></p>';
        echo '</div>';

        echo '<p><label for="nacs-template-email-content-editor"><strong>' . esc_html__('Email Content', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label></p>';
        wp_editor(
            (string) $edit_template['email_content'],
            'nacs_template_email_content_editor',
            [
                'textarea_name' => 'template_email_content',
                'textarea_rows' => 8,
                'media_buttons' => true,
                'teeny' => false,
                'quicktags' => true,
            ]
        );
        echo '<p class="description">' . esc_html__('Tags: {order_date} {order_number} {customer_name} {customer_first_name} {customer_last_name} {delivery_date} {delivery_time} {order_details}', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<div class="nacs-reminder-trigger-row">';
        echo '<label>' . esc_html__('Trigger Alert', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<input type="number" min="1" step="1" name="template_trigger_value" value="' . esc_attr((string) absint((int) $edit_template['trigger_value'])) . '" />';
        echo '<select name="template_trigger_unit"><option value="hours" ' . selected((string) $edit_template['trigger_unit'], 'hours', false) . '>' . esc_html__('Hour(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="days" ' . selected((string) $edit_template['trigger_unit'], 'days', false) . '>' . esc_html__('Day(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="weeks" ' . selected((string) $edit_template['trigger_unit'], 'weeks', false) . '>' . esc_html__('Week(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '<select name="template_trigger_timing"><option value="before_delivery" ' . selected((string) $edit_template['trigger_timing'], 'before_delivery', false) . '>' . esc_html__('Before Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="after_delivery" ' . selected((string) $edit_template['trigger_timing'], 'after_delivery', false) . '>' . esc_html__('After Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="before_pickup" ' . selected((string) $edit_template['trigger_timing'], 'before_pickup', false) . '>' . esc_html__('Before Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="after_pickup" ' . selected((string) $edit_template['trigger_timing'], 'after_pickup', false) . '>' . esc_html__('After Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '</div>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save Email Notification', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></p>';
        echo '</form>';
        echo '<p class="description">' . esc_html__('Email notifications will be sent for orders placed after template creation.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</div>';
    }

    private function NACS_render_sms_templates_sub_tab(): void
    {
        $templates = $this->NACS_get_sms_templates();
        $edit_id = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce')) {
            if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $edit_id = isset($_GET['nacs_edit_sms_template']) ? sanitize_text_field(wp_unslash($_GET['nacs_edit_sms_template'])) : '';
            }
        }
        $edit_template = null;
        foreach ($templates as $template) {
            if ((string) $template['id'] === $edit_id) {
                $edit_template = $template;
                break;
            }
        }
        if (! is_array($edit_template)) {
            $edit_template = [
                'id' => '',
                'status' => 'yes',
                'title' => '',
                'sms_content' => 'Hi {customer_first_name}, your order {order_number} is scheduled on {delivery_date} at {delivery_time}.',
                'trigger_value' => 1,
                'trigger_unit' => 'hours',
                'trigger_timing' => 'before_delivery',
            ];
        }

        echo '<div class="nacs-reminder-card">';
        echo '<h3>' . esc_html__('SMS Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p class="description">' . esc_html__('Manage automated SMS templates and trigger timing independently from email.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post" class="nacs-reminder-list-form">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="bulk_sms_templates" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="sms-templates" />';
        echo '<table class="widefat striped nacs-reminder-table"><thead><tr>';
        echo '<th style="width:44px;"><input type="checkbox" id="nacs-select-all-reminders" /></th>';
        echo '<th style="width:120px;">' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('SMS Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:280px;">' . esc_html__('Send Time', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th style="width:130px;">' . esc_html__('Actions', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';
        if (empty($templates)) {
            echo '<tr><td colspan="5">' . esc_html__('No SMS templates found.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</td></tr>';
        } else {
            foreach ($templates as $template) {
                $edit_url = add_query_arg(
                    [
                        'page' => 'nacs-delivery-settings',
                '_wpnonce' => wp_create_nonce('nacs_ddts_view_settings'),
                        'tab' => 'reminders',
                        'nacs_reminder_tab' => 'sms-templates',
                        'nacs_edit_sms_template' => $template['id'],
                    ],
                    admin_url('admin.php')
                );
                echo '<tr>';
                echo '<td><input type="checkbox" name="selected_templates[]" value="' . esc_attr((string) $template['id']) . '" class="nacs-reminder-select-row" /></td>';
                echo '<td>';
                echo '<span class="nacs-reminder-status ' . esc_attr('yes' === (string) $template['status'] ? 'is-on' : 'is-off') . '">' . esc_html('yes' === (string) $template['status'] ? __('Active', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Inactive', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '</span>';
                echo '</td>';
                echo '<td>' . esc_html((string) $template['title']) . '</td>';
                echo '<td>' . esc_html($this->NACS_get_reminder_timing_label($template)) . '</td>';
                echo '<td>';
                printf('<a href="%1$s" class="button button-small">%2$s</a> ', esc_url($edit_url), esc_html__('Edit', 'nacstech-delivery-and-pickup-date-time-scheduler'));
                echo '<button type="submit" name="nacs_reminder_action" value="delete_sms_template" class="button button-small nacs-danger-button" onclick="this.form.template_id.value=\'' . esc_js((string) $template['id']) . '\';return confirm(\'' . esc_js(__('Delete this SMS template?', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '\');">' . esc_html__('Delete', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
                echo '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';
        echo '<input type="hidden" name="template_id" value="" />';
        echo '<div class="nacs-reminder-bulk-row">';
        echo '<select name="bulk_action"><option value="">' . esc_html__('Bulk Action', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="enable">' . esc_html__('Enable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="disable">' . esc_html__('Disable', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="delete">' . esc_html__('Delete', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select> ';
        echo '<button type="submit" class="button">' . esc_html__('Apply', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</div>';
        echo '</form>';

        echo '<hr />';
        echo '<h3>' . esc_html('' !== (string) $edit_template['id'] ? __('Edit SMS Template', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Add New SMS Notification', 'nacstech-delivery-and-pickup-date-time-scheduler')) . '</h3>';
        echo '<form method="post" class="nacs-reminder-template-form">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="save_sms_template" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="sms-templates" />';
        echo '<input type="hidden" name="template_id" value="' . esc_attr((string) $edit_template['id']) . '" />';

        echo '<div class="nacs-reminder-grid">';
        echo '<p><label>' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><select name="template_status"><option value="yes" ' . selected((string) $edit_template['status'], 'yes', false) . '>' . esc_html__('Enabled', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) $edit_template['status'], '', false) . '>' . esc_html__('Disabled', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select></p>';
        echo '<p><label>' . esc_html__('Title', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label><input type="text" name="template_title" value="' . esc_attr((string) $edit_template['title']) . '" class="regular-text" /></p>';
        echo '</div>';

        echo '<p><label for="nacs-template-sms-content"><strong>' . esc_html__('SMS Content', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label></p>';
        echo '<textarea id="nacs-template-sms-content" name="template_sms_content" rows="6" class="large-text">' . esc_textarea((string) $edit_template['sms_content']) . '</textarea>';
        echo '<p class="description">' . esc_html__('Tags: {order_date} {order_number} {customer_name} {customer_first_name} {customer_last_name} {delivery_date} {delivery_time} {order_details}', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<div class="nacs-reminder-trigger-row">';
        echo '<label>' . esc_html__('Trigger Alert', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<input type="number" min="1" step="1" name="template_trigger_value" value="' . esc_attr((string) absint((int) $edit_template['trigger_value'])) . '" />';
        echo '<select name="template_trigger_unit"><option value="hours" ' . selected((string) $edit_template['trigger_unit'], 'hours', false) . '>' . esc_html__('Hour(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="days" ' . selected((string) $edit_template['trigger_unit'], 'days', false) . '>' . esc_html__('Day(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="weeks" ' . selected((string) $edit_template['trigger_unit'], 'weeks', false) . '>' . esc_html__('Week(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '<select name="template_trigger_timing"><option value="before_delivery" ' . selected((string) $edit_template['trigger_timing'], 'before_delivery', false) . '>' . esc_html__('Before Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="after_delivery" ' . selected((string) $edit_template['trigger_timing'], 'after_delivery', false) . '>' . esc_html__('After Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="before_pickup" ' . selected((string) $edit_template['trigger_timing'], 'before_pickup', false) . '>' . esc_html__('Before Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="after_pickup" ' . selected((string) $edit_template['trigger_timing'], 'after_pickup', false) . '>' . esc_html__('After Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '</div>';

        echo '<p><label for="nacs-template-test-phone"><strong>' . esc_html__('Test SMS Number', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label><br />';
        echo '<input type="text" id="nacs-template-test-phone" name="template_test_phone" class="regular-text nacs-help-full" placeholder="' . esc_attr__('Example: 919999999999', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" /></p>';

        echo '<p class="nacs-reminder-actions-row">';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Save SMS Notification', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '<button type="submit" class="button" name="nacs_reminder_action" value="send_sms_template_test">' . esc_html__('Send Test SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</p>';
        echo '</form>';
        echo '<p class="description">' . esc_html__('SMS notifications will be sent for orders placed after template creation.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</div>';
    }

    private function NACS_render_admin_reminder_sub_tab(): void
    {
        $settings = $this->NACS_get_settings();

        echo '<div class="nacs-reminder-card">';
        echo '<h3>' . esc_html__('Automatic Admin Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p class="description">' . esc_html__('Configure automatic alert notifications for store admins about upcoming schedules.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="save_admin_reminder" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="admin-reminder" />';

        echo '<div class="nacs-reminder-toggle-row">';
        echo '<label for="nacs-admin-reminder-enabled">' . esc_html__('Send alert to admin for next day schedules', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<select id="nacs-admin-reminder-enabled" name="admin_reminder_enabled"><option value="yes" ' . selected((string) $settings['admin_reminder_enabled'], 'yes', false) . '>' . esc_html__('Yes', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) $settings['admin_reminder_enabled'], '', false) . '>' . esc_html__('No', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '</div>';

        echo '<div class="nacs-reminder-toggle-row">';
        echo '<label for="nacs-admin-reminder-same-day">' . esc_html__('Include same day delivery/pickup in admin alert', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<select id="nacs-admin-reminder-same-day" name="admin_reminder_include_same_day"><option value="yes" ' . selected((string) $settings['admin_reminder_include_same_day'], 'yes', false) . '>' . esc_html__('Yes', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) $settings['admin_reminder_include_same_day'], '', false) . '>' . esc_html__('No', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select>';
        echo '</div>';

        echo '<div class="notice notice-info inline" style="margin:12px 0 0;">';
        echo '<p><strong>' . esc_html__('How alert scheduling works', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong></p>';
        echo '<p>' . esc_html__('This plugin runs alerts using WordPress Cron every 15 minutes. In normal mode, Cron executes only when your site receives a request (visitor/admin/API call).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<p>' . esc_html__('If your site has low traffic, alerts can be delayed. For reliable timing, disable WP-Cron in wp-config.php and set a real server cron to call wp-cron.php every 5 minutes.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '<p><code>define(\'DISABLE_WP_CRON\', true);</code></p>';
        echo '<p><code>*/5 * * * * php /path/to/site/wp-cron.php >/dev/null 2>&1</code></p>';
        echo '</div>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></p>';
        echo '</form>';
        echo '</div>';
    }

    private function NACS_render_sms_gateway_sub_tab(): void
    {
        $settings = $this->NACS_get_settings();

        echo '<div class="nacs-reminder-card">';
        echo '<h3>' . esc_html__('Generic SMS Gateway', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p class="description">' . esc_html__('Configure any SMS provider that supports GET or POST API requests. Use placeholders: {phone} and {message}.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_action" value="save_sms_gateway" />';
        echo '<input type="hidden" name="nacs_reminder_tab" value="sms-gateway" />';
        echo '<table class="form-table nacs-sms-gateway-table" role="presentation"><tbody>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-enabled">' . esc_html__('Enable SMS Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><select id="nacs-sms-enabled" name="sms_notifications_enabled"><option value="yes" ' . selected((string) ($settings['sms_notifications_enabled'] ?? ''), 'yes', false) . '>' . esc_html__('Yes', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) ($settings['sms_notifications_enabled'] ?? ''), '', false) . '>' . esc_html__('No', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select></td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-auto-enabled">' . esc_html__('Enable Automatic SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><select id="nacs-sms-auto-enabled" name="sms_auto_notifications_enabled"><option value="yes" ' . selected((string) ($settings['sms_auto_notifications_enabled'] ?? ''), 'yes', false) . '>' . esc_html__('Yes', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option><option value="" ' . selected((string) ($settings['sms_auto_notifications_enabled'] ?? ''), '', false) . '>' . esc_html__('No', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option></select><p class="description">' . esc_html__('Uses active templates from SMS Notifications tab.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p></td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-method">' . esc_html__('HTTP Method', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><select id="nacs-sms-method" name="sms_gateway_method"><option value="post" ' . selected((string) ($settings['sms_gateway_method'] ?? 'post'), 'post', false) . '>POST</option><option value="get" ' . selected((string) ($settings['sms_gateway_method'] ?? 'post'), 'get', false) . '>GET</option></select></td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-url">' . esc_html__('Gateway URL', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><input type="url" id="nacs-sms-url" name="sms_gateway_url" class="regular-text nacs-help-full" value="' . esc_attr((string) ($settings['sms_gateway_url'] ?? '')) . '" placeholder="' . esc_attr__('Enter your SMS gateway endpoint URL', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" /></td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-headers">' . esc_html__('Headers (one per line)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><textarea id="nacs-sms-headers" name="sms_gateway_headers" rows="4" class="large-text code nacs-help-full">' . esc_textarea((string) ($settings['sms_gateway_headers'] ?? '')) . '</textarea></td>';
        echo '</tr>';

        echo '<tr class="nacs-sms-method-row-get">';
        echo '<th scope="row"><label for="nacs-sms-query-template">' . esc_html__('GET Query Template', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><input type="text" id="nacs-sms-query-template" name="sms_gateway_query_template" class="regular-text nacs-help-full" value="' . esc_attr((string) ($settings['sms_gateway_query_template'] ?? 'phone={phone}&message={message}')) . '" /></td>';
        echo '</tr>';

        echo '<tr class="nacs-sms-method-row-post">';
        echo '<th scope="row"><label for="nacs-sms-body-template">' . esc_html__('POST Body Template', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><textarea id="nacs-sms-body-template" name="sms_gateway_body_template" rows="4" class="large-text code nacs-help-full">' . esc_textarea((string) ($settings['sms_gateway_body_template'] ?? 'phone={phone}&message={message}')) . '</textarea></td>';
        echo '</tr>';

        echo '<tr>';
        echo '<th scope="row"><label for="nacs-sms-success-keyword">' . esc_html__('Success Keyword (optional)', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label></th>';
        echo '<td><input type="text" id="nacs-sms-success-keyword" name="sms_success_keyword" class="regular-text nacs-help-full" value="' . esc_attr((string) ($settings['sms_success_keyword'] ?? '')) . '" placeholder="' . esc_attr__('Example: success', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" />';
        echo '<p class="description">' . esc_html__('If set, SMS is considered successful only when response body contains this keyword.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p></td>';
        echo '</tr>';

        echo '</tbody></table>';
        echo '<p class="description"><strong>' . esc_html__('Standard Placeholders', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> {phone}, {message}, {phone_json}, {message_json}</p>';
        echo '<p class="description"><strong>' . esc_html__('Custom Placeholders', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> {NACS_TECH_MOBILE}, {NACS_TECH_TEXT}, {NACS_TECH_MOBILE_JSON}, {NACS_TECH_TEXT_JSON}</p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save Settings', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></p>';
        echo '</form>';
        echo '</div>';
    }

    private function NACS_render_manual_reminder_sub_tab(): void
    {
        $settings = $this->NACS_get_settings();
        $recent_orders = $this->NACS_get_recent_scheduled_orders_for_reminder();

        echo '<div class="nacs-reminder-card">';
        echo '<h3>' . esc_html__('Send Alerts', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h3>';
        echo '<p class="description">' . esc_html__('Send manual email or SMS to selected orders. Use comma-separated order IDs or pick from suggested list.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post">';
        wp_nonce_field('nacs_ddts_reminders_action', 'nacs_ddts_reminders_nonce');
        echo '<input type="hidden" name="nacs_reminder_tab" value="manual-reminder" />';

        echo '<p><label for="nacs-manual-order-ids"><strong>' . esc_html__('Order IDs / Order Numbers', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label><br />';
        echo '<input type="text" id="nacs-manual-order-ids" name="manual_order_ids" class="regular-text nacs-help-full" placeholder="' . esc_attr__('Example: 123, #124, 63', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" /></p>';

        if (! empty($recent_orders)) {
            echo '<p class="description"><strong>' . esc_html__('Recent Scheduled Orders', 'nacstech-delivery-and-pickup-date-time-scheduler') . ':</strong> ';
            $parts = [];
            foreach ($recent_orders as $order) {
                $parts[] = '#' . $order['number'] . ' [ID: ' . $order['id'] . '] (' . $order['date'] . ')';
            }
            echo esc_html(implode(', ', $parts));
            echo '</p>';
        }

        echo '<p><label for="nacs-manual-subject"><strong>' . esc_html__('Subject', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label><br />';
        echo '<input type="text" id="nacs-manual-subject" name="manual_subject" value="' . esc_attr((string) $settings['manual_reminder_subject']) . '" class="regular-text nacs-help-full" /></p>';

        echo '<p><label for="nacs-manual-message-editor"><strong>' . esc_html__('Message', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong></label></p>';
        wp_editor(
            (string) $settings['manual_reminder_message'],
            'nacs_manual_message_editor',
            [
                'textarea_name' => 'manual_message',
                'textarea_rows' => 10,
                'media_buttons' => true,
                'teeny' => false,
                'quicktags' => true,
            ]
        );
        echo '<p class="description">' . esc_html__('Tags: {order_date} {order_number} {customer_name} {customer_first_name} {customer_last_name} {delivery_date} {delivery_time} {order_details}', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<p>';
        echo '<button type="submit" class="button" name="nacs_reminder_action" value="save_manual_draft">' . esc_html__('Save Draft', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button> ';
        echo '<button type="submit" class="button" name="nacs_reminder_action" value="send_manual_sms">' . esc_html__('Send SMS', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button> ';
        echo '<button type="submit" class="button button-primary" name="nacs_reminder_action" value="send_manual_reminder">' . esc_html__('Send Email', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</p>';
        echo '</form>';
        echo '</div>';
    }

    /**
     * @return array<int, array<string, string|int>>
     */
    private function NACS_get_reminder_templates(): array
    {
        $settings = $this->NACS_get_settings();
        return $this->NACS_sanitize_reminder_templates($settings['reminder_templates'] ?? []);
    }

    /**
     * @return array<int, array<string, string|int>>
     */
    private function NACS_get_sms_templates(): array
    {
        $settings = $this->NACS_get_settings();
        return $this->NACS_sanitize_sms_templates($settings['sms_templates'] ?? []);
    }

    /**
     * @param mixed $raw_templates
     * @return array<int, array<string, string|int>>
     */
    private function NACS_sanitize_reminder_templates($raw_templates): array
    {
        if (! is_array($raw_templates)) {
            return $this->NACS_get_default_settings()['reminder_templates'];
        }
        $sanitized = [];
        foreach ($raw_templates as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = sanitize_text_field((string) ($row['id'] ?? ''));
            if ('' === $id) {
                $id = $this->NACS_generate_reminder_template_id();
            }
            $status = $this->NACS_sanitize_checkbox_value($row['status'] ?? '');
            $title = sanitize_text_field((string) ($row['title'] ?? ''));
            $email_subject = sanitize_text_field((string) ($row['email_subject'] ?? ''));
            $email_heading = sanitize_text_field((string) ($row['email_heading'] ?? ''));
            $email_content = wp_kses_post((string) ($row['email_content'] ?? ''));
            $trigger_value = max(1, absint($row['trigger_value'] ?? 1));
            $trigger_unit = sanitize_key((string) ($row['trigger_unit'] ?? 'hours'));
            if (! in_array($trigger_unit, ['hours', 'days', 'weeks'], true)) {
                $trigger_unit = 'hours';
            }
            $trigger_timing = $this->NACS_normalize_trigger_timing((string) ($row['trigger_timing'] ?? 'before_delivery'));
            if ('' === trim($title)) {
                /* translators: 1: timing label, 2: trigger numeric value, 3: trigger unit key. */
                $title = sprintf(__('Send alert %1$s %2$d %3$s', 'nacstech-delivery-and-pickup-date-time-scheduler'), strtolower($this->NACS_get_trigger_timing_label($trigger_timing)), $trigger_value, $trigger_unit);
            }
            if ('' === trim($email_subject)) {
                $email_subject = '[{blogname}] Delivery/Pickup Alert';
            }
            if ('' === trim($email_heading)) {
                $email_heading = __('Delivery Alert', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
            if ('' === trim(wp_strip_all_tags($email_content))) {
                $email_content = '<p>{delivery_date}</p>';
            }
            $sanitized[] = [
                'id' => $id,
                'status' => $status,
                'title' => $title,
                'email_subject' => $email_subject,
                'email_heading' => $email_heading,
                'email_content' => $email_content,
                'trigger_value' => $trigger_value,
                'trigger_unit' => $trigger_unit,
                'trigger_timing' => $trigger_timing,
            ];
        }

        return ! empty($sanitized) ? $sanitized : $this->NACS_get_default_settings()['reminder_templates'];
    }

    private function NACS_generate_reminder_template_id(): string
    {
        return uniqid('nacs_rem_', true);
    }

    private function NACS_generate_sms_template_id(): string
    {
        return uniqid('nacs_sms_', true);
    }

    /**
     * @param mixed $raw_templates
     * @return array<int, array<string, string|int>>
     */
    private function NACS_sanitize_sms_templates($raw_templates): array
    {
        if (! is_array($raw_templates)) {
            return $this->NACS_get_default_settings()['sms_templates'];
        }
        $sanitized = [];
        foreach ($raw_templates as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = sanitize_text_field((string) ($row['id'] ?? ''));
            if ('' === $id) {
                $id = $this->NACS_generate_sms_template_id();
            }
            $status = $this->NACS_sanitize_checkbox_value($row['status'] ?? '');
            $title = sanitize_text_field((string) ($row['title'] ?? ''));
            $sms_content = sanitize_textarea_field((string) ($row['sms_content'] ?? ''));
            $trigger_value = max(1, absint($row['trigger_value'] ?? 1));
            $trigger_unit = sanitize_key((string) ($row['trigger_unit'] ?? 'hours'));
            if (! in_array($trigger_unit, ['hours', 'days', 'weeks'], true)) {
                $trigger_unit = 'hours';
            }
            $trigger_timing = $this->NACS_normalize_trigger_timing((string) ($row['trigger_timing'] ?? 'before_delivery'));
            if ('' === trim($title)) {
                /* translators: 1: timing label, 2: trigger numeric value, 3: trigger unit key. */
                $title = sprintf(__('Send SMS %1$s %2$d %3$s', 'nacstech-delivery-and-pickup-date-time-scheduler'), strtolower($this->NACS_get_trigger_timing_label($trigger_timing)), $trigger_value, $trigger_unit);
            }
            if ('' === trim($sms_content)) {
                $sms_content = 'Order {order_number} is scheduled on {delivery_date} at {delivery_time}.';
            }
            $sanitized[] = [
                'id' => $id,
                'status' => $status,
                'title' => $title,
                'sms_content' => $sms_content,
                'trigger_value' => $trigger_value,
                'trigger_unit' => $trigger_unit,
                'trigger_timing' => $trigger_timing,
            ];
        }

        return ! empty($sanitized) ? $sanitized : $this->NACS_get_default_settings()['sms_templates'];
    }

    /**
     * @param array<string, string|int> $template
     */
    private function NACS_get_reminder_timing_label(array $template): string
    {
        $value = absint((int) ($template['trigger_value'] ?? 1));
        $unit = (string) ($template['trigger_unit'] ?? 'hours');
        $timing = $this->NACS_normalize_trigger_timing((string) ($template['trigger_timing'] ?? 'before_delivery'));
        $unit_label = 'hours' === $unit ? __('Hour(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : ('days' === $unit ? __('Day(s)', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Week(s)', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        $timing_label = $this->NACS_get_trigger_timing_label($timing);

        return sprintf('%1$d %2$s %3$s', $value, $unit_label, $timing_label);
    }

    private function NACS_normalize_trigger_timing(string $timing): string
    {
        $timing = sanitize_key($timing);
        if ('before' === $timing) {
            return 'before_delivery';
        }
        if ('after' === $timing) {
            return 'after_delivery';
        }
        if (in_array($timing, ['before_delivery', 'after_delivery', 'before_pickup', 'after_pickup'], true)) {
            return $timing;
        }

        return 'before_delivery';
    }

    private function NACS_get_trigger_timing_target_type(string $timing): string
    {
        $timing = $this->NACS_normalize_trigger_timing($timing);
        return (false !== strpos($timing, '_pickup')) ? 'pickup' : 'delivery';
    }

    private function NACS_is_trigger_timing_after(string $timing): bool
    {
        $timing = $this->NACS_normalize_trigger_timing($timing);
        return 0 === strpos($timing, 'after_');
    }

    private function NACS_get_trigger_timing_label(string $timing): string
    {
        $timing = $this->NACS_normalize_trigger_timing($timing);
        $map = [
            'before_delivery' => __('Before Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'after_delivery' => __('After Delivery Date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'before_pickup' => __('Before Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'after_pickup' => __('After Pickup Date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];

        return $map[$timing] ?? $map['before_delivery'];
    }

    /**
     * @param array<int, array<string, string|int>> $templates
     * @return array{from:string,to:string}
     */
    private function NACS_get_reminder_scan_window(array $templates): array
    {
        $max_before = 0;
        $max_after = 0;
        foreach ($templates as $template) {
            $seconds = $this->NACS_get_template_offset_seconds($template);
            if ($this->NACS_is_trigger_timing_after((string) ($template['trigger_timing'] ?? 'before_delivery'))) {
                $max_after = max($max_after, $seconds);
            } else {
                $max_before = max($max_before, $seconds);
            }
        }

        $now = current_time('timestamp');
        $from_ts = $now - $max_after - DAY_IN_SECONDS;
        $to_ts = $now + $max_before + DAY_IN_SECONDS;
        $tz = wp_timezone();

        return [
            'from' => wp_date('Y-m-d', $from_ts, $tz),
            'to' => wp_date('Y-m-d', $to_ts, $tz),
        ];
    }

    /**
     * @param array<string, string|int> $template
     */
    private function NACS_get_template_offset_seconds(array $template): int
    {
        $value = max(1, absint((int) ($template['trigger_value'] ?? 1)));
        $unit = (string) ($template['trigger_unit'] ?? 'hours');
        if ('weeks' === $unit) {
            return $value * WEEK_IN_SECONDS;
        }
        if ('days' === $unit) {
            return $value * DAY_IN_SECONDS;
        }

        return $value * HOUR_IN_SECONDS;
    }

    private function NACS_get_reminder_sent_meta_key(string $template_id): string
    {
        return '_nacs_reminder_sent_' . substr(wp_hash($template_id), 0, 12);
    }

    private function NACS_get_sms_sent_meta_key(string $template_id): string
    {
        return '_nacs_sms_sent_' . substr(wp_hash($template_id), 0, 12);
    }

    private function NACS_get_order_schedule_timestamp(\WC_Order $order): int
    {
        $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return 0;
        }

        $slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        $parsed = $this->NACS_parse_ics_slot_timestamps($date, $slot);
        if (isset($parsed['start'])) {
            return (int) $parsed['start'];
        }

        $fallback = \DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' 09:00', wp_timezone());
        if (! $fallback) {
            return 0;
        }

        return (int) $fallback->getTimestamp();
    }

    private function NACS_get_reminder_notice_text(string $code): string
    {
        if (0 === strpos($code, 'manual_sent_')) {
            $count = absint((int) str_replace('manual_sent_', '', $code));
            /* translators: %d: number of orders that received manual email. */
            return sprintf(__('Manual email sent for %d order(s).', 'nacstech-delivery-and-pickup-date-time-scheduler'), $count);
        }
        if (0 === strpos($code, 'manual_sms_sent_')) {
            $count = absint((int) str_replace('manual_sms_sent_', '', $code));
            /* translators: %d: number of orders that received manual SMS. */
            return sprintf(__('Manual SMS sent for %d order(s).', 'nacstech-delivery-and-pickup-date-time-scheduler'), $count);
        }

        $map = [
            'template_saved' => __('Notification template saved successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'template_deleted' => __('Notification template deleted successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_template_saved' => __('SMS template saved successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_template_deleted' => __('SMS template deleted successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_test_sent' => __('Test SMS sent successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_test_failed' => __('Test SMS failed.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'bulk_updated' => __('Bulk action applied successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'bulk_skipped' => __('Please select notification rows and a valid bulk action.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'admin_saved' => __('Admin alert settings saved.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_saved' => __('SMS gateway settings saved.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_placeholder_missing_get' => __('GET template must contain both standard placeholders: {phone} and {message}.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sms_placeholder_missing_post' => __('POST body template must contain standard placeholders: {phone}/{message} or {phone_json}/{message_json}.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_saved' => __('Manual alert draft saved.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_no_orders' => __('Please provide at least one valid order ID.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_no_valid_email' => __('Selected order has no valid customer email (billing/account).', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_mail_transport_failed' => __('Email transport failed. Configure SMTP/mail settings in WordPress server.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_send_failed' => __('No email alert could be sent. Please check order IDs and customer emails.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_sms_not_configured' => __('SMS gateway is not configured. Enable SMS and set gateway URL first.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_sms_transport_failed' => __('SMS sending failed. Check SMS gateway URL, headers, and templates.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'manual_sms_send_failed' => __('No SMS alert could be sent. Please check order IDs, customer phones, and gateway settings.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];

        return $map[$code] ?? __('Action completed.', 'nacstech-delivery-and-pickup-date-time-scheduler');
    }

    /**
     * @param array{success:bool,code:int,body:string,error:string} $result
     */
    private function NACS_store_sms_test_result(array $result): void
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        set_transient(self::NACS_SMS_TEST_RESULT_TRANSIENT . $user_id, $result, 2 * MINUTE_IN_SECONDS);
    }

    /**
     * @return array{success:bool,code:int,body:string,error:string}|null
     */
    private function NACS_get_sms_test_result(): ?array
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return null;
        }
        $key = self::NACS_SMS_TEST_RESULT_TRANSIENT . $user_id;
        $result = get_transient($key);
        if (! is_array($result)) {
            return null;
        }
        delete_transient($key);

        $success = ! empty($result['success']);
        $code = isset($result['code']) ? absint((int) $result['code']) : 0;
        $body = isset($result['body']) ? sanitize_textarea_field((string) $result['body']) : '';
        $error = isset($result['error']) ? sanitize_text_field((string) $result['error']) : '';

        return [
            'success' => $success,
            'code' => $code,
            'body' => $body,
            'error' => $error,
        ];
    }

    /**
     * @return int[]
     */
    private function NACS_extract_manual_order_ids(string $raw): array
    {
        if ('' === trim($raw)) {
            return [];
        }
        $tokens = preg_split('/[\s,]+/', trim($raw));
        if (! is_array($tokens)) {
            return [];
        }
        $tokens = array_values(
            array_filter(
                array_map('trim', $tokens),
                static function (string $token): bool {
                    return '' !== $token;
                }
            )
        );
        if (empty($tokens)) {
            return [];
        }

        $scheduled_orders = $this->NACS_get_filtered_scheduled_orders(
            [
                'from' => gmdate('Y-m-d', strtotime('-365 days')),
                'to' => gmdate('Y-m-d', strtotime('+365 days')),
                'type' => 'all',
                'status' => 'all',
                'category_id' => 0,
                'shipping_method' => 'all',
            ]
        );
        $lookup = [];
        foreach ($scheduled_orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }
            $order_id = (int) $order->get_id();
            $order_number = (string) $order->get_order_number();
            if ($order_id > 0) {
                $lookup[(string) $order_id] = $order_id;
                $lookup['#' . $order_id] = $order_id;
            }
            if ('' !== $order_number) {
                $lookup[$order_number] = $order_id;
                $lookup['#' . $order_number] = $order_id;
                $no_zero = ltrim($order_number, '0');
                if ('' !== $no_zero) {
                    $lookup[$no_zero] = $order_id;
                    $lookup['#' . $no_zero] = $order_id;
                }
            }
        }

        $resolved_ids = [];
        foreach ($tokens as $token) {
            $normalized = ltrim($token, '#');
            if (isset($lookup[$token])) {
                $resolved_ids[] = (int) $lookup[$token];
                continue;
            }
            if (isset($lookup[$normalized])) {
                $resolved_ids[] = (int) $lookup[$normalized];
                continue;
            }
            if (ctype_digit($normalized) && function_exists('wc_get_order')) {
                $order = wc_get_order((int) $normalized);
                if (is_a($order, 'WC_Order')) {
                    $resolved_ids[] = (int) $order->get_id();
                }
            }
        }

        return array_values(array_unique(array_filter($resolved_ids)));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function NACS_get_recent_scheduled_orders_for_reminder(): array
    {
        $filters = [
            'from' => gmdate('Y-m-d', strtotime('-7 days')),
            'to' => gmdate('Y-m-d', strtotime('+30 days')),
            'type' => 'all',
            'status' => 'all',
            'category_id' => 0,
            'shipping_method' => 'all',
        ];
        $orders = $this->NACS_get_filtered_scheduled_orders($filters);
        $rows = [];
        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }
            $schedule_date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
            $rows[] = [
                'id' => (string) $order->get_id(),
                'number' => (string) $order->get_order_number(),
                'date' => $this->NACS_format_date_display($schedule_date),
            ];
            if (count($rows) >= 12) {
                break;
            }
        }
        return $rows;
    }

    private function NACS_replace_reminder_tags(string $content, \WC_Order $order): string
    {
        $schedule_date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
        $schedule_slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        $first_name = (string) $order->get_billing_first_name();
        $last_name = (string) $order->get_billing_last_name();
        $customer_name = trim($first_name . ' ' . $last_name);
        $order_details = [];
        foreach ($order->get_items('line_item') as $item) {
            if (! is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }
            $order_details[] = sprintf('%s x%d', $item->get_name(), max(1, (int) $item->get_quantity()));
        }
        $replacements = [
            '{blogname}' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            '{order_date}' => (string) ($order->get_date_created() ? $order->get_date_created()->date_i18n('d-m-Y') : ''),
            '{order_number}' => (string) $order->get_order_number(),
            '{customer_name}' => $customer_name,
            '{customer_first_name}' => $first_name,
            '{customer_last_name}' => $last_name,
            '{delivery_date}' => $this->NACS_format_date_display($schedule_date),
            '{delivery_time}' => $schedule_slot,
            '{order_details}' => implode(', ', $order_details),
        ];

        return strtr($content, $replacements);
    }

    private function NACS_get_order_recipient_email(\WC_Order $order): string
    {
        $email = (string) $order->get_billing_email();
        if (is_email($email)) {
            return $email;
        }

        $customer_id = (int) $order->get_customer_id();
        if ($customer_id > 0) {
            $user = get_userdata($customer_id);
            if ($user && ! empty($user->user_email) && is_email((string) $user->user_email)) {
                return (string) $user->user_email;
            }
        }

        return '';
    }

    private function NACS_get_order_recipient_phone(\WC_Order $order): string
    {
        $phone = preg_replace('/[^0-9+]/', '', (string) $order->get_billing_phone());
        return is_string($phone) ? trim($phone) : '';
    }

    private function NACS_is_sms_notifications_enabled(): bool
    {
        $settings = $this->NACS_get_settings();
        return 'yes' === (string) ($settings['sms_notifications_enabled'] ?? '');
    }

    private function NACS_is_sms_auto_notifications_enabled(): bool
    {
        $settings = $this->NACS_get_settings();
        return 'yes' === (string) ($settings['sms_auto_notifications_enabled'] ?? '');
    }

    private function NACS_get_sms_gateway_url(): string
    {
        $settings = $this->NACS_get_settings();
        return (string) ($settings['sms_gateway_url'] ?? '');
    }

    private function NACS_send_generic_sms(string $phone, string $message): bool
    {
        $result = $this->NACS_send_generic_sms_with_response($phone, $message);
        return ! empty($result['success']);
    }

    /**
     * @return array{success:bool,code:int,body:string,error:string}
     */
    private function NACS_send_generic_sms_with_response(string $phone, string $message): array
    {
        if (! $this->NACS_is_sms_notifications_enabled()) {
            return ['success' => false, 'code' => 0, 'body' => '', 'error' => 'SMS notifications are disabled.'];
        }
        $gateway_url = $this->NACS_get_sms_gateway_url();
        if ('' === trim($gateway_url)) {
            return ['success' => false, 'code' => 0, 'body' => '', 'error' => 'Gateway URL is empty.'];
        }
        if ('' === trim($phone)) {
            return ['success' => false, 'code' => 0, 'body' => '', 'error' => 'Phone is empty.'];
        }
        if ('' === trim($message)) {
            return ['success' => false, 'code' => 0, 'body' => '', 'error' => 'Message is empty.'];
        }

        $settings = $this->NACS_get_settings();
        $method = in_array((string) ($settings['sms_gateway_method'] ?? 'post'), ['post', 'get'], true) ? (string) $settings['sms_gateway_method'] : 'post';
        $headers = $this->NACS_parse_sms_headers((string) ($settings['sms_gateway_headers'] ?? ''));
        $success_keyword = trim((string) ($settings['sms_success_keyword'] ?? ''));
        $phone_key_upper = 'NACS_TECH_MOBILE';
        $message_key_upper = 'NACS_TECH_TEXT';
        $phone_key_lower = 'nacs_tech_mobile';
        $message_key_lower = 'nacs_tech_text';
        $replace = [
            '{phone}' => $phone,
            '{message}' => $message,
            '{' . $phone_key_upper . '}' => $phone,
            '{' . $message_key_upper . '}' => $message,
            '{' . $phone_key_lower . '}' => $phone,
            '{' . $message_key_lower . '}' => $message,
        ];

        $args = [
            'timeout' => 20,
            'headers' => $headers,
            'method' => strtoupper($method),
        ];

        $request_url = $gateway_url;
        if ('get' === $method) {
            $query_template = (string) ($settings['sms_gateway_query_template'] ?? 'phone={phone}&message={message}');
            $query_string = strtr($query_template, $replace);
            $query_data = [];
            parse_str($query_string, $query_data);
            if (! empty($query_data)) {
                $request_url = add_query_arg($query_data, $gateway_url);
            }
        } else {
            $body_template = (string) ($settings['sms_gateway_body_template'] ?? 'phone={phone}&message={message}');
            $body_string = strtr($body_template, $replace);
            $trimmed = ltrim($body_string);
            $has_json_content_type = false;
            foreach ($headers as $header_name => $header_value) {
                if ('content-type' === strtolower((string) $header_name) && false !== stripos((string) $header_value, 'application/json')) {
                    $has_json_content_type = true;
                    break;
                }
            }
            if ($has_json_content_type || ('' !== $trimmed && in_array($trimmed[0], ['{', '['], true))) {
                if (! $has_json_content_type) {
                    $args['headers']['Content-Type'] = 'application/json';
                }
                $json_safe_body = str_replace(
                    ['"{phone}"', '"{message}"'],
                    [wp_json_encode($phone), wp_json_encode($message)],
                    $body_template
                );
                $json_safe_body = str_replace(
                    ['"{' . $phone_key_upper . '}"', '"{' . $message_key_upper . '}"', '"{' . $phone_key_lower . '}"', '"{' . $message_key_lower . '}"'],
                    [wp_json_encode($phone), wp_json_encode($message), wp_json_encode($phone), wp_json_encode($message)],
                    $json_safe_body
                );
                $json_safe_body = strtr(
                    $json_safe_body,
                    [
                        '{phone_json}' => wp_json_encode($phone),
                        '{message_json}' => wp_json_encode($message),
                        '{' . $phone_key_upper . '_JSON}' => wp_json_encode($phone),
                        '{' . $message_key_upper . '_JSON}' => wp_json_encode($message),
                        '{' . $phone_key_upper . '_json}' => wp_json_encode($phone),
                        '{' . $message_key_upper . '_json}' => wp_json_encode($message),
                        '{' . $phone_key_lower . '_JSON}' => wp_json_encode($phone),
                        '{' . $message_key_lower . '_JSON}' => wp_json_encode($message),
                        '{' . $phone_key_lower . '_json}' => wp_json_encode($phone),
                        '{' . $message_key_lower . '_json}' => wp_json_encode($message),
                        '{phone}' => $phone,
                        '{message}' => $message,
                        '{' . $phone_key_upper . '}' => $phone,
                        '{' . $message_key_upper . '}' => $message,
                        '{' . $phone_key_lower . '}' => $phone,
                        '{' . $message_key_lower . '}' => $message,
                    ]
                );
                $decoded_body = json_decode($json_safe_body, true);
                if (JSON_ERROR_NONE !== json_last_error()) {
                    return ['success' => false, 'code' => 0, 'body' => '', 'error' => 'Invalid JSON body after placeholder replacement.'];
                }
                $args['body'] = wp_json_encode($decoded_body);
            } else {
                $form_body = [];
                parse_str($body_string, $form_body);
                $args['body'] = $form_body;
            }
        }

        $response = wp_remote_request($request_url, $args);
        if (is_wp_error($response)) {
            return ['success' => false, 'code' => 0, 'body' => '', 'error' => $response->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        if ($code < 200 || $code >= 300) {
            return ['success' => false, 'code' => $code, 'body' => $body, 'error' => 'HTTP ' . $code];
        }
        if ('' !== $success_keyword && false === stripos($body, $success_keyword)) {
            return ['success' => false, 'code' => $code, 'body' => $body, 'error' => 'Success keyword not found in response.'];
        }

        return ['success' => true, 'code' => $code, 'body' => $body, 'error' => ''];
    }

    /**
     * @return array<string, string>
     */
    private function NACS_parse_sms_headers(string $raw): array
    {
        $headers = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ('' === $line || false === strpos($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if ('' === $key || '' === $value) {
                continue;
            }
            $headers[$key] = $value;
        }

        return $headers;
    }

    private function NACS_render_exports_tab(): void
    {
        $filters = $this->NACS_get_reporting_filters('exports');
        $export_url = add_query_arg(['action' => 'nacs_export_schedules_csv'], admin_url('admin-post.php'));

        echo '<div class="nacs-ddts-panel-card">';
        echo '<h2 class="nacs-ddts-panel-title">' . esc_html__('Exports', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
        echo '<p class="description">' . esc_html__('Export delivery/pickup schedule data to CSV for reports, operations, or BI tools.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';

        echo '<form method="post" action="' . esc_url($export_url) . '" class="nacs-analytics-filter-form">';
        wp_nonce_field('nacs_export_schedules_csv', 'nacs_export_schedules_csv_nonce');
        echo '<label>' . esc_html__('From', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <input type="date" name="nacs_from_date" value="' . esc_attr($filters['from']) . '" required /></label>';
        echo '<label>' . esc_html__('To', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <input type="date" name="nacs_to_date" value="' . esc_attr($filters['to']) . '" required /></label>';
        echo '<label>' . esc_html__('Type', 'nacstech-delivery-and-pickup-date-time-scheduler') . ' <select name="nacs_schedule_type_filter">';
        echo '<option value="all">' . esc_html__('All', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option>';
        echo '<option value="delivery" ' . selected($filters['type'], 'delivery', false) . '>' . esc_html__('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option>';
        echo '<option value="pickup" ' . selected($filters['type'], 'pickup', false) . '>' . esc_html__('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option>';
        echo '</select></label>';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Download CSV', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</form>';

        echo '<p class="description">' . esc_html__('CSV columns include Order ID, Status, Customer, Schedule Type, Schedule Date, Slot, Instructions, and totals.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        echo '</div>';
    }

    public function NACS_handle_export_schedules_csv(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to export data.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        }

        $nonce = isset($_POST['nacs_export_schedules_csv_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_export_schedules_csv_nonce'])) : '';
        if ('' === $nonce) {
            wp_die(esc_html__('Invalid export request.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        }
        if (! wp_verify_nonce($nonce, 'nacs_export_schedules_csv')) {
            wp_die(esc_html__('Invalid export request.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        }

        $filters = $this->NACS_get_reporting_filters('exports', true);
        $orders = $this->NACS_get_filtered_scheduled_orders($filters);
        $filename = sprintf('nacs-schedules-export-%s.csv', gmdate('Ymd-His'));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $output = fopen('php://output', 'w');
        if (! $output) {
            exit;
        }

        fputcsv($output, [
            'Order ID',
            'Order Number',
            'Order Status',
            'Created At',
            'Customer Name',
            'Customer Email',
            'Customer Phone',
            'Schedule Type',
            'Schedule Date',
            'Time Slot',
            'Instructions',
            'Order Total',
            'Currency',
            'Payment Method',
            'Shipping Method',
        ], ',', '"', '\\');

        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }
            $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
            $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
            $slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
            $instructions = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_instructions_key());
            $shipping_methods = $order->get_shipping_methods();
            $shipping_method = '—';
            if (! empty($shipping_methods)) {
                $first = array_shift($shipping_methods);
                if (is_object($first) && method_exists($first, 'get_name')) {
                    $shipping_method = (string) $first->get_name();
                }
            }

            fputcsv($output, [
                (string) $order->get_id(),
                (string) $order->get_order_number(),
                (string) wc_get_order_status_name($order->get_status()),
                (string) ($order->get_date_created() ? $order->get_date_created()->date_i18n('Y-m-d H:i:s') : ''),
                trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                (string) $order->get_billing_email(),
                (string) $order->get_billing_phone(),
                (string) ('pickup' === $type ? 'Pickup' : 'Delivery'),
                (string) $date,
                (string) $slot,
                (string) $instructions,
                (string) $order->get_total(),
                (string) $order->get_currency(),
                (string) $order->get_payment_method_title(),
                (string) $shipping_method,
            ], ',', '"', '\\');
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing output stream resource opened with fopen('php://output', 'w').
        fclose($output);
        exit;
    }

    public function NACS_handle_admin_ics_download(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to download calendar feed.', 'nacstech-delivery-and-pickup-date-time-scheduler'));
        }

        check_admin_referer('nacs_download_calendar_ics');
        $filters = [
            'from' => current_time('Y-m-d'),
            'to' => gmdate('Y-m-d', strtotime('+365 days')),
            'type' => 'all',
        ];
        $orders = $this->NACS_get_filtered_scheduled_orders($filters);
        $this->NACS_output_calendar_ics($orders, 'nacs-schedules.ics');
    }

    public function NACS_handle_calendar_feed_request(): void
    {
        if (! $this->NACS_is_calendar_feed_request()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public ICS feed access is authorized by the signed token parameter, not an admin nonce.
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
        if ('' === $token || ! hash_equals($this->NACS_get_calendar_feed_token(), $token)) {
            status_header(403);
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            echo esc_html__('Invalid calendar token.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            exit;
        }

        $filters = [
            'from' => gmdate('Y-m-d', strtotime('-1 day')),
            'to' => gmdate('Y-m-d', strtotime('+365 days')),
            'type' => 'all',
        ];
        $orders = $this->NACS_get_filtered_scheduled_orders($filters);
        $this->NACS_output_calendar_ics($orders, 'nacs-schedules-feed.ics');
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array<int, \WC_Order>
     */
    private function NACS_get_filtered_scheduled_orders(array $filters): array
    {
        if (! function_exists('wc_get_orders')) {
            return [];
        }

        $meta_query = [
            [
                'key' => NACS_Checkout::NACS_get_meta_date_key(),
                'value' => [$filters['from'], $filters['to']],
                'type' => 'DATE',
                'compare' => 'BETWEEN',
            ],
        ];

        if ('all' !== $filters['type']) {
            $meta_query[] = [
                'key' => NACS_Checkout::NACS_get_meta_type_key(),
                'value' => $filters['type'],
                'compare' => '=',
            ];
        }

        $all_statuses = array_keys((array) wc_get_order_statuses());
        $statuses = array_map(
            static function (string $status): string {
                return str_replace('wc-', '', $status);
            },
            $all_statuses
        );
        if (isset($filters['status']) && is_string($filters['status']) && '' !== $filters['status'] && 'all' !== $filters['status']) {
            $statuses = [sanitize_key($filters['status'])];
        }

        $orders = wc_get_orders([
            'limit' => -1,
            'return' => 'objects',
            'orderby' => 'date',
            'order' => 'DESC',
            'status' => $statuses,
            'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Reporting filters require schedule date meta.
        ]);

        $orders = is_array($orders) ? $orders : [];
        $category_id = isset($filters['category_id']) ? absint($filters['category_id']) : 0;
        if ($category_id > 0) {
            $orders = array_values(
                array_filter(
                    $orders,
                    function ($order) use ($category_id): bool {
                        return is_a($order, 'WC_Order') && $this->NACS_order_has_category($order, $category_id);
                    }
                )
            );
        }
        $shipping_method = isset($filters['shipping_method']) ? sanitize_key((string) $filters['shipping_method']) : 'all';
        if ('' !== $shipping_method && 'all' !== $shipping_method) {
            $orders = array_values(
                array_filter(
                    $orders,
                    function ($order) use ($shipping_method): bool {
                        return is_a($order, 'WC_Order') && $this->NACS_order_has_shipping_method($order, $shipping_method);
                    }
                )
            );
        }

        return $orders;
    }

    /**
     * @param array<int, \WC_Order> $orders
     * @return array<string, mixed>
     */
    private function NACS_build_analytics_summary(array $orders): array
    {
        $summary = [
            'total' => 0,
            'delivery' => 0,
            'pickup' => 0,
            'unique_slots' => 0,
            'slot_counts' => [],
            'date_counts' => [],
        ];

        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }

            $summary['total']++;
            $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
            if ('pickup' === $type) {
                $summary['pickup']++;
            } else {
                $summary['delivery']++;
            }

            $slot = trim((string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key()));
            if ('' !== $slot) {
                if (! isset($summary['slot_counts'][$slot])) {
                    $summary['slot_counts'][$slot] = 0;
                }
                $summary['slot_counts'][$slot]++;
            }

            $date = trim((string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key()));
            if ('' !== $date) {
                if (! isset($summary['date_counts'][$date])) {
                    $summary['date_counts'][$date] = 0;
                }
                $summary['date_counts'][$date]++;
            }
        }

        arsort($summary['slot_counts']);
        ksort($summary['date_counts']);
        $summary['unique_slots'] = count($summary['slot_counts']);

        return $summary;
    }

    /**
     * @param array<int, \WC_Order> $orders
     * @return array<string, mixed>
     */
    private function NACS_build_analytics_calendar(array $orders, string $month): array
    {
        $timezone = wp_timezone();
        $first_day = \DateTimeImmutable::createFromFormat('Y-m-d', $month . '-01', $timezone);
        if (! $first_day) {
            $first_day = \DateTimeImmutable::createFromFormat('Y-m-d', current_time('Y-m') . '-01', $timezone);
        }
        if (! $first_day) {
            return ['month_label' => '', 'weeks' => []];
        }

        $month_start = $first_day->format('Y-m-d');
        $month_end = $first_day->modify('last day of this month')->format('Y-m-d');

        $events_by_date = [];
        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }
            $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            if ($date < $month_start || $date > $month_end) {
                continue;
            }
            if (! isset($events_by_date[$date])) {
                $events_by_date[$date] = [];
            }
            $events_by_date[$date][] = $this->NACS_get_order_calendar_event_data($order, $date);
        }

        $weekday = (int) $first_day->format('w'); // 0(Sun) to 6(Sat)
        $grid_start = $first_day->modify('-' . $weekday . ' days');
        $weeks = [];
        for ($week = 0; $week < 6; $week++) {
            $week_cells = [];
            for ($day_index = 0; $day_index < 7; $day_index++) {
                $cell_date = $grid_start->modify('+' . (($week * 7) + $day_index) . ' days');
                $date_key = $cell_date->format('Y-m-d');
                $week_cells[] = [
                    'date' => $date_key,
                    'day' => $cell_date->format('j'),
                    'is_current_month' => $cell_date->format('Y-m') === $first_day->format('Y-m'),
                    'events' => $events_by_date[$date_key] ?? [],
                ];
            }
            $weeks[] = $week_cells;
        }

        return [
            'month_label' => $first_day->format('F Y'),
            'weeks' => $weeks,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_order_calendar_event_data(\WC_Order $order, string $date): array
    {
        $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
        $prefix = 'pickup' === $type ? __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');
        $item_data = $this->NACS_get_order_primary_item_data($order);
        $customer = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        if ('' === $customer) {
            $customer = __('Guest Customer', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }
        $order_url = get_edit_post_link((int) $order->get_id(), '');
        if (! is_string($order_url) || '' === $order_url) {
            $order_url = add_query_arg(
                [
                    'page' => 'wc-orders',
                    'action' => 'edit',
                    'id' => (int) $order->get_id(),
                ],
                admin_url('admin.php')
            );
        }

        $event_label = sprintf('%s: %s', $prefix, $item_data['label']);
        $time_slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        $instructions = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_instructions_key());
        if ('' === trim($time_slot)) {
            $time_slot = '—';
        }
        if ('' === trim($instructions)) {
            $instructions = '—';
        }

        return [
            'order_id' => (string) $order->get_id(),
            'order_number' => '#' . $order->get_order_number(),
            'event_label' => $event_label,
            'product_label' => $item_data['label'],
            'customer' => $customer,
            'schedule_type_label' => $prefix,
            'date_label' => $this->NACS_format_date_human($date),
            'time_slot' => $time_slot,
            'instructions' => $instructions,
            'order_url' => $order_url,
            'image_url' => $item_data['image_url'],
        ];
    }

    /**
     * @return array{label:string,image_url:string}
     */
    private function NACS_get_order_primary_item_data(\WC_Order $order): array
    {
        foreach ($order->get_items('line_item') as $item) {
            if (! is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }
            $item_name = (string) $item->get_name();
            $qty = max(1, (int) $item->get_quantity());
            $label = '' !== $item_name ? sprintf('%s x%d', $item_name, $qty) : __('Order Item', 'nacstech-delivery-and-pickup-date-time-scheduler');

            $image_url = '';
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            $candidate_id = $variation_id > 0 ? $variation_id : $product_id;
            if ($candidate_id > 0 && function_exists('wc_get_product')) {
                $product = wc_get_product($candidate_id);
                if (! $product && $product_id > 0) {
                    $product = wc_get_product($product_id);
                }
                if ($product && method_exists($product, 'get_image_id')) {
                    $image_id = (int) $product->get_image_id();
                    if ($image_id > 0) {
                        $image_url = (string) wp_get_attachment_image_url($image_id, 'thumbnail');
                    }
                }
            }
            if ('' === $image_url && function_exists('wc_placeholder_img_src')) {
                $image_url = (string) wc_placeholder_img_src('thumbnail');
            }

            return [
                'label' => $label,
                'image_url' => $image_url,
            ];
        }

        return [
            'label' => __('Order Item', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'image_url' => '',
        ];
    }

    private function NACS_format_date_human(string $date): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date, wp_timezone());
        if (! $dt) {
            return $date;
        }

        return $dt->format('j F, Y');
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_reporting_filters(string $context = 'analytics', bool $from_post = false): array
    {
        $from_default = gmdate('Y-m-d', strtotime('-30 days'));
        $to_default = gmdate('Y-m-d');

        if ($from_post) {
            $nonce = isset($_POST['nacs_export_schedules_csv_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_export_schedules_csv_nonce'])) : '';
            if ('' === $nonce) {
                $filters = [
                    'from' => '',
                    'to' => '',
                    'type' => '',
                    'status' => '',
                    'category_id' => 0,
                    'shipping_method' => '',
                ];
            } elseif (! wp_verify_nonce($nonce, 'nacs_export_schedules_csv')) {
                $filters = [
                    'from' => '',
                    'to' => '',
                    'type' => '',
                    'status' => '',
                    'category_id' => 0,
                    'shipping_method' => '',
                ];
            } else {
                $filters = [
                    'from' => isset($_POST['nacs_from_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_from_date'])) : '',
                    'to' => isset($_POST['nacs_to_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_to_date'])) : '',
                    'type' => isset($_POST['nacs_schedule_type_filter']) ? sanitize_key(wp_unslash($_POST['nacs_schedule_type_filter'])) : '',
                    'status' => isset($_POST['nacs_order_status_filter']) ? sanitize_key(wp_unslash($_POST['nacs_order_status_filter'])) : '',
                    'category_id' => isset($_POST['nacs_category_filter']) ? absint(sanitize_text_field(wp_unslash($_POST['nacs_category_filter']))) : 0,
                    'shipping_method' => isset($_POST['nacs_shipping_method_filter']) ? sanitize_key(wp_unslash($_POST['nacs_shipping_method_filter'])) : '',
                ];
            }
        } else {
            $view_request = [
                'nacs_from_date' => '',
                'nacs_to_date' => '',
                'nacs_schedule_type_filter' => '',
                'nacs_order_status_filter' => '',
                'nacs_category_filter' => 0,
                'nacs_shipping_method_filter' => '',
            ];
            $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
            if (current_user_can('manage_woocommerce') && '' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view_request['nacs_from_date'] = isset($_GET['nacs_from_date']) ? sanitize_text_field(wp_unslash($_GET['nacs_from_date'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view_request['nacs_to_date'] = isset($_GET['nacs_to_date']) ? sanitize_text_field(wp_unslash($_GET['nacs_to_date'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view_request['nacs_schedule_type_filter'] = isset($_GET['nacs_schedule_type_filter']) ? sanitize_key(wp_unslash($_GET['nacs_schedule_type_filter'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view_request['nacs_order_status_filter'] = isset($_GET['nacs_order_status_filter']) ? sanitize_key(wp_unslash($_GET['nacs_order_status_filter'])) : '';
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $category_value = isset($_GET['nacs_category_filter']) ? sanitize_text_field(wp_unslash($_GET['nacs_category_filter'])) : '';
                $view_request['nacs_category_filter'] = absint($category_value);
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
                $view_request['nacs_shipping_method_filter'] = isset($_GET['nacs_shipping_method_filter']) ? sanitize_key(wp_unslash($_GET['nacs_shipping_method_filter'])) : '';
            }
            $filters = [
                'from' => $view_request['nacs_from_date'],
                'to' => $view_request['nacs_to_date'],
                'type' => $view_request['nacs_schedule_type_filter'],
                'status' => $view_request['nacs_order_status_filter'],
                'category_id' => $view_request['nacs_category_filter'],
                'shipping_method' => $view_request['nacs_shipping_method_filter'],
            ];
        }
        $from = $filters['from'];
        $to = $filters['to'];
        $type = $filters['type'];
        $status = $filters['status'];
        $category_id = $filters['category_id'];
        $shipping_method = $filters['shipping_method'];

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = $from_default;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $to_default;
        }
        if ($from > $to) {
            $tmp = $from;
            $from = $to;
            $to = $tmp;
        }
        if (! in_array($type, ['all', 'delivery', 'pickup'], true)) {
            $type = 'all';
        }
        $status_options = $this->NACS_get_order_status_filter_options();
        if (! isset($status_options[$status])) {
            $status = 'all';
        }

        if ('exports' === $context && '' === $filters['from']) {
            $from = $from_default;
            $to = $to_default;
        }
        $category_options = $this->NACS_get_category_filter_options();
        if ($category_id > 0 && ! isset($category_options[$category_id])) {
            $category_id = 0;
        }
        $shipping_options = $this->NACS_get_shipping_method_filter_options();
        if (! isset($shipping_options[$shipping_method])) {
            $shipping_method = 'all';
        }

        return [
            'from' => $from,
            'to' => $to,
            'type' => $type,
            'status' => $status,
            'category_id' => $category_id,
            'shipping_method' => $shipping_method,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_order_status_filter_options(): array
    {
        $options = ['all' => __('All statuses', 'nacstech-delivery-and-pickup-date-time-scheduler')];
        if (! function_exists('wc_get_order_statuses')) {
            return $options;
        }

        foreach ((array) wc_get_order_statuses() as $status_key => $label) {
            $key = sanitize_key((string) str_replace('wc-', '', (string) $status_key));
            if ('' === $key) {
                continue;
            }
            $options[$key] = sanitize_text_field((string) $label);
        }

        return $options;
    }

    /**
     * @return array<int|string, string>
     */
    private function NACS_get_category_filter_options(): array
    {
        $options = [0 => __('All categories', 'nacstech-delivery-and-pickup-date-time-scheduler')];
        foreach ($this->NACS_get_product_category_options() as $category_id => $name) {
            $options[(int) $category_id] = $name;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_shipping_method_filter_options(): array
    {
        $options = ['all' => __('All shipping methods', 'nacstech-delivery-and-pickup-date-time-scheduler')];
        foreach ($this->NACS_get_shipping_method_options() as $method_id => $label) {
            $options[sanitize_key((string) $method_id)] = sanitize_text_field((string) $label);
        }

        return $options;
    }

    private function NACS_order_has_category(\WC_Order $order, int $category_id): bool
    {
        foreach ($order->get_items('line_item') as $item) {
            if (! is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            if ($product_id > 0) {
                $categories = wc_get_product_term_ids($product_id, 'product_cat');
                if (in_array($category_id, array_map('absint', (array) $categories), true)) {
                    return true;
                }
            }
            if ($variation_id > 0) {
                $categories = wc_get_product_term_ids($variation_id, 'product_cat');
                if (in_array($category_id, array_map('absint', (array) $categories), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function NACS_order_has_shipping_method(\WC_Order $order, string $shipping_method_id): bool
    {
        $shipping_method_id = sanitize_key($shipping_method_id);
        if ('' === $shipping_method_id) {
            return false;
        }

        foreach ($order->get_items('shipping') as $item) {
            if (! is_a($item, 'WC_Order_Item_Shipping')) {
                continue;
            }
            $method_id = sanitize_key((string) $item->get_method_id());
            if ($method_id === $shipping_method_id) {
                return true;
            }
        }

        return false;
    }

    private function NACS_get_calendar_feed_token(): string
    {
        $token = get_option(self::NACS_CALENDAR_TOKEN_OPTION, '');
        if (! is_string($token) || '' === $token) {
            $token = $this->NACS_generate_calendar_feed_token();
            update_option(self::NACS_CALENDAR_TOKEN_OPTION, $token, false);
        }

        return $token;
    }

    private function NACS_generate_calendar_feed_token(): string
    {
        return wp_generate_password(32, false, false);
    }

    private function NACS_get_calendar_feed_url(): string
    {
        return add_query_arg(
            [
                'nacs_ddts_ics' => '1',
                'token' => $this->NACS_get_calendar_feed_token(),
            ],
            home_url('/')
        );
    }

    /**
     * @param array<int, \WC_Order> $orders
     */
    private function NACS_output_calendar_ics(array $orders, string $filename): void
    {
        nocache_headers();
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//NACS Tech//Delivery Pickup Scheduler//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:NACS Delivery and Pickup',
        ];

        foreach ($orders as $order) {
            if (! is_a($order, 'WC_Order')) {
                continue;
            }

            $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
            $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
            $slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }

            $title = sprintf(
                /* translators: 1: order number, 2: schedule type label (Pickup or Delivery). */
                __('Order #%1$s %2$s', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                $order->get_order_number(),
                'pickup' === $type ? __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
            $description = sprintf(
                "Order #%s\\nType: %s\\nSlot: %s\\nCustomer: %s",
                $order->get_order_number(),
                'pickup' === $type ? 'Pickup' : 'Delivery',
                $slot ?: 'N/A',
                trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name())
            );

            $uid = sprintf('nacs-%d-%s@%s', (int) $order->get_id(), wp_hash($date . '|' . $slot . '|' . $type), wp_parse_url(home_url('/'), PHP_URL_HOST));
            $created = $order->get_date_created();
            $dtstamp = $created ? gmdate('Ymd\THis\Z', $created->getTimestamp()) : gmdate('Ymd\THis\Z');
            $slot_range = $this->NACS_parse_slot_time_range($date, $slot);

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $uid;
            $lines[] = 'DTSTAMP:' . $dtstamp;
            if (! empty($slot_range['start']) && ! empty($slot_range['end'])) {
                $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', (int) $slot_range['start']);
                $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', (int) $slot_range['end']);
            } else {
                $start = str_replace('-', '', $date);
                $end = gmdate('Ymd', strtotime($date . ' +1 day'));
                $lines[] = 'DTSTART;VALUE=DATE:' . $start;
                $lines[] = 'DTEND;VALUE=DATE:' . $end;
            }
            $lines[] = 'SUMMARY:' . $this->NACS_escape_ics_text($title);
            $lines[] = 'DESCRIPTION:' . $this->NACS_escape_ics_text($description);
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming plain-text ICS content to php://output.
        $output = fopen('php://output', 'wb');
        if (false !== $output) {
            foreach ($lines as $line) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming plain-text ICS content to php://output.
                fwrite($output, $line . "\r\n");
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing output stream resource opened for ICS response.
            fclose($output);
        }
        exit;
    }

    /**
     * @return array<string, int>
     */
    private function NACS_parse_slot_time_range(string $date, string $slot): array
    {
        $slot = trim($slot);
        $matches = [];
        $wp_tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        if (preg_match('/(\d{1,2}:\d{2}\s*[APap][Mm])\s*-\s*(\d{1,2}:\d{2}\s*[APap][Mm])/', $slot, $matches)) {
            $start = \DateTime::createFromFormat('Y-m-d g:i A', $date . ' ' . strtoupper(trim($matches[1])), $wp_tz);
            $end = \DateTime::createFromFormat('Y-m-d g:i A', $date . ' ' . strtoupper(trim($matches[2])), $wp_tz);
            if ($start && $end) {
                return [
                    'start' => $start->getTimestamp(),
                    'end' => $end->getTimestamp(),
                ];
            }
        }

        if (preg_match('/(\d{2}:\d{2})\s*-\s*(\d{2}:\d{2})/', $slot, $matches)) {
            $start = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . trim($matches[1]), $wp_tz);
            $end = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . trim($matches[2]), $wp_tz);
            if ($start && $end) {
                return [
                    'start' => $start->getTimestamp(),
                    'end' => $end->getTimestamp(),
                ];
            }
        }

        return [];
    }

    private function NACS_escape_ics_text(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace("\n", '\\n', $value);
        $value = str_replace("\r", '', $value);
        $value = str_replace(',', '\,', $value);
        return str_replace(';', '\;', $value);
    }

    /**
     * @return string[]
     */
    private function NACS_get_no_save_tabs(): array
    {
        return ['documentation', 'help', 'calendar-sync', 'analytics', 'exports', 'reminders'];
    }

    /**
     * @return string[]
     */
    private function NACS_get_tabs(): array
    {
        return [
            'delivery-settings'  => __('Delivery Settings', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'pickup-settings' => __('Pickup Setting', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'time-slots' => __('Time Slots', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'holidays' => __('Holidays', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'calendar-sync' => __('Calendar Sync', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'analytics' => __('Analytics', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'exports' => __('Exports', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'reminders' => __('Notifications', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'documentation' => __('Documentation', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'help' => __('Help', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];
    }

    private function NACS_get_active_tab(): string
    {
        $tab = '';
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (current_user_can('manage_woocommerce') && '' !== $nonce && wp_verify_nonce($nonce, 'nacs_ddts_view_settings')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin settings view nonce is validated immediately above.
            $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        }
        if ('' === $tab) {
            $tab = 'delivery-settings';
        }

        if ('slots' === $tab) {
            $tab = 'time-slots';
        } elseif ('general' === $tab) {
            $tab = 'delivery-settings';
        } elseif ('advanced-rules' === $tab) {
            $tab = 'delivery-settings';
        }
        $tabs = $this->NACS_get_tabs();

        if (! isset($tabs[$tab])) {
            return 'delivery-settings';
        }

        return $tab;
    }

    /**
     * @return mixed[]
     */
    private function NACS_get_default_settings(): array
    {
        return [
            'enabled'     => '',
            'pickup_enabled' => '',
            'delivery_date_format' => 'yy-mm-dd',
            'delivery_date_label' => 'Delivery Date',
            'delivery_time_label' => 'Delivery Time',
            'delivery_display_pages' => 'checkout',
            'slot_fee_label' => 'Delivery Fee',
            'slot_discount_label' => 'Delivery Discount',
            'delivery_instruction_label' => 'Delivery Instructions',
            'pickup_date_label' => 'Pickup Date',
            'pickup_time_label' => 'Pickup Time',
            'pickup_display_pages' => 'checkout',
            'pickup_slot_fee_label' => 'Pickup Fee',
            'pickup_slot_discount_label' => 'Pickup Discount',
            'pickup_instruction_label' => 'Pickup Instructions',
            'delivery_date_required' => '',
            'delivery_time_required' => '',
            'delivery_instruction_enabled' => 'yes',
            'delivery_instruction_required' => '',
            'pickup_date_required' => '',
            'pickup_time_required' => '',
            'pickup_instruction_enabled' => 'yes',
            'pickup_instruction_required' => '',
            'schedule_type_label' => 'Delivery & Pickup',
            'show_schedule_heading' => 'yes',
            'schedule_heading_text' => 'Delivery Schedule',
            'show_pickup_schedule_heading' => 'yes',
            'pickup_schedule_heading_text' => 'Pickup Schedule',
            'slot_rows'   => [
                [
                    'name'         => 'Morning',
                    'applies_to'   => 'all',
                    'day'          => 'all',
                    'start_time'   => '09:00',
                    'end_time'     => '12:00',
                    'max_orders'   => 20,
                    'price_adjustment' => 0,
                ],
                [
                    'name'         => 'Afternoon',
                    'applies_to'   => 'all',
                    'day'          => 'all',
                    'start_time'   => '12:00',
                    'end_time'     => '16:00',
                    'max_orders'   => 20,
                    'price_adjustment' => 0,
                ],
                [
                    'name'         => 'Evening',
                    'applies_to'   => 'all',
                    'day'          => 'all',
                    'start_time'   => '16:00',
                    'end_time'     => '20:00',
                    'max_orders'   => 20,
                    'price_adjustment' => 0,
                ],
            ],
            'cutoff_time' => '14:00',
            'delivery_daywise_cutoff' => $this->NACS_get_empty_daywise_cutoff(),
            'pickup_daywise_cutoff' => $this->NACS_get_empty_daywise_cutoff(),
            'holidays'    => '',
            'pickup_holidays' => '',
            'advanced_rules_enabled' => '',
            'delivery_lead_days' => 0,
            'delivery_max_days' => 30,
            'pickup_lead_days' => 0,
            'pickup_max_days' => 30,
            'delivery_recurring_holiday_days' => [],
            'pickup_recurring_holiday_days' => [],
            'delivery_allowed_shipping_methods' => [],
            'pickup_allowed_shipping_methods' => [],
            'delivery_allowed_zones' => [],
            'pickup_allowed_zones' => [],
            'delivery_blackout_ranges' => [],
            'pickup_blackout_ranges' => [],
            'delivery_rule_product_ids' => [],
            'pickup_rule_product_ids' => [],
            'delivery_rule_category_ids' => [],
            'pickup_rule_category_ids' => [],
            'customer_reschedule_enabled' => '',
            'customer_reschedule_statuses' => ['pending', 'on-hold', 'processing'],
            'reschedule_pricing_mode' => 'keep',
            'reminder_templates' => [
                [
                    'id' => 'nacs_rem_default_1',
                    'status' => 'yes',
                    'title' => 'Alert before 24 hour(s)',
                    'email_subject' => '[{blogname}] Delivery/Pickup alert for {delivery_date}',
                    'email_heading' => 'Delivery Alert',
                    'email_content' => 'Hi {customer_first_name}, your order {order_number} is scheduled on {delivery_date} at {delivery_time}. {order_details}',
                    'trigger_value' => 24,
                    'trigger_unit' => 'hours',
                    'trigger_timing' => 'before_delivery',
                ],
                [
                    'id' => 'nacs_rem_default_2',
                    'status' => 'yes',
                    'title' => 'Alert before 2 hour(s)',
                    'email_subject' => '[{blogname}] Upcoming delivery/pickup in 2 hours',
                    'email_heading' => 'Upcoming Schedule Alert',
                    'email_content' => 'Your order {order_number} is planned for {delivery_date} {delivery_time}.',
                    'trigger_value' => 2,
                    'trigger_unit' => 'hours',
                    'trigger_timing' => 'before_pickup',
                ],
            ],
            'sms_templates' => [
                [
                    'id' => 'nacs_sms_default_1',
                    'status' => '',
                    'title' => 'SMS before 2 hour(s)',
                    'sms_content' => 'Order {order_number} is scheduled on {delivery_date} at {delivery_time}.',
                    'trigger_value' => 2,
                    'trigger_unit' => 'hours',
                    'trigger_timing' => 'before_delivery',
                ],
            ],
            'admin_reminder_enabled' => 'yes',
            'admin_reminder_include_same_day' => '',
            'manual_reminder_subject' => 'Delivery Alert',
            'manual_reminder_message' => '<p>{delivery_date}</p>',
            'sms_notifications_enabled' => '',
            'sms_auto_notifications_enabled' => '',
            'sms_gateway_method' => 'post',
            'sms_gateway_url' => '',
            'sms_gateway_headers' => "Content-Type: application/x-www-form-urlencoded",
            'sms_gateway_query_template' => 'phone={phone}&message={message}',
            'sms_gateway_body_template' => 'phone={phone}&message={message}',
            'sms_success_keyword' => '',
            'sms_phone_placeholder' => 'NACS_TECH_MOBILE',
            'sms_message_placeholder' => 'NACS_TECH_TEXT',
        ];
    }

    /**
     * @param mixed $rows_raw
     *
     * @return array<int, array<string, string|int>>
     */
    private function NACS_sanitize_slot_rows($rows_raw): array
    {
        if (! is_array($rows_raw)) {
            return [];
        }

        $rows = [];

        foreach ($rows_raw as $row_raw) {
            if (! is_array($row_raw)) {
                continue;
            }

            $day = $this->NACS_sanitize_day((string) ($row_raw['day'] ?? 'all'));
            $applies_to = $this->NACS_sanitize_applies_to((string) ($row_raw['applies_to'] ?? 'all'));
            $start_time = $this->NACS_sanitize_time(
                (string) ($row_raw['start_time'] ?? $this->NACS_build_time_from_legacy_fields($row_raw, 'start', '09:00')),
                '09:00'
            );
            $end_time = $this->NACS_sanitize_time(
                (string) ($row_raw['end_time'] ?? $this->NACS_build_time_from_legacy_fields($row_raw, 'end', '12:00')),
                '12:00'
            );
            $name = sanitize_text_field((string) ($row_raw['name'] ?? ''));
            if ($this->NACS_is_legacy_auto_slot_name($name)) {
                $name = '';
            }

            $max_orders = absint($row_raw['max_orders'] ?? 1);
            if ($max_orders < 1) {
                $max_orders = 1;
            }
            $price_adjustment = $this->NACS_sanitize_decimal((string) ($row_raw['price_adjustment'] ?? '0'));

            $rows[] = [
                'name'         => $name,
                'applies_to'   => $applies_to,
                'day'          => $day,
                'start_time'   => $start_time,
                'end_time'     => $end_time,
                'max_orders'   => $max_orders,
                'price_adjustment' => $price_adjustment,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, string|int>>
     */
    private function NACS_get_slot_rows(): array
    {
        $rows = $this->NACS_get_settings()['slot_rows'] ?? [];
        $rows = $this->NACS_sanitize_slot_rows($rows);

        if (empty($rows)) {
            $rows = $this->NACS_get_default_settings()['slot_rows'];
        }

        return $rows;
    }

    /**
     * @param string $option_key
     * @param int    $index
     * @param array<string, string|int> $row
     */
    private function NACS_render_slot_row(string $option_key, int $index, array $row): void
    {
        $show_extended_slot_pricing = true;
        $index = absint($index);
        $name = (string) ($row['name'] ?? '');
        $applies_to = (string) ($row['applies_to'] ?? 'all');
        $day = (string) ($row['day'] ?? 'all');
        $start_time = (string) ($row['start_time'] ?? '09:00');
        $end_time = (string) ($row['end_time'] ?? '12:00');

        $max_orders = (int) ($row['max_orders'] ?? 1);
        $max_orders = max(1, $max_orders);
        $price_adjustment = $this->NACS_sanitize_decimal((string) ($row['price_adjustment'] ?? '0'));
        $base_name = $option_key . '[slot_rows][' . $index . ']';

        echo '<tr>';
        echo '<td><input type="text" class="regular-text" name="' . esc_attr($base_name . '[name]') . '" value="' . esc_attr($name) . '" placeholder="' . esc_attr__('Slot name', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" /></td>';
        echo '<td><input type="time" name="' . esc_attr($base_name . '[start_time]') . '" value="' . esc_attr($start_time) . '" /></td>';
        echo '<td><input type="time" name="' . esc_attr($base_name . '[end_time]') . '" value="' . esc_attr($end_time) . '" /></td>';
        if ($show_extended_slot_pricing) {
            echo '<td><select name="' . esc_attr($base_name . '[applies_to]') . '">';
            foreach ($this->NACS_get_applies_to_options() as $type_key => $type_label) {
                printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($type_key), selected($applies_to, $type_key, false), esc_html($type_label));
            }
            echo '</select></td>';

            echo '<td><select name="' . esc_attr($base_name . '[day]') . '">';
            foreach ($this->NACS_get_day_options() as $day_key => $day_label) {
                printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($day_key), selected($day, $day_key, false), esc_html($day_label));
            }
            echo '</select></td>';

            echo '<td><input type="number" min="1" step="1" style="width:100px;" name="' . esc_attr($base_name . '[max_orders]') . '" value="' . esc_attr((string) absint($max_orders)) . '" /></td>';
            echo '<td><input type="number" step="0.01" style="width:120px;" name="' . esc_attr($base_name . '[price_adjustment]') . '" value="' . esc_attr($price_adjustment) . '" placeholder="0.00" /></td>';
        } else {
            echo '<input type="hidden" name="' . esc_attr($base_name . '[applies_to]') . '" value="' . esc_attr($applies_to) . '" />';
            echo '<input type="hidden" name="' . esc_attr($base_name . '[day]') . '" value="' . esc_attr($day) . '" />';
            echo '<input type="hidden" name="' . esc_attr($base_name . '[max_orders]') . '" value="' . esc_attr((string) absint($max_orders)) . '" />';
            echo '<input type="hidden" name="' . esc_attr($base_name . '[price_adjustment]') . '" value="0" />';
        }

        echo '<td><button type="button" class="button-link-delete nacs-remove-slot-row">' . esc_html__('Remove', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></td>';
        echo '</tr>';
    }

    private function NACS_get_row_template(string $option_key): string
    {
        $show_extended_slot_pricing = true;
        $base_name = $option_key . '[slot_rows][__INDEX__]';

        $html  = '<tr>';
        $html .= '<td><input type="text" class="regular-text" name="' . esc_attr($base_name . '[name]') . '" value="" placeholder="' . esc_attr__('Slot name', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" /></td>';
        $html .= '<td><input type="time" name="' . esc_attr($base_name . '[start_time]') . '" value="09:00" /></td>';
        $html .= '<td><input type="time" name="' . esc_attr($base_name . '[end_time]') . '" value="12:00" /></td>';
        if ($show_extended_slot_pricing) {
            $html .= '<td><select name="' . esc_attr($base_name . '[applies_to]') . '">';
            foreach ($this->NACS_get_applies_to_options() as $type_key => $type_label) {
                $html .= sprintf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($type_key), selected('all', $type_key, false), esc_html($type_label));
            }
            $html .= '</select></td>';

            $html .= '<td><select name="' . esc_attr($base_name . '[day]') . '">';
            foreach ($this->NACS_get_day_options() as $day_key => $day_label) {
                $html .= sprintf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($day_key), selected('all', $day_key, false), esc_html($day_label));
            }
            $html .= '</select></td>';

            $html .= '<td><input type="number" min="1" step="1" style="width:100px;" name="' . esc_attr($base_name . '[max_orders]') . '" value="20" /></td>';
            $html .= '<td><input type="number" step="0.01" style="width:120px;" name="' . esc_attr($base_name . '[price_adjustment]') . '" value="0" placeholder="0.00" /></td>';
        } else {
            $html .= '<input type="hidden" name="' . esc_attr($base_name . '[applies_to]') . '" value="all" />';
            $html .= '<input type="hidden" name="' . esc_attr($base_name . '[day]') . '" value="all" />';
            $html .= '<input type="hidden" name="' . esc_attr($base_name . '[max_orders]') . '" value="20" />';
            $html .= '<input type="hidden" name="' . esc_attr($base_name . '[price_adjustment]') . '" value="0" />';
        }
        $html .= '<td><button type="button" class="button-link-delete nacs-remove-slot-row">' . esc_html__('Remove', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></td>';
        $html .= '</tr>';

        return $html;
    }

    private function NACS_get_slot_label(array $row): string
    {
        $name = (string) ($row['name'] ?? '');
        $start_time = $this->NACS_sanitize_time((string) ($row['start_time'] ?? '09:00'), '09:00');
        $end_time = $this->NACS_sanitize_time((string) ($row['end_time'] ?? '12:00'), '12:00');
        if ($this->NACS_is_legacy_auto_slot_name($name)) {
            $name = '';
        }
        $time_label = sprintf('%s - %s', $this->NACS_format_time_label($start_time), $this->NACS_format_time_label($end_time));

        if ('' === trim($name)) {
            return $time_label;
        }

        return sprintf('%s (%s)', $name, $time_label);
    }

    /**
     * @return array<int, array<string, string|int>>
     */
    private function NACS_migrate_legacy_slots($legacy_slots): array
    {
        if (! is_string($legacy_slots) || '' === trim($legacy_slots)) {
            return $this->NACS_get_default_settings()['slot_rows'];
        }

        $rows = [];
        $lines = array_filter(array_map('trim', explode("\n", $legacy_slots)));

        foreach ($lines as $line) {
            $name = sanitize_text_field($line);
            if ('' === $name) {
                continue;
            }

            $rows[] = [
                'name'         => $name,
                'applies_to'   => 'all',
                'day'          => 'all',
                'start_time'   => '09:00',
                'end_time'     => '12:00',
                'max_orders'   => 20,
                'price_adjustment' => 0,
            ];
        }

        return ! empty($rows) ? $rows : $this->NACS_get_default_settings()['slot_rows'];
    }

    private function NACS_sanitize_time(string $time, string $fallback): string
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return $time;
        }

        return $fallback;
    }

    private function NACS_build_time_from_legacy_fields(array $row_raw, string $prefix, string $fallback): string
    {
        $hour = isset($row_raw[$prefix . '_hour']) ? (int) $row_raw[$prefix . '_hour'] : 0;
        $minute = isset($row_raw[$prefix . '_minute']) ? (int) $row_raw[$prefix . '_minute'] : 0;
        $ampm = isset($row_raw[$prefix . '_ampm']) ? strtoupper((string) $row_raw[$prefix . '_ampm']) : 'AM';

        if ($hour < 1 || $hour > 12 || $minute < 0 || $minute > 59 || ! in_array($ampm, ['AM', 'PM'], true)) {
            return $fallback;
        }

        if ('PM' === $ampm && 12 !== $hour) {
            $hour += 12;
        }

        if ('AM' === $ampm && 12 === $hour) {
            $hour = 0;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    private function NACS_format_time_label(string $time): string
    {
        $parsed = strtotime($time);
        if (false === $parsed) {
            return $time;
        }

        return gmdate('g:i A', $parsed);
    }

    private function NACS_is_legacy_auto_slot_name(string $name): bool
    {
        $normalized = trim($name);
        if ((bool) preg_match('/^Slot\\s+\\d+(?:\\s*\\(\\d{1,2}:\\d{2}\\s*-\\s*\\d{1,2}:\\d{2}\\))?$/i', $normalized)) {
            return true;
        }

        return (bool) preg_match('/^Slot\\s+\\d+\\b.*\\(\\d{1,2}:\\d{2}\\s*[AP]M\\s*-\\s*\\d{1,2}:\\d{2}\\s*[AP]M\\)$/i', $normalized);
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_day_options(): array
    {
        return [
            'all'       => __('All Days', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'monday'    => __('Monday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'tuesday'   => __('Tuesday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'wednesday' => __('Wednesday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'thursday'  => __('Thursday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'friday'    => __('Friday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'saturday'  => __('Saturday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'sunday'    => __('Sunday', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_applies_to_options(): array
    {
        return [
            'all' => __('All', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'delivery' => __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'pickup' => __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];
    }

    private function NACS_sanitize_day(string $day): string
    {
        $day = sanitize_key($day);
        $options = $this->NACS_get_day_options();
        return isset($options[$day]) ? $day : 'all';
    }

    private function NACS_sanitize_applies_to(string $type): string
    {
        $type = sanitize_key($type);
        $options = $this->NACS_get_applies_to_options();
        return isset($options[$type]) ? $type : 'all';
    }

    /**
     * @param mixed $raw
     * @return array<string, string>
     */
    private function NACS_sanitize_daywise_cutoff($raw): array
    {
        $values = $this->NACS_get_empty_daywise_cutoff();
        if (! is_array($raw)) {
            return $values;
        }

        foreach ($values as $day_key => $unused) {
            $candidate = isset($raw[$day_key]) ? sanitize_text_field((string) $raw[$day_key]) : '';
            if ((bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $candidate)) {
                $values[$day_key] = $candidate;
            }
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_empty_daywise_cutoff(): array
    {
        return [
            'monday' => '',
            'tuesday' => '',
            'wednesday' => '',
            'thursday' => '',
            'friday' => '',
            'saturday' => '',
            'sunday' => '',
        ];
    }

    private function NACS_day_key_to_weekday(string $day): int
    {
        $map = [
            'sunday'    => 0,
            'monday'    => 1,
            'tuesday'   => 2,
            'wednesday' => 3,
            'thursday'  => 4,
            'friday'    => 5,
            'saturday'  => 6,
        ];

        return $map[$day] ?? 0;
    }

    private function NACS_weekday_to_day_key(int $weekday): string
    {
        $map = [
            0 => 'sunday',
            1 => 'monday',
            2 => 'tuesday',
            3 => 'wednesday',
            4 => 'thursday',
            5 => 'friday',
            6 => 'saturday',
        ];

        return $map[$weekday] ?? 'monday';
    }

    private function NACS_get_weekday_from_date(string $date): ?int
    {
        $timezone = wp_timezone();
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $date, $timezone);

        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            return null;
        }

        return (int) $parsed->format('w');
    }

    private function NACS_is_valid_date(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        $parsed = \DateTime::createFromFormat('Y-m-d', $date);
        return $parsed && $parsed->format('Y-m-d') === $date;
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_delivery_date_formats(): array
    {
        return [
            'yy-mm-dd' => 'YYYY-MM-DD',
            'dd-mm-yy' => 'DD-MM-YYYY',
            'mm-dd-yy' => 'MM-DD-YYYY',
            'dd/mm/yy' => 'DD/MM/YYYY',
            'mm/dd/yy' => 'MM/DD/YYYY',
        ];
    }

    private function NACS_render_date_format_field(): void
    {
        $current = $this->NACS_get_delivery_date_format();
        printf('<select name="%1$s[delivery_date_format]">', esc_attr(self::NACS_OPTION_KEY));
        foreach ($this->NACS_get_delivery_date_formats() as $value => $label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($value), selected($current, $value, false), esc_html($label));
        }
        echo '</select>';
    }

    private function NACS_render_date_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[delivery_date_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_delivery_date_label())
        );
    }

    private function NACS_render_time_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[delivery_time_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_delivery_time_label())
        );
    }

    private function NACS_render_slot_fee_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[slot_fee_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_slot_fee_label())
        );
    }

    private function NACS_render_slot_discount_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[slot_discount_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_slot_discount_label())
        );
    }

    private function NACS_render_pickup_date_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_date_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_date_label())
        );
    }

    private function NACS_render_pickup_time_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_time_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_time_label())
        );
    }

    private function NACS_render_pickup_slot_fee_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_slot_fee_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_slot_fee_label())
        );
    }

    private function NACS_render_pickup_slot_discount_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_slot_discount_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_slot_discount_label())
        );
    }

    private function NACS_render_delivery_instruction_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[delivery_instruction_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_delivery_instruction_label())
        );
    }

    private function NACS_render_pickup_instruction_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_instruction_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_instruction_label())
        );
    }

    private function NACS_render_date_required_field(bool $show_label = true): void
    {
        $this->NACS_render_yes_no_select_field('delivery_date_required', $this->NACS_is_delivery_date_required());
    }

    private function NACS_render_time_required_field(): void
    {
        $this->NACS_render_yes_no_select_field('delivery_time_required', $this->NACS_is_delivery_time_required());
    }

    private function NACS_render_delivery_instruction_enabled_field(): void
    {
        $this->NACS_render_yes_no_select_field('delivery_instruction_enabled', $this->NACS_is_delivery_instruction_enabled());
    }

    private function NACS_render_delivery_instruction_required_field(): void
    {
        $this->NACS_render_yes_no_select_field('delivery_instruction_required', $this->NACS_is_delivery_instruction_required());
    }

    private function NACS_render_pickup_date_required_field(): void
    {
        $this->NACS_render_yes_no_select_field('pickup_date_required', $this->NACS_is_pickup_date_required());
    }

    private function NACS_render_pickup_time_required_field(): void
    {
        $this->NACS_render_yes_no_select_field('pickup_time_required', $this->NACS_is_pickup_time_required());
    }

    private function NACS_render_pickup_instruction_enabled_field(): void
    {
        $this->NACS_render_yes_no_select_field('pickup_instruction_enabled', $this->NACS_is_pickup_instruction_enabled());
    }

    private function NACS_render_pickup_instruction_required_field(): void
    {
        $this->NACS_render_yes_no_select_field('pickup_instruction_required', $this->NACS_is_pickup_instruction_required());
    }

    private function NACS_render_yes_no_select_field(string $field_key, bool $enabled): void
    {
        printf(
            '<select name="%1$s[%2$s]" class="nacs-required-select">' .
            '<option value="yes" %3$s>%4$s</option>' .
            '<option value="no" %5$s>%6$s</option>' .
            '</select>',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($field_key),
            selected($enabled, true, false),
            esc_html__('Yes', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            selected($enabled, false, false),
            esc_html__('No', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_schedule_type_label_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[schedule_type_label]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_schedule_type_label())
        );
    }

    private function NACS_render_show_schedule_heading_field(): void
    {
        $this->NACS_render_yes_no_select_field('show_schedule_heading', $this->NACS_show_schedule_heading());
    }

    private function NACS_render_schedule_heading_text_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[schedule_heading_text]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_schedule_heading_text())
        );
    }

    private function NACS_render_show_pickup_schedule_heading_field(): void
    {
        $this->NACS_render_yes_no_select_field('show_pickup_schedule_heading', $this->NACS_show_pickup_schedule_heading());
    }

    private function NACS_render_pickup_schedule_heading_text_field(): void
    {
        printf(
            '<input type="text" class="regular-text" name="%1$s[pickup_schedule_heading_text]" value="%2$s" />',
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($this->NACS_get_pickup_schedule_heading_text())
        );
    }

    private function NACS_get_help_tip_html(string $text): string
    {
        $escaped = esc_attr(wp_strip_all_tags($text));

        return sprintf(
            ' <span class="woocommerce-help-tip nacs-help-tip" tabindex="0" data-tip="%1$s" aria-label="%1$s" title="%1$s">?</span>',
            $escaped
        );
    }

    private function NACS_render_advanced_rules_enabled_field(): void
    {
        printf('<input type="hidden" name="%1$s[advanced_rules_enabled]" value="" />', esc_attr(self::NACS_OPTION_KEY));
        printf(
            '<label><input type="checkbox" name="%1$s[advanced_rules_enabled]" value="yes" %2$s /> %3$s</label>',
            esc_attr(self::NACS_OPTION_KEY),
            checked($this->NACS_is_advanced_rules_enabled(), true, false),
            esc_html__('Enable lead/max day rules, recurring holidays, and shipping method filters.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_delivery_lead_days_field(): void
    {
        printf(
            '<input type="number" min="0" step="1" name="%1$s[delivery_lead_days]" value="%2$d" /> <p class="description">%3$s</p>',
            esc_attr(self::NACS_OPTION_KEY),
            absint($this->NACS_get_delivery_lead_days()),
            esc_html__('Minimum days from today before delivery can be selected (0 = today allowed).', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_delivery_max_days_field(): void
    {
        printf(
            '<input type="number" min="1" step="1" name="%1$s[delivery_max_days]" value="%2$d" /> <p class="description">%3$s</p>',
            esc_attr(self::NACS_OPTION_KEY),
            absint($this->NACS_get_delivery_max_days()),
            esc_html__('Maximum booking days ahead for delivery.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_pickup_lead_days_field(): void
    {
        printf(
            '<input type="number" min="0" step="1" name="%1$s[pickup_lead_days]" value="%2$d" /> <p class="description">%3$s</p>',
            esc_attr(self::NACS_OPTION_KEY),
            absint($this->NACS_get_pickup_lead_days()),
            esc_html__('Minimum days from today before pickup can be selected.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_pickup_max_days_field(): void
    {
        printf(
            '<input type="number" min="1" step="1" name="%1$s[pickup_max_days]" value="%2$d" /> <p class="description">%3$s</p>',
            esc_attr(self::NACS_OPTION_KEY),
            absint($this->NACS_get_pickup_max_days()),
            esc_html__('Maximum booking days ahead for pickup.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_customer_reschedule_enabled_field(): void
    {
        printf('<input type="hidden" name="%1$s[customer_reschedule_enabled]" value="" />', esc_attr(self::NACS_OPTION_KEY));
        printf(
            '<label><input type="checkbox" name="%1$s[customer_reschedule_enabled]" value="yes" %2$s /> %3$s</label>',
            esc_attr(self::NACS_OPTION_KEY),
            checked($this->NACS_is_customer_reschedule_enabled(), true, false),
            esc_html__('Allow customers to reschedule after order placement only when order-level permission is enabled by admin.', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
    }

    private function NACS_render_customer_reschedule_statuses_field(): void
    {
        $selected_statuses = $this->NACS_get_customer_reschedule_statuses();
        $status_options = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : [];
        printf('<input type="hidden" name="%1$s[customer_reschedule_statuses][]" value="" />', esc_attr(self::NACS_OPTION_KEY));
        printf('<select class="nacs-order-status-select" name="%1$s[customer_reschedule_statuses][]" multiple="multiple" size="6" style="min-width:320px;min-height:120px;">', esc_attr(self::NACS_OPTION_KEY));
        foreach ($status_options as $status_key => $status_label) {
            $normalized_status = sanitize_key((string) str_replace('wc-', '', (string) $status_key));
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr($normalized_status),
                selected(in_array($normalized_status, $selected_statuses, true), true, false),
                esc_html((string) $status_label)
            );
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Customer can reschedule only when order status matches selected statuses.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    private function NACS_render_reschedule_pricing_mode_field(): void
    {
        $mode = $this->NACS_get_reschedule_pricing_mode();
        printf('<select name="%1$s[reschedule_pricing_mode]">', esc_attr(self::NACS_OPTION_KEY));
        printf(
            '<option value="keep" %1$s>%2$s</option>',
            selected('keep', $mode, false),
            esc_html__('Keep original pricing (Block price-impacting reschedule)', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf(
            '<option value="recalculate" %1$s>%2$s</option>',
            selected('recalculate', $mode, false),
            esc_html__('Recalculate pricing on reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        echo '</select>';
        echo '<p class="description">' . esc_html__('Recommended: Keep original pricing. If selected slot changes order amount, customer/admin cannot save reschedule in keep mode.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    private function NACS_render_delivery_recurring_holiday_days_field(): void
    {
        $this->NACS_render_weekday_checkboxes('delivery_recurring_holiday_days', $this->NACS_get_delivery_recurring_holiday_days());
    }

    private function NACS_render_pickup_recurring_holiday_days_field(): void
    {
        $this->NACS_render_weekday_checkboxes('pickup_recurring_holiday_days', $this->NACS_get_pickup_recurring_holiday_days());
    }

    /**
     * @param string[] $selected_days
     */
    private function NACS_render_weekday_checkboxes(string $field_key, array $selected_days): void
    {
        printf('<input type="hidden" name="%1$s[%2$s][]" value="" />', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        foreach ($this->NACS_get_day_options() as $day_key => $day_label) {
            if ('all' === $day_key) {
                continue;
            }
            printf(
                '<label style="display:inline-block;margin-right:12px;margin-bottom:6px;"><input type="checkbox" name="%1$s[%2$s][]" value="%3$s" %4$s /> %5$s</label>',
                esc_attr(self::NACS_OPTION_KEY),
                esc_attr($field_key),
                esc_attr($day_key),
                checked(in_array($day_key, $selected_days, true), true, false),
                esc_html($day_label)
            );
        }
    }

    private function NACS_render_delivery_allowed_shipping_methods_field(): void
    {
        $this->NACS_render_shipping_method_multiselect('delivery_allowed_shipping_methods', $this->NACS_get_delivery_allowed_shipping_methods());
    }

    private function NACS_render_pickup_allowed_shipping_methods_field(): void
    {
        $this->NACS_render_shipping_method_multiselect('pickup_allowed_shipping_methods', $this->NACS_get_pickup_allowed_shipping_methods());
    }

    private function NACS_render_delivery_allowed_zones_field(): void
    {
        $this->NACS_render_zone_multiselect('delivery_allowed_zones', $this->NACS_get_delivery_allowed_zones());
    }

    private function NACS_render_pickup_allowed_zones_field(): void
    {
        $this->NACS_render_zone_multiselect('pickup_allowed_zones', $this->NACS_get_pickup_allowed_zones());
    }

    /**
     * @param string[] $selected_methods
     */
    private function NACS_render_shipping_method_multiselect(string $field_key, array $selected_methods): void
    {
        $options = $this->NACS_get_shipping_method_options();
        printf('<input type="hidden" name="%1$s[%2$s][]" value="" />', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        printf('<select class="nacs-shipping-method-select" name="%1$s[%2$s][]" multiple="multiple" size="6" style="min-width:320px;min-height:120px;">', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        foreach ($options as $method_id => $method_label) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr($method_id),
                selected(in_array($method_id, $selected_methods, true), true, false),
                esc_html($method_label)
            );
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Leave empty to allow all shipping methods.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    /**
     * @param int[] $selected_zones
     */
    private function NACS_render_zone_multiselect(string $field_key, array $selected_zones): void
    {
        $options = $this->NACS_get_shipping_zone_options();

        printf('<input type="hidden" name="%1$s[%2$s][]" value="" />', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        printf('<select class="nacs-shipping-zone-select" name="%1$s[%2$s][]" multiple="multiple" size="6" style="min-width:320px;min-height:120px;">', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        foreach ($options as $zone_id => $zone_label) {
            printf(
                '<option value="%1$d" %2$s>%3$s</option>',
                (int) $zone_id,
                selected(in_array((int) $zone_id, array_map('intval', $selected_zones), true), true, false),
                esc_html($zone_label)
            );
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Leave empty to allow all zones.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    private function NACS_render_blackout_ranges_field(string $field_key): void
    {
        $ranges = $this->NACS_sanitize_blackout_ranges($this->NACS_get_settings()[$field_key] ?? []);
        $target = 'delivery_blackout_ranges' === $field_key ? 'delivery' : 'pickup';

        echo '<div class="nacs-blackout-picker-wrap nacs-mini-loader-target">';
        printf(
            '<input type="text" id="nacs_blackout_start_%1$s" class="nacs-blackout-date-picker nacs-blackout-start" data-target="%1$s" placeholder="%2$s" autocomplete="off" />',
            esc_attr($target),
            esc_attr__('Start date', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf(
            '<input type="text" id="nacs_blackout_end_%1$s" class="nacs-blackout-date-picker nacs-blackout-end" data-target="%1$s" placeholder="%2$s" autocomplete="off" />',
            esc_attr($target),
            esc_attr__('End date', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf(
            '<button type="button" class="button nacs-add-blackout-range" data-target="%1$s" data-field-key="%2$s">%3$s</button>',
            esc_attr($target),
            esc_attr($field_key),
            esc_html__('Add Range', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        echo '</div>';

        echo '<div class="nacs-blackout-tags-box nacs-mini-loader-target">';
        printf('<div id="nacs-blackout-tags-%1$s" class="nacs-blackout-tags">', esc_attr($target));
        foreach ($ranges as $range) {
            $start = (string) ($range['start'] ?? '');
            $end = (string) ($range['end'] ?? '');
            if (! $this->NACS_is_valid_date($start) || ! $this->NACS_is_valid_date($end)) {
                continue;
            }
            $display = $this->NACS_format_blackout_range_display($start, $end);
            $stored = $start === $end ? $start : ($start . ' to ' . $end);
            printf(
                '<span class="nacs-blackout-tag" data-range="%1$s">%2$s <button type="button" class="nacs-blackout-tag-remove" aria-label="%3$s">×</button><input type="hidden" name="%4$s[%5$s][]" value="%1$s" /></span>',
                esc_attr($stored),
                esc_html($display),
                esc_attr__('Remove blackout range', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                esc_attr(self::NACS_OPTION_KEY),
                esc_attr($field_key)
            );
        }
        echo '</div>';
        echo '</div>';
        echo '<p class="description">' . esc_html__('Pick start and end date in DD-MM-YYYY. End date optional (single-day blackout).', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
    }

    private function NACS_render_product_select_field(string $field_key, string $description): void
    {
        $ids = $this->NACS_sanitize_id_list($this->NACS_get_settings()[$field_key] ?? []);
        $options = $this->NACS_get_product_options();
        printf('<input type="hidden" name="%1$s[%2$s][]" value="" />', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        $select_id = 'nacs-filter-' . sanitize_key($field_key);
        printf('<div class="nacs-filter-native-wrap nacs-mini-loader-target">');
        printf(
            '<input type="text" class="regular-text nacs-filter-search-input" data-target="%1$s" placeholder="%2$s" />',
            esc_attr($select_id),
            esc_attr__('Search products...', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf('<select id="%1$s" class="nacs-filter-native" multiple="multiple" size="8" name="%2$s[%3$s][]">', esc_attr($select_id), esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        foreach ($options as $product_id => $label) {
            printf(
                '<option value="%1$d" %2$s>%3$s</option>',
                absint($product_id),
                selected(in_array((int) $product_id, $ids, true), true, false),
                esc_html($label)
            );
        }
        foreach ($ids as $product_id) {
            if (isset($options[$product_id])) {
                continue;
            }
            $label = $this->NACS_get_product_label_by_id($product_id);
            printf('<option value="%1$d" selected="selected">%2$s</option>', absint($product_id), esc_html($label));
        }
        echo '</select>';
        echo '</div>';
        printf('<p class="description">%s</p>', esc_html($description));
    }

    private function NACS_render_category_multiselect_field(string $field_key, string $description): void
    {
        $selected_ids = $this->NACS_sanitize_id_list($this->NACS_get_settings()[$field_key] ?? []);
        $options = $this->NACS_get_product_category_options();
        printf('<input type="hidden" name="%1$s[%2$s][]" value="" />', esc_attr(self::NACS_OPTION_KEY), esc_attr($field_key));
        $select_id = 'nacs-filter-' . sanitize_key($field_key);
        echo '<div class="nacs-filter-native-wrap nacs-mini-loader-target">';
        printf(
            '<input type="text" class="regular-text nacs-filter-search-input" data-target="%1$s" placeholder="%2$s" />',
            esc_attr($select_id),
            esc_attr__('Search categories...', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );
        printf(
            '<select id="%1$s" class="nacs-filter-native" multiple="multiple" size="8" name="%2$s[%3$s][]">',
            esc_attr($select_id),
            esc_attr(self::NACS_OPTION_KEY),
            esc_attr($field_key)
        );
        foreach ($options as $category_id => $category_name) {
            printf(
                '<option value="%1$d" %2$s>%3$s</option>',
                absint($category_id),
                selected(in_array((int) $category_id, $selected_ids, true), true, false),
                esc_html($category_name)
            );
        }
        echo '</select>';
        echo '</div>';
        printf('<p class="description">%s</p>', esc_html($description));
    }

    private function NACS_get_product_label_by_id(int $product_id): string
    {
        if ($product_id < 1 || ! function_exists('wc_get_product')) {
            return '#' . absint($product_id);
        }

        $product = wc_get_product($product_id);
        if (! $product) {
            return '#' . absint($product_id);
        }

        return sprintf('#%1$d %2$s', absint($product_id), $product->get_formatted_name());
    }

    /**
     * @return array<int, string>
     */
    private function NACS_get_product_options(): array
    {
        $options = [];
        if (! function_exists('wc_get_products')) {
            return $options;
        }

        $ids = wc_get_products(
            [
                'status' => ['publish', 'private'],
                'limit' => -1,
                'orderby' => 'title',
                'order' => 'ASC',
                'return' => 'ids',
            ]
        );
        if (! is_array($ids)) {
            return $options;
        }

        foreach ($ids as $product_id) {
            $product_id = absint($product_id);
            if ($product_id < 1) {
                continue;
            }
            $options[$product_id] = $this->NACS_get_product_label_by_id($product_id);
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function NACS_get_product_category_options(): array
    {
        $options = [];
        $terms = get_terms(
            [
                'taxonomy' => 'product_cat',
                'hide_empty' => false,
            ]
        );

        if (is_wp_error($terms) || ! is_array($terms)) {
            return $options;
        }

        foreach ($terms as $term) {
            if (! isset($term->term_id, $term->name)) {
                continue;
            }
            $options[(int) $term->term_id] = (string) $term->name;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_shipping_method_options(): array
    {
        $options = [];
        if (! function_exists('WC') || ! WC()) {
            return $options;
        }

        if (! class_exists('WC_Shipping_Zones')) {
            return $options;
        }

        $zones = \WC_Shipping_Zones::get_zones();
        $rest_zone = \WC_Shipping_Zones::get_zone(0);
        if ($rest_zone) {
            $zones[] = [
                'zone_id' => 0,
                'zone_name' => __('Rest of the world', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            ];
        }

        foreach ($zones as $zone_data) {
            $zone_id = isset($zone_data['zone_id']) ? absint($zone_data['zone_id']) : 0;
            $zone = new \WC_Shipping_Zone($zone_id);
            $zone_methods = $zone->get_shipping_methods(true);
            if (! is_array($zone_methods)) {
                continue;
            }

            foreach ($zone_methods as $method) {
                if (! is_object($method) || ! isset($method->id)) {
                    continue;
                }
                if (isset($method->enabled) && 'yes' !== (string) $method->enabled) {
                    continue;
                }

                $method_id = sanitize_key((string) $method->id);
                if ('' === $method_id || isset($options[$method_id])) {
                    continue;
                }

                $method_label = '';
                if (isset($method->method_title) && is_string($method->method_title) && '' !== trim($method->method_title)) {
                    $method_label = $method->method_title;
                } elseif (isset($method->title) && is_string($method->title) && '' !== trim($method->title)) {
                    $method_label = $method->title;
                } else {
                    $method_label = ucwords(str_replace('_', ' ', $method_id));
                }

                $options[$method_id] = $method_label;
            }
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function NACS_get_shipping_zone_options(): array
    {
        $options = [];
        if (! class_exists('WC_Shipping_Zones')) {
            return $options;
        }

        $zones = \WC_Shipping_Zones::get_zones();
        foreach ($zones as $zone_data) {
            $zone_id = isset($zone_data['zone_id']) ? absint($zone_data['zone_id']) : 0;
            $zone_name = isset($zone_data['zone_name']) ? sanitize_text_field((string) $zone_data['zone_name']) : '';
            if ($zone_id <= 0 || '' === $zone_name) {
                continue;
            }
            $options[$zone_id] = $zone_name;
        }

        $options[0] = __('Rest of the world', 'nacstech-delivery-and-pickup-date-time-scheduler');
        ksort($options);

        return $options;
    }

    /**
     * @param mixed $ids_raw
     * @return int[]
     */
    private function NACS_sanitize_id_list($ids_raw): array
    {
        $items = [];
        if (is_array($ids_raw)) {
            $items = $ids_raw;
        } elseif (is_string($ids_raw)) {
            $items = preg_split('/[\s,]+/', $ids_raw) ?: [];
        }

        $normalized = [];
        foreach ($items as $item) {
            $id = absint($item);
            if ($id > 0) {
                $normalized[] = $id;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param mixed $ranges_raw
     * @return array<int, array{start:string,end:string}>
     */
    private function NACS_sanitize_blackout_ranges($ranges_raw): array
    {
        $items = [];
        if (is_array($ranges_raw)) {
            $items = $ranges_raw;
        } elseif (is_string($ranges_raw)) {
            $items = preg_split('/\r\n|\r|\n/', $ranges_raw) ?: [];
        }

        $normalized = [];
        foreach ($items as $item) {
            $start = '';
            $end = '';

            if (is_array($item)) {
                $start = sanitize_text_field((string) ($item['start'] ?? ''));
                $end = sanitize_text_field((string) ($item['end'] ?? ''));
            } else {
                $line = sanitize_text_field((string) $item);
                preg_match_all('/\d{4}-\d{2}-\d{2}/', $line, $matches);
                $dates = $matches[0] ?? [];
                if (isset($dates[0])) {
                    $start = (string) $dates[0];
                    $end = isset($dates[1]) ? (string) $dates[1] : (string) $dates[0];
                }
            }

            if (! $this->NACS_is_valid_date($start)) {
                continue;
            }
            if (! $this->NACS_is_valid_date($end)) {
                $end = $start;
            }
            if ($start > $end) {
                $swap = $start;
                $start = $end;
                $end = $swap;
            }

            $normalized[] = [
                'start' => $start,
                'end' => $end,
            ];
        }

        $unique = [];
        foreach ($normalized as $range) {
            $unique[$range['start'] . '|' . $range['end']] = $range;
        }

        return array_values($unique);
    }

    /**
     * @param array<int, array{start:string,end:string}> $ranges
     */
    private function NACS_blackout_ranges_to_text(array $ranges): string
    {
        $lines = [];
        foreach ($ranges as $range) {
            $start = (string) ($range['start'] ?? '');
            $end = (string) ($range['end'] ?? '');
            if (! $this->NACS_is_valid_date($start) || ! $this->NACS_is_valid_date($end)) {
                continue;
            }
            $lines[] = $start === $end ? $start : ($start . ' to ' . $end);
        }

        return implode("\n", $lines);
    }

    private function NACS_format_blackout_range_display(string $start, string $end): string
    {
        $start_display = $this->NACS_format_date_display($start);
        $end_display = $this->NACS_format_date_display($end);
        if ($start === $end) {
            return $start_display;
        }

        return $start_display . ' to ' . $end_display;
    }

    private function NACS_sanitize_decimal(string $value): string
    {
        $value = trim(str_replace(',', '.', $value));
        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $value)) {
            return '0';
        }

        $float_value = (float) $value;
        if (abs($float_value) < 0.01) {
            return '0';
        }

        return number_format($float_value, 2, '.', '');
    }

    /**
     * @param mixed $holidays_raw
     * @return string[]
     */
    private function NACS_normalize_holidays($holidays_raw): array
    {
        $items = [];

        if (is_array($holidays_raw)) {
            $items = array_map('strval', $holidays_raw);
        } elseif (is_string($holidays_raw)) {
            $items = preg_split('/\r\n|\r|\n/', $holidays_raw) ?: [];
        }

        $normalized = [];
        foreach ($items as $item) {
            $date = trim($item);
            if ($this->NACS_is_valid_date($date)) {
                $normalized[] = $date;
                continue;
            }

            $parsed = \DateTime::createFromFormat('d-m-Y', $date);
            if ($parsed && $parsed->format('d-m-Y') === $date) {
                $normalized[] = $parsed->format('Y-m-d');
            }
        }

        return array_values(array_unique($normalized));
    }

    private function NACS_format_date_display(string $date): string
    {
        $parsed = \DateTime::createFromFormat('Y-m-d', $date);
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            return $date;
        }

        return $parsed->format('d-m-Y');
    }

    /**
     * @param mixed $days_raw
     * @return string[]
     */
    private function NACS_sanitize_weekday_list($days_raw): array
    {
        if (! is_array($days_raw)) {
            return [];
        }

        $allowed = array_keys($this->NACS_get_day_options());
        $allowed = array_values(array_diff($allowed, ['all']));
        $normalized = [];
        foreach ($days_raw as $day_raw) {
            $day_key = sanitize_key((string) $day_raw);
            if (in_array($day_key, $allowed, true)) {
                $normalized[] = $day_key;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param mixed $methods_raw
     * @return string[]
     */
    private function NACS_sanitize_shipping_method_list($methods_raw): array
    {
        if (! is_array($methods_raw)) {
            return [];
        }

        $available = array_keys($this->NACS_get_shipping_method_options());
        $normalized = [];
        foreach ($methods_raw as $method_raw) {
            $method = sanitize_key((string) $method_raw);
            if ('' === $method) {
                continue;
            }
            if (empty($available) || in_array($method, $available, true)) {
                $normalized[] = $method;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param mixed $statuses_raw
     * @return string[]
     */
    private function NACS_sanitize_reschedule_status_list($statuses_raw): array
    {
        if (! is_array($statuses_raw)) {
            return [];
        }

        $valid_statuses = function_exists('wc_get_order_statuses') ? array_keys((array) wc_get_order_statuses()) : [];
        $valid_statuses = array_map(
            static function ($status): string {
                return sanitize_key((string) str_replace('wc-', '', (string) $status));
            },
            $valid_statuses
        );

        $normalized = [];
        foreach ($statuses_raw as $status_raw) {
            $status = sanitize_key((string) $status_raw);
            if ('' === $status) {
                continue;
            }
            if (empty($valid_statuses) || in_array($status, $valid_statuses, true)) {
                $normalized[] = $status;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param mixed $zones_raw
     * @return int[]
     */
    private function NACS_sanitize_zone_id_list($zones_raw): array
    {
        if (! is_array($zones_raw)) {
            return [];
        }

        $available = array_map('intval', array_keys($this->NACS_get_shipping_zone_options()));
        $normalized = [];
        foreach ($zones_raw as $zone_raw) {
            if (! is_scalar($zone_raw)) {
                continue;
            }

            $zone_raw_text = trim((string) $zone_raw);
            if ('' === $zone_raw_text) {
                continue;
            }

            $zone_id = (int) $zone_raw;
            if ($zone_id < 0) {
                continue;
            }
            if (empty($available) || in_array($zone_id, $available, true)) {
                $normalized[] = $zone_id;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function NACS_format_timestamp(int $timestamp): string
    {
        if ($timestamp <= 0) {
            return '—';
        }

        return wp_date('Y-m-d H:i:s', $timestamp, wp_timezone());
    }

    private function NACS_get_server_scalar(string $key): string
    {
        $key = strtoupper(sanitize_key($key));
        if ('' === $key) {
            return '';
        }

        if (! isset($_SERVER[$key])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Value is unslashed and sanitized below.
        $value = wp_unslash($_SERVER[$key]);
        if (! is_scalar($value)) {
            return '';
        }

        return sanitize_text_field((string) $value);
    }

    private function NACS_is_calendar_feed_request(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public ICS feed access is authorized by the signed token parameter, not an admin nonce.
        return isset($_GET['nacs_ddts_ics']) && '1' === sanitize_key(wp_unslash($_GET['nacs_ddts_ics']));
    }

    private static function NACS_filter_input_text_value($value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return sanitize_text_field((string) $value);
    }

    private static function NACS_filter_input_key_value($value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return sanitize_key((string) $value);
    }

    private static function NACS_filter_input_textarea_value($value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return sanitize_textarea_field((string) $value);
    }

    private static function NACS_filter_input_raw_value($value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return (string) wp_kses_no_null((string) $value);
    }

    /**
     * @param mixed[] $value
     * @return mixed[]
     */
    private static function NACS_filter_input_array_value($value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return map_deep(
            $value,
            static function ($item): string {
                if (! is_scalar($item)) {
                    return '';
                }

                return sanitize_text_field((string) $item);
            }
        );
    }

    /**
     * @param mixed $value
     */
    private function NACS_sanitize_checkbox_value($value): string
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ('yes' === sanitize_key((string) $item)) {
                    return 'yes';
                }
            }
            return 'no';
        }

        $normalized = sanitize_key((string) $value);
        return in_array($normalized, ['yes', '1', 'true', 'on'], true) ? 'yes' : 'no';
    }
}
