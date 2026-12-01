<?php
/**
 * Plugin Name: Softkom Commercial Orders
 */
defined('ABSPATH') || exit;
add_action('init',function(){
 register_post_type('softkom_order',[
 'labels'=>['name'=>'Quotes and orders','singular_name'=>'Quote or order'],
 'public'=>false,'show_ui'=>true,'show_in_rest'=>false,'publicly_queryable'=>false,'exclude_from_search'=>true,
 'supports'=>['title'],'map_meta_cap'=>false,
 'capabilities'=>array_fill_keys(['edit_post','read_post','delete_post','edit_posts','edit_others_posts','publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts','delete_others_posts','edit_private_posts','edit_published_posts','create_posts'],'manage_options')]);
});
add_filter('wp_insert_post_data',function($data){
 if($data['post_type']==='softkom_order' && in_array($data['post_status'],['publish','future'],true)) $data['post_status']='private';
 return $data;
});
function softkom_order_fields(){
 return ['customer_user'=>'Customer WordPress user ID','customer'=>'Customer reference','scope'=>'Agreed scope','price'=>'Customer price excl VAT','cost'=>'Partner cost excl VAT','commission'=>'Referral commission','other'=>'Other direct costs','deposit'=>'Required deposit excl VAT'];
}
add_action('add_meta_boxes_softkom_order',function(){
 add_meta_box('sk_order_terms','Commercial terms',function($post){
 wp_nonce_field('sk_order_save','sk_order_nonce');
 $terms=get_post_meta($post->ID,'sk_order_terms',true);
 $terms=is_array($terms)?$terms:[];
 $state=$terms['state']??'draft';
 echo '<p>Current commercial state: <strong>'.esc_html($state).'</strong></p>';
 foreach(softkom_order_fields() as $key=>$label){
 echo '<p><label>'.esc_html($label).'<br><input class="widefat" name="sk_order['.esc_attr($key).']" value="'.esc_attr($terms[$key]??'').'" '.($state!=='draft'?'readonly':'').'></label></p>';
 }
 echo '<p><label>Delivery project ID <input name="sk_order_project" inputmode="numeric" value="'.esc_attr($terms['project']??'').'"></label></p>';
 echo '<p><label>Action <select name="sk_order_action"><option value="keep">Save without transition</option>';
 $actions=['draft'=>['issued','cancelled'],'issued'=>['accepted','cancelled'],'accepted'=>['funded','cancelled'],'funded'=>['allocated'],'allocated'=>['delivered'],'delivered'=>['closed']];
 foreach($actions[$state]??[] as $next) echo '<option value="'.esc_attr($next).'">'.esc_html($next).'</option>';
 echo '</select></label></p><p><label>Evidence reference for transition <input class="widefat" name="sk_order_evidence"></label></p><p>Funding requires manual bank reconciliation; amounts must exclude VAT consistently with the quotation. Accepted terms are locked after issue.</p>'; if($state==='accepted')echo '<p><label>Reconciled EFT amount excluding VAT (ZAR) <input name="sk_order_received" inputmode="decimal"></label></p>'; if(isset($terms['funding']['received_cents']))echo '<p>Recorded funding: R '.esc_html(number_format($terms['funding']['received_cents']/100,2)).' excluding VAT.</p>';
 },'softkom_order');
});
add_action('save_post_softkom_order',function($id){
 if(wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!isset($_POST['sk_order_nonce'])||!is_string($_POST['sk_order_nonce'])||!wp_verify_nonce(wp_unslash($_POST['sk_order_nonce']),'sk_order_save')) return;
 $old=get_post_meta($id,'sk_order_terms',true);$old=is_array($old)?$old:[];
 $state=$old['state']??'draft';$terms=$old;
 $raw=isset($_POST['sk_order'])&&is_array($_POST['sk_order'])?wp_unslash($_POST['sk_order']):[];
 if($state==='draft'){
 foreach(softkom_order_fields() as $key=>$label){
 if(!isset($raw[$key])||!is_string($raw[$key])) return;
 $terms[$key]=sanitize_text_field($raw[$key]);
 }
 }
 $action=isset($_POST['sk_order_action'])&&is_string($_POST['sk_order_action'])?sanitize_key(wp_unslash($_POST['sk_order_action'])):'keep';
 $evidence=isset($_POST['sk_order_evidence'])&&is_string($_POST['sk_order_evidence'])?sanitize_text_field(wp_unslash($_POST['sk_order_evidence'])):'';
 $allowed=['draft'=>['issued','cancelled'],'issued'=>['accepted','cancelled'],'accepted'=>['funded','cancelled'],'funded'=>['allocated'],'allocated'=>['delivered'],'delivered'=>['closed']];
 if($action!=='keep'&&(!in_array($action,$allowed[$state]??[],true)||$evidence==='')) return;
 if($action==='issued'){
 if(!function_exists('softkom_ds_parse_cents')||empty($terms['customer'])||empty($terms['scope'])) return;
 $uid=$terms['customer_user']??'';
 if(!ctype_digit($uid)||!($user=get_user_by('id',(int)$uid))||array_values($user->roles)!==['subscriber'])return;
 $money=[];foreach(['price','cost','commission','other','deposit'] as $key){$money[$key]=softkom_ds_parse_cents($terms[$key]);if($money[$key]===null)return;}
 if($money['price']<=0||$money['deposit']>$money['price']||$money['price']<=$money['cost']+$money['commission']+$money['other'])return;
 }
 if($action==='funded'){
 if(!function_exists('softkom_ds_parse_cents'))return;
 $received=isset($_POST['sk_order_received'])&&is_string($_POST['sk_order_received'])?softkom_ds_parse_cents(wp_unslash($_POST['sk_order_received'])):null;
 $required=softkom_ds_parse_cents($terms['deposit']??'');
 $price=softkom_ds_parse_cents($terms['price']??'');
 if($received===null||$required===null||$price===null||$received<$required||$received<=0||$received>$price)return;
 $terms['funding']=['received_cents'=>$received,'reference'=>$evidence,'verified_by'=>get_current_user_id(),'verified_at'=>current_time('mysql',true),'basis'=>'manual_bank_reconciliation_excl_vat'];
 }
 if($action==='allocated'){
 $required=function_exists('softkom_ds_parse_cents')?softkom_ds_parse_cents($terms['deposit']??''):null;
 if($required===null||empty($old['funding']['reference'])||!isset($old['funding']['received_cents'])||!is_int($old['funding']['received_cents'])||$old['funding']['received_cents']<max(1,$required))return;
 }
 if(in_array($action,['allocated','delivered','closed'],true)){
 $project=$action==='allocated'?(isset($_POST['sk_order_project'])&&is_string($_POST['sk_order_project'])?absint($_POST['sk_order_project']):0):(int)($old['project']??0);
 if(!$project||get_post_type($project)!=='softkom_delivery'||get_post_status($project)!=='private')return;
 $partner=(int)get_post_meta($project,'sk_partner_id',true);
 if(!$partner||get_post_type($partner)!=='softkom_partner'||get_post_status($partner)!=='private')return;
 if($action==='allocated'&&(get_post_meta($partner,'review_status',true)!=='approved'||get_post_meta($partner,'vetting_verified',true)!=='1'||get_post_meta($partner,'partner_kind',true)!=='delivery'))return;
 if((string)get_post_meta($project,'sk_client_reference',true)!==(string)$terms['customer']||(string)get_post_meta($project,'sk_scope',true)!==(string)$terms['scope'])return;
 $status=get_post_meta($project,'sk_delivery_status',true);
 if($action==='allocated'&&!in_array($status,['allocated','in_progress'],true))return;
 if($action!=='allocated'&&($status!=='accepted'||get_post_meta($project,'sk_qa',true)!=='1'))return;
 if($action==='closed'){
 if(!get_post_meta($project,'sk_fin_reference',true)||!function_exists('softkom_ds_parse_cents'))return;
 $expected=softkom_ds_parse_cents($terms['price']);
 $ledger=[];
 foreach(['receipts','refunds','delivery_cost','commission','supplier_paid','commission_paid'] as $key){
 $value=get_post_meta($project,'sk_fin_'.$key,true);
 if(!is_string($value)||!preg_match('/^[0-9]{1,12}$/D',$value))return;
 $ledger[$key]=(int)$value;
 }
 if($expected===null||$ledger['receipts']-$ledger['refunds']!==$expected||$ledger['supplier_paid']!==$ledger['delivery_cost']||$ledger['commission_paid']!==$ledger['commission'])return;
 }
 $terms['project']=$project;
 }
 $terms['state']=$action==='keep'?$state:$action;
 if($action!=='keep'){
 $history=isset($old['history'])&&is_array($old['history'])?$old['history']:[];
 $history[]=['from'=>$state,'to'=>$action,'evidence'=>$evidence,'actor'=>get_current_user_id(),'at'=>current_time('mysql',true)];
 $terms['history']=$history;
 }
 if($old) update_post_meta($id,'sk_order_terms',$terms,$old);
 else add_post_meta($id,'sk_order_terms',$terms,true);
});

