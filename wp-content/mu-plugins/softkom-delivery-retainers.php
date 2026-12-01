<?php
/**
 * Plugin Name: Softkom Recurring Service Contracts
 */
defined('ABSPATH') || exit;
function softkom_retainer_fields() {
    return array('reference'=>'Contract reference','monthly_revenue'=>'Monthly client fee excluding tax','monthly_cost'=>'Monthly direct delivery costs excluding tax','renewal'=>'Renewal date (YYYY-MM-DD)','status'=>'Contract status');
}
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_retainer','Recurring service contract',function ($post) {
        wp_nonce_field('softkom_retainer_save','softkom_retainer_nonce');
        $record=get_post_meta($post->ID,'_softkom_retainer',true);
        $record=is_array($record)?$record:array();
        foreach (softkom_retainer_fields() as $key=>$label) {
            echo '<p><label>'.esc_html($label).'<br>';
            if ($key==='status') {
                echo '<select name="skr[status]">';
                foreach (array('draft','active','paused','ended') as $status) echo '<option value="'.esc_attr($status).'"'.selected($record[$key] ?? 'draft',$status,false).'>'.esc_html($status).'</option>';
                echo '</select>';
            } else echo '<input class="widefat" name="skr['.esc_attr($key).']" value="'.esc_attr($record[$key] ?? '').'">';
            echo '</label></p>';
        }
        if (isset($record['monthly_revenue'],$record['monthly_cost'])&&function_exists('softkom_delivery_amount')) {
            echo '<p>Expected monthly gross profit: '.esc_html(($record['currency'] ?? '').' '.number_format((softkom_delivery_amount($record['monthly_revenue'])-softkom_delivery_amount($record['monthly_cost']))/100,2)).'</p>';
        }
        echo '<p><label>Contract evidence or change reference <input class="widefat" name="skr[evidence]"></label></p><p><label><input type="checkbox" name="softkom_retainer_confirm" value="1"> Save contract record</label></p>';
        $key='skr_error_'.get_current_user_id().'_'.$post->ID;
        if ($error=get_transient($key)) { echo '<p class="notice notice-error">'.esc_html($error).'</p>'; delete_transient($key); }
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_retainer_nonce'])||!is_string($_POST['softkom_retainer_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_retainer_nonce'])),'softkom_retainer_save')) return;
    if (($_POST['softkom_retainer_confirm'] ?? '')!=='1'||!isset($_POST['skr'])||!is_array($_POST['skr'])) return;
    $fail=function($message) use ($id) { set_transient('skr_error_'.get_current_user_id().'_'.$id,$message,120); };
    $data=wp_unslash($_POST['skr']); $record=array();
    foreach (array_keys(softkom_retainer_fields()+array('evidence'=>'Evidence')) as $key) {
        if (!isset($data[$key])||!is_string($data[$key])) { $fail('Incomplete contract.'); return; }
        $record[$key]=sanitize_text_field($data[$key]);
    }
    if (!function_exists('softkom_delivery_amount')||softkom_delivery_amount($record['monthly_revenue'])===null||softkom_delivery_amount($record['monthly_cost'])===null||!in_array($record['status'],array('draft','active','paused','ended'),true)||$record['reference']===''||$record['evidence']==='') { $fail('Valid amounts, status and contract evidence required.'); return; }
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$record['renewal']);
    if (!$date||$date->format('Y-m-d')!==$record['renewal']) { $fail('Valid renewal date required.'); return; }
    $currency=get_post_meta($id,'_softkom_delivery_currency',true);
    if (!preg_match('/^[A-Z]{3}$/D',$currency)) { $fail('Valid project currency required.'); return; }
    $old=get_post_meta($id,'_softkom_retainer',true);
    if (is_array($old)&&($old['currency'] ?? '')!==$currency) { $fail('Contract currency cannot be changed.'); return; }
    if ($record['status']==='active'&&(get_post_meta($id,'_softkom_quote_status',true)!=='accepted'||softkom_delivery_amount($record['monthly_revenue'])<=0)) { $fail('Accepted quotation and positive monthly fee required.'); return; }
    $record['currency']=$currency; $record['at']=gmdate('c'); $record['by']=get_current_user_id();
    if (update_post_meta($id,'_softkom_retainer',$record)) add_post_meta($id,'_softkom_retainer_history',$record);
},60);
