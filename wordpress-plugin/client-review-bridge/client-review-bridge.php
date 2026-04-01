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
        add_action('add_meta_boxes', array($this, 'register_annotation_meta_box'));
        add_action('admin_footer-post.php', array($this, 'render_post_editor_annotation_script'));
        add_action('admin_footer-post-new.php', array($this, 'render_post_editor_annotation_script'));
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
            'site_api_key' => '',
            'developer_email' => '',
            'developer_password' => ''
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

    private function get_post_changes($post_id) {
        $changes = $this->fetch_changes();

        if (is_wp_error($changes)) {
            return $changes;
        }

        return array_values(array_filter($changes, function ($change) use ($post_id) {
            return isset($change['postId']) && intval($change['postId']) === intval($post_id);
        }));
    }

    private function build_action_url($change) {
        if (!empty($change['elementFeedback']['selector']) && !empty($change['pageUrl'])) {
            $latest_message = $change['summary'];

            if (!empty($change['comments']) && is_array($change['comments'])) {
                $last_comment = end($change['comments']);

                if (!empty($last_comment['message'])) {
                    $latest_message = $last_comment['message'];
                }
            }

            return add_query_arg(
                array(
                    'crb_selector' => $change['elementFeedback']['selector'],
                    'crb_change' => $change['id'],
                    'crb_message' => $latest_message,
                    'crb_type' => !empty($change['elementFeedback']['feedbackType']) ? $change['elementFeedback']['feedbackType'] : $change['status'],
                    'crb_client' => $change['assignedClientEmail']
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

    private function get_developer_token() {
        $settings = $this->get_settings();

        if (empty($settings['developer_email']) || empty($settings['developer_password'])) {
            return new WP_Error('crb_missing_developer_credentials', 'Save developer email and password in Client Review settings first.');
        }

        $login_response = wp_remote_post(
            trailingslashit($settings['react_server_url']) . 'auth/login',
            array(
                'timeout' => 10,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array(
                    'siteUrl' => $settings['site_url'],
                    'email' => $settings['developer_email'],
                    'password' => $settings['developer_password']
                ))
            )
        );

        if (is_wp_error($login_response)) {
            return $login_response;
        }

        $login_body = json_decode(wp_remote_retrieve_body($login_response), true);

        if (wp_remote_retrieve_response_code($login_response) >= 300 || empty($login_body['token'])) {
            return new WP_Error('crb_developer_login_failed', 'Developer login failed. Check saved credentials in Client Review settings.');
        }

        return $login_body['token'];
    }

    private function process_change_actions() {
        if (!current_user_can('manage_options') || empty($_POST['crb_change_action'])) {
            return null;
        }

        check_admin_referer('crb_change_action');

        $change_id = isset($_POST['crb_change_id']) ? sanitize_text_field(wp_unslash($_POST['crb_change_id'])) : '';
        $action = sanitize_text_field(wp_unslash($_POST['crb_change_action']));
        $reply_message = isset($_POST['crb_reply_message']) ? sanitize_textarea_field(wp_unslash($_POST['crb_reply_message'])) : '';

        if (empty($change_id)) {
            return new WP_Error('crb_missing_change_id', 'Missing change ID.');
        }

        $token = $this->get_developer_token();

        if (is_wp_error($token)) {
            return $token;
        }

        $settings = $this->get_settings();

        if ($action === 'mark_completed') {
            $response = wp_remote_post(
                trailingslashit($settings['react_server_url']) . 'changes/' . rawurlencode($change_id) . '/decision',
                array(
                    'timeout' => 10,
                    'headers' => array(
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ' . $token
                    ),
                    'body' => wp_json_encode(array('decision' => 'approved'))
                )
            );

            if (is_wp_error($response)) {
                return $response;
            }

            if (wp_remote_retrieve_response_code($response) >= 300) {
                return new WP_Error('crb_mark_completed_failed', 'Could not mark this suggestion as completed.');
            }

            return array('message' => 'Suggestion marked as completed.');
        }

        if ($action === 'reply') {
            if (empty($reply_message)) {
                return new WP_Error('crb_missing_reply', 'Write a reply before sending it.');
            }

            $response = wp_remote_post(
                trailingslashit($settings['react_server_url']) . 'changes/' . rawurlencode($change_id) . '/comments',
                array(
                    'timeout' => 10,
                    'headers' => array(
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ' . $token
                    ),
                    'body' => wp_json_encode(array('message' => $reply_message))
                )
            );

            if (is_wp_error($response)) {
                return $response;
            }

            if (wp_remote_retrieve_response_code($response) >= 300) {
                return new WP_Error('crb_reply_failed', 'Could not send reply to the client.');
            }

            return array('message' => 'Reply sent to client.');
        }

        return null;
    }

    public function register_annotation_meta_box() {
        $post_types = get_post_types(array('public' => true), 'names');

        foreach ($post_types as $post_type) {
            add_meta_box(
                'crb_annotations',
                'Client Annotations',
                array($this, 'render_annotation_meta_box'),
                $post_type,
                'normal',
                'high'
            );
        }
    }

    public function render_annotation_meta_box($post) {
        $changes = $this->get_post_changes($post->ID);

        if (is_wp_error($changes)) {
            echo '<p>' . esc_html($changes->get_error_message()) . '</p>';
            return;
        }

        if (empty($changes)) {
            echo '<p>No client annotations for this item yet.</p>';
            return;
        }

        echo '<div class="crb-annotation-list">';

        foreach ($changes as $change) {
            $text_preview = !empty($change['elementFeedback']['textPreview']) ? $change['elementFeedback']['textPreview'] : $change['postTitle'];
            $selector = !empty($change['elementFeedback']['selector']) ? $change['elementFeedback']['selector'] : '';
            $feedback_type = !empty($change['elementFeedback']['feedbackType']) ? $change['elementFeedback']['feedbackType'] : $change['status'];
            $latest_message = !empty($change['comments']) ? end($change['comments'])['message'] : $change['summary'];
            ?>
            <div
                class="crb-annotation-card"
                data-crb-change-id="<?php echo esc_attr($change['id']); ?>"
                data-crb-text-preview="<?php echo esc_attr($text_preview); ?>"
                data-crb-selector="<?php echo esc_attr($selector); ?>"
            >
                <div class="crb-annotation-target">
                    <strong><?php echo esc_html($text_preview); ?></strong>
                </div>
                <p class="crb-annotation-message"><?php echo esc_html($latest_message); ?></p>
                <div class="crb-annotation-meta">
                    <span><?php echo esc_html($feedback_type); ?></span>
                    <span><?php echo esc_html($change['assignedClientEmail']); ?></span>
                    <span><?php echo esc_html($change['updatedAt']); ?></span>
                </div>
            </div>
            <?php
        }

        echo '</div>';
    }

    public function render_reviews_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $registration_result = null;
        $change_action_result = null;

        if (isset($_POST['crb_register_site'])) {
            $registration_result = $this->register_site_with_server();
        }

        if (isset($_POST['crb_change_action'])) {
            $change_action_result = $this->process_change_actions();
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
            <?php if (is_wp_error($change_action_result)) : ?>
                <div class="notice notice-error"><p><?php echo esc_html($change_action_result->get_error_message()); ?></p></div>
            <?php elseif (is_array($change_action_result)) : ?>
                <div class="notice notice-success"><p><?php echo esc_html($change_action_result['message']); ?></p></div>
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
                                        <form method="post" style="margin-top:10px;">
                                            <?php wp_nonce_field('crb_change_action'); ?>
                                            <input type="hidden" name="crb_change_id" value="<?php echo esc_attr($change['id']); ?>" />
                                            <input type="hidden" name="crb_change_action" value="mark_completed" />
                                            <button class="button button-secondary" type="submit" style="margin-top:8px;">Mark Completed</button>
                                        </form>
                                        <form method="post" style="margin-top:10px;">
                                            <?php wp_nonce_field('crb_change_action'); ?>
                                            <input type="hidden" name="crb_change_id" value="<?php echo esc_attr($change['id']); ?>" />
                                            <input type="hidden" name="crb_change_action" value="reply" />
                                            <textarea
                                                name="crb_reply_message"
                                                rows="3"
                                                style="width:100%;margin-top:8px;"
                                                placeholder="Reply to client..."
                                            ></textarea>
                                            <button class="button" type="submit" style="margin-top:8px;">Send Reply</button>
                                        </form>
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
            const message = params.get("crb_message");
            const feedbackType = params.get("crb_type");
            const clientEmail = params.get("crb_client");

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

            if (message) {
              const existingCard = document.getElementById("crb-feedback-card");

              if (existingCard) {
                existingCard.remove();
              }

              const card = document.createElement("div");
              card.id = "crb-feedback-card";
              card.style.marginTop = "12px";
              card.style.padding = "14px 16px";
              card.style.borderRadius = "12px";
              card.style.border = "2px solid #3f8cff";
              card.style.background = "#fffdf8";
              card.style.boxShadow = "0 16px 32px rgba(0, 0, 0, 0.10)";
              card.style.color = "#172033";
              card.style.maxWidth = "720px";

              const title = document.createElement("div");
              title.style.fontWeight = "700";
              title.style.marginBottom = "8px";
              title.textContent = "Client Feedback";

              const meta = document.createElement("div");
              meta.style.fontSize = "12px";
              meta.style.color = "#5c6475";
              meta.style.marginBottom = "8px";
              meta.textContent = [feedbackType || "feedback", clientEmail || ""].filter(Boolean).join(" - ");

              const body = document.createElement("div");
              body.style.fontSize = "14px";
              body.style.lineHeight = "1.6";
              body.textContent = message;

              card.appendChild(title);
              card.appendChild(meta);
              card.appendChild(body);

              element.insertAdjacentElement("afterend", card);
            }

            setTimeout(function () {
              element.style.outline = "4px solid #19d3a6";
            }, 1200);
          })();
        </script>
        <?php
    }

    public function render_post_editor_annotation_script() {
        global $post;

        if (!$post || !current_user_can('edit_post', $post->ID)) {
            return;
        }
        ?>
        <style>
          .crb-annotation-list {
            display: grid;
            gap: 14px;
          }
          .crb-annotation-card {
            border: 1px solid #dcdcde;
            border-radius: 12px;
            padding: 14px;
            background: #fff;
          }
          .crb-annotation-target {
            border-left: 5px solid #3f8cff;
            background: #eef5ff;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 10px;
          }
          .crb-annotation-message {
            margin: 0 0 10px;
            font-size: 14px;
          }
          .crb-annotation-meta {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            color: #50575e;
            font-size: 12px;
          }
          .crb-editor-highlight {
            outline: 3px solid #3f8cff !important;
            outline-offset: 4px !important;
            border-radius: 4px;
            background: rgba(63, 140, 255, 0.08);
          }
        </style>
        <script>
          (function () {
            const cards = Array.from(document.querySelectorAll("[data-crb-change-id]"));

            if (!cards.length) {
              return;
            }

            function collectEditorTargets() {
              return [
                ...document.querySelectorAll(".block-editor-writing-flow p, .block-editor-writing-flow h1, .block-editor-writing-flow h2, .block-editor-writing-flow h3, .block-editor-writing-flow h4, .block-editor-writing-flow li, .editor-post-title__input"),
                ...document.querySelectorAll("textarea.wp-editor-area, #content")
              ];
            }

            function highlightMatch(textPreview) {
              if (!textPreview) {
                return;
              }

              const normalizedNeedle = textPreview.trim().toLowerCase();
              const targets = collectEditorTargets();

              for (const target of targets) {
                const content = (target.value || target.textContent || "").trim().toLowerCase();

                if (!content || content.indexOf(normalizedNeedle) === -1) {
                  continue;
                }

                const elementToHighlight = target.closest(".block-editor-block-list__block, .wp-editor-wrap, .editor-post-title") || target;
                elementToHighlight.classList.add("crb-editor-highlight");
                return;
              }
            }

            cards.forEach((card) => {
              highlightMatch(card.dataset.crbTextPreview || "");
            });

            const observer = new MutationObserver(function () {
              cards.forEach((card) => {
                highlightMatch(card.dataset.crbTextPreview || "");
              });
            });

            observer.observe(document.body, { childList: true, subtree: true });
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
                    <tr>
                        <th scope="row"><label for="developer_email_setting">Developer email</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[developer_email]"
                                id="developer_email_setting"
                                type="email"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['developer_email']); ?>"
                            />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="developer_password_setting">Developer password</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[developer_password]"
                                id="developer_password_setting"
                                type="password"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['developer_password']); ?>"
                            />
                            <p class="description">Used by this plugin to mark changes completed and send replies to clients.</p>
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
