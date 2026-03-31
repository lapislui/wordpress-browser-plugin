<?php
/**
 * Plugin Name: Client Review Bridge
 * Description: Pulls client review items from a React server into wp-admin.
 * Version: 0.1.0
 * Author: Keval
 */

if (!defined('ABSPATH')) {
    exit;
}

class Client_Review_Bridge {
    const OPTION_KEY = 'crb_settings';

    public function __construct() {
        add_action('admin_menu', array($this, 'register_admin_pages'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('wp_footer', array($this, 'render_frontend_focus_script'));
    }

    public function register_admin_pages() {
        add_menu_page(
            'Client Review',
            'Client Review',
            'manage_options',
            'client-review-bridge',
            array($this, 'render_reviews_page'),
            'dashicons-yes-alt',
            56
        );

        add_submenu_page(
            'client-review-bridge',
            'Settings',
            'Settings',
            'manage_options',
            'client-review-bridge-settings',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('crb_settings_group', self::OPTION_KEY);
    }

    private function get_settings() {
        $defaults = array(
            'react_server_url' => 'http://localhost:4010',
            'site_url' => home_url(),
            'site_name' => get_bloginfo('name'),
            'site_api_key' => ''
        );

        return wp_parse_args(get_option(self::OPTION_KEY, array()), $defaults);
    }

    private function fetch_changes() {
        $settings = $this->get_settings();
        $request_url = add_query_arg(
            array('siteUrl' => $settings['site_url']),
            trailingslashit($settings['react_server_url']) . 'wordpress/changes'
        );

        $response = wp_remote_get($request_url, array(
            'timeout' => 10,
            'headers' => array(
                'x-site-key' => $settings['site_api_key']
            )
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($body) || !isset($body['changes'])) {
            return new WP_Error('crb_invalid_response', 'React server returned an invalid payload.');
        }

        return $body['changes'];
    }

    private function build_action_url($change) {
        if (!empty($change['elementFeedback']['selector']) && !empty($change['pageUrl'])) {
            return add_query_arg(
                array(
                    'crb_selector' => $change['elementFeedback']['selector'],
                    'crb_change' => $change['id']
                ),
                $change['pageUrl']
            );
        }

        return $change['wpAdminEditUrl'];
    }

    private function register_site_with_server() {
        if (!current_user_can('manage_options')) {
            return new WP_Error('crb_permissions', 'Insufficient permissions.');
        }

        check_admin_referer('crb_register_site');

        $settings = $this->get_settings();
        $developer_email = isset($_POST['developer_email']) ? sanitize_email(wp_unslash($_POST['developer_email'])) : '';
        $developer_password = isset($_POST['developer_password']) ? sanitize_text_field(wp_unslash($_POST['developer_password'])) : '';
        $client_name = isset($_POST['client_name']) ? sanitize_text_field(wp_unslash($_POST['client_name'])) : '';
        $client_email = isset($_POST['client_email']) ? sanitize_email(wp_unslash($_POST['client_email'])) : '';
        $client_password = isset($_POST['client_password']) ? sanitize_text_field(wp_unslash($_POST['client_password'])) : '';

        $login_response = wp_remote_post(
            trailingslashit($settings['react_server_url']) . 'auth/login',
            array(
                'timeout' => 10,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array(
                    'siteUrl' => $settings['site_url'],
                    'email' => $developer_email,
                    'password' => $developer_password
                ))
            )
        );

        if (is_wp_error($login_response)) {
            return $login_response;
        }

        $login_body = json_decode(wp_remote_retrieve_body($login_response), true);

        if (wp_remote_retrieve_response_code($login_response) >= 300 || empty($login_body['token'])) {
            return new WP_Error('crb_login_failed', 'Developer login failed on the React server.');
        }

        $register_response = wp_remote_post(
            trailingslashit($settings['react_server_url']) . 'developer/sites',
            array(
                'timeout' => 10,
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $login_body['token']
                ),
                'body' => wp_json_encode(array(
                    'siteUrl' => $settings['site_url'],
                    'siteName' => $settings['site_name'],
                    'clientEmail' => $client_email,
                    'clientPassword' => $client_password,
                    'clientName' => $client_name
                ))
            )
        );

        if (is_wp_error($register_response)) {
            return $register_response;
        }

        $register_body = json_decode(wp_remote_retrieve_body($register_response), true);

        if (wp_remote_retrieve_response_code($register_response) >= 300 || empty($register_body['site']['wordpressApiKey'])) {
            return new WP_Error('crb_register_failed', 'Site registration failed on the React server.');
        }

        $settings['site_api_key'] = $register_body['site']['wordpressApiKey'];
        update_option(self::OPTION_KEY, $settings);

        return $register_body;
    }

    public function render_reviews_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $registration_result = null;

        if (isset($_POST['crb_register_site'])) {
            $registration_result = $this->register_site_with_server();
        }

        $changes = $this->fetch_changes();
        ?>
        <div class="wrap">
            <h1>Client Review Queue</h1>
            <p>Items below are stored on the React server and linked back to the WordPress editor.</p>
            <?php if (is_wp_error($registration_result)) : ?>
                <div class="notice notice-error"><p><?php echo esc_html($registration_result->get_error_message()); ?></p></div>
            <?php elseif (is_array($registration_result)) : ?>
                <div class="notice notice-success">
                    <p>
                        Client login created:
                        <strong><?php echo esc_html($registration_result['client']['email']); ?></strong>
                        and site API key saved to this plugin.
                    </p>
                </div>
            <?php endif; ?>
            <h2>Register This Site and Client</h2>
            <form method="post">
                <?php wp_nonce_field('crb_register_site'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="developer_email">Developer email</label></th>
                        <td><input name="developer_email" id="developer_email" type="email" class="regular-text" required /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="developer_password">Developer password</label></th>
                        <td><input name="developer_password" id="developer_password" type="password" class="regular-text" required /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="client_name">Client name</label></th>
                        <td><input name="client_name" id="client_name" type="text" class="regular-text" required /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="client_email">Client email</label></th>
                        <td><input name="client_email" id="client_email" type="email" class="regular-text" required /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="client_password">Client password</label></th>
                        <td><input name="client_password" id="client_password" type="text" class="regular-text" required /></td>
                    </tr>
                </table>
                <p><button class="button button-secondary" name="crb_register_site" value="1">Create client login on React server</button></p>
            </form>
            <?php if (is_wp_error($changes)) : ?>
                <div class="notice notice-error"><p><?php echo esc_html($changes->get_error_message()); ?></p></div>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Post</th>
                            <th>Summary</th>
                            <th>Status</th>
                            <th>Client</th>
                            <th>Updated</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($changes)) : ?>
                            <tr><td colspan="6">No review items found.</td></tr>
                        <?php else : ?>
                            <?php foreach ($changes as $change) : ?>
                                <tr>
                                    <td><?php echo esc_html($change['postTitle']); ?></td>
                                    <td>
                                        <?php echo esc_html($change['summary']); ?>
                                        <?php if (!empty($change['elementFeedback'])) : ?>
                                            <div style="margin-top:8px;padding:8px 10px;background:#f6f7f7;border-radius:8px;">
                                                <strong>Element Feedback</strong><br />
                                                <small>Text: <?php echo esc_html($change['elementFeedback']['textPreview']); ?></small><br />
                                                <small>Selector: <?php echo esc_html($change['elementFeedback']['selector']); ?></small><br />
                                                <small>Type: <?php echo esc_html($change['elementFeedback']['feedbackType']); ?></small>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo esc_html($change['status']); ?></td>
                                    <td><?php echo esc_html($change['assignedClientEmail']); ?></td>
                                    <td><?php echo esc_html($change['updatedAt']); ?></td>
                                    <td>
                                        <a class="button button-primary" href="<?php echo esc_url($this->build_action_url($change)); ?>" target="_blank" rel="noopener noreferrer">
                                            <?php echo !empty($change['elementFeedback']) ? 'Open page change' : 'Open wp-admin editor'; ?>
                                        </a>
                                    </td>
                                </tr>
                                <?php if (!empty($change['comments'])) : ?>
                                    <tr>
                                        <td colspan="6">
                                            <strong>Chat</strong>
                                            <ul>
                                                <?php foreach ($change['comments'] as $comment) : ?>
                                                    <li>
                                                        <?php echo esc_html($comment['authorName']); ?>:
                                                        <?php echo esc_html($comment['message']); ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_frontend_focus_script() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return;
        }
        ?>
        <script>
          (function () {
            const params = new URLSearchParams(window.location.search);
            const encodedSelector = params.get("crb_selector");

            if (!encodedSelector) {
              return;
            }

            const selector = decodeURIComponent(encodedSelector);
            const element = document.querySelector(selector);

            if (!element) {
              return;
            }

            element.scrollIntoView({ behavior: "smooth", block: "center" });
            element.style.outline = "4px solid #3f8cff";
            element.style.outlineOffset = "6px";
            element.style.transition = "outline 0.2s ease";

            setTimeout(function () {
              element.style.outline = "4px solid #19d3a6";
            }, 1200);
          })();
        </script>
        <?php
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>Client Review Bridge Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('crb_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="react_server_url">React server URL</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[react_server_url]"
                                id="react_server_url"
                                type="url"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['react_server_url']); ?>"
                            />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="site_url">Site URL</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[site_url]"
                                id="site_url"
                                type="url"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['site_url']); ?>"
                            />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="site_name">Site name</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[site_name]"
                                id="site_name"
                                type="text"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['site_name']); ?>"
                            />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="site_api_key">WordPress site API key</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[site_api_key]"
                                id="site_api_key"
                                type="text"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['site_api_key']); ?>"
                            />
                            <p class="description">Returned by the React server when you register the site.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}

new Client_Review_Bridge();
