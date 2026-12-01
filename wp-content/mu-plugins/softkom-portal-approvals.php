<?php
/**
 * Plugin Name: Softkom Portal Approvals
 */
defined('ABSPATH') || exit;
function softkom_external_action_allowed($id,$kind,$uid) {
    if (!function_exists('softkom_portal_allowed')||!softkom_portal_allowed($id,$kind,$uid)) return false;
    $state=get_post_meta($id,'_softkom_workflow_state',true);
    return $kind==='partner'?$state==='allocated':$state==='client_review';
}
function softkom_external_action_form($id,$kind) {
    if (!softkom_external_action_allowed($id,$kind,get_current_user_id())) return '';
    $label=$kind==='partner'?'Acknowledge assignment':'Approve reviewed delivery';
    return '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="softkom_external_approval"><input type="hidden" name="project" value="'.esc_attr((string)$id).'"><input type="hidden" name="kind" value="'.esc_attr($kind).'">'.wp_nonce_field('softkom_external_'.$id.'_'.$kind,'sk_external_nonce',true,false).'<label><input type="checkbox" name="confirm" value="1" required> '.esc_html($label).'</label><button type="submit">Confirm</button></form>';
}
add_action('admin_post_softkom_external_approval',function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') wp_die('Method not allowed.', '',array('response'=>405));
    $id=isset($_POST['project'])&&is_string($_POST['project'])&&ctype_digit($_POST['project'])?(int)$_POST['project']:0;
    $kind=isset($_POST['kind'])&&is_string($_POST['kind'])?$_POST['kind']:'';
    $uid=get_current_user_id();
    if (!in_array($kind,array('client','partner'),true)||!softkom_external_action_allowed($id,$kind,$uid)) wp_die('Access denied.', '',array('response'=>403));
    check_admin_referer('softkom_external_'.$id.'_'.$kind,'sk_external_nonce');
    if (($_POST['confirm'] ?? '')!=='1') wp_die('Confirmation required.');
    $record=array('user'=>$uid,'kind'=>$kind,'state'=>get_post_meta($id,'_softkom_workflow_state',true),'partner'=>(int)get_post_meta($id,'_softkom_delivery_partner',true),'lead'=>(int)get_post_meta($id,'_softkom_delivery_lead',true),'at'=>gmdate('c'));
    if (!add_post_meta($id,'_softkom_external_'.$kind.'_approval',$record,true)) wp_die('An acknowledgement already exists. Contact Softkom to review it.');
    wp_safe_redirect(wp_get_referer() ?: home_url('/'));
    exit;
});
