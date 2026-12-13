<?php
/**
 * Plugin Name: Softkom Partner Delivery Workflow
 */
defined('ABSPATH') || exit;
function softkom_dw_access($id){
 if(!is_user_logged_in()||array_values(wp_get_current_user()->roles)!==['subscriber']||get_post_type($id)!=='softkom_delivery'||get_post_status($id)!=='private')return false;
 $p=(int)get_post_meta($id,'sk_partner_id',true);
 return $p && get_post_type($p)==='softkom_partner' && get_post_status($p)==='private' && get_post_meta($p,'review_status',true)==='approved' && get_post_meta($p,'vetting_verified',true)==='1' && get_post_meta($p,'partner_kind',true)==='delivery' && (int)get_post_meta($p,'sk_portal_user',true)===get_current_user_id() && strcasecmp(wp_get_current_user()->user_email,(string)get_post_meta($p,'email',true))===0;
}
add_action('admin_post_softkom_delivery_work',function(){
 nocache_headers();header('Cache-Control: private, no-store, max-age=0');
 if(($_SERVER['REQUEST_METHOD']??'')!=='GET')wp_die('Method not allowed','',['response'=>405]);
 $id=isset($_GET['id'])&&is_string($_GET['id'])?absint($_GET['id']):0;
 if(!softkom_dw_access($id))wp_die('Assignment unavailable','',['response'=>404]);
 $state=get_post_meta($id,'sk_delivery_status',true);
 echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Softkom assignment</title></head><body><main style="max-width:720px;margin:40px auto;padding:20px;font-family:system-ui"><h1>Assignment #'.esc_html((string)$id).'</h1>';
 foreach(['sk_scope'=>'Scope','sk_due_date'=>'Due date','sk_delivery_status'=>'Status'] as $key=>$label)echo '<p><strong>'.esc_html($label).':</strong> '.esc_html(get_post_meta($id,$key,true)).'</p>';
 if(in_array($state,['allocated','in_progress'],true)){
 echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="softkom_delivery_update"><input type="hidden" name="id" value="'.esc_attr((string)$id).'">';
 wp_nonce_field('softkom_dw_'.$id.'_'.$state);
 echo '<label>Update or delivery reference <textarea name="note" required maxlength="2000"></textarea></label><p><button name="operation" value="'.($state==='allocated'?'accept':'progress').'">'.($state==='allocated'?'Accept assignment':'Record progress').'</button>';
 if($state==='in_progress')echo ' <button name="operation" value="submit">Submit for quality review</button>';
 echo '</p></form>';
 }
 echo '</main></body></html>';exit;
});
add_action('admin_post_softkom_delivery_update',function(){
 nocache_headers();
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_die('Method not allowed','',['response'=>405]);
 $id=isset($_POST['id'])&&is_string($_POST['id'])?absint($_POST['id']):0;
 if(!softkom_dw_access($id))wp_die('Assignment unavailable','',['response'=>404]);
 $state=get_post_meta($id,'sk_delivery_status',true);
 check_admin_referer('softkom_dw_'.$id.'_'.$state);
 $op=isset($_POST['operation'])&&is_string($_POST['operation'])?sanitize_key(wp_unslash($_POST['operation'])):'';
 $note=isset($_POST['note'])&&is_string($_POST['note'])?sanitize_textarea_field(wp_unslash($_POST['note'])):'';
 if(!$note||strlen($note)>2000)wp_die('Valid update required','',['response'=>400]);
 $next=$state;
 if($state==='allocated'&&$op==='accept')$next='in_progress';
 elseif($state==='in_progress'&&$op==='submit')$next='quality_review';
 elseif($state!=='in_progress'||$op!=='progress')wp_die('Invalid transition','',['response'=>409]);
 if(!softkom_dw_access($id))wp_die('Assignment unavailable','',['response'=>404]);
 if($next!==$state&&!update_post_meta($id,'sk_delivery_status',$next,$state))wp_die('Assignment changed','',['response'=>409]);
 add_post_meta($id,'sk_partner_update',['actor'=>get_current_user_id(),'operation'=>$op,'note'=>$note,'at'=>current_time('mysql',true)]);
 wp_safe_redirect(add_query_arg(['action'=>'softkom_delivery_work','id'=>$id],admin_url('admin-post.php')));exit;
});
add_action('add_meta_boxes_softkom_delivery',function(){
 add_meta_box('sk_dw_updates','Partner delivery updates',function($post){
 if(!current_user_can('manage_options'))return;
 foreach(get_post_meta($post->ID,'sk_partner_update',false) as $entry){
 if(!is_array($entry))continue;
 echo '<p><strong>'.esc_html($entry['operation']??'').' — '.esc_html($entry['at']??'').'</strong><br>'.nl2br(esc_html($entry['note']??'')).'</p>';
 }
 echo '<p>Partner workspace URL: <code>'.esc_html(add_query_arg(['action'=>'softkom_delivery_work','id'=>$post->ID],admin_url('admin-post.php'))).'</code></p>';
 },'softkom_delivery');
});
