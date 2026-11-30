<?php
/**
 * Plugin Name: Softkom Delivery Projects
 */
defined('ABSPATH') || exit;
function softkom_delivery_fields() {
    return array('lead'=>'CRM lead ID','partner'=>'Approved partner ID','currency'=>'Currency (ISO code)','revenue'=>'Client price excluding tax','partner_cost'=>'Partner cost excluding tax','other_cost'=>'Other direct costs excluding tax','deadline'=>'Delivery deadline (YYYY-MM-DD)','scope'=>'Scope and acceptance criteria');
}
add_action('init', function () {
    register_post_type('softkom_delivery', array(
        'labels'=>array('name'=>'Delivery Projects','singular_name'=>'Delivery Project'),
        'public'=>false,'show_ui'=>true,'show_in_rest'=>false,'rewrite'=>false,'query_var'=>false,
        'supports'=>array('title'),'menu_icon'=>'dashicons-clipboard','map_meta_cap'=>false,
        'capabilities'=>array_fill_keys(array('edit_post','read_post','delete_post','edit_posts','edit_others_posts','publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts','delete_others_posts','edit_private_posts','edit_published_posts','create_posts'),'manage_options')
    ));
});
function softkom_delivery_amount($value) {
    if (!is_string($value) || !preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$value)) return null;
    $parts=explode('.',$value,2);
    return (int)$parts[0]*100+(int)str_pad($parts[1] ?? '',2,'0');
}
function softkom_delivery_margin($id) {
    $r=softkom_delivery_amount(get_post_meta($id,'_softkom_delivery_revenue',true));
    $p=softkom_delivery_amount(get_post_meta($id,'_softkom_delivery_partner_cost',true));
    $o=softkom_delivery_amount(get_post_meta($id,'_softkom_delivery_other_cost',true));
    if ($r===null || $p===null || $o===null) return 'Enter all three amounts (zero if none).';
    $profit=$r-$p-$o;
    return number_format($profit/100,2).' gross profit; '.($r>0 ? number_format(100*$profit/$r,2).'%' : 'N/A').' margin';
}
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_delivery_details','Project allocation and commercial details',function ($post) {
        wp_nonce_field('softkom_delivery_save','softkom_delivery_nonce');
        foreach (softkom_delivery_fields() as $key=>$label) {
            $v=get_post_meta($post->ID,'_softkom_delivery_'.$key,true);
            echo '<p><label for="skd_'.esc_attr($key).'">'.esc_html($label).'</label><br>';
            if ($key==='scope') echo '<textarea class="widefat" rows="5" id="skd_scope" name="skd[scope]">'.esc_textarea($v).'</textarea>';
            else echo '<input class="widefat" id="skd_'.esc_attr($key).'" name="skd['.esc_attr($key).']" value="'.esc_attr($v).'">';
            echo '</p>';
        }
        echo '<p><strong>Estimated economics:</strong> '.esc_html(softkom_delivery_margin($post->ID)).'</p>';
        echo '<p>Amounts must use one currency. Save to recalculate. This record does not send a quote or assign work externally.</p>';
    },'softkom_delivery','normal','high');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_delivery_nonce'])||!is_string($_POST['softkom_delivery_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_delivery_nonce'])),'softkom_delivery_save')) return;
    if (!isset($_POST['skd'])||!is_array($_POST['skd'])) return;
    $data=wp_unslash($_POST['skd']); $clean=array();
    foreach (softkom_delivery_fields() as $key=>$label) {
        if (!isset($data[$key])||!is_string($data[$key])) return;
        $v=sanitize_text_field($data[$key]);
        if ($key==='scope') $v=sanitize_textarea_field($data[$key]);
        if ($key==='lead'||$key==='partner') {
            if ($v!=='' && (!ctype_digit($v)||get_post_type((int)$v)!==($key==='lead'?'softkom_lead':'softkom_partner')||in_array(get_post_status((int)$v),array('trash','auto-draft'),true))) return;
            if ($key==='partner' && $v!=='' && get_post_meta((int)$v,'_softkom_partner_status',true)!=='approved') return;
        }
        if ($key==='currency') { $v=strtoupper($v); if (!preg_match('/^[A-Z]{3}$/D',$v)) return; }
        if (in_array($key,array('revenue','partner_cost','other_cost'),true)&&$v!==''&&softkom_delivery_amount($v)===null) return;
        if ($key==='deadline'&&$v!=='') {
            $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);
            if (!$d||$d->format('Y-m-d')!==$v) return;
        }
        $clean[$key]=$v;
    }
    foreach ($clean as $key=>$v) update_post_meta($id,'_softkom_delivery_'.$key,$v);
});
