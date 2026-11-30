<?php
/**
 * Plugin Name: Softkom Delivery Quotations
 */
defined('ABSPATH') || exit;
add_action('add_meta_boxes_softkom_delivery', function () {
    add_meta_box('softkom_quote','Quotation and acceptance',function ($post) {
        wp_nonce_field('softkom_quote_save','softkom_quote_nonce');
        $quote=get_post_meta($post->ID,'_softkom_quote_snapshot',true);
        if (is_array($quote)) {
            echo '<p>Reference: '.esc_html($quote['reference']).'</p>';
            echo '<p>Client price excluding tax: '.esc_html($quote['currency'].' '.$quote['revenue']).'</p>';
            echo '<p>Scope: '.nl2br(esc_html($quote['scope'])).'</p>';
            echo '<p>Recorded: '.esc_html($quote['created']).'</p>';
            $status=get_post_meta($post->ID,'_softkom_quote_status',true);
            echo '<p>Status: '.esc_html($status ?: 'draft').'</p>';
            if ($status==='draft') echo '<p><label><input type="checkbox" name="softkom_quote_issue" value="1"> Record quotation as issued (manual delivery)</label></p>';
            if ($status==='issued') {
                echo '<p><label>Client acceptance evidence/reference <input class="widefat" name="softkom_quote_evidence"></label></p>';
                echo '<p><label><input type="checkbox" name="softkom_quote_accept" value="1"> Record verified client acceptance</label></p>';
            }
        } else {
            echo '<p><label><input type="checkbox" name="softkom_quote_create" value="1"> Create quotation snapshot from saved project</label></p>';
            echo '<p>Save project pricing and scope first. This creates an internal record only; no email or external document is sent.</p>';
        }
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_quote_nonce'])||!is_string($_POST['softkom_quote_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_quote_nonce'])),'softkom_quote_save')) return;
    $quote=get_post_meta($id,'_softkom_quote_snapshot',true);
    $status=get_post_meta($id,'_softkom_quote_status',true);
    if (!is_array($quote) && isset($_POST['softkom_quote_create']) && $_POST['softkom_quote_create']==='1') {
        $currency=get_post_meta($id,'_softkom_delivery_currency',true);
        $revenue=get_post_meta($id,'_softkom_delivery_revenue',true);
        $scope=get_post_meta($id,'_softkom_delivery_scope',true);
        $lead=(int)get_post_meta($id,'_softkom_delivery_lead',true);
        if (!function_exists('softkom_delivery_amount')||softkom_delivery_amount($revenue)===null||softkom_delivery_amount($revenue)<=0||!preg_match('/^[A-Z]{3}$/D',$currency)||trim($scope)===''||get_post_type($lead)!=='softkom_lead'||get_post_status($lead)==='trash') return;
        $snapshot=array('reference'=>'SK-Q-'.$id.'-01','currency'=>$currency,'revenue'=>$revenue,'scope'=>$scope,'lead'=>$lead,'created'=>gmdate('c'),'created_by'=>get_current_user_id());
        if (add_post_meta($id,'_softkom_quote_snapshot',$snapshot,true)) update_post_meta($id,'_softkom_quote_status','draft');
    } elseif (is_array($quote)&&$status==='draft'&&isset($_POST['softkom_quote_issue'])&&$_POST['softkom_quote_issue']==='1') {
        if (update_post_meta($id,'_softkom_quote_status','issued','draft')) update_post_meta($id,'_softkom_quote_issued_at',gmdate('c'));
    } elseif (is_array($quote)&&$status==='issued'&&isset($_POST['softkom_quote_accept'])&&$_POST['softkom_quote_accept']==='1') {
        $evidence=isset($_POST['softkom_quote_evidence'])&&is_string($_POST['softkom_quote_evidence'])?sanitize_text_field(wp_unslash($_POST['softkom_quote_evidence'])):'';
        if ($evidence==='') return;
        if (update_post_meta($id,'_softkom_quote_status','accepted','issued')) {
            update_post_meta($id,'_softkom_quote_acceptance',array('reference'=>$evidence,'recorded_at'=>gmdate('c'),'recorded_by'=>get_current_user_id()));
        }
    }
},30);
