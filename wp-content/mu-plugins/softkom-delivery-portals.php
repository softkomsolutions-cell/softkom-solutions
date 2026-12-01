<?php
/**
 * Plugin Name: Softkom Delivery Portals
 */
defined('ABSPATH') || exit;
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_portal_grants','External portal access',function ($post) {
        wp_nonce_field('softkom_portal_save','softkom_portal_nonce');
        foreach (array('client','partner') as $kind) {
            $id=(int)get_post_meta($post->ID,'_softkom_portal_'.$kind,true);
            echo '<p><label>'.esc_html(ucfirst($kind)).' WordPress user ID (0 revokes access) <input type="number" min="0" name="skportal['.esc_attr($kind).']" value="'.esc_attr((string)$id).'"></label></p>';
        }
        echo '<p>Use dedicated accounts. Grant only after verifying identity and project ownership. Changing partner assignment revokes effective partner access until reauthorised.</p>';
        echo '<p><label><input type="checkbox" name="skportal_confirm" value="1"> Confirm access grants</label></p>';
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_portal_nonce'])||!is_string($_POST['softkom_portal_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_portal_nonce'])),'softkom_portal_save')) return;
    if (($_POST['skportal_confirm'] ?? '')!=='1'||!isset($_POST['skportal'])||!is_array($_POST['skportal'])) return;
    $grants=array();
    foreach (array('client','partner') as $kind) {
        $v=$_POST['skportal'][$kind] ?? '';
        if (!is_string($v)||!ctype_digit($v)) return;
        $uid=(int)$v;
        if ($uid && (!get_userdata($uid)||user_can($uid,'edit_posts')||user_can($uid,'manage_options'))) return;
        $grants[$kind]=$uid;
    }
    if ($grants['client'] && $grants['client']===$grants['partner']) return;
    $partner=(int)get_post_meta($id,'_softkom_delivery_partner',true);
    if ($grants['partner'] && (get_post_type($partner)!=='softkom_partner'||get_post_status($partner)==='trash'||get_post_meta($partner,'_softkom_partner_status',true)!=='approved')) return;
    foreach ($grants as $kind=>$uid) update_post_meta($id,'_softkom_portal_'.$kind,$uid);
    update_post_meta($id,'_softkom_portal_partner_binding',$partner);
    update_post_meta($id,'_softkom_portal_client_binding',(int)get_post_meta($id,'_softkom_delivery_lead',true));
    add_post_meta($id,'_softkom_portal_grant_event',array('grants'=>$grants,'by'=>get_current_user_id(),'at'=>gmdate('c')));
},70);
function softkom_portal_allowed($id,$kind,$uid) {
    if (!$uid||!in_array($kind,array('client','partner'),true)||get_post_type($id)!=='softkom_delivery'||!in_array(get_post_status($id),array('publish','private'),true)) return false;
    if ((int)get_post_meta($id,'_softkom_portal_'.$kind,true)!==$uid) return false;
    if ($kind==='client') {
        $lead=(int)get_post_meta($id,'_softkom_delivery_lead',true);
        return $lead>0&&get_post_type($lead)==='softkom_lead'&&get_post_status($lead)!=='trash'&&$lead===(int)get_post_meta($id,'_softkom_portal_client_binding',true);
    }
    $partner=(int)get_post_meta($id,'_softkom_delivery_partner',true);
    return $partner>0&&$partner===(int)get_post_meta($id,'_softkom_portal_partner_binding',true)&&get_post_type($partner)==='softkom_partner'&&get_post_status($partner)!=='trash'&&get_post_meta($partner,'_softkom_partner_status',true)==='approved';
}
add_action('template_redirect',function () {
    if (!is_singular()) return;
    $post=get_queried_object();
    if ($post instanceof WP_Post && (has_shortcode($post->post_content,'softkom_client_portal')||has_shortcode($post->post_content,'softkom_partner_portal'))) {
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        nocache_headers();
    }
},0);
function softkom_portal_render($kind) {
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    if (!headers_sent()) nocache_headers();
    if (!is_user_logged_in()) return '<p><a href="'.esc_url(wp_login_url(get_permalink())).'">Sign in to your workspace</a></p>';
    $uid=get_current_user_id();
    $q=new WP_Query(array('post_type'=>'softkom_delivery','post_status'=>array('publish','private'),'fields'=>'ids','posts_per_page'=>100,'no_found_rows'=>true,'meta_key'=>'_softkom_portal_'.$kind,'meta_value'=>(string)$uid));
    $out='<section><h2>'.esc_html(ucfirst($kind)).' workspace</h2>'; $count=0;
    foreach ($q->posts as $id) {
        if (!softkom_portal_allowed($id,$kind,$uid)) continue;
        $count++;
        $out.='<article><h3>'.esc_html(get_the_title($id)).'</h3><p>Stage: '.esc_html(get_post_meta($id,'_softkom_workflow_state',true) ?: 'planning').'</p>';
        $out.='<p>Deadline: '.esc_html(get_post_meta($id,'_softkom_delivery_deadline',true)).'</p>';
        // Internal scope, notes, evidence and costs are deliberately excluded.
        $rows=get_post_meta($id,'_softkom_milestones',true);
        if (is_array($rows)) {
            $out.='<ul>';
            foreach ($rows as $row) $out.='<li>'.esc_html($row['title'].' — '.$row['due'].' — '.$row['status']).'</li>';
            $out.='</ul>';
        }
        $out.='</article>';
    }
    if (!$count) $out.='<p>No assigned projects available.</p>';
    return $out.'</section>';
}
add_shortcode('softkom_client_portal',function(){return softkom_portal_render('client');});
add_shortcode('softkom_partner_portal',function(){return softkom_portal_render('partner');});
