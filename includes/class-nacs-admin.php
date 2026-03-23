<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

class NACS_Admin
{
    /** @var NACS_Settings */
    private $NACS_settings;
    public function __construct(NACS_Settings $NACS_settings)
    {
        $this->NACS_settings = $NACS_settings;
    }

    public function NACS_init(): void
    {
        add_filter('manage_edit-shop_order_columns', [$this, 'NACS_add_order_columns'], 20);
        add_action('manage_shop_order_posts_custom_column', [$this, 'NACS_render_order_columns'], 20, 2);

        add_filter('manage_woocommerce_page_wc-orders_columns', [$this, 'NACS_add_order_columns'], 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [$this, 'NACS_render_hpos_order_columns'], 20, 2);

        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'NACS_render_admin_order_details']);
        add_action('wp_dashboard_setup', [$this, 'NACS_register_dashboard_widget']);
    }

    public function NACS_register_dashboard_widget(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        wp_add_dashboard_widget(
            'nacs_delivery_pickup_widget',
            __('Delivery & Pickup Schedule', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            [$this, 'NACS_render_dashboard_widget']
        );
    }

    /**
     * @param mixed[] $columns
     *
     * @return mixed[]
     */
    public function NACS_add_order_columns(array $columns): array
    {
        $updated = [];

        foreach ($columns as $key => $label) {
            $updated[$key] = $label;

            if ('order_status' === $key || 'order_total' === $key) {
                $updated['nacs_delivery_pickup'] = __('Delivery & Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler');
            }
        }

        if (! isset($updated['nacs_delivery_pickup'])) {
            $updated['nacs_delivery_pickup'] = __('Delivery & Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler');
        }

        return $updated;
    }

    public function NACS_render_order_columns(string $column, int $post_id): void
    {
        if ('nacs_delivery_pickup' !== $column) {
            return;
        }

        $order = wc_get_order($post_id);
        if (! $order) {
            echo '&mdash;';
            return;
        }

        echo esc_html($this->NACS_get_column_value($order, $column));
    }

    /**
     * @param \WC_Order $order
     */
    public function NACS_render_hpos_order_columns(string $column, $order): void
    {
        if ('nacs_delivery_pickup' !== $column) {
            return;
        }

        if (! is_a($order, 'WC_Order')) {
            $order = wc_get_order((int) $order);
        }

        if (! $order) {
            echo '&mdash;';
            return;
        }

        echo esc_html($this->NACS_get_column_value($order, $column));
    }

    /**
     * @param \WC_Order $order
     */
    public function NACS_render_admin_order_details($order): void
    {
        if (! $order) {
            return;
        }

        $type = $this->NACS_get_order_schedule_type($order);
        $date = $this->NACS_get_order_schedule_date($order);
        $slot = $this->NACS_get_order_schedule_slot($order);
        $instructions = $this->NACS_get_order_schedule_instructions($order);
        $label = 'pickup' === $type ? __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');

        echo '<div class="nacs-delivery-order-admin" style="margin-top:12px;">';
        echo '<p><strong>' . esc_html__('Delivery & Pickup:', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong> ' . esc_html($label) . '</p>';
        echo '<p><strong>' . esc_html__('Date:', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong> ' . esc_html($date ?: '—') . '</p>';
        echo '<p><strong>' . esc_html__('Time Slot:', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong> ' . esc_html($slot ?: '—') . '</p>';
        echo '<p><strong>' . esc_html__('Instructions:', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</strong> ' . esc_html($instructions ?: '—') . '</p>';
        echo '</div>';
    }

    public function NACS_render_dashboard_widget(): void
    {
        $status_filter = 'all';
        $date_filter = '';
        if (current_user_can('manage_woocommerce')) {
            $has_filter = isset($_GET['nacs_dash_status']) || isset($_GET['nacs_dash_date']);
            if ($has_filter) {
                $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
                if ('' !== $nonce && wp_verify_nonce($nonce, 'nacs_dashboard_filters')) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filter is validated immediately above.
                    $status_filter = isset($_GET['nacs_dash_status']) ? sanitize_text_field(wp_unslash($_GET['nacs_dash_status'])) : 'all';
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filter is validated immediately above.
                    $date_filter = isset($_GET['nacs_dash_date']) ? sanitize_text_field(wp_unslash($_GET['nacs_dash_date'])) : '';
                }
            }
        }
        if ('all' !== $status_filter) {
            $statuses = array_keys(wc_get_order_statuses());
            if (! in_array($status_filter, $statuses, true)) {
                $status_filter = 'all';
            }
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_filter)) {
            $date_filter = '';
        }

        $orders = $this->NACS_get_dashboard_orders($status_filter, $date_filter);
        $all_statuses = wc_get_order_statuses();

        echo '<form method="get" action="' . esc_url(admin_url('index.php')) . '" style="margin-bottom:10px;display:flex;gap:8px;align-items:center;">';
        wp_nonce_field('nacs_dashboard_filters');
        echo '<label for="nacs_dash_status" style="font-weight:600;">' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<select id="nacs_dash_status" name="nacs_dash_status">';
        echo '<option value="all"' . selected('all', $status_filter, false) . '>' . esc_html__('All statuses', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</option>';
        foreach ($all_statuses as $status_key => $status_label) {
            echo '<option value="' . esc_attr($status_key) . '"' . selected($status_filter, $status_key, false) . '>' . esc_html($status_label) . '</option>';
        }
        echo '</select>';
        echo '<label for="nacs_dash_date" style="font-weight:600;">' . esc_html__('Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</label>';
        echo '<input id="nacs_dash_date" type="date" name="nacs_dash_date" value="' . esc_attr($date_filter) . '" />';
        echo '<button type="submit" class="button">' . esc_html__('Filter', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</button>';
        echo '</form>';

        if (empty($orders)) {
            echo '<p>' . esc_html__('No scheduled orders found for the selected status.', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</p>';
            return;
        }

        echo '<table class="widefat striped">';
        echo '<thead><tr>';
        echo '<th>' . esc_html__('Order', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Type', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Date', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Time Slot', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '<th>' . esc_html__('Status', 'nacstech-delivery-and-pickup-date-time-scheduler') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($orders as $order) {
            if (! $order instanceof \WC_Order) {
                continue;
            }

            $type = $this->NACS_get_order_schedule_type($order);
            $type_label = 'pickup' === $type
                ? __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler')
                : __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');

            $date = $this->NACS_get_order_schedule_date($order);
            $slot = $this->NACS_get_order_schedule_slot($order);
            $status_name = wc_get_order_status_name($order->get_status());

            echo '<tr>';
            echo '<td><a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html((string) $order->get_id()) . '</a></td>';
            echo '<td>' . esc_html($type_label) . '</td>';
            echo '<td>' . esc_html('' !== $date ? $date : '—') . '</td>';
            echo '<td>' . esc_html('' !== $slot ? $slot : '—') . '</td>';
            echo '<td>' . esc_html($status_name) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_column_value($order, string $column): string
    {
        $type = $this->NACS_get_order_schedule_type($order);
        $type_label = 'pickup' === $type ? __('Pickup', 'nacstech-delivery-and-pickup-date-time-scheduler') : __('Delivery', 'nacstech-delivery-and-pickup-date-time-scheduler');
        $date = $this->NACS_get_order_schedule_date($order);
        $slot = $this->NACS_get_order_schedule_slot($order);

        if ('' === $date && '' === $slot) {
            return '—';
        }

        return sprintf('%s: %s | %s', $type_label, $date ?: '—', $slot ?: '—');
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_schedule_type($order): string
    {
        $type = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_type_key());
        return in_array($type, ['delivery', 'pickup'], true) ? $type : 'delivery';
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_schedule_date($order): string
    {
        $date = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_date_key());
        if ('' !== $date) {
            return $date;
        }

        return (string) $order->get_meta('_nacs_delivery_date');
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_schedule_slot($order): string
    {
        $slot = (string) $order->get_meta(NACS_Checkout::NACS_get_meta_slot_key());
        if ('' !== $slot) {
            return $slot;
        }

        return (string) $order->get_meta('_nacs_delivery_slot');
    }

    /**
     * @param \WC_Order $order
     */
    private function NACS_get_order_schedule_instructions($order): string
    {
        return (string) $order->get_meta(NACS_Checkout::NACS_get_meta_instructions_key());
    }

    /**
     * @return \WC_Order[]
     */
    private function NACS_get_dashboard_orders(string $status_filter, string $date_filter = ''): array
    {
        $today = current_time('Y-m-d');
        $date_compare = '' !== $date_filter ? '=' : '>=';
        $date_value = '' !== $date_filter ? $date_filter : $today;
        $has_active_filter = ('all' !== $status_filter) || ('' !== $date_filter);

        $query_args = [
            'limit' => $has_active_filter ? -1 : 10,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Required to sort scheduled orders by saved schedule date meta in admin dashboard widget.
            'meta_key' => NACS_Checkout::NACS_get_meta_date_key(),
            'orderby' => 'meta_value',
            'order' => 'ASC',
            'return' => 'objects',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required to filter upcoming or selected scheduled date records shown in widget.
            'meta_query' => [
                [
                    'key' => NACS_Checkout::NACS_get_meta_date_key(),
                    'value' => $date_value,
                    'compare' => $date_compare,
                    'type' => 'DATE',
                ],
            ],
        ];

        if ('all' !== $status_filter) {
            $query_args['status'] = str_replace('wc-', '', $status_filter);
        }

        $orders = wc_get_orders($query_args);
        return is_array($orders) ? $orders : [];
    }
}
