<?php

namespace NACS\DeliverySlots;

if (! defined('ABSPATH')) {
    exit;
}

class NACS_Deactivation_Feedback
{
    /** @var array<string, string>|null */
    private $NACS_ajax_post_cache = null;

    public function NACS_init(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'NACS_enqueue_plugins_page_assets']);
        add_action('admin_footer-plugins.php', [$this, 'NACS_render_feedback_modal']);
        add_action('wp_ajax_nacs_send_deactivation_feedback', [$this, 'NACS_handle_deactivation_feedback']);
    }

    public function NACS_enqueue_plugins_page_assets(string $hook): void
    {
        if ('plugins.php' !== $hook) {
            return;
        }

        wp_enqueue_style(
            'nacs-ddts-deactivation-feedback',
            NACS_DDTS_URL . 'assets/css/deactivation-feedback.css',
            [],
            NACS_DDTS_VERSION
        );

        wp_enqueue_script(
            'nacs-ddts-deactivation-feedback',
            NACS_DDTS_URL . 'assets/js/deactivation-feedback.js',
            ['jquery'],
            NACS_DDTS_VERSION,
            true
        );

        wp_localize_script(
            'nacs-ddts-deactivation-feedback',
            'nacsDeactivationFeedback',
            [
                'pluginBasename' => plugin_basename(NACS_DDTS_FILE),
                'nonce' => wp_create_nonce('nacs_deactivation_feedback'),
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'chooseReasonText' => __('Please choose a reason before deactivating.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            ]
        );
    }

    public function NACS_render_feedback_modal(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (! $screen || 'plugins' !== $screen->id) {
            return;
        }

        $reasons = [
            'short_period' => __('I only needed the plugin for a short period.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'found_better' => __('I found a better delivery and pickup scheduling plugin.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'not_working' => __('The plugin is not working as expected on my store.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'not_compatible' => __('The plugin is not compatible with another plugin or theme.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'feature_gap' => __('Some features I need are not available.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'switched_plugin' => __('I switched to another plugin.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'need_custom' => __('The plugin is good, but I need custom features.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'minimum_time_issue' => __('Minimum delivery/pickup timing behavior is not meeting my requirement.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'no_longer_needed' => __('We no longer need delivery/pickup scheduling.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'privacy' => __('I do not want to share my usage details.', 'nacstech-delivery-and-pickup-date-time-scheduler'),
            'other' => __('Other', 'nacstech-delivery-and-pickup-date-time-scheduler'),
        ];
        ?>
        <div id="nacs-deactivate-overlay"></div>
        <div id="nacs-deactivate-modal" role="dialog" aria-modal="true" aria-labelledby="nacs-deactivate-title">
            <h2 id="nacs-deactivate-title"><?php echo esc_html__('Quick Feedback', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?></h2>
            <p><?php echo esc_html__('If you have a moment, please let us know why you are deactivating this plugin:', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?></p>
            <div class="nacs-deactivate-reasons">
                <?php foreach ($reasons as $reason_key => $reason_label) : ?>
                    <label>
                        <input type="radio" name="nacs_deactivate_reason" value="<?php echo esc_attr($reason_key); ?>" />
                        <span><?php echo esc_html($reason_label); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p>
                <textarea id="nacs-deactivate-details" rows="4" class="nacs-deactivate-details" placeholder="<?php echo esc_attr__('Optional details...', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?>"></textarea>
            </p>
            <p class="nacs-deactivate-note">
                <?php echo esc_html__('If you choose "Submit & Deactivate", the selected reason, optional details, site name, site URL, admin email, WordPress version, and WooCommerce version will be emailed to NACSTech at info@nacstech.in.', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?>
            </p>
            <div class="nacs-deactivate-actions">
                <button type="button" class="button button-primary" id="nacs-deactivate-submit"><?php echo esc_html__('Submit & Deactivate', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?></button>
                <button type="button" class="button" id="nacs-deactivate-skip"><?php echo esc_html__('Skip & Deactivate', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?></button>
                <button type="button" class="button-link" id="nacs-deactivate-cancel"><?php echo esc_html__('Cancel', 'nacstech-delivery-and-pickup-date-time-scheduler'); ?></button>
            </div>
        </div>
        <?php
    }

    public function NACS_handle_deactivation_feedback(): void
    {
        if (! current_user_can('activate_plugins')) {
            wp_send_json_error(['message' => __('Permission denied.', 'nacstech-delivery-and-pickup-date-time-scheduler')], 403);
        }

        check_ajax_referer('nacs_deactivation_feedback', 'nonce');

        $reason = isset($_POST['reason']) ? sanitize_key(wp_unslash($_POST['reason'])) : '';
        $details = isset($_POST['details']) ? sanitize_textarea_field(wp_unslash($_POST['details'])) : '';

        $reason_labels = [
            'short_period' => 'I only needed the plugin for a short period.',
            'found_better' => 'I found a better delivery and pickup scheduling plugin.',
            'not_working' => 'The plugin is not working as expected on my store.',
            'not_compatible' => 'The plugin is not compatible with another plugin or theme.',
            'feature_gap' => 'Some features I need are not available.',
            'switched_plugin' => 'I switched to another plugin.',
            'need_custom' => 'The plugin is good, but I need custom features.',
            'minimum_time_issue' => 'Minimum delivery/pickup timing behavior is not meeting my requirement.',
            'no_longer_needed' => 'We no longer need delivery/pickup scheduling.',
            'privacy' => 'I do not want to share my usage details.',
            'other' => 'Other',
        ];

        $reason_text = isset($reason_labels[$reason]) ? $reason_labels[$reason] : 'No reason selected.';
        $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $site_url = home_url('/');
        $admin_email = (string) get_option('admin_email', '');
        $wc_version = defined('WC_VERSION') ? (string) WC_VERSION : 'N/A';

        $subject = '[NACS Plugin Feedback] Deactivation reason submitted';
        $body = "Plugin: NACSTech Delivery and Pickup Date Time Scheduler for WooCommerce\n";
        $body .= "Site: {$site_name}\n";
        $body .= "Site URL: {$site_url}\n";
        $body .= "Admin Email: {$admin_email}\n";
        $body .= "WordPress Version: " . get_bloginfo('version') . "\n";
        $body .= "WooCommerce Version: {$wc_version}\n\n";
        $body .= "Reason: {$reason_text}\n";
        $body .= "Details:\n" . ('' !== $details ? $details : 'N/A') . "\n";

        wp_mail('info@nacstech.in', $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);

        wp_send_json_success();
    }

}
