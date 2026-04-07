<?php

/*
Plugin Name: OneSignal Notify API Custom
Description: Custom REST API to send OneSignal notifications + store and fetch user notifications.
Author: A.DEV
Version: 1.0.0
Requires Plugins: onesignal-free-web-push-notifications,jwt-authentication-for-wp-rest-api
*/

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Create the custom DB table on plugin activation
register_activation_hook(__FILE__, function () {
    global $wpdb;
    $table_name = $wpdb->prefix . 'user_notifications';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table_name (
        ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint(20) unsigned NOT NULL,
        title varchar(255) NOT NULL,
        message text NOT NULL,
        link varchar(255) DEFAULT '',
        read_status tinyint(1) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        PRIMARY KEY  (ID),
        KEY user_id (user_id),
        KEY read_status (read_status)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
});

// Register REST API routes
add_action('rest_api_init', function () {
    // Send notification endpoint
    register_rest_route('osna/v1', '/notify', [
        'methods' => 'POST',
        'callback' => 'osna_send_onesignal_notification',
        'permission_callback' => function () {
            return is_user_logged_in() && current_user_can('edit_posts');
        },
    ]);

    // Fetch user notifications endpoint
    register_rest_route('osna/v1', '/notifications', [
        'methods' => 'GET',
        'callback' => 'osna_get_user_notifications',
        'permission_callback' => function () {
            return is_user_logged_in();
        },
    ]);

    // Mark notification as read endpoint
    register_rest_route('osna/v1', '/notifications/(?P<id>\d+)/read', [
        'methods'  => 'POST',
        'callback' => 'osna_mark_notification_read',
        'permission_callback' => function () {
            return is_user_logged_in();
        },
        'args' => [
            'id' => [
                'validate_callback' => function ($param) {
                    return is_numeric($param);
                }
            ],
        ],
    ]);
});

/**
 * Send OneSignal notification and save in DB
 */
function osna_send_onesignal_notification(WP_REST_Request $request)
{
    $title = sanitize_text_field($request->get_param('title'));
    $message = sanitize_text_field($request->get_param('message'));
    $link = esc_url_raw($request->get_param('link'));
    $target_user_id = intval($request->get_param('user_id')); // Optional: send notification for specific user

    if (empty($title) || empty($message)) {
        return new WP_REST_Response(['error' => 'Title and message are required'], 400);
    }

    // OneSignal credentials - replace with your keys
    $app_id = '6401efab-a402-445c-b623-2777cc9e2485';
    $api_key = 'N2MwYTU4NjItNzY3NC00MzQ4LTg3MzYtMTkzMzE5ZWY5MzVh';

    $fields = [
        'app_id' => $app_id,
        'headings' => ['en' => $title],
        'contents' => ['en' => $message],
    ];

    // Targeting all or specific user/device
    if ($target_user_id > 0) {
        // Here you should map your WP user ID to OneSignal player IDs / tags
        // For demo, sending to All - customize as needed
        $fields['included_segments'] = ['All'];
    } else {
        $fields['included_segments'] = ['All'];
    }

    $response = wp_remote_post('https://onesignal.com/api/v1/notifications', [
        'headers' => [
            'Content-Type'  => 'application/json; charset=utf-8',
            'Authorization' => 'Basic ' . $api_key,
        ],
        'body' => json_encode($fields),
    ]);

    if (is_wp_error($response)) {
        return new WP_REST_Response(['error' => $response->get_error_message()], 500);
    }

    $code = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);

    if ($code !== 200 && $code !== 201) {
        return new WP_REST_Response(['error' => 'OneSignal API error', 'response' => $body], $code);
    }

    // Save notification in DB for all users or target user
    global $wpdb;
    $table = $wpdb->prefix . 'user_notifications';

    if ($target_user_id > 0) {
        // Save for specific user
        $wpdb->insert($table, [
            'user_id' => $target_user_id,
            'title' => $title,
            'message' => $message,
            'link' => $link ?: '',
            'read_status' => 0,
            'created_at' => current_time('mysql'),
        ]);
    } else {
        // Save for all users (simplified: save one entry with user_id = 0)
        $wpdb->insert($table, [
            'user_id' => 0,
            'title' => $title,
            'message' => $message,
            'link' => $link ?: '',
            'read_status' => 0,
            'created_at' => current_time('mysql'),
        ]);
    }

    return new WP_REST_Response(['success' => true, 'response' => json_decode($body)]);
}

/**
 * Fetch notifications for logged-in user
 * Includes notifications sent to user_id = 0 (all users) plus specific user notifications
 */
function osna_get_user_notifications(WP_REST_Request $request)
{
    global $wpdb;
    $table = $wpdb->prefix . 'user_notifications';

    $user_id = get_current_user_id();

    $notifications = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table WHERE user_id = 0 OR user_id = %d ORDER BY created_at DESC",
        $user_id
    ));

    return rest_ensure_response($notifications);
}

/**
 * Mark a notification as read
 */
function osna_mark_notification_read(WP_REST_Request $request)
{
    global $wpdb;

    $notification_id = intval($request->get_param('id'));
    $user_id = get_current_user_id();

    if (!$notification_id || !$user_id) {
        return new WP_Error(
            'invalid_request',
            'Invalid notification ID or user not logged in.',
            ['status' => 400]
        );
    }

    $table_name = $wpdb->prefix . 'user_notifications';

    // Check if notification exists for this user
    $notification = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$table_name} WHERE ID = %d AND user_id = %d",
        $notification_id,
        $user_id
    ));

    if (!$notification) {
        return new WP_Error(
            'not_found',
            'Notification not found or does not belong to you.',
            ['status' => 404]
        );
    }

    // Update read status
    $updated = $wpdb->update(
        $table_name,
        ['read_status' => 1],
        ['ID' => $notification_id],
        ['%d'],
        ['%d']
    );

    if ($updated === false) {
        return new WP_Error(
            'db_error',
            'Failed to update notification.',
            ['status' => 500]
        );
    }

    return rest_ensure_response([
        'success' => true,
        'message' => 'Notification marked as read.',
        'notification_id' => $notification_id
    ]);
}

