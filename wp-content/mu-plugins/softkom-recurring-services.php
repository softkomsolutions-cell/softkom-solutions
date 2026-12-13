<?php
/**
 * Plugin Name: Softkom Recurring Services
 */
defined('ABSPATH') || exit;
add_action('init',function(){
 register_post_type('softkom_contract',[
 'labels'=>['name'=>'Recurring contracts','singular_name'=>'Recurring contract'],
 'public'=>false,'show_ui'=>true,'show_in_rest'=>false,'publicly_queryable'=>false,'exclude_from_search'=>true,
 'supports'=>['title'],'map_meta_cap'=>false,
 'capabilities'=>array_fill_keys(['edit_post','read_post','delete_post','edit_posts','edit_others_posts','publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts','delete_others_posts','edit_private_posts','edit_published_posts','create_posts'],'manage_options')]);
});
add_filter('wp_insert_post_data',function($data){
 if($data['post_type']==='softkom_contract'&&in_array($data['post_status'],['publish','future'],true))$data['post_status']='private';
 return $data;
});
function softkom_rc_fields(){return ['customer'=>'Customer reference','scope'=>'Monthly service scope','price'=>'Monthly revenue excl VAT','cost'=>'Monthly partner cost excl VAT','other'=>'Other monthly direct costs','renewal'=>'Next renewal (YYYY-MM-DD)','reference'=>'Signed agreement reference'];}
add_action('add_meta_boxes_softkom_contract',function(){
 add_meta_box('sk_rc_terms','Recurring agreement',function($post){
 wp_nonce_field('sk_rc_save','sk_rc_nonce');
 $v=get_post_meta($post->ID,'sk_rc_terms',true);$v=is_array($v)?$v:[];
 foreach(softkom_rc_fields() as $key=>$label)echo '<p><label>'.esc_html($label).'<br><input class="widefat" name="sk_rc['.esc_attr($key).']" value="'.esc_attr($v[$key]??'').'"></label></p>';
 echo '<p><label>Status <select name="sk_rc[state]">';
 foreach(['draft','active','paused','ended'] as $state)echo '<option value="'.esc_attr($state).'" '.selected($v['state']??'draft',$state,false).'>'.esc_html($state).'</option>';
 echo '</select></label></p><p>Manual contract register; does not collect payments or issue invoices.</p>';
 },'softkom_contract');
});
add_action('save_post_softkom_contract',function($id){
 if(wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!isset($_POST['sk_rc_nonce'])||!is_string($_POST['sk_rc_nonce'])||!wp_verify_nonce(wp_unslash($_POST['sk_rc_nonce']),'sk_rc_save')||!isset($_POST['sk_rc'])||!is_array($_POST['sk_rc']))return;
 $raw=wp_unslash($_POST['sk_rc']);$v=[];
 foreach(array_merge(array_keys(softkom_rc_fields()),['state']) as $key){if(!isset($raw[$key])||!is_string($raw[$key]))return;$v[$key]=sanitize_text_field($raw[$key]);}
 if(!in_array($v['state'],['draft','active','paused','ended'],true)||!function_exists('softkom_ds_parse_cents'))return;
 foreach(['price','cost','other'] as $key){$v[$key.'_cents']=softkom_ds_parse_cents($v[$key]);if($v[$key.'_cents']===null)return;}
 $date=DateTimeImmutable::createFromFormat('!Y-m-d',$v['renewal']);
 if(!$date||$date->format('Y-m-d')!==$v['renewal'])return;
 if($v['state']==='active'&&(!$v['customer']||!$v['scope']||!$v['reference']||$v['price_cents']<=$v['cost_cents']+$v['other_cents']))return;
 $v['updated_by']=get_current_user_id();$v['updated_at']=current_time('mysql',true);
 update_post_meta($id,'sk_rc_terms',$v);
});
add_action('admin_menu',function(){add_submenu_page('edit.php?post_type=softkom_contract','Recurring revenue','Recurring revenue','manage_options','sk-rc-report','softkom_rc_report');});
function softkom_rc_report(){
 if(!current_user_can('manage_options'))wp_die('Access denied','',['response'=>403]);
 $revenue=0;$cost=0;$count=0;$page=1;$today=current_time('Y-m-d');$due=[];
 do{
 $q=new WP_Query(['post_type'=>'softkom_contract','post_status'=>'private','posts_per_page'=>100,'paged'=>$page,'fields'=>'ids','orderby'=>'ID','order'=>'ASC','no_found_rows'=>true]);
 foreach($q->posts as $id){$v=get_post_meta($id,'sk_rc_terms',true);if(!is_array($v)||($v['state']??'')!=='active')continue;$count++;$revenue+=(int)$v['price_cents'];$cost+=(int)$v['cost_cents']+(int)$v['other_cents'];if($v['renewal']<=$today)$due[]=$id;}
 $page++;
 }while(count($q->posts)===100&&$page<=20);
 echo '<div class="wrap"><h1>Recurring revenue</h1><p>Contracted monthly amounts, not collected revenue. Up to 2,000 private records scanned.</p><p>Active contracts: '.esc_html((string)$count).'</p><p>Contracted MRR: R '.esc_html(number_format($revenue/100,2)).'</p><p>Estimated monthly contribution: R '.esc_html(number_format(($revenue-$cost)/100,2)).'</p><h2>Renewals due or overdue</h2><ul>';
 foreach($due as $id)echo '<li><a href="'.esc_url(get_edit_post_link($id)).'">Contract #'.esc_html((string)$id).'</a></li>';
 echo '</ul></div>';
}
