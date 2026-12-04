<?php
/**
 * Plugin Name: Softkom Operations Workspace
 */
defined('ABSPATH') || exit;
add_action('admin_menu',function(){
 add_menu_page('Softkom Operations','Softkom Operations','manage_options','softkom-operations','softkom_operations_page','dashicons-chart-area',3);
});
function softkom_operations_page(){
 if(!current_user_can('manage_options')) wp_die('Access denied','',['response'=>403]);
 $modules=[
 'softkom_service'=>['Service catalogue','publish'],
 'softkom_partner'=>['Partner network','private'],
 'softkom_order'=>['Quotes and orders','private'],
 'softkom_delivery'=>['Delivery projects','private'],
 'softkom_lead'=>['Sales pipeline','private'],
 'softkom_contract'=>['Recurring contracts','private']
 ];
 echo '<div class="wrap"><h1>Softkom Operations</h1><p>Manage sales, service offerings, partner delivery and commercial operations.</p><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px">';
 foreach($modules as $type=>$config){
 if(!post_type_exists($type))continue;
 $counts=wp_count_posts($type);
 $count=(int)($counts->{$config[1]}??0);
 echo '<section style="background:white;border:1px solid #c3c4c7;padding:20px;border-radius:8px"><h2>'.esc_html($config[0]).'</h2><p style="font-size:28px">'.esc_html((string)$count).'</p><p>'.esc_html($config[1]==='publish'?'Published records':'Private records').'</p><a class="button" href="'.esc_url(admin_url('edit.php?post_type='.$type)).'">Manage</a></section>';
 }
 if(post_type_exists('softkom_contract'))echo '<section style="background:white;border:1px solid #c3c4c7;padding:20px;border-radius:8px"><h2>Recurring revenue</h2><a class="button" href="'.esc_url(admin_url('edit.php?post_type=softkom_contract&page=sk-rc-report')).'">Revenue and renewals</a></section>';
 echo '</div><h2>Commercial tools</h2><p><a class="button" href="'.esc_url(admin_url('admin.php?page=softkom-ds-pricing')).'">Calculate project economics</a></p><h2>Order pipeline</h2>';
 if(post_type_exists('softkom_order')){
 $states=array_fill_keys(['draft','issued','accepted','funded','allocated','delivered','closed','cancelled'],0);
 $page=1;
 do{
 $q=new WP_Query(['post_type'=>'softkom_order','post_status'=>'private','posts_per_page'=>100,'paged'=>$page,'orderby'=>'ID','order'=>'ASC','fields'=>'ids','no_found_rows'=>true]);
 foreach($q->posts as $id){$terms=get_post_meta($id,'sk_order_terms',true);$state=is_array($terms)?($terms['state']??'draft'):'draft';if(isset($states[$state]))$states[$state]++;}
 $page++;
 }while(count($q->posts)===100 && $page<=20);
 echo '<p>Private orders scanned: up to 2,000 records.</p><table class="widefat striped"><thead><tr><th>Stage</th><th>Orders</th></tr></thead><tbody>';
 foreach($states as $state=>$count)echo '<tr><td>'.esc_html(ucfirst($state)).'</td><td>'.esc_html((string)$count).'</td></tr>';
 echo '</tbody></table>';
 }
 echo '<p>Order stages are administrator attestations, not verified payment or delivery events.</p></div>';
}
