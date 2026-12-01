<?php
/**
 * Plugin Name: Softkom Transactional Notices
 */
defined('ABSPATH') || exit;
function sk_notice_event($id,$key,$value){
 if(get_post_status($id)!=='private')return;
 $type=get_post_type($id);$uid=0;$action='';$state='';
 if($type==='softkom_order'&&$key==='sk_order_terms'&&is_array($value)){
 $state=$value['state']??'';
 if(!in_array($state,['issued','accepted','funded','delivered','closed'],true))return;
 $uid=(int)($value['customer_user']??0);$action='softkom_quote_view';
 }elseif($type==='softkom_delivery'&&$key==='sk_delivery_status'&&$value==='allocated'){
 $partner=(int)get_post_meta($id,'sk_partner_id',true);
 if(get_post_type($partner)!=='softkom_partner'||get_post_status($partner)!=='private'||get_post_meta($partner,'review_status',true)!=='approved'||(string)get_post_meta($partner,'vetting_verified',true)!=='1')return;
 $uid=(int)get_post_meta($partner,'sk_portal_user',true);$action='softkom_delivery_work';$state='allocated';
 }else return;
 $user=get_userdata($uid);
 if(!$user||array_values($user->roles)!==['subscriber']||!is_email($user->user_email))return;
 if($action==='softkom_delivery_work'&&strcasecmp($user->user_email,(string)get_post_meta($partner,'email',true))!==0)return;
 if(!defined('SOFTKOM_TRANSACTIONAL_EMAIL_ENABLED')||SOFTKOM_TRANSACTIONAL_EMAIL_ENABLED!==true)return;
 $event='sk_notice_'.hash('sha256',$action.'|'.$state.'|'.$uid);
 if(!add_post_meta($id,$event,['status'=>'attempting','at'=>current_time('mysql',true)],true))return;
 $url=add_query_arg(['action'=>$action,'id'=>$id],admin_url('admin-post.php'));
 $ok=wp_mail($user->user_email,'Softkom Solutions: workspace update',"A record in your Softkom workspace has been updated.\n\nSign in to review: ".$url."\n\nSoftkom Solutions");
 update_post_meta($id,$event,['status'=>$ok?'accepted_by_mailer':'failed','at'=>current_time('mysql',true)]);
}
add_action('added_post_meta',function($mid,$id,$key,$value){sk_notice_event($id,$key,$value);},20,4);
add_action('updated_post_meta',function($mid,$id,$key,$value){sk_notice_event($id,$key,$value);},20,4);
add_action('add_meta_boxes',function(){
 foreach(['softkom_order','softkom_delivery'] as $type)add_meta_box('sk_notice_audit','Transactional email audit',function($post){
 if(!current_user_can('manage_options'))return;
 echo '<p>'.(defined('SOFTKOM_TRANSACTIONAL_EMAIL_ENABLED')&&SOFTKOM_TRANSACTIONAL_EMAIL_ENABLED===true?'Notifications enabled.':'Notifications disabled pending mail testing.').'</p>';
 foreach(get_post_meta($post->ID) as $key=>$values){
 if(strpos($key,'sk_notice_')!==0)continue;
 $entry=maybe_unserialize($values[0]);
 if(is_array($entry))echo '<p>'.esc_html($entry['status']??'').' — '.esc_html($entry['at']??'').'</p>';
 }
 echo '<p>Mailer acceptance does not prove delivery. Failed attempts require administrator review.</p>';
 },$type,'side');
});
