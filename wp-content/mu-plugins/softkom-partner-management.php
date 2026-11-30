<?php
/**
 * Plugin Name: Softkom Partner Management
 * Description: Internal specialist partner registry for outsourced delivery.
 */
defined('ABSPATH') || exit;

function softkom_partner_fields() {
    return array(
        'contact' => 'Contact person',
        'email' => 'Business email',
        'phone' => 'Phone',
        'skills' => 'Capabilities and services',
        'currency' => 'Rate currency (ISO code)',
        'rate' => 'Indicative hourly rate',
        'status' => 'Approval status',
        'notes' => 'Internal due diligence notes',
    );
}
add_action('init', function () {
    register_post_type('softkom_partner', array(
        'labels' => array('name' => 'Delivery Partners', 'singular_name' => 'Delivery Partner', 'add_new_item' => 'Add Delivery Partner'),
        'public' => false, 'show_ui' => true, 'show_in_menu' => true,
        'show_in_rest' => false, 'rewrite' => false, 'query_var' => false,
        'map_meta_cap' => false,
        'capabilities' => array_fill_keys(array('edit_post','read_post','delete_post','edit_posts','edit_others_posts','publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts','delete_others_posts','edit_private_posts','edit_published_posts','create_posts'), 'manage_options'),
        'supports' => array('title'), 'menu_icon' => 'dashicons-groups',
    ));
});
add_action('add_meta_boxes_softkom_partner', function () {
    add_meta_box('softkom_partner_profile', 'Partner profile', function ($post) {
        wp_nonce_field('softkom_partner_save', 'softkom_partner_nonce');
        foreach (softkom_partner_fields() as $key => $label) {
            $value = get_post_meta($post->ID, '_softkom_partner_' . $key, true);
            echo '<p><label for="sk_partner_' . esc_attr($key) . '">' . esc_html($label) . '</label><br>';
            if ($key === 'status') {
                echo '<select id="sk_partner_status" name="sk_partner[status]">';
                foreach (array('pending','approved','suspended','rejected') as $status) {
                    echo '<option value="' . esc_attr($status) . '"' . selected($value ?: 'pending', $status, false) . '>' . esc_html(ucfirst($status)) . '</option>';
                }
                echo '</select>';
            } elseif (in_array($key, array('skills','notes'), true)) {
                echo '<textarea class="widefat" rows="4" id="sk_partner_' . esc_attr($key) . '" name="sk_partner[' . esc_attr($key) . ']">' . esc_textarea($value) . '</textarea>';
            } else {
                echo '<input class="widefat" type="text" id="sk_partner_' . esc_attr($key) . '" name="sk_partner[' . esc_attr($key) . ']" value="' . esc_attr($value) . '">';
            }
            echo '</p>';
        }
    }, 'softkom_partner', 'normal', 'high');
});
add_action('save_post_softkom_partner', function ($id) {
    if (wp_is_post_revision($id) || wp_is_post_autosave($id) || !current_user_can('manage_options') || !current_user_can('edit_post', $id)) return;
    if (!isset($_POST['softkom_partner_nonce']) || !is_string($_POST['softkom_partner_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_partner_nonce'])), 'softkom_partner_save')) return;
    if (!isset($_POST['sk_partner']) || !is_array($_POST['sk_partner'])) return;
    $data = wp_unslash($_POST['sk_partner']);
    foreach (softkom_partner_fields() as $key => $label) {
        if (!isset($data[$key]) || !is_string($data[$key])) continue;
        $value = sanitize_text_field($data[$key]);
        if ($key === 'email') $value = sanitize_email($value);
        if (in_array($key, array('skills','notes'), true)) $value = sanitize_textarea_field($data[$key]);
        if ($key === 'status' && !in_array($value, array('pending','approved','suspended','rejected'), true)) continue;
        if ($key === 'currency') {
            $value = strtoupper($value);
            if ($value !== '' && !preg_match('/^[A-Z]{3}$/D', $value)) continue;
        }
        if ($key === 'rate' && $value !== '' && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $value)) continue;
        update_post_meta($id, '_softkom_partner_' . $key, $value);
    }
});
add_filter('manage_softkom_partner_posts_columns', function ($columns) {
    $columns['partner_status'] = 'Approval';
    $columns['partner_skills'] = 'Capabilities';
    return $columns;
});
add_action('manage_softkom_partner_posts_custom_column', function ($column, $id) {
    if ($column === 'partner_status') echo esc_html(get_post_meta($id, '_softkom_partner_status', true) ?: 'pending');
    if ($column === 'partner_skills') echo esc_html(wp_trim_words(get_post_meta($id, '_softkom_partner_skills', true), 15));
}, 10, 2);
