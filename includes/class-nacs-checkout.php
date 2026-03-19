<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

class NACS_Checkout
{
    private const NACS_META_TYPE = '_nacs_schedule_type';
    private const NACS_META_DATE = '_nacs_schedule_date';
    private const NACS_META_SLOT = '_nacs_schedule_slot';
    private const NACS_META_INSTRUCTIONS = '_nacs_schedule_instructions';

    /** @var NACS_Settings */
    private $NACS_settings;
    /** @var array<string, mixed>|null */
    private $NACS_checkout_request_cache = null;
    /** @var array<string, mixed>|null */
    private $NACS_checkout_post_cache = null;
    /** @var array<string, string>|null */
    private $NACS_cart_schedule_post_cache = null;
    /** @var bool */
    private $NACS_shortcode_render_guard = false;

    public function __construct(NACS_Settings $NACS_settings)
    {
        $this->NACS_settings = $NACS_settings;
    }

    public function NACS_init(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'NACS_enqueue_checkout_assets']);
        add_action('woocommerce_after_order_notes', [$this, 'NACS_render_checkout_fields']);
        add_action('woocommerce_after_cart_totals', [$this, 'NACS_render_cart_fields'], 20);
        add_action('woocommerce_after_checkout_validation', [$this, 'NACS_validate_after_checkout'], 10, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'NACS_save_checkout_fields'], 10, 2);
        add_action('woocommerce_cart_calculate_fees', [$this, 'NACS_apply_slot_price_adjustment_fee'], 25);
        add_filter('the_content', [$this, 'NACS_render_classic_checkout_for_block_page'], 20);
        add_filter('render_block', [$this, 'NACS_render_cart_fields_in_block_totals'], 20, 2);
        add_action('wp_ajax_nacs_ddts_save_cart_schedule', [$this, 'NACS_handle_cart_schedule_ajax']);
        add_action('wp_ajax_nopriv_nacs_ddts_save_cart_schedule', [$this, 'NACS_handle_cart_schedule_ajax']);
    }

    /**
     * Keep compatibility with checkout blocks by rendering classic checkout shortcode
     * on block-based checkout page. This preserves existing field logic/validation.
     */
    public function NACS_render_classic_checkout_for_block_page(string $content): string
    {
        if ($this->NACS_shortcode_render_guard) {
            return $content;
        }

        if (! $this->NACS_settings->NACS_has_schedule_enabled()) {
            return $content;
        }
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $content;
        }

        $is_checkout = function_exists('is_checkout') && is_checkout() && ! is_order_received_page();
        if (! $is_checkout) {
            return $content;
        }

        if (! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        if (
            ! $this->NACS_settings->NACS_is_delivery_visible_on_context('checkout')
            && ! $this->NACS_settings->NACS_is_pickup_visible_on_context('checkout')
        ) {
            return $content;
        }

        global $post;
        if (! $post instanceof \WP_Post) {
            return $content;
        }

        // Run fallback only on the configured checkout page to avoid touching other pages/routes.
        $checkout_page_id = function_exists('wc_get_page_id') ? (int) wc_get_page_id('checkout') : 0;
        if ($checkout_page_id <= 0 || (int) $post->ID !== $checkout_page_id || 'page' !== $post->post_type) {
            return $content;
        }

        $shortcode = '[woocommerce_checkout]';
        if (false !== stripos($content, $shortcode)) {
            return $content;
        }

        if (! function_exists('has_block')) {
            return $content;
        }
        if (! has_block('woocommerce/checkout', $post)) {
            return $content;
        }

        $this->NACS_shortcode_render_guard = true;
        $shortcode_content = do_shortcode($shortcode);
        $this->NACS_shortcode_render_guard = false;

        if ('' === trim((string) $shortcode_content)) {
            return $content;
        }

        return (string) $shortcode_content;
    }

    /**
     * Render schedule fields inside WooCommerce Cart Block totals area
     * without forcing a full classic-cart fallback.
     */
    public function NACS_render_cart_fields_in_block_totals(string $block_content, array $block): string
    {
        if (! function_exists('is_cart') || ! is_cart() || is_admin() || wp_doing_ajax()) {
            return $block_content;
        }

        if (
            ! $this->NACS_settings->NACS_has_schedule_enabled()
            || (
                ! $this->NACS_settings->NACS_is_delivery_visible_on_context('cart')
                && ! $this->NACS_settings->NACS_is_pickup_visible_on_context('cart')
            )
        ) {
            return $block_content;
        }

        $name = isset($block['blockName']) ? (string) $block['blockName'] : '';
        $allowed = [
            'woocommerce/cart-totals-block',
            'woocommerce/cart-order-summary-block',
            'woocommerce/cart-totals',
            'woocommerce/cart-order-summary',
        ];
        if (! in_array($name, $allowed, true)) {
            return $block_content;
        }

        static $rendered = false;
        if ($rendered) {
            return $block_content;
        }
        $rendered = true;

        ob_start();
        $this->NACS_render_cart_fields();
        $fields = (string) ob_get_clean();
        if ('' === trim($fields)) {
            return $block_content;
        }

        return $block_content . $fields;
    }

    public function NACS_enqueue_checkout_assets(): void
    {
        if (! $this->NACS_settings->NACS_has_schedule_enabled()) {
            return;
        }

        $is_checkout = function_exists('is_checkout') && is_checkout() && ! is_order_received_page();
        $is_cart = function_exists('is_cart') && is_cart();
        if (! $is_checkout && ! $is_cart) {
            return;
        }

        $script_path = NACS_DDTS_DIR . 'assets/js/checkout.js';
        $style_path = NACS_DDTS_DIR . 'assets/css/checkout.css';
        $script_version = file_exists($script_path) ? (string) filemtime($script_path) : NACS_DDTS_VERSION;
        $style_version = file_exists($style_path) ? (string) filemtime($style_path) : NACS_DDTS_VERSION;

        wp_enqueue_script('jquery-ui-datepicker');

        wp_enqueue_script(
            'nacs-ddts-checkout',
            NACS_DDTS_URL . 'assets/js/checkout.js',
            ['jquery', 'jquery-ui-datepicker'],
            $script_version,
            true
        );

        wp_localize_script(
            'nacs-ddts-checkout',
            'NACSDDTS',
            [
                'availableTypes' => array_keys($this->NACS_get_available_schedule_types($is_cart ? 'cart' : 'checkout')),
                'deliveryHolidays' => $this->NACS_settings->NACS_get_holidays_array(),
                'pickupHolidays'   => $this->NACS_settings->NACS_get_pickup_holidays_array(),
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
                'dateFormat'    => $this->NACS_settings->NACS_get_delivery_date_format(),
                'minDate'       => 0,
                'advancedRulesEnabled' => $this->NACS_settings->NACS_is_advanced_rules_enabled() ? 'yes' : 'no',
                'leadDays' => [
                    'delivery' => $this->NACS_settings->NACS_get_delivery_lead_days(),
                    'pickup' => $this->NACS_settings->NACS_get_pickup_lead_days(),
                ],
                'maxDays' => [
                    'delivery' => $this->NACS_settings->NACS_get_delivery_max_days(),
                    'pickup' => $this->NACS_settings->NACS_get_pickup_max_days(),
                ],
                'slotRows'      => $this->NACS_settings->NACS_get_slot_rows_for_checkout(),
                'currencySymbol' => function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '',
                'slotPlaceholder' => __('Select a time slot', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'noSlotsMessage'  => __('No slots available for selected date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'holidayError'    => __('Selected date is a holiday. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'blackoutError'   => __('Selected date falls in a blocked date range. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'cutoffErrorDelivery' => __('Same-day delivery is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'cutoffErrorPickup'   => __('Same-day pickup is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'scheduleTypeSelector' => '#nacs_schedule_type',
                'labels' => [
                    'deliveryDate' => $this->NACS_settings->NACS_get_delivery_date_label(),
                    'deliveryTime' => $this->NACS_settings->NACS_get_delivery_time_label(),
                    'deliveryInstructions' => $this->NACS_settings->NACS_get_delivery_instruction_label(),
                    'pickupDate' => $this->NACS_settings->NACS_get_pickup_date_label(),
                    'pickupTime' => $this->NACS_settings->NACS_get_pickup_time_label(),
                    'pickupInstructions' => $this->NACS_settings->NACS_get_pickup_instruction_label(),
                ],
                'instructions' => [
                    'deliveryShow' => $this->NACS_settings->NACS_is_delivery_instruction_enabled() ? 'yes' : 'no',
                    'deliveryRequired' => $this->NACS_settings->NACS_is_delivery_instruction_required() ? 'yes' : 'no',
                    'pickupShow' => $this->NACS_settings->NACS_is_pickup_instruction_enabled() ? 'yes' : 'no',
                    'pickupRequired' => $this->NACS_settings->NACS_is_pickup_instruction_required() ? 'yes' : 'no',
                ],
                'headings' => [
                    'deliveryShow' => $this->NACS_settings->NACS_show_schedule_heading() ? 'yes' : 'no',
                    'deliveryText' => $this->NACS_settings->NACS_get_schedule_heading_text(),
                    'pickupShow' => $this->NACS_settings->NACS_show_pickup_schedule_heading() ? 'yes' : 'no',
                    'pickupText' => $this->NACS_settings->NACS_get_pickup_schedule_heading_text(),
                ],
                'context' => $is_cart ? 'cart' : 'checkout',
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'cartNonce' => wp_create_nonce('nacs_ddts_cart_schedule'),
                'cartSaveAction' => 'nacs_ddts_save_cart_schedule',
            ]
        );

        wp_enqueue_style(
            'nacs-ddts-checkout',
            NACS_DDTS_URL . 'assets/css/checkout.css',
            [],
            $style_version
        );
    }

    public function NACS_render_checkout_fields(): void
    {
        $context = (function_exists('is_cart') && is_cart()) ? 'cart' : 'checkout';
        $available_types = $this->NACS_get_available_schedule_types($context);
        if (empty($available_types)) {
            return;
        }

        $selected_type = $this->NACS_get_prefill_schedule_type();
        if (! isset($available_types[$selected_type])) {
            $selected_type = array_key_first($available_types);
        }
        $selected_date = $this->NACS_get_prefill_schedule_date();
        $selected_display = $this->NACS_get_prefill_schedule_date_display();
        if ('' === $selected_display) {
            $selected_display = $this->NACS_get_display_date_from_ymd($selected_date);
        }
        $slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($selected_date, $selected_type);
        $date_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_date_label() : $this->NACS_settings->NACS_get_delivery_date_label();
        $time_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_time_label() : $this->NACS_settings->NACS_get_delivery_time_label();
        $date_required = 'pickup' === $selected_type ? $this->NACS_settings->NACS_is_pickup_date_required() : $this->NACS_settings->NACS_is_delivery_date_required();
        $time_required = 'pickup' === $selected_type ? $this->NACS_settings->NACS_is_pickup_time_required() : $this->NACS_settings->NACS_is_delivery_time_required();
        $instructions_enabled = 'pickup' === $selected_type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $instructions_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_instruction_label() : $this->NACS_settings->NACS_get_delivery_instruction_label();
        $instructions_required = 'pickup' === $selected_type ? $this->NACS_settings->NACS_is_pickup_instruction_required() : $this->NACS_settings->NACS_is_delivery_instruction_required();

        $heading_show = 'pickup' === $selected_type ? $this->NACS_settings->NACS_show_pickup_schedule_heading() : $this->NACS_settings->NACS_show_schedule_heading();
        $heading_text = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_schedule_heading_text() : $this->NACS_settings->NACS_get_schedule_heading_text();

        echo '<div id="nacs-delivery-fields">';
        if ($heading_show) {
            printf('<h3 class="nacs-schedule-title">%s</h3>', esc_html($heading_text));
        } else {
            echo '<h3 class="nacs-schedule-title" style="display:none;"></h3>';
        }

        if (count($available_types) > 1) {
            echo '<p class="form-row form-row-wide" id="nacs_schedule_type_choice_field" data-priority="10">';
            echo '<label>' . esc_html($this->NACS_settings->NACS_get_schedule_type_label()) . ' <abbr class="required" title="required">*</abbr></label>';
            echo '<span class="woocommerce-input-wrapper nacs-schedule-type-options">';
            foreach ($available_types as $type_key => $type_label) {
                printf(
                    '<label style="display:inline-flex;align-items:center;margin-right:16px;"><input type="radio" name="nacs_schedule_type_choice" value="%1$s" %2$s /> <span style="margin-left:6px;">%3$s</span></label>',
                    esc_attr($type_key),
                    checked($selected_type, $type_key, false),
                    esc_html($type_label)
                );
            }
            echo '</span>';
            echo '</p>';
            printf('<input type="hidden" id="nacs_schedule_type" name="nacs_schedule_type" value="%s" />', esc_attr($selected_type));
        } else {
            printf('<input type="hidden" id="nacs_schedule_type" name="nacs_schedule_type" value="%s" />', esc_attr($selected_type));
        }

        woocommerce_form_field(
            'nacs_delivery_date_display',
            [
                'type'        => 'text',
                'class'       => ['form-row-wide'],
                'label'       => $date_label,
                'required'    => $date_required,
                'placeholder' => __('Select date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'input_class' => ['nacs-datepicker'],
                'custom_attributes' => [
                    'readonly' => 'readonly',
                ],
            ],
            $selected_display
        );
        printf('<input type="hidden" id="nacs_delivery_date" name="nacs_delivery_date" value="%s" />', esc_attr($selected_date));

        $slot_options = ['' => __('Select a time slot', 'nacstech-delivery-and-pickup-date-time-scheduler')];
        foreach ($slots as $slot) {
            $slot_options[$slot] = $slot;
        }

        $selected_slot = $this->NACS_get_prefill_schedule_slot();

        woocommerce_form_field(
            'nacs_delivery_slot',
            [
                'type'     => 'select',
                'class'    => ['form-row-wide'],
                'label'    => $time_label,
                'required' => $time_required,
                'options'  => $slot_options,
                'custom_attributes' => [
                    'data-selected-slot' => $selected_slot,
                ],
            ],
            $selected_slot
        );

        $delivery_instructions_enabled = $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $pickup_instructions_enabled = $this->NACS_settings->NACS_is_pickup_instruction_enabled();
        if ($delivery_instructions_enabled || $pickup_instructions_enabled) {
            $selected_instructions = $this->NACS_get_submitted_schedule_instructions();
            $wrapper_class = ['form-row-wide'];
            if (! $instructions_enabled) {
                $wrapper_class[] = 'nacs-hidden-field';
            }

            woocommerce_form_field(
                'nacs_schedule_instructions',
                [
                    'type' => 'textarea',
                    'class' => $wrapper_class,
                    'label' => $instructions_label,
                    'required' => $instructions_required,
                    'placeholder' => __('Add instructions', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'custom_attributes' => [
                        'rows' => '3',
                    ],
                ],
                $selected_instructions
            );
        }

        echo '</div>';
    }

    public function NACS_render_cart_fields(): void
    {
        if (! function_exists('is_cart') || ! is_cart()) {
            return;
        }

        $available_types = $this->NACS_get_available_schedule_types('cart');
        if (empty($available_types)) {
            return;
        }

        $selected_type = $this->NACS_get_prefill_schedule_type();
        if (! isset($available_types[$selected_type])) {
            $selected_type = array_key_first($available_types);
        }
        $selected_date = $this->NACS_get_prefill_schedule_date();
        $selected_display = $this->NACS_get_prefill_schedule_date_display();
        if ('' === $selected_display) {
            $selected_display = $this->NACS_get_display_date_from_ymd($selected_date);
        }
        $slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($selected_date, $selected_type);
        $date_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_date_label() : $this->NACS_settings->NACS_get_delivery_date_label();
        $time_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_time_label() : $this->NACS_settings->NACS_get_delivery_time_label();
        $instructions_enabled = 'pickup' === $selected_type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $instructions_label = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_instruction_label() : $this->NACS_settings->NACS_get_delivery_instruction_label();

        $heading_show = 'pickup' === $selected_type ? $this->NACS_settings->NACS_show_pickup_schedule_heading() : $this->NACS_settings->NACS_show_schedule_heading();
        $heading_text = 'pickup' === $selected_type ? $this->NACS_settings->NACS_get_pickup_schedule_heading_text() : $this->NACS_settings->NACS_get_schedule_heading_text();

        echo '<div id="nacs-delivery-fields" class="nacs-cart-schedule-wrap">';
        if ($heading_show) {
            printf('<h3 class="nacs-schedule-title">%s</h3>', esc_html($heading_text));
        } else {
            echo '<h3 class="nacs-schedule-title" style="display:none;"></h3>';
        }

        if (count($available_types) > 1) {
            echo '<p class="form-row form-row-wide" id="nacs_schedule_type_choice_field" data-priority="10">';
            echo '<label>' . esc_html($this->NACS_settings->NACS_get_schedule_type_label()) . ' <abbr class="required" title="required">*</abbr></label>';
            echo '<span class="woocommerce-input-wrapper nacs-schedule-type-options">';
            foreach ($available_types as $type_key => $type_label) {
                printf(
                    '<label style="display:inline-flex;align-items:center;margin-right:16px;"><input type="radio" name="nacs_schedule_type_choice" value="%1$s" %2$s /> <span style="margin-left:6px;">%3$s</span></label>',
                    esc_attr($type_key),
                    checked($selected_type, $type_key, false),
                    esc_html($type_label)
                );
            }
            echo '</span>';
            echo '</p>';
        }
        printf('<input type="hidden" id="nacs_schedule_type" name="nacs_schedule_type" value="%s" />', esc_attr($selected_type));

        woocommerce_form_field(
            'nacs_delivery_date_display',
            [
                'type' => 'text',
                'class' => ['form-row-wide'],
                'label' => $date_label,
                'required' => false,
                'placeholder' => __('Select date', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'input_class' => ['nacs-datepicker'],
                'custom_attributes' => [
                    'readonly' => 'readonly',
                ],
            ],
            $selected_display
        );
        printf('<input type="hidden" id="nacs_delivery_date" name="nacs_delivery_date" value="%s" />', esc_attr($selected_date));

        $slot_options = ['' => __('Select a time slot', 'nacstech-delivery-and-pickup-date-time-scheduler')];
        foreach ($slots as $slot) {
            $slot_options[$slot] = $slot;
        }
        $selected_slot = $this->NACS_get_prefill_schedule_slot();
        woocommerce_form_field(
            'nacs_delivery_slot',
            [
                'type' => 'select',
                'class' => ['form-row-wide'],
                'label' => $time_label,
                'required' => false,
                'options' => $slot_options,
                'custom_attributes' => [
                    'data-selected-slot' => $selected_slot,
                ],
            ],
            $selected_slot
        );

        $delivery_instructions_enabled = $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $pickup_instructions_enabled = $this->NACS_settings->NACS_is_pickup_instruction_enabled();
        if ($delivery_instructions_enabled || $pickup_instructions_enabled) {
            $selected_instructions = $this->NACS_get_prefill_schedule_instructions();
            $wrapper_class = ['form-row-wide'];
            if (! $instructions_enabled) {
                $wrapper_class[] = 'nacs-hidden-field';
            }
            woocommerce_form_field(
                'nacs_schedule_instructions',
                [
                    'type' => 'textarea',
                    'class' => $wrapper_class,
                    'label' => $instructions_label,
                    'required' => false,
                    'placeholder' => __('Add instructions', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'custom_attributes' => [
                        'rows' => '3',
                    ],
                ],
                $selected_instructions
            );
        }
        echo '</div>';
    }

    public function NACS_validate_checkout_fields(): void
    {
        $available_types = $this->NACS_get_available_schedule_types('checkout');
        if (empty($available_types)) {
            return;
        }

        if (! $this->NACS_has_valid_checkout_nonce()) {
            return;
        }

        $date = $this->NACS_get_submitted_schedule_date();
        $slot = $this->NACS_get_submitted_schedule_slot();
        $type = $this->NACS_get_submitted_schedule_type();
        $shipping_method = $this->NACS_get_selected_shipping_method();
        $shipping_zone_id = $this->NACS_get_selected_shipping_zone_id();
        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }
        $date_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_date_required() : $this->NACS_settings->NACS_is_delivery_date_required();
        $time_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_time_required() : $this->NACS_settings->NACS_is_delivery_time_required();
        $instructions_enabled = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $instructions_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_required() : $this->NACS_settings->NACS_is_delivery_instruction_required();
        $instructions = $this->NACS_get_submitted_schedule_instructions();

        if ('' === $date && $date_required) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Please select a pickup date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please select a delivery date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        if ('' === $date) {
            return;
        }

        if (! $this->NACS_is_valid_date($date)) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Invalid pickup date format.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Invalid delivery date format.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        if ('' === $slot && $time_required) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Please select a pickup time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please select a delivery time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        if ($instructions_enabled && $instructions_required && '' === $instructions) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Please enter pickup instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please enter delivery instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        if ('' === $slot) {
            return;
        }

        $available_slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
        if (! in_array($slot, $available_slots, true)) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Selected pickup slot is not available.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Selected delivery slot is not available.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        $today = current_time('Y-m-d');
        if ($date < $today) {
            wc_add_notice(
                'pickup' === $type
                    ? __('Pickup date cannot be in the past.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Delivery date cannot be in the past.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'error'
            );
            return;
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled()) {
            $lead_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_lead_days() : $this->NACS_settings->NACS_get_delivery_lead_days();
            $max_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_max_days() : $this->NACS_settings->NACS_get_delivery_max_days();
            $min_allowed = $this->NACS_add_days_to_date($today, $lead_days);
            $max_allowed = $this->NACS_add_days_to_date($today, $max_days);

            if ($date < $min_allowed) {
                wc_add_notice(
                    'pickup' === $type
                        ? __('Pickup date is earlier than allowed lead time.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery date is earlier than allowed lead time.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'
                );
                return;
            }

            if ($date > $max_allowed) {
                wc_add_notice(
                    'pickup' === $type
                        ? __('Pickup date is outside the allowed booking window.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery date is outside the allowed booking window.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'
                );
                return;
            }

            if (! $this->NACS_settings->NACS_is_type_allowed_for_shipping($type, $shipping_method)) {
                wc_add_notice(
                    'pickup' === $type
                        ? __('Pickup is not available for the selected shipping method.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery is not available for the selected shipping method.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'
                );
                return;
            }
            if (! $this->NACS_settings->NACS_is_type_allowed_for_zone($type, $shipping_zone_id)) {
                wc_add_notice(
                    'pickup' === $type
                        ? __('Pickup is not available for the selected shipping zone.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery is not available for the selected shipping zone.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'
                );
                return;
            }
        }

        if (
            in_array($date, $this->NACS_settings->NACS_get_holidays_by_type($type), true)
            || $this->NACS_settings->NACS_is_recurring_holiday_for_date($date, $type)
        ) {
            wc_add_notice(__('Selected date is a holiday. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled() && $this->NACS_settings->NACS_is_date_in_blackout_range($date, $type)) {
            wc_add_notice(__('Selected date falls in a blocked date range. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            return;
        }

        if ($date === $today) {
            $cutoff = $this->NACS_settings->NACS_get_cutoff_time_for_date_and_type($date, $type);
            $current = current_time('H:i');
            if ((bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $cutoff) && $current > $cutoff) {
                wc_add_notice(
                    'pickup' === $type
                        ? __('Same-day pickup is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Same-day delivery is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                    'error'
                );
                return;
            }
        }

        $slot_limits = $this->NACS_settings->NACS_get_slot_limits_for_date_and_type($date, $type);
        if (isset($slot_limits[$slot])) {
            $max_orders = (int) $slot_limits[$slot];
            $existing_orders = $this->NACS_get_slot_order_count($date, $slot, $type);
            if ($max_orders > 0 && $existing_orders >= $max_orders) {
                wc_add_notice(__('Selected time slot is full for this date. Please choose another slot.', 'nacstech-delivery-and-pickup-date-time-scheduler'), 'error');
            }
        }
    }

    /**
     * @param mixed[]   $data
     * @param \WP_Error $errors
     */
    public function NACS_validate_after_checkout(array $data, $errors): void
    {
        $available_types = $this->NACS_get_available_schedule_types('checkout');
        if (empty($available_types)) {
            return;
        }

        if (! is_a($errors, 'WP_Error')) {
            return;
        }

        if (! $this->NACS_has_valid_checkout_nonce()) {
            return;
        }

        $date = $this->NACS_get_submitted_schedule_date();
        $slot = $this->NACS_get_submitted_schedule_slot();
        $type = $this->NACS_get_submitted_schedule_type();
        $shipping_method = $this->NACS_get_selected_shipping_method();
        $shipping_zone_id = $this->NACS_get_selected_shipping_zone_id();
        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }
        $date_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_date_required() : $this->NACS_settings->NACS_is_delivery_date_required();
        $time_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_time_required() : $this->NACS_settings->NACS_is_delivery_time_required();
        $instructions_enabled = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();
        $instructions_required = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_required() : $this->NACS_settings->NACS_is_delivery_instruction_required();
        $instructions = $this->NACS_get_submitted_schedule_instructions();

        if ('' === $date && $date_required) {
            $errors->add(
                'nacs_delivery_date_required',
                'pickup' === $type
                    ? __('Please select a pickup date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please select a delivery date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ('' === $slot && $time_required) {
            $errors->add(
                'nacs_delivery_slot_required',
                'pickup' === $type
                    ? __('Please select a pickup time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please select a delivery time slot.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ($instructions_enabled && $instructions_required && '' === $instructions) {
            $errors->add(
                'nacs_schedule_instructions_required',
                'pickup' === $type
                    ? __('Please enter pickup instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Please enter delivery instructions.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ('' === $date) {
            return;
        }

        if (! $this->NACS_is_valid_date($date)) {
            $errors->add(
                'nacs_delivery_date_invalid',
                'pickup' === $type
                    ? __('Invalid pickup date format.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Invalid delivery date format.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
            return;
        }

        $today = current_time('Y-m-d');
        if ($date < $today) {
            $errors->add(
                'nacs_delivery_date_past',
                'pickup' === $type
                    ? __('Pickup date cannot be in the past.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Delivery date cannot be in the past.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled()) {
            $lead_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_lead_days() : $this->NACS_settings->NACS_get_delivery_lead_days();
            $max_days = 'pickup' === $type ? $this->NACS_settings->NACS_get_pickup_max_days() : $this->NACS_settings->NACS_get_delivery_max_days();
            $min_allowed = $this->NACS_add_days_to_date($today, $lead_days);
            $max_allowed = $this->NACS_add_days_to_date($today, $max_days);
            if ($date < $min_allowed) {
                $errors->add(
                    'nacs_delivery_date_lead',
                    'pickup' === $type
                        ? __('Pickup date is earlier than allowed lead time.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery date is earlier than allowed lead time.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
            if ($date > $max_allowed) {
                $errors->add(
                    'nacs_delivery_date_max',
                    'pickup' === $type
                        ? __('Pickup date is outside the allowed booking window.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery date is outside the allowed booking window.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
            if (! $this->NACS_settings->NACS_is_type_allowed_for_shipping($type, $shipping_method)) {
                $errors->add(
                    'nacs_delivery_shipping_method',
                    'pickup' === $type
                        ? __('Pickup is not available for the selected shipping method.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery is not available for the selected shipping method.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
            if (! $this->NACS_settings->NACS_is_type_allowed_for_zone($type, $shipping_zone_id)) {
                $errors->add(
                    'nacs_delivery_shipping_zone',
                    'pickup' === $type
                        ? __('Pickup is not available for the selected shipping zone.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Delivery is not available for the selected shipping zone.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
        }

        $holidays = $this->NACS_settings->NACS_get_holidays_by_type($type);
        if (in_array($date, $holidays, true) || $this->NACS_settings->NACS_is_recurring_holiday_for_date($date, $type)) {
            $errors->add(
                'nacs_delivery_holiday',
                __('Selected date is a holiday. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ($this->NACS_settings->NACS_is_advanced_rules_enabled() && $this->NACS_settings->NACS_is_date_in_blackout_range($date, $type)) {
            $errors->add(
                'nacs_delivery_blackout',
                __('Selected date falls in a blocked date range. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
        }

        if ($date === $today) {
            $cutoff = $this->NACS_settings->NACS_get_cutoff_time_for_date_and_type($date, $type);
            $current = current_time('H:i');
            if ((bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $cutoff) && $current > $cutoff) {
                $errors->add(
                    'nacs_delivery_cutoff',
                    'pickup' === $type
                        ? __('Same-day pickup is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                        : __('Same-day delivery is closed for today. Please choose another date.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
        }

        if ('' === $slot) {
            return;
        }

        $available_slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
        if (! in_array($slot, $available_slots, true)) {
            $errors->add(
                'nacs_delivery_slot_unavailable',
                'pickup' === $type
                    ? __('Selected pickup slot is not available.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                    : __('Selected delivery slot is not available.', 'nacstech-delivery-and-pickup-date-time-scheduler')
            );
            return;
        }

        $slot_limits = $this->NACS_settings->NACS_get_slot_limits_for_date_and_type($date, $type);
        if (isset($slot_limits[$slot])) {
            $max_orders = (int) $slot_limits[$slot];
            $existing_orders = $this->NACS_get_slot_order_count($date, $slot, $type);
            if ($max_orders > 0 && $existing_orders >= $max_orders) {
                $errors->add(
                    'nacs_delivery_slot_full',
                    __('Selected time slot is full for this date. Please choose another slot.', 'nacstech-delivery-and-pickup-date-time-scheduler')
                );
            }
        }
    }

    /**
     * @param \WC_Order $order
     * @param mixed[]    $data
     */
    public function NACS_save_checkout_fields($order, array $data): void
    {
        $available_types = $this->NACS_get_available_schedule_types('checkout');
        if (empty($available_types)) {
            return;
        }

        if (! $this->NACS_has_valid_checkout_nonce()) {
            return;
        }

        $date = $this->NACS_get_submitted_schedule_date();
        $slot = $this->NACS_get_submitted_schedule_slot();
        $type = $this->NACS_get_submitted_schedule_type();
        $instructions = $this->NACS_get_submitted_schedule_instructions();
        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }
        $instructions_enabled = 'pickup' === $type ? $this->NACS_settings->NACS_is_pickup_instruction_enabled() : $this->NACS_settings->NACS_is_delivery_instruction_enabled();

        $order->update_meta_data(self::NACS_META_TYPE, $type);

        if ('' !== $date) {
            $order->update_meta_data(self::NACS_META_DATE, $date);
        }

        if ('' !== $slot) {
            $order->update_meta_data(self::NACS_META_SLOT, $slot);
        }

        if ($instructions_enabled && '' !== $instructions) {
            $order->update_meta_data(self::NACS_META_INSTRUCTIONS, $instructions);
        }
    }

    public static function NACS_get_meta_date_key(): string
    {
        return self::NACS_META_DATE;
    }

    public static function NACS_get_meta_slot_key(): string
    {
        return self::NACS_META_SLOT;
    }

    public static function NACS_get_meta_type_key(): string
    {
        return self::NACS_META_TYPE;
    }

    public static function NACS_get_meta_instructions_key(): string
    {
        return self::NACS_META_INSTRUCTIONS;
    }

    /**
     * @param \WC_Cart $cart
     */
    public function NACS_apply_slot_price_adjustment_fee($cart): void
    {
        if (! is_a($cart, 'WC_Cart')) {
            return;
        }

        if (is_admin() && ! wp_doing_ajax()) {
            return;
        }

        $available_types = $this->NACS_get_available_schedule_types('checkout');
        if (empty($available_types)) {
            return;
        }

        $type = $this->NACS_get_checkout_request_schedule_type();
        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }

        $date = $this->NACS_get_checkout_request_schedule_date();
        $slot = $this->NACS_get_checkout_request_schedule_slot();
        if ('' === $date || '' === $slot || ! $this->NACS_is_valid_date($date)) {
            return;
        }

        $available_slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
        if (! in_array($slot, $available_slots, true)) {
            return;
        }

        $amount = $this->NACS_settings->NACS_get_slot_price_adjustment_for_selection($date, $type, $slot);
        if (abs($amount) < 0.01) {
            return;
        }

        if ('pickup' === $type) {
            $fee_label = $amount > 0
                ? $this->NACS_settings->NACS_get_pickup_slot_fee_label()
                : $this->NACS_settings->NACS_get_pickup_slot_discount_label();
        } else {
            $fee_label = $amount > 0
                ? $this->NACS_settings->NACS_get_slot_fee_label()
                : $this->NACS_settings->NACS_get_slot_discount_label();
        }
        $cart->add_fee($fee_label, $amount, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function NACS_get_checkout_request_data(): array
    {
        if (is_array($this->NACS_checkout_request_cache)) {
            return $this->NACS_checkout_request_cache;
        }

        $this->NACS_checkout_request_cache = [];
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return $this->NACS_checkout_request_cache;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Serialized checkout post_data is parsed and sanitized field-by-field below.
        $post_data_raw = isset($_POST['post_data']) ? (string) wp_unslash($_POST['post_data']) : '';
        if ('' === $post_data_raw) {
            return $this->NACS_checkout_request_cache;
        }

        parse_str($post_data_raw, $parsed);
        if (! is_array($parsed)) {
            return $this->NACS_checkout_request_cache;
        }

        $type = $parsed['nacs_schedule_type'] ?? '';
        if (is_scalar($type)) {
            $this->NACS_checkout_request_cache['nacs_schedule_type'] = sanitize_key((string) $type);
        }

        $date = $parsed['nacs_delivery_date'] ?? '';
        if (is_scalar($date)) {
            $this->NACS_checkout_request_cache['nacs_delivery_date'] = sanitize_text_field((string) $date);
        }

        $slot = $parsed['nacs_delivery_slot'] ?? '';
        if (is_scalar($slot)) {
            $this->NACS_checkout_request_cache['nacs_delivery_slot'] = sanitize_text_field((string) $slot);
        }

        $shipping_methods = $parsed['shipping_method'] ?? [];
        if (is_array($shipping_methods)) {
            $sanitized_methods = [];
            foreach ($shipping_methods as $shipping_method) {
                if (is_scalar($shipping_method)) {
                    $sanitized_methods[] = sanitize_text_field((string) $shipping_method);
                }
            }
            $this->NACS_checkout_request_cache['shipping_method'] = $sanitized_methods;
        }

        return $this->NACS_checkout_request_cache;
    }

    private function NACS_is_valid_date(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        $parsed = \DateTime::createFromFormat('Y-m-d', $date);
        return $parsed && $parsed->format('Y-m-d') === $date;
    }

    private function NACS_has_valid_checkout_nonce(): bool
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        return '' !== $nonce && (bool) wp_verify_nonce($nonce, 'woocommerce-process_checkout');
    }

    private function NACS_get_submitted_schedule_type(): string
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return '';
        }

        return isset($_POST['nacs_schedule_type']) ? sanitize_key(wp_unslash($_POST['nacs_schedule_type'])) : '';
    }

    private function NACS_get_submitted_schedule_date(): string
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return '';
        }

        return isset($_POST['nacs_delivery_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_date'])) : '';
    }

    private function NACS_get_submitted_schedule_date_display(): string
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return '';
        }

        return isset($_POST['nacs_delivery_date_display']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_date_display'])) : '';
    }

    private function NACS_get_submitted_schedule_slot(): string
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return '';
        }

        return isset($_POST['nacs_delivery_slot']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_slot'])) : '';
    }

    private function NACS_get_submitted_schedule_instructions(): string
    {
        $nonce = isset($_POST['woocommerce-process-checkout-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'])) : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, 'woocommerce-process_checkout')) {
            return '';
        }

        return isset($_POST['nacs_schedule_instructions']) ? sanitize_textarea_field(wp_unslash($_POST['nacs_schedule_instructions'])) : '';
    }

    private function NACS_get_prefill_schedule_type(): string
    {
        $value = $this->NACS_get_submitted_schedule_type();
        return '' !== $value ? $value : $this->NACS_get_session_scalar('nacs_schedule_type', 'key');
    }

    private function NACS_get_prefill_schedule_date(): string
    {
        $value = $this->NACS_get_submitted_schedule_date();
        return '' !== $value ? $value : $this->NACS_get_session_scalar('nacs_delivery_date');
    }

    private function NACS_get_prefill_schedule_date_display(): string
    {
        $value = $this->NACS_get_submitted_schedule_date_display();
        return '' !== $value ? $value : $this->NACS_get_session_scalar('nacs_delivery_date_display');
    }

    private function NACS_get_prefill_schedule_slot(): string
    {
        $value = $this->NACS_get_submitted_schedule_slot();
        return '' !== $value ? $value : $this->NACS_get_session_scalar('nacs_delivery_slot');
    }

    private function NACS_get_prefill_schedule_instructions(): string
    {
        $value = $this->NACS_get_submitted_schedule_instructions();
        return '' !== $value ? $value : $this->NACS_get_session_scalar('nacs_schedule_instructions', 'textarea');
    }

    private function NACS_get_checkout_request_schedule_type(): string
    {
        $value = $this->NACS_get_submitted_schedule_type();
        if ('' !== $value) {
            return $value;
        }

        $data = $this->NACS_get_checkout_request_data();
        if (isset($data['nacs_schedule_type']) && is_string($data['nacs_schedule_type']) && '' !== $data['nacs_schedule_type']) {
            return $data['nacs_schedule_type'];
        }

        return $this->NACS_get_session_scalar('nacs_schedule_type', 'key');
    }

    private function NACS_get_checkout_request_schedule_date(): string
    {
        $value = $this->NACS_get_submitted_schedule_date();
        if ('' !== $value) {
            return $value;
        }

        $data = $this->NACS_get_checkout_request_data();
        if (isset($data['nacs_delivery_date']) && is_string($data['nacs_delivery_date']) && '' !== $data['nacs_delivery_date']) {
            return sanitize_text_field($data['nacs_delivery_date']);
        }

        return $this->NACS_get_session_scalar('nacs_delivery_date');
    }

    private function NACS_get_checkout_request_schedule_slot(): string
    {
        $value = $this->NACS_get_submitted_schedule_slot();
        if ('' !== $value) {
            return $value;
        }

        $data = $this->NACS_get_checkout_request_data();
        if (isset($data['nacs_delivery_slot']) && is_string($data['nacs_delivery_slot']) && '' !== $data['nacs_delivery_slot']) {
            return sanitize_text_field($data['nacs_delivery_slot']);
        }

        return $this->NACS_get_session_scalar('nacs_delivery_slot');
    }

    private function NACS_get_session_scalar(string $key, string $sanitize = 'text'): string
    {
        if (! function_exists('WC') || ! WC() || ! isset(WC()->session)) {
            return '';
        }

        $value = WC()->session->get($key);
        if (! is_scalar($value)) {
            return '';
        }

        $value = (string) $value;
        if ('' === $value) {
            return '';
        }

        if ('key' === $sanitize) {
            return sanitize_key($value);
        }
        if ('textarea' === $sanitize) {
            return sanitize_textarea_field($value);
        }

        return sanitize_text_field($value);
    }

    private function NACS_set_session_scalar(string $key, string $value): void
    {
        if (! function_exists('WC') || ! WC() || ! isset(WC()->session)) {
            return;
        }

        WC()->session->set($key, $value);
    }

    public function NACS_handle_cart_schedule_ajax(): void
    {
        if (! check_ajax_referer('nacs_ddts_cart_schedule', 'nonce', false)) {
            wp_send_json_error(['message' => __('Invalid request.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 403);
        }

        $available_types = $this->NACS_get_available_schedule_types('cart');
        if (empty($available_types)) {
            wp_send_json_error(['message' => __('Scheduling is not available for current cart.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 400);
        }

        $type = isset($_POST['nacs_schedule_type']) ? sanitize_key(wp_unslash($_POST['nacs_schedule_type'])) : '';
        $date = isset($_POST['nacs_delivery_date']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_date'])) : '';
        $display = isset($_POST['nacs_delivery_date_display']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_date_display'])) : '';
        $slot = isset($_POST['nacs_delivery_slot']) ? sanitize_text_field(wp_unslash($_POST['nacs_delivery_slot'])) : '';
        $instructions = isset($_POST['nacs_schedule_instructions']) ? sanitize_textarea_field(wp_unslash($_POST['nacs_schedule_instructions'])) : '';

        if (! isset($available_types[$type])) {
            $type = array_key_first($available_types);
        }

        if ('' !== $date && ! $this->NACS_is_valid_date($date)) {
            $date = '';
            $display = '';
            $slot = '';
        }

        if ('' !== $date && '' === $display) {
            $display = $this->NACS_get_display_date_from_ymd($date);
        }

        if ('' !== $slot && '' !== $date) {
            $available_slots = $this->NACS_settings->NACS_get_slots_for_date_and_type($date, $type);
            if (! in_array($slot, $available_slots, true)) {
                $slot = '';
            }
        } elseif ('' === $date) {
            $slot = '';
        }

        $this->NACS_set_session_scalar('nacs_schedule_type', (string) $type);
        $this->NACS_set_session_scalar('nacs_delivery_date', (string) $date);
        $this->NACS_set_session_scalar('nacs_delivery_date_display', (string) $display);
        $this->NACS_set_session_scalar('nacs_delivery_slot', (string) $slot);
        $this->NACS_set_session_scalar('nacs_schedule_instructions', (string) $instructions);

        wp_send_json_success(['message' => __('Schedule selection saved.', 'nacstech-delivery-and-pickup-date-time-scheduler')]);
    }

    private function NACS_get_slot_order_count(string $date, string $slot, string $type): int
    {
        $type = in_array($type, ['delivery', 'pickup'], true) ? $type : 'delivery';
        $order_ids = wc_get_orders(
            [
                'limit'      => -1,
                'return'     => 'ids',
                'status'     => ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed'],
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required for slot-capacity validation by date, slot, and schedule type.
                'meta_query' => [
                    [
                        'key'   => self::NACS_META_DATE,
                        'value' => $date,
                    ],
                    [
                        'key'   => self::NACS_META_SLOT,
                        'value' => $slot,
                    ],
                    [
                        'key'   => self::NACS_META_TYPE,
                        'value' => $type,
                    ],
                ],
            ]
        );

        if (! is_array($order_ids)) {
            return 0;
        }

        return count($order_ids);
    }

    private function NACS_get_display_date_from_ymd(string $ymd): string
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

    private function NACS_add_days_to_date(string $date, int $days): string
    {
        $timezone = wp_timezone();
        $base = \DateTimeImmutable::createFromFormat('Y-m-d', $date, $timezone);
        if (! $base) {
            return $date;
        }

        return $base->modify('+' . absint($days) . ' days')->format('Y-m-d');
    }

    private function NACS_get_selected_shipping_method(): string
    {
        $selected = $this->NACS_get_selected_shipping_method_with_instance();
        if ('' === $selected) {
            return '';
        }

        return $this->NACS_normalize_shipping_method($selected);
    }

    private function NACS_normalize_shipping_method(string $method): string
    {
        $method = sanitize_text_field($method);
        $parts = explode(':', $method);
        return sanitize_key((string) ($parts[0] ?? ''));
    }

    private function NACS_get_selected_shipping_method_with_instance(): string
    {
        $checkout_data = $this->NACS_get_checkout_request_data();
        if (isset($checkout_data['shipping_method']) && is_array($checkout_data['shipping_method']) && isset($checkout_data['shipping_method'][0])) {
            return sanitize_text_field((string) $checkout_data['shipping_method'][0]);
        }

        if (function_exists('WC') && WC() && isset(WC()->session)) {
            $chosen_methods = WC()->session->get('chosen_shipping_methods');
            if (is_array($chosen_methods) && isset($chosen_methods[0])) {
                return sanitize_text_field((string) $chosen_methods[0]);
            }
        }

        return '';
    }

    private function NACS_get_selected_shipping_zone_id(): ?int
    {
        $method_with_instance = $this->NACS_get_selected_shipping_method_with_instance();
        if ('' === $method_with_instance) {
            return null;
        }

        $parts = explode(':', $method_with_instance);
        if (! isset($parts[1])) {
            return null;
        }

        $instance_id = absint($parts[1]);
        if ($instance_id <= 0 || ! class_exists('WC_Shipping_Zones')) {
            return null;
        }

        $zones = \WC_Shipping_Zones::get_zones();
        $zones[] = ['zone_id' => 0];

        foreach ($zones as $zone_data) {
            $zone_id = isset($zone_data['zone_id']) ? absint($zone_data['zone_id']) : 0;
            $zone = new \WC_Shipping_Zone($zone_id);
            $zone_methods = $zone->get_shipping_methods(true);
            if (! is_array($zone_methods)) {
                continue;
            }

            foreach ($zone_methods as $method) {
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
     * @return array<string, string>
     */
    private function NACS_get_available_schedule_types(string $context = 'checkout'): array
    {
        $context = in_array($context, ['checkout', 'cart'], true) ? $context : 'checkout';
        if (! $this->NACS_settings->NACS_has_schedule_enabled()) {
            return [];
        }

        $shipping_method = $this->NACS_get_selected_shipping_method();
        $shipping_zone_id = $this->NACS_get_selected_shipping_zone_id();
        $cart_context = $this->NACS_get_cart_context();
        $types = [];

        if (
            $this->NACS_settings->NACS_is_delivery_enabled()
            && $this->NACS_settings->NACS_is_delivery_visible_on_context($context)
            && $this->NACS_settings->NACS_is_type_allowed_for_shipping('delivery', $shipping_method)
            && $this->NACS_settings->NACS_is_type_allowed_for_zone('delivery', $shipping_zone_id)
            && $this->NACS_settings->NACS_is_type_allowed_for_cart_context('delivery', $cart_context['product_ids'], $cart_context['category_ids'])
        ) {
            $types['delivery'] = __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }
        if (
            $this->NACS_settings->NACS_is_pickup_enabled()
            && $this->NACS_settings->NACS_is_pickup_visible_on_context($context)
            && $this->NACS_settings->NACS_is_type_allowed_for_shipping('pickup', $shipping_method)
            && $this->NACS_settings->NACS_is_type_allowed_for_zone('pickup', $shipping_zone_id)
            && $this->NACS_settings->NACS_is_type_allowed_for_cart_context('pickup', $cart_context['product_ids'], $cart_context['category_ids'])
        ) {
            $types['pickup'] = __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        // UX fallback: when both are enabled, keep both radio choices visible on checkout.
        // Rule restrictions are still validated on checkout submit.
        if (
            $this->NACS_settings->NACS_is_delivery_enabled()
            && $this->NACS_settings->NACS_is_delivery_visible_on_context($context)
            && $this->NACS_settings->NACS_is_pickup_enabled()
            && $this->NACS_settings->NACS_is_pickup_visible_on_context($context)
            && count($types) < 2
        ) {
            $types = [
                'delivery' => __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler'),
                'pickup' => __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            ];
        }

        return $types;
    }

    /**
     * @return array{product_ids:int[],category_ids:int[]}
     */
    private function NACS_get_cart_context(): array
    {
        $product_ids = [];
        $category_ids = [];

        if (! function_exists('WC') || ! WC() || ! WC()->cart) {
            return [
                'product_ids' => [],
                'category_ids' => [],
            ];
        }

        foreach ((array) WC()->cart->get_cart() as $cart_item) {
            $product_id = isset($cart_item['product_id']) ? absint($cart_item['product_id']) : 0;
            if ($product_id > 0) {
                $product_ids[] = $product_id;
                $category_ids = array_merge($category_ids, wc_get_product_term_ids($product_id, 'product_cat'));
            }

            $variation_id = isset($cart_item['variation_id']) ? absint($cart_item['variation_id']) : 0;
            if ($variation_id > 0) {
                $product_ids[] = $variation_id;
            }
        }

        return [
            'product_ids' => array_values(array_unique(array_map('absint', $product_ids))),
            'category_ids' => array_values(array_unique(array_map('absint', $category_ids))),
        ];
    }
}
