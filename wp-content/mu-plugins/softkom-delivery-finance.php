<?php
/**
 * Plugin Name: Softkom Delivery Finance
 */
defined('ABSPATH') || exit;
function softkom_finance_fields() {
    return array('invoice_ref'=>'Client invoice reference','invoice_total'=>'Invoice total including tax','received'=>'Client payments received including tax','partner_ref'=>'Partner invoice reference','partner_total'=>'Partner invoice total including tax','partner_paid'=>'Partner payments made including tax','evidence'=>'Reconciliation evidence/reference');
}
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_finance','Financial reconciliation',function ($post) {
        wp_nonce_field('softkom_finance_save','softkom_finance_nonce');
        $record=get_post_meta($post->ID,'_softkom_finance_record',true);
        $record=is_array($record)?$record:array();
        echo '<p>Currency: '.esc_html($record['currency'] ?? get_post_meta($post->ID,'_softkom_delivery_currency',true)).'. Enter cumulative amounts in the same currency, including tax. This is not an accounting ledger.</p>';
        foreach (softkom_finance_fields() as $key=>$label) {
            echo '<p><label for="skf_'.esc_attr($key).'">'.esc_html($label).'</label><br><input class="widefat" id="skf_'.esc_attr($key).'" name="skf['.esc_attr($key).']" value="'.esc_attr($key==='evidence'?'':($record[$key] ?? '')).'"></p>';
        }
        if (function_exists('softkom_delivery_amount') && isset($record['invoice_total'],$record['received'],$record['partner_total'],$record['partner_paid'])) {
            echo '<p>Client balance: '.esc_html(number_format((softkom_delivery_amount($record['invoice_total'])-softkom_delivery_amount($record['received']))/100,2)).'</p>';
            echo '<p>Partner balance: '.esc_html(number_format((softkom_delivery_amount($record['partner_total'])-softkom_delivery_amount($record['partner_paid']))/100,2)).'</p>';
        }
        echo '<p><label><input type="checkbox" name="softkom_finance_confirm" value="1"> Save verified reconciliation snapshot</label></p>';
        $key='sk_fin_error_'.get_current_user_id().'_'.$post->ID;
        if ($error=get_transient($key)) { echo '<p class="notice notice-error">'.esc_html($error).'</p>'; delete_transient($key); }
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_finance_nonce'])||!is_string($_POST['softkom_finance_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_finance_nonce'])),'softkom_finance_save')) return;
    if (($_POST['softkom_finance_confirm'] ?? '')!=='1') return;
    $fail=function($message) use ($id) { set_transient('sk_fin_error_'.get_current_user_id().'_'.$id,$message,120); };
    if (!function_exists('softkom_delivery_amount')||get_post_meta($id,'_softkom_quote_status',true)!=='accepted') { $fail('Accepted quotation required.'); return; }
    if (!isset($_POST['skf'])||!is_array($_POST['skf'])) return;
    $data=wp_unslash($_POST['skf']); $record=array();
    foreach (softkom_finance_fields() as $key=>$label) {
        if (!isset($data[$key])||!is_string($data[$key])) { $fail('Incomplete reconciliation.'); return; }
        $record[$key]=sanitize_text_field($data[$key]);
    }
    foreach (array('invoice_total','received','partner_total','partner_paid') as $key) {
        if (softkom_delivery_amount($record[$key])===null) { $fail('Enter valid non-negative amounts, including zero.'); return; }
    }
    if (softkom_delivery_amount($record['received'])>softkom_delivery_amount($record['invoice_total'])||softkom_delivery_amount($record['partner_paid'])>softkom_delivery_amount($record['partner_total'])) { $fail('Payments exceed invoice totals; reconcile externally first.'); return; }
    if ($record['evidence']===''||(softkom_delivery_amount($record['invoice_total'])>0&&$record['invoice_ref']==='')||(softkom_delivery_amount($record['partner_total'])>0&&$record['partner_ref']==='')) { $fail('Invoice references and evidence required.'); return; }
    $quote=get_post_meta($id,'_softkom_quote_snapshot',true);
    $currency=is_array($quote)?($quote['currency'] ?? ''):'';
    if (!preg_match('/^[A-Z]{3}$/D',$currency)||$currency!==get_post_meta($id,'_softkom_delivery_currency',true)) { $fail('Currency mismatch.'); return; }
    $record['currency']=$currency;
    $record['at']=gmdate('c'); $record['by']=get_current_user_id();
    $previous=get_post_meta($id,'_softkom_finance_record',true);
    if (is_array($previous)&&($previous['currency'] ?? '')!==$currency) { $fail('Existing reconciliation currency cannot be changed.'); return; }
    if (update_post_meta($id,'_softkom_finance_record',$record)) add_post_meta($id,'_softkom_finance_history',$record);
},50);
