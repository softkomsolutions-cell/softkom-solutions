<?php
/**
 * Plugin Name: Softkom Service Catalogue
 */
defined('ABSPATH') || exit;
add_action('init', function () {
    register_post_type('softkom_service', [
        'labels'=>['name'=>'Service catalogue','singular_name'=>'Service'],
        'public'=>false,'show_ui'=>true,'show_in_rest'=>false,
        'publicly_queryable'=>false,'exclude_from_search'=>true,
        'supports'=>['title','editor','excerpt'],
        'capability_type'=>'post','map_meta_cap'=>false,
        'capabilities'=>array_fill_keys(['edit_post','read_post','delete_post','edit_posts','edit_others_posts','publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts','delete_others_posts','edit_private_posts','edit_published_posts','create_posts'],'manage_options'),
    ]);
});
add_action('add_meta_boxes_softkom_service',function(){
    add_meta_box('sk_service_offer','Customer offer',function($post){
        wp_nonce_field('sk_service_offer','sk_service_nonce');
        echo '<p><label>Public starting price (ZAR, excluding VAT) <input name="sk_service_price" inputmode="decimal" value="'.esc_attr(get_post_meta($post->ID,'sk_service_price',true)).'"></label></p>';
        echo '<p><label>Billing <select name="sk_service_billing">';
        foreach(['quote'=>'Custom quotation','once'=>'Once-off','monthly'=>'Monthly'] as $key=>$label) echo '<option value="'.esc_attr($key).'" '.selected(get_post_meta($post->ID,'sk_service_billing',true),$key,false).'>'.esc_html($label).'</option>';
        echo '</select></label></p><p><label><input type="checkbox" name="sk_service_visible" value="1" '.checked(get_post_meta($post->ID,'sk_service_visible',true),'1',false).'> Show in public catalogue when published</label></p>';
        echo '<p>Only enter public-facing information in the title, description and excerpt.</p>';
    },'softkom_service');
});
add_action('save_post_softkom_service',function($id){
    if(wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!isset($_POST['sk_service_nonce'])||!is_string($_POST['sk_service_nonce'])||!wp_verify_nonce(wp_unslash($_POST['sk_service_nonce']),'sk_service_offer')) return;
    $price=isset($_POST['sk_service_price'])&&is_string($_POST['sk_service_price'])?trim(wp_unslash($_POST['sk_service_price'])):'';
    $billing=isset($_POST['sk_service_billing'])&&is_string($_POST['sk_service_billing'])?wp_unslash($_POST['sk_service_billing']):'';
    if(!in_array($billing,['quote','once','monthly'],true)||($billing!=='quote'&&!preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D',$price))){
        update_post_meta($id,'sk_service_visible','0');return;
    }
    update_post_meta($id,'sk_service_price',$billing==='quote'?'':$price);
    update_post_meta($id,'sk_service_billing',$billing);
    update_post_meta($id,'sk_service_visible',isset($_POST['sk_service_visible'])&&$_POST['sk_service_visible']==='1'?'1':'0');
});
add_shortcode('softkom_service_catalogue',function(){
    $q=new WP_Query(['post_type'=>'softkom_service','post_status'=>'publish','posts_per_page'=>50,'orderby'=>'title','order'=>'ASC','meta_key'=>'sk_service_visible','meta_value'=>'1','no_found_rows'=>true]);
    $html='<section class="sk-service-catalogue"><h2>Explore our services</h2><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:1.25rem">';
    foreach($q->posts as $post){
        if($post->post_password!=='') continue;
        $billing=get_post_meta($post->ID,'sk_service_billing',true);
        $price=get_post_meta($post->ID,'sk_service_price',true);
        $label='Request a quotation';
        if(in_array($billing,['once','monthly'],true)&&preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D',(string)$price)) $label='From R '.number_format((float)$price,2).($billing==='monthly'?' / month':'').' excl. VAT';
        $html.='<article style="border:1px solid #cbd5e1;border-radius:12px;padding:1.5rem"><h3>'.esc_html($post->post_title).'</h3><p>'.esc_html(wp_strip_all_tags($post->post_excerpt?:wp_trim_words($post->post_content,45))).'</p><p><strong>'.esc_html($label).'</strong></p><a href="'.esc_url('https://calendly.com/softkomsolutions/30mins').'">Discuss your requirements</a></article>';
    }
    if(!$q->posts) $html.='<p>Contact Softkom for a tailored service quotation.</p>';
    return $html.'</div></section>';
});
