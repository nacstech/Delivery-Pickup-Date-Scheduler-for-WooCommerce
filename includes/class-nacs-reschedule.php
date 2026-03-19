<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

class NACS_Reschedule
{
    private const NACS_META_ALLOW_CUSTOMER_RESCHEDULE = '_nacs_allow_customer_reschedule';
    private const NACS_META_RESCHEDULE_PRICE_DELTA = '_nacs_reschedule_price_delta';
    private const NACS_FEE_ITEM_META_KEY = '_nacs_reschedule_adjustment_fee';

    /** @var NACS_Settings */
    private $NACS_settings;
    /** @var array<string, string>|null */
    private $NACS_my_account_post_cache = null;
    /** @var array<string, string>|null */
    private $NACS_admin_post_cache = null;
    /** @var array<string, string>|null */
    private $NACS_ajax_post_cache = null;

    public function __construct(NACS_Settings $NACS_settings)
    {
        $this->NACS_settings = $NACS_settings;
    }

    public function NACS_init(): void
    {
        add_action('template_redirect', [$this, 'NACS_handle_my_account_submit']);
        add_action('woocommerce_order_details_after_order_table', [$this, 'NACS_render_my_account_form'], 25);
        add_action('wp_ajax_nacs_get_reschedule_slots', [$this, 'NACS_handle_ajax_get_slots']);

        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'NACS_render_admin_form'], 30);
        add_action('woocommerce_process_shop_order_meta', [$this, 'NACS_handle_admin_save'], 45, 2);

        add_action('wp_enqueue_scripts', [$this, 'NACS_enqueue_my_account_assets']);
        add_action('admin_enqueue_scripts', [$this, 'NACS_enqueue_admin_assets']);
    }

    public function NACS_enqueue_my_account_assets(): void
    {
        if (! function_exists('is_account_page') || ! is_account_page() || ! function_exists('is_wc_endpoint_url') || ! is_wc_endpoint_url('view-order')) {
            return;
        }

        $this->NACS_enqueue_shared_assets(false);
    }

    public function NACS_enqueue_admin_assets(string $hook): void
    {
        if ('post.php' !== $hook && 'woocommerce_page_wc-orders' !== $hook) {
            return;
        }

        $this->NACS_enqueue_shared_assets(true);
    }

    private function NACS_enqueue_shared_assets(bool $is_admin): void
    {
        $script_path = NACS_DDTS_DIR . 'assets/js/reschedule.js';
        $style_path = NACS_DDTS_DIR . 'assets/css/reschedule.css';
        $script_version = file_exists($script_path) ? (string) filemtime($script_path) : NACS_DDTS_VERSION;
        $style_version = file_exists($style_path) ? (string) filemtime($style_path) : NACS_DDTS_VERSION;

        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_script(
            'nacs-ddts-reschedule',
            NACS_DDTS_URL . 'assets/js/reschedule.js',
            ['jquery', 'jquery-ui-datepicker'],
            $script_version,
            true
        );

        wp_localize_script(
            'nacs-ddts-reschedule',
            'NACSDDTSReschedule',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('nacs_ddts_reschedule_slots'),
                'dateFormat' => $this->NACS_settings->NACS_get_delivery_date_format(),
                'isAdmin' => $is_admin ? 'yes' : 'no',
                'messages' => [
                    'noSlots' => __('No slots available for selected date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                ],
            ]
        );

        wp_enqueue_style(
            'nacs-ddts-reschedule',
            NACS_DDTS_URL . 'assets/css/reschedule.css',
            [],
            $style_version
        );
    }

    /**
     * @param \WC_Order $order
     */
    public function NACS_render_my_account_form($order): void
    {
        if (! is_a($order, 'WC_Order')) {
            return;
        }

        if (! is_user_logged_in()) {
            return;
        }

        $current_user_id = get_current_user_id();
        if ($current_user_id <= 0 || (int) $order->get_user_id() !== $current_user_id) {
            return;
        }

        if (! $this->NACS_is_customer_reschedule_allowed_for_order($order)) {
            return;
        }

        $this->NACS_render_reschedule_form_markup($order, 'myaccount');
    }

    /**
     * @param \WC_Order $order
     */
    public function NACS_render_admin_form($order): void
    {
        if (! current_user_can('edit_shop_orders')) {
            return;
        }

        if (! is_a($order, 'WC_Order')) {
            return;
        }

        $this->NACS_render_reschedule_form_markup($order, 'admin');
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_render_reschedule_form_markup($order, string $context): void
    {
        $available_types = $this->NACS_get_available_types_for_order($order);
        if (empty($available_types)) {
            return;
        }

        $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }

        $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
        $slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        $instructions = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_instructions_key());
        $slot_options = $this->NACS_is_valid_date($date) ? $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type) : [];

        $config = [
            'holidays' => [
                'delivery' => $this->NACS_settings->NACS_get_holidays_by_type('delivery'),
                'pickup' => $this->NACS_settings->NACS_get_holidays_by_type('pickup'),
            ],
            'recurringHolidays' => [
                'delivery' => $this->NACS_settings->NACS_get_recurring_holiday_weekdays_by_type('delivery'),
                'pickup' => $this->NACS_settings->NACS_get_recurring_holiday_weekdays_by_type('pickup'),
            ],
            'blackoutRanges' => [
                'delivery' => $this->NACS_settings->NACS_get_blackout_ranges_by_type('delivery'),
                'pickup' => $this->NACS_settings->NACS_get_blackout_ranges_by_type('pickup'),
            ],
            'daywiseCutoff' => [
                'delivery' => $this->NACS_settings->NACS_get_delivery_daywise_cutoff(),
                'pickup' => $this->NACS_settings->NACS_get_pickup_daywise_cutoff(),
            ],
            'advancedRulesEnabled' => $this->NACS_settings->NACS_is_advanced_rules_enabled() ? 'yes' : 'no',
            'leadDays' => [
                'delivery' => $this->NACS_settings->NACS_get_delivery_lead_days(),
                'pickup' => $this->NACS_settings->NACS_get_pickup_lead_days(),
            ],
            'maxDays' => [
                'delivery' => $this->NACS_settings->NACS_get_delivery_max_days(),
                'pickup' => $this->NACS_settings->NACS_get_pickup_max_days(),
            ],
        ];

        if ('admin' === $context) {
            echo '<div class="nacs-reschedule-admin-wrap" style="margin-top:12px;">';
            echo '<h4>' . esc_html__('Reschedule Delivery/Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h4>';
            echo '<p class="description">' . esc_html__('Change schedule type, date, slot, and instructions for this order.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        } else {
            echo '<section class="nacs-reschedule-account-wrap">';
            echo '<h2>' . esc_html__('Reschedule Delivery/Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</h2>';
            echo '<p>' . esc_html__('Need to change your selected date/time? Update it below and save.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
            echo '<form method="post" class="nacs-reschedule-account-form">';
        }

        printf(
            '<div class="nacs-reschedule-form" data-order-id="%1$d" data-config="%2$s">',
            (int) $order->get_id(),
            esc_attr(wp_json_encode($config))
        );

        if ('myaccount' === $context) {
            wp_nonce_field('nacs_reschedule_order_' . (int) $order->get_id(), 'nacs_reschedule_nonce');
            echo '<input type="hidden" name="nacs_reschedule_order_id" value="' . (int) $order->get_id() . '" />';
        } else {
            wp_nonce_field('nacs_admin_reschedule_order_' . (int) $order->get_id(), 'nacs_admin_reschedule_nonce');
            echo '<p class="form-row form-row-wide">';
            printf('<input type="hidden" name="nacs_allow_customer_reschedule" value="" />');
            printf(
                '<label><input type="checkbox" name="nacs_allow_customer_reschedule" value="yes" %1$s /> %2$s</label>',
                checked($this->NACS_get_order_allow_customer_reschedule($order), true, false),
                esc_html__('Allow customer to reschedule this order', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
            echo '</p>';
        }

        echo '<p class="form-row form-row-wide">';
        echo '<label for="nacs_reschedule_type_' . (int) $order->get_id() . '">' . esc_html__('Schedule Type', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<select id="nacs_reschedule_type_' . (int) $order->get_id() . '" class="nacs-reschedule-type" name="' . ('admin' === $context ? 'nacs_admin_schedule_type' : 'nacs_schedule_type') . '">';
        foreach ($available_types as $type_key => $type_label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($type_key), selected($type, $type_key, false), esc_html($type_label));
        }
        echo '</select>';
        echo '</p>';

        $display_date = $this->NACS_format_display_date($date);
        echo '<p class="form-row form-row-wide">';
        echo '<label for="nacs_reschedule_date_display_' . (int) $order->get_id() . '">' . esc_html__('Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<input type="text" id="nacs_reschedule_date_display_' . (int) $order->get_id() . '" class="nacs-reschedule-date-display" value="' . esc_attr($display_date) . '" placeholder="' . esc_attr__('Select date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '" autocomplete="off" readonly="readonly" />';
        echo '<input type="hidden" class="nacs-reschedule-date" name="' . ('admin' === $context ? 'nacs_admin_schedule_date' : 'nacs_schedule_date') . '" value="' . esc_attr($date) . '" />';
        echo '</p>';

        echo '<p class="form-row form-row-wide">';
        echo '<label for="nacs_reschedule_slot_' . (int) $order->get_id() . '">' . esc_html__('Time Slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<select id="nacs_reschedule_slot_' . (int) $order->get_id() . '" class="nacs-reschedule-slot" name="' . ('admin' === $context ? 'nacs_admin_schedule_slot' : 'nacs_schedule_slot') . '" data-selected-slot="' . esc_attr($slot) . '">';
        echo '<option value="">' . esc_html__('Select a time slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option>';
        foreach ($slot_options as $slot_label) {
            printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($slot_label), selected($slot, $slot_label, false), esc_html($slot_label));
        }
        echo '</select>';
        echo '</p>';

        echo '<p class="form-row form-row-wide">';
        echo '<label for="nacs_reschedule_instructions_' . (int) $order->get_id() . '">' . esc_html__('Instructions', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<textarea id="nacs_reschedule_instructions_' . (int) $order->get_id() . '" name="' . ('admin' === $context ? 'nacs_admin_schedule_instructions' : 'nacs_schedule_instructions') . '" rows="3">' . esc_textarea($instructions) . '</textarea>';
        echo '</p>';

        if ('myaccount' === $context) {
            echo '<p><button type="submit" class="button" name="nacs_reschedule_submit" value="1">' . esc_html__('Save Reschedule', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button></p>';
        } else {
            echo '<p class="description">' . esc_html__('Click "Update" to save reschedule changes.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
        }
        echo '</div>';

        if ('admin' === $context) {
            echo '</div>';
        } else {
            echo '</form>';
            echo '</section>';
        }
    }

    public function NACS_handle_my_account_submit(): void
    {
        if ('POST' !== strtoupper($this->NACS_get_server_scalar('REQUEST_METHOD'))) {
            return;
        }

        $post_data = $this->NACS_get_verified_my_account_post_data();
        $submit = $post_data['nacs_reschedule_submit'] ?? '';
        if ('1' !== $submit) {
            return;
        }

        if (! is_user_logged_in()) {
            return;
        }

        $order_id = isset($post_data['nacs_reschedule_order_id']) ? absint($post_data['nacs_reschedule_order_id']) : 0;
        if ($order_id <= 0) {
            wc_add_notice(__('Invalid reschedule request.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        $order = wc_get_order($order_id);
        if (! is_a($order, 'WC_Order')) {
            wc_add_notice(__('Order not found.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        if ((int) $order->get_user_id() !== get_current_user_id()) {
            wc_add_notice(__('You are not allowed to reschedule this order.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        if (! $this->NACS_is_customer_reschedule_allowed_for_order($order)) {
            wc_add_notice(__('Reschedule is not available for this order.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        $type = isset($post_data['nacs_schedule_type']) ? sanitize_key($post_data['nacs_schedule_type']) : '';
        $date = isset($post_data['nacs_schedule_date']) ? sanitize_text_field($post_data['nacs_schedule_date']) : '';
        $slot = isset($post_data['nacs_schedule_slot']) ? sanitize_text_field($post_data['nacs_schedule_slot']) : '';
        $instructions = isset($post_data['nacs_schedule_instructions']) ? sanitize_textarea_field($post_data['nacs_schedule_instructions']) : '';

        $errors = $this->NACS_validate_reschedule_selection($order, $type, $date, $slot, $instructions);
        if (! empty($errors)) {
            foreach ($errors as $error) {
                wc_add_notice($error, 'error');
            }
            return;
        }

        $this->NACS_save_reschedule_to_order($order, $type, $date, $slot, $instructions, 'customer');
        wc_add_notice(__('Schedule updated successfully.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'success');

        $redirect_url = add_query_arg('nacs_rescheduled', '1', $order->get_view_order_url());
        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * @param mixed $post
     */
    public function NACS_handle_admin_save(int $order_id, $post = null): void
    {
        if (! current_user_can('edit_shop_orders')) {
            return;
        }

        $post_data = $this->NACS_get_verified_admin_post_data($order_id);
        if (empty($post_data)) {
            return;
        }

        $order = wc_get_order($order_id);
        if (! is_a($order, 'WC_Order')) {
            return;
        }

        $allow_customer = isset($post_data['nacs_allow_customer_reschedule']) && 'yes' === sanitize_key($post_data['nacs_allow_customer_reschedule']) ? 'yes' : '';
        $order->update_meta_data(self::NACS_META_ALLOW_CUSTOMER_RESCHEDULE, $allow_customer);
        $order->save();

        $type = isset($post_data['nacs_admin_schedule_type']) ? sanitize_key($post_data['nacs_admin_schedule_type']) : '';
        $date = isset($post_data['nacs_admin_schedule_date']) ? sanitize_text_field($post_data['nacs_admin_schedule_date']) : '';
        $slot = isset($post_data['nacs_admin_schedule_slot']) ? sanitize_text_field($post_data['nacs_admin_schedule_slot']) : '';
        $instructions = isset($post_data['nacs_admin_schedule_instructions']) ? sanitize_textarea_field($post_data['nacs_admin_schedule_instructions']) : '';

        $errors = $this->NACS_validate_reschedule_selection($order, $type, $date, $slot, $instructions);
        if (! empty($errors)) {
            if (class_exists('WC_Admin_Meta_Boxes')) {
                foreach ($errors as $error) {
                    \WC_Admin_Meta_Boxes::add_error($error);
                }
            }
            return;
        }

        $this->NACS_save_reschedule_to_order($order, $type, $date, $slot, $instructions, 'admin');
    }

    public function NACS_handle_ajax_get_slots(): void
    {
        check_ajax_referer('nacs_ddts_reschedule_slots', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint(sanitize_text_field(wp_unslash($_POST['order_id']))) : 0;
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        $date = isset($_POST['date']) ? sanitize_text_field(wp_unslash($_POST['date'])) : '';

        $order = wc_get_order($order_id);
        if (! is_a($order, 'WC_Order')) {
            wp_send_json_error(['message' => __('Order not found.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 404);
        }

        if (! $this->NACS_user_can_manage_order($order)) {
            wp_send_json_error(['message' => __('Unauthorized request.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 403);
        }

        $available_types = $this->NACS_get_available_types_for_order($order);
        if (! isset($available_types[$type])) {
            wp_send_json_error(['message' => __('Invalid schedule type.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 400);
        }

        if (! $this->NACS_is_valid_date($date)) {
            wp_send_json_success(['slots' => []]);
        }

        $slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
        wp_send_json_success(['slots' => array_values($slots)]);
    }

    /**
     * @param \WC_Order $order
     * @return array<string, string>
     */
    private function NACS_get_available_types_for_order($order): array
    {
        if (! $this->NACS_settings->NACS_has_schedule_enabled()) {
            return [];
        }

        $shipping_method = $this->NACS_get_order_shipping_method($order);
        $shipping_zone_id = $this->NACS_get_order_shipping_zone_id($order);
        $context = $this->NACS_get_order_context($order);
        $types = [];

        if (
            $this->NACS_settings->NACS_is_delivery_enabled()
            && $this->NACS_settings->NACS_is_type_allowed_for_shipping('delivery', $shipping_method)
            && $this->NACS_settings->NACS_is_type_allowed_for_zone('delivery', $shipping_zone_id)
            && $this->NACS_settings->NACS_is_type_allowed_for_cart_context('delivery', $context['product_ids'], $context['category_ids'])
        ) {
            $types['delivery'] = __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        if (
            $this->NACS_settings->NACS_is_pickup_enabled()
            && $this->NACS_settings->NACS_is_type_allowed_for_shipping('pickup', $shipping_method)
            && $this->NACS_settings->NACS_is_type_allowed_for_zone('pickup', $shipping_zone_id)
            && $this->NACS_settings->NACS_is_type_allowed_for_cart_context('pickup', $context['product_ids'], $context['category_ids'])
        ) {
            $types['pickup'] = __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        return $types;
    }

    /**
     * @param \WC_Order $order
     * @return array{product_ids:int[],category_ids:int[]}
     */
    private function NACS_get_order_context($order): array
    {
        $product_ids = [];
        $category_ids = [];
        foreach ($order->get_items('line_item') as $item) {
            if (! is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }

            $product_id = absint((int) $item->get_product_id());
            $variation_id = absint((int) $item->get_variation_id());
            if ($product_id > 0) {
                $product_ids[] = $product_id;
                $category_ids = array_merge($category_ids, wc_get_product_term_ids($product_id, 'product_cat'));
            }
            if ($variation_id > 0) {
                $product_ids[] = $variation_id;
            }
        }

        return [
            'product_ids' => array_values(array_unique(array_map('absint', $product_ids))),
            'category_ids' => array_values(array_unique(array_map('absint', $category_ids))),
        ];
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_shipping_method($order): string
    {
        foreach ($order->get_items('shipping') as $shipping_item) {
            if (! is_a($shipping_item, 'WC_Order_Item_Shipping')) {
                continue;
            }
            $method_id = sanitize_key((string) $shipping_item->get_method_id());
            if ('' !== $method_id) {
                return $method_id;
            }
        }

        return '';
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_shipping_zone_id($order): ?int
    {
        $instance_id = 0;
        foreach ($order->get_items('shipping') as $shipping_item) {
            if (! is_a($shipping_item, 'WC_Order_Item_Shipping')) {
                continue;
            }
            $instance_id = absint((int) $shipping_item->get_instance_id());
            if ($instance_id > 0) {
                break;
            }
        }

        if ($instance_id <= 0 || ! class_exists('WC_Shipping_Zones')) {
            return null;
        }

        $zones = \WC_Shipping_Zones::get_zones();
        $zones[] = ['zone_id' => 0];
        foreach ($zones as $zone_data) {
            $zone_id = isset($zone_data['zone_id']) ? absint($zone_data['zone_id']) : 0;
            $zone = new \WC_Shipping_Zone($zone_id);
            $methods = $zone->get_shipping_methods(true);
            if (! is_array($methods)) {
                continue;
            }
            foreach ($methods as $method) {
                if (! is_object($method) || ! isset($method->instance_id)) {
                    continue;
                }
                if (absint($method->instance_id) === $instance_id) {
                    return $zone_id;
                }
            }
        }

        return null;
    }

    /**
     * @param \WC_Order $order
     * @return string[]
     */
    private function NACS_validate_reschedule_selection($order, string $type, string $date, string $slot, string $instructions): array
    {
        $errors = [];
        $available_types = $this->NACS_get_available_types_for_order($order);
        if (! isset($available_types[$type])) {
            $errors[] = __('Selected schedule type is not available for this order.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            return $errors;
        }

        $date_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_date_required() : $this->NACS_settings->NACS_is_delivery_date_required();
        $time_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_time_required() : $this->NACS_settings->NACS_is_delivery_time_required();
        $instructions_enabled = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $instructions_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_required() : $this->NACS_settings->NACS_is_delivery_instruction_required();

        if ($date_required && '' === $date) {
            $errors[] = 'pickup' === $type
                ? __('Please select a pickup date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                : __('Please select a delivery date.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            return $errors;
        }

        if (! $this->NACS_is_valid_date($date)) {
            $errors[] = __('Invalid date format.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            return $errors;
        }

        if ($time_required && '' === $slot) {
            $errors[] = 'pickup' === $type
                ? __('Please select a pickup time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                : __('Please select a delivery time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            return $errors;
        }

        if ($instructions_enabled && $instructions_required && '' === trim($instructions)) {
            $errors[] = 'pickup' === $type
                ? __('Please enter pickup instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                : __('Please enter delivery instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        $today = current_time('Y-m-d');
        if ($date < $today) {
            $errors[] = __('Date cannot be in the past.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled()) {
            $lead_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_lead_days() : $this->NACS_settings->NACS_get_delivery_lead_days();
            $max_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_max_days() : $this->NACS_settings->NACS_get_delivery_max_days();
            $min_allowed = $this->NACS_add_days_to_date($today, $lead_days);
            $max_allowed = $this->NACS_add_days_to_date($today, $max_days);
            if ($date < $min_allowed) {
                $errors[] = __('Selected date is earlier than allowed lead time.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
            if ($date > $max_allowed) {
                $errors[] = __('Selected date is outside allowed booking window.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
        }

        if (
            in_array($date, $this->NACS_settings->NACS_get_holidays_by_type($type), true)
            || $this->NACS_settings->NACS_is_recurring_holiday_for_date($date, $type)
        ) {
            $errors[] = __('Selected date is a holiday. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled() && $this->NACS_settings->NACS_is_date_in_blackout_range($date, $type)) {
            $errors[] = __('Selected date falls in a blocked date range. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        if ($date === $today) {
            $cutoff = $this->NACS_settings->NACS_get_cutoff_time_for_date_and_type($date, $type);
            $current = current_time('H:i');
            if ((bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $cutoff) && $current > $cutoff) {
                $errors[] = 'pickup' === $type
                    ? __('Same-day pickup is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Same-day delivery is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
        }

        $available_slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
        if ('' !== $slot && ! in_array($slot, $available_slots, true)) {
            $errors[] = __('Selected slot is not available for the selected date.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            return $errors;
        }

        if ('' !== $slot) {
            $slot_limits = $this->NACS_settings->NACS_get_slot_limits_for_date_and_type($date, $type);
            if (isset($slot_limits[$slot])) {
                $max_orders = (int) $slot_limits[$slot];
                $existing_orders = $this->NACS_get_slot_order_count($date, $slot, $type, (int) $order->get_id());
                if ($max_orders > 0 && $existing_orders >= $max_orders) {
                    $errors[] = __('Selected time slot is full for this date. Please choose another slot.', 'nacstech-delivery-and-pickup-date-time-scheduler');
                }
            }
        }

        if ('keep' === $this->NACS_settings->NACS_get_reschedule_pricing_mode()) {
            $old_type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
            $old_date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
            $old_slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
            $old_amount = $this->NACS_get_slot_adjustment_amount($old_date, $old_type, $old_slot);
            $new_amount = $this->NACS_get_slot_adjustment_amount($date, $type, $slot);
            if (abs($new_amount - $old_amount) >= 0.01) {
                $errors[] = __('This reschedule changes order amount. Current pricing mode is "Keep original pricing", so this change is not allowed.', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_save_reschedule_to_order($order, string $type, string $date, string $slot, string $instructions, string $source): void
    {
        $old_type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
        $old_date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
        $old_slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        $old_amount = $this->NACS_get_slot_adjustment_amount($old_date, $old_type, $old_slot);
        $new_amount = $this->NACS_get_slot_adjustment_amount($date, $type, $slot);
        $delta = $new_amount - $old_amount;

        $order->update_meta_data(NACS_Checkout::NACS_get_meta_type_key(), $type);
        $order->update_meta_data(NACS_Checkout::NACS_get_meta_date_key(), $date);
        $order->update_meta_data(NACS_Checkout::NACS_get_meta_slot_key(), $slot);
        $order->update_meta_data(NACS_Checkout::NACS_get_meta_instructions_key(), $instructions);

        if ('recalculate' === $this->NACS_settings->NACS_get_reschedule_pricing_mode()) {
            $this->NACS_apply_reschedule_price_delta($order, $delta);
        }

        $order->save();

        $actor = 'admin' === $source
            ? __('Admin', 'nacstech-delivery-and-pickup-date-time-scheduler')
            : __('Customer', 'nacstech-delivery-and-pickup-date-time-scheduler');
        $note = sprintf(
            /* translators: 1: actor, 2: old value, 3: new value */
            __('%1$s rescheduled order: %2$s -> %3$s', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            $actor,
            sprintf('%s %s %s', $old_type ?: '-', $old_date ?: '-', $old_slot ?: '-'),
            sprintf('%s %s %s', $type, $date, $slot)
        );
        $order->add_order_note($note);
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_allow_customer_reschedule($order): bool
    {
        return sanitize_key((string) $order->get_meta(self::NACS_META_ALLOW_CUSTOMER_RESCHEDULE)) === 'yes';
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_is_customer_reschedule_allowed_for_order($order): bool
    {
        if (! $this->NACS_settings->NACS_is_customer_reschedule_enabled()) {
            return false;
        }

        if (! $this->NACS_get_order_allow_customer_reschedule($order)) {
            return false;
        }

        $allowed_statuses = $this->NACS_settings->NACS_get_customer_reschedule_statuses();
        if (empty($allowed_statuses)) {
            return false;
        }

        return in_array((string) $order->get_status(), $allowed_statuses, true);
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_user_can_manage_order($order): bool
    {
        if (current_user_can('manage_woocommerce')) {
            return true;
        }

        if (! is_user_logged_in()) {
            return false;
        }

        if ((int) $order->get_user_id() !== get_current_user_id()) {
            return false;
        }

        return $this->NACS_is_customer_reschedule_allowed_for_order($order);
    }

    private function NACS_format_display_date(string $ymd): string
    {
        if (! $this->NACS_is_valid_date($ymd)) {
            return '';
        }

        $format_map = [
            'yy-mm-dd' => 'Y-m-d',
            'dd-mm-yy' => 'd-m-Y',
            'mm-dd-yy' => 'm-d-Y',
            'dd/mm/yy' => 'd/m/Y',
            'mm/dd/yy' => 'm/d/Y',
        ];
        $jquery_format = $this->NACS_settings->NACS_get_delivery_date_format();
        $php_format = $format_map[$jquery_format] ?? 'Y-m-d';

        $date = \DateTime::createFromFormat('Y-m-d', $ymd);
        if (! $date) {
            return '';
        }

        return $date->format($php_format);
    }

    private function NACS_is_valid_date(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        $parsed = \DateTime::createFromFormat('Y-m-d', $date);
        return $parsed && $parsed->format('Y-m-d') === $date;
    }

    private function NACS_add_days_to_date(string $date, int $days): string
    {
        $timezone = wp_timezone();
        $base = \DateTimeImmutable::createFromFormat('Y-m-d', $date, $timezone);
        if (! $base) {
            return $date;
        }

        return $base->modify('+' . absint($days) . ' days')->format('Y-m-d');
    }

    private function NACS_get_slot_order_count(string $date, string $slot, string $type, int $exclude_order_id = 0): int
    {
        $order_ids = wc_get_orders(
            [
                'limit'      => -1,
                'return'     => 'ids',
                'status'     => ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed'],
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required for slot-capacity validation by date, slot, and schedule type.
                'meta_query' => [
                    [
                        'key'   => NACS_Checkout::NACS_get_meta_date_key(),
                        'value' => $date,
                    ],
                    [
                        'key'   => NACS_Checkout::NACS_get_meta_slot_key(),
                        'value' => $slot,
                    ],
                    [
                        'key'   => NACS_Checkout::NACS_get_meta_type_key(),
                        'value' => $type,
                    ],
                ],
            ]
        );

        if (! is_array($order_ids)) {
            return 0;
        }

        if ($exclude_order_id > 0) {
            $order_ids = array_values(array_diff(array_map('intval', $order_ids), [$exclude_order_id]));
        }

        return count($order_ids);
    }

    private function NACS_get_slot_adjustment_amount(string $date, string $type, string $slot): float
    {
        if (! $this->NACS_is_valid_date($date) || '' === trim($slot)) {
            return 0.0;
        }

        return (float) $this->NACS_settings->NACS_get_slot_price_adjustment_for_selection($date, $type, $slot);
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_apply_reschedule_price_delta($order, float $delta): void
    {
        if (abs($delta) < 0.01) {
            return;
        }

        $existing_delta = (float) $order->get_meta(self::NACS_META_RESCHEDULE_PRICE_DELTA);
        $new_total_delta = $existing_delta + $delta;
        $fee_item = null;

        foreach ($order->get_items('fee') as $item) {
            if (! is_a($item, 'WC_Order_Item_Fee')) {
                continue;
            }
            if ('yes' === sanitize_key((string) $item->get_meta(self::NACS_FEE_ITEM_META_KEY))) {
                $fee_item = $item;
                break;
            }
        }

        if (abs($new_total_delta) < 0.01) {
            if ($fee_item && is_callable([$order, 'remove_item'])) {
                $order->remove_item((int) $fee_item->get_id());
            }
            $order->delete_meta_data(self::NACS_META_RESCHEDULE_PRICE_DELTA);
            return;
        }

        $label = $new_total_delta >= 0
            ? __('Reschedule Fee Adjustment', 'nacstech-delivery-and-pickup-date-time-scheduler')
            : __('Reschedule Discount Adjustment', 'nacstech-delivery-and-pickup-date-time-scheduler');

        if (! $fee_item) {
            $fee_item = new \WC_Order_Item_Fee();
            $fee_item->set_name($label);
            $fee_item->set_tax_status('none');
            $fee_item->add_meta_data(self::NACS_FEE_ITEM_META_KEY, 'yes', true);
            $order->add_item($fee_item);
        } else {
            $fee_item->set_name($label);
        }

        $fee_item->set_amount($new_total_delta);
        $fee_item->set_total($new_total_delta);
        $fee_item->save();

        $order->update_meta_data(self::NACS_META_RESCHEDULE_PRICE_DELTA, wc_format_decimal((string) $new_total_delta, 2));
        $order->calculate_totals(false);
    }

    private function NACS_get_server_scalar(string $key): string
    {
        $key = strtoupper(sanitize_key($key));
        if ('' === $key) {
            return '';
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below.
        $raw_value = isset($_SERVER[$key]) ? wp_unslash($_SERVER[$key]) : null;
        if (! is_scalar($raw_value)) {
            return '';
        }

        return sanitize_text_field((string) $raw_value);
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_verified_my_account_post_data(): array
    {
        if (is_array($this->NACS_my_account_post_cache)) {
            return $this->NACS_my_account_post_cache;
        }

        $this->NACS_my_account_post_cache = [];

        $order_id = isset($_POST['nacs_reschedule_order_id']) ? absint(sanitize_text_field(wp_unslash($_POST['nacs_reschedule_order_id']))) : 0;
        $nonce = isset($_POST['nacs_reschedule_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_reschedule_nonce'])) : '';

        if ($order_id <= 0 || '' === $nonce || ! wp_verify_nonce($nonce, 'nacs_reschedule_order_' . $order_id)) {
            return $this->NACS_my_account_post_cache;
        }

        return $this->NACS_my_account_post_cache = [
            'nacs_reschedule_submit' => isset($_POST['nacs_reschedule_submit']) ? sanitize_text_field(wp_unslash($_POST['nacs_reschedule_submit'])) : '',
            'nacs_reschedule_order_id' => (string) $order_id,
            'nacs_schedule_type' => isset($_POST['nacs_schedule_type']) ? sanitize_key(wp_unslash($_POST['nacs_schedule_type'])) : '',
            'nacs_schedule_date' => isset($_POST['nacs_schedule_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_schedule_date'])) : '',
            'nacs_schedule_slot' => isset($_POST['nacs_schedule_slot']) ? sanitize_text_field(wp_unslash($_POST['nacs_schedule_slot'])) : '',
            'nacs_schedule_instructions' => isset($_POST['nacs_schedule_instructions']) ? sanitize_textarea_field(wp_unslash($_POST['nacs_schedule_instructions'])) : '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function NACS_get_verified_admin_post_data(int $order_id): array
    {
        if (is_array($this->NACS_admin_post_cache)) {
            return $this->NACS_admin_post_cache;
        }

        $this->NACS_admin_post_cache = [];
        if ($order_id <= 0) {
            return $this->NACS_admin_post_cache;
        }

        $nonce = isset($_POST['nacs_admin_reschedule_nonce']) ? sanitize_text_field(wp_unslash($_POST['nacs_admin_reschedule_nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'nacs_admin_reschedule_order_' . $order_id)) {
            return $this->NACS_admin_post_cache;
        }

        return $this->NACS_admin_post_cache = [
            'nacs_admin_schedule_type' => isset($_POST['nacs_admin_schedule_type']) ? sanitize_key(wp_unslash($_POST['nacs_admin_schedule_type'])) : '',
            'nacs_admin_schedule_date' => isset($_POST['nacs_admin_schedule_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_admin_schedule_date'])) : '',
            'nacs_admin_schedule_slot' => isset($_POST['nacs_admin_schedule_slot']) ? sanitize_text_field(wp_unslash($_POST['nacs_admin_schedule_slot'])) : '',
            'nacs_admin_schedule_instructions' => isset($_POST['nacs_admin_schedule_instructions']) ? sanitize_textarea_field(wp_unslash($_POST['nacs_admin_schedule_instructions'])) : '',
        ];
    }

}