function softkom_order_customer_access($id,$terms){
 return is_user_logged_in() && get_post_type($id)==='softkom_order' && get_post_status($id)==='private' && is_array($terms) && (int)($terms['customer_user']??0)===get_current_user_id() && array_values(wp_get_current_user()->roles)===['subscriber'];
}
add_action('admin_post_softkom_quote_view',function(){
 nocache_headers();
 header('Cache-Control: private, no-store, max-age=0');
 if(($_SERVER['REQUEST_METHOD']??'')!=='GET')wp_die('Method not allowed','',['response'=>405]);
 $id=isset($_GET['id'])&&is_string($_GET['id'])?absint($_GET['id']):0;
 $terms=get_post_meta($id,'sk_order_terms',true);
 if(!softkom_order_customer_access($id,$terms)||!in_array($terms['state']??'',['issued','accepted','funded','allocated','delivered','closed'],true))wp_die('Quote unavailable','',['response'=>404]);
 echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Softkom quotation</title></head><body><main style="max-width:720px;margin:40px auto;padding:20px;font-family:system-ui"><h1>Softkom quotation #'.esc_html((string)$id).'</h1>';
 foreach(['scope'=>'Scope','price'=>'Price (ZAR excl VAT)','deposit'=>'Deposit (ZAR excl VAT)','state'=>'Status'] as $key=>$label)echo '<p><strong>'.esc_html($label).':</strong> '.esc_html($terms[$key]??'').'</p>';
 if($terms['state']==='issued'){
 echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="softkom_quote_accept"><input type="hidden" name="id" value="'.esc_attr((string)$id).'">';
 wp_nonce_field('softkom_quote_accept_'.$id.'_'.hash('sha256',serialize($terms)));
 echo '<label><input type="checkbox" name="agree" value="1" required> I accept the displayed scope, price and deposit requirement.</label><p><button type="submit">Accept quotation</button></p></form>';
 }
 if(function_exists('sk_doc_links'))echo '<section><h2>Your documents</h2>'.sk_doc_links($id).'</section>';
 echo '<p><a href="'.esc_url(admin_url('admin-post.php?action=softkom_customer_view')).'">Return to customer workspace</a></p>';
 echo '</main></body></html>';exit;
});
add_action('admin_post_softkom_quote_accept',function(){
 nocache_headers();
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_die('Method not allowed','',['response'=>405]);
 $id=isset($_POST['id'])&&is_string($_POST['id'])?absint($_POST['id']):0;
 $old=get_post_meta($id,'sk_order_terms',true);
 if(!softkom_order_customer_access($id,$old)||($old['state']??'')!=='issued')wp_die('Quote unavailable','',['response'=>404]);
 check_admin_referer('softkom_quote_accept_'.$id.'_'.hash('sha256',serialize($old)));
 if(($_POST['agree']??'')!=='1')wp_die('Acceptance required','',['response'=>400]);
 $new=$old;$new['state']='accepted';
 $new['history'][]=['from'=>'issued','to'=>'accepted','evidence'=>'Authenticated customer acceptance','actor'=>get_current_user_id(),'at'=>current_time('mysql',true)];
 if(!update_post_meta($id,'sk_order_terms',$new,$old))wp_die('Quote changed; reload and review','',['response'=>409]);
 wp_safe_redirect(add_query_arg(['action'=>'softkom_quote_view','id'=>$id],admin_url('admin-post.php')));exit;
});
