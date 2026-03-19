<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

require_once NACS_DDTS_DIR . 'includes/class-nacs-settings.php';
require_once NACS_DDTS_DIR . 'includes/class-nacs-checkout.php';
require_once NACS_DDTS_DIR . 'includes/class-nacs-admin.php';
require_once NACS_DDTS_DIR . 'includes/class-nacs-reschedule.php';
require_once NACS_DDTS_DIR . 'includes/class-nacs-deactivation-feedback.php';

final class NACS_Plugin
{
    /** @var NACS_Plugin|null */
    private static $NACS_instance = null;

    /** @var NACS_Settings */
    private $NACS_settings;

    /** @var NACS_Checkout */
    private $NACS_checkout;

    /** @var NACS_Admin */
    private $NACS_admin;

    /** @var NACS_Reschedule */
    private $NACS_reschedule;

    /** @var NACS_Deactivation_Feedback */
    private $NACS_deactivation_feedback;

    private function __construct()
    {
        $this->NACS_settings = new NACS_Settings();
        $this->NACS_checkout = new NACS_Checkout($this->NACS_settings);
        $this->NACS_admin = new NACS_Admin($this->NACS_settings);
        $this->NACS_reschedule = new NACS_Reschedule($this->NACS_settings);
        $this->NACS_deactivation_feedback = new NACS_Deactivation_Feedback();
    }

    public static function NACS_get_instance(): NACS_Plugin
    {
        if (null === self::$NACS_instance) {
            self::$NACS_instance = new self();
        }

        return self::$NACS_instance;
    }

    public function NACS_boot(): void
    {
        $this->NACS_register_plugin_action_links();
        $this->NACS_deactivation_feedback->NACS_init();

        if (! class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'NACS_render_woocommerce_notice']);
            return;
        }

        $this->NACS_settings->NACS_init();

        $this->NACS_checkout->NACS_init();
        $this->NACS_admin->NACS_init();
        $this->NACS_reschedule->NACS_init();
    }

    public function NACS_render_woocommerce_notice(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Delivery & Pickup Date Scheduler for WooCommerce requires WooCommerce to be active.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        echo '</p></div>';
    }

    private function NACS_register_plugin_action_links(): void
    {
        $hook = 'plugin_action_links_' . plugin_basename(NACS_DDTS_FILE);
        add_filter($hook, [$this, 'NACS_add_plugin_action_links']);
    }

    /**
     * @param string[] $links
     *
     * @return string[]
     */
    public function NACS_add_plugin_action_links(array $links): array
    {
        if (! current_user_can('manage_woocommerce')) {
            return $links;
        }

        $settings_url = add_query_arg(
            [
                'page' => 'nacs-delivery-settings',
            ],
            admin_url('admin.php')
        );

        $links['settings'] = sprintf(
            '<a href="%1$s">%2$s</a>',
            esc_url($settings_url),
            esc_html__('Settings', 'nacstech-delivery-and-pickup-date-time-scheduler')
        );

        return $links;
    }

}
