<?php
/**
 * Plugin Name: Softkom Daily Sales Follow-up
 * Version: 1.0.0
 */
if (!defined('ABSPATH')) exit;

add_action('init', function () {
    if (!wp_next_scheduled('softkom_daily_sales_followup')) {
        wp_schedule_event(time()+300, 'daily', 'softkom_daily_sales_followup');
    }
});

function softkom_daily_sales_followup_run() {
    $today = wp_date('Y-m-d');
    $ids = get_posts([
        'post_type' => 'softkom_lead',
        'post_status' => 'private',
        'numberposts' => -1,
        'fields' => 'ids'
    ]);
    $rows = [];
    foreach ($ids as $id) {
        $m = function ($key) use ($id) {
            return get_post_meta($id, '_softkom_'.$key, true);
        };
        if ($m('record_classification') !== 'genuine') continue;
        if ($m('followup_excluded') === 'yes') continue;
        if (in_array(strtolower(trim((string) $m('pipeline_stage'))), ['won','lost','closed'], true)) continue;
        if ($m('follow_up_date') && $m('follow_up_date') > $today) continue;
        $rows[] = 'Lead #'.$id.' | '.$m('company').' | '.$m('lead_temperature').' | '.admin_url('post.php?post='.$id.'&action=edit');
    }
    update_option('softkom_sales_last_check', current_time('mysql', true), false);
    update_option('softkom_sales_due_count', count($rows), false);
    if (!$rows || get_option('softkom_sales_last_digest') === $today) return;
    if (wp_mail('softkomsolutions@gmail.com', 'Softkom Daily Sales Follow-ups', implode("\n\n", $rows))) {
        update_option('softkom_sales_last_digest', $today, false);
    }
}
add_action('softkom_daily_sales_followup', 'softkom_daily_sales_followup_run');
