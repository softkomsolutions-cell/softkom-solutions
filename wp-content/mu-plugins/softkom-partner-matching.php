<?php
/**
 * Plugin Name: Softkom Partner Matching
 */
defined('ABSPATH') || exit;
add_action('add_meta_boxes_softkom_partner',function(){
 add_meta_box('sk_match_availability','Delivery availability',function($post){
 wp_nonce_field('sk_match_availability_'.$post->ID,'sk_match_nonce');
 echo '<p><label>Available from <input type="date" name="sk_match_from" value="'.esc_attr(get_post_meta($post->ID,'sk_match_from',true)).'"></label></p><p><label>Estimated delivery days <input type="number" min="1" max="365" name="sk_match_days" value="'.esc_attr(get_post_meta($post->ID,'sk_match_days',true)).'"></label></p>';
 },'softkom_partner');
});
add_action('save_post_softkom_partner',function($id){
 if(wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!isset($_POST['sk_match_nonce'])||!is_string($_POST['sk_match_nonce'])||!wp_verify_nonce(wp_unslash($_POST['sk_match_nonce']),'sk_match_availability_'.$id))return;
 $from=isset($_POST['sk_match_from'])&&is_string($_POST['sk_match_from'])?wp_unslash($_POST['sk_match_from']):'';
 $days=isset($_POST['sk_match_days'])&&is_string($_POST['sk_match_days'])?wp_unslash($_POST['sk_match_days']):'';
 $date=DateTimeImmutable::createFromFormat('!Y-m-d',$from);
 if(!$date||$date->format('Y-m-d')!==$from||!ctype_digit($days)||(int)$days<1||(int)$days>365)return;
 update_post_meta($id,'sk_match_from',$from);update_post_meta($id,'sk_match_days',(int)$days);
});
add_action('admin_menu',function(){
 add_submenu_page('softkom-operations','Partner matching','Partner matching','manage_options','sk-partner-match','softkom_match_page');
});
function softkom_match_page(){
 if(!current_user_can('manage_options'))wp_die('Access denied','',['response'=>403]);
 echo '<div class="wrap"><h1>Delivery partner matching</h1><p>Shortlist vetted partners by exact service name, project budget and estimated delivery date. No assignment or supplier commitment is created.</p><form method="post">';
 wp_nonce_field('sk_match_search');
 echo '<p><label>Service name <input required name="service"></label></p><p><label>Maximum wholesale cost (ZAR excl VAT) <input required name="budget" inputmode="decimal"></label></p><p><label>Required completion date <input required type="date" name="deadline"></label></p>';
 submit_button('Find partners');echo '</form>';
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 check_admin_referer('sk_match_search');
 $read=function($key){return isset($_POST[$key])&&is_string($_POST[$key])?sanitize_text_field(wp_unslash($_POST[$key])):'';};
 $service=$read('service');$deadline=$read('deadline');$budget=function_exists('softkom_ds_parse_cents')?softkom_ds_parse_cents($read('budget')):null;
 $date=DateTimeImmutable::createFromFormat('!Y-m-d',$deadline);
 if(!$service||$budget===null||!$date||$date->format('Y-m-d')!==$deadline||$deadline<current_time('Y-m-d')){echo '<p>Invalid search criteria.</p></div>';return;}
 $matches=[];$page=1;$today=current_time('Y-m-d');
 do{
 $q=new WP_Query(['post_type'=>'softkom_partner','post_status'=>'private','posts_per_page'=>100,'paged'=>$page,'fields'=>'ids','orderby'=>'ID','order'=>'ASC','no_found_rows'=>true,'meta_query'=>[['key'=>'review_status','value'=>'approved'],['key'=>'vetting_verified','value'=>'1'],['key'=>'partner_kind','value'=>'delivery'],['key'=>'sk_service_name','value'=>$service],['key'=>'sk_billing_period','value'=>'project']]]);
 foreach($q->posts as $id){
 $cost=get_post_meta($id,'sk_wholesale_cents',true);$from=get_post_meta($id,'sk_match_from',true);$days=get_post_meta($id,'sk_match_days',true);
 if(!preg_match('/^[0-9]{1,9}$/D',(string)$cost)||(int)$cost>$budget||!ctype_digit((string)$days)||(int)$days<1||(int)$days>365||!get_post_meta($id,'sk_terms_reference',true)||!get_post_meta($id,'sk_service_scope',true))continue;
 $start=DateTimeImmutable::createFromFormat('!Y-m-d',$from);
 if(!$start||$start->format('Y-m-d')!==$from)continue;
 $start=new DateTimeImmutable(max($from,$today));$finish=$start->modify('+'.(int)$days.' days')->format('Y-m-d');
 if($finish>$deadline)continue;
 $matches[]=['id'=>$id,'cost'=>(int)$cost,'finish'=>$finish];
 }
 $page++;
 }while(count($q->posts)===100&&$page<=20);
 usort($matches,function($a,$b){return [$a['cost'],$a['finish'],$a['id']]<=>[$b['cost'],$b['finish'],$b['id']];});
 echo '<h2>Eligible shortlist</h2><p>Confirm capacity, scope and current price directly before assignment. Up to 2,000 matching records scanned.</p><ul>';
 foreach($matches as $m)echo '<li><a href="'.esc_url(get_edit_post_link($m['id'])).'">'.esc_html(get_the_title($m['id'])).'</a> — R '.esc_html(number_format($m['cost']/100,2)).' — estimated completion '.esc_html($m['finish']).'</li>';
 if(!$matches)echo '<li>No eligible matches found.</li>';
 echo '</ul>';
 }
 echo '</div>';
}
