<?php
/**
 * Plugin Name: Softkom Private Documents
 */
defined('ABSPATH') || exit;
add_action('add_meta_boxes_softkom_order',function(){
 add_meta_box('sk_private_docs','Private order documents',function($post){
 if(!current_user_can('manage_options'))return;
 echo '<p>Upload a PDF for this customer (maximum 2 MB). Stored privately in the database, not the media library.</p>';
 $url=admin_url('admin-post.php');
 echo '<p><a href="'.esc_url(add_query_arg(['action'=>'sk_doc_manage','id'=>$post->ID],$url)).'">Manage documents</a></p>';
 },'softkom_order','side');
});
function sk_doc_order($id){
 return get_post_type($id)==='softkom_order'&&get_post_status($id)==='private';
}
add_action('admin_post_sk_doc_manage',function(){
 if(!current_user_can('manage_options'))wp_die('Forbidden','',['response'=>403]);
 nocache_headers();
 $id=isset($_REQUEST['id'])&&is_string($_REQUEST['id'])?absint($_REQUEST['id']):0;
 if(!sk_doc_order($id))wp_die('Not found','',['response'=>404]);
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 check_admin_referer('sk_doc_'.$id);
 $f=$_FILES['document']??null;
 if(!is_array($f)||!isset($f['tmp_name'],$f['name'],$f['size'])||!is_string($f['tmp_name'])||!is_string($f['name'])||!is_int($f['size'])||($f['error']??1)!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name'])||$f['size']>2097152||$f['size']<5)wp_die('Invalid upload');
 $data=file_get_contents($f['tmp_name'],false,null,0,2097153);
 if(!is_string($data)||strlen($data)>2097152||substr($data,0,5)!=='%PDF-')wp_die('PDF required');
 if(count(get_post_meta($id,'sk_private_document'))>=10)wp_die('Document limit reached');
 if(!add_post_meta($id,'sk_private_document',['id'=>wp_generate_uuid4(),'name'=>sanitize_file_name($f['name']),'data'=>base64_encode($data),'actor'=>get_current_user_id(),'at'=>current_time('mysql',true)]))wp_die('Storage failed');
 wp_safe_redirect(add_query_arg(['action'=>'sk_doc_manage','id'=>$id],admin_url('admin-post.php')));exit;
 }
 echo '<h1>Private order documents</h1><form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="sk_doc_manage"><input type="hidden" name="id" value="'.esc_attr($id).'">';
 wp_nonce_field('sk_doc_'.$id);
 echo '<input type="file" name="document" accept="application/pdf" required><button>Upload PDF</button></form>';
 echo sk_doc_links($id);exit;
});
function sk_doc_links($id){
 $html='<ul>';
 foreach(get_post_meta($id,'sk_private_document') as $doc){
 if(!is_array($doc)||empty($doc['id']))continue;
 $html.='<li><a href="'.esc_url(add_query_arg(['action'=>'sk_doc_download','id'=>$id,'doc'=>$doc['id']],admin_url('admin-post.php'))).'">'.esc_html($doc['name']).'</a></li>';
 }
 return $html.'</ul>';
}
add_action('admin_post_sk_doc_download',function(){
 nocache_headers();header('Cache-Control: private, no-store, max-age=0');
 $id=isset($_GET['id'])&&is_string($_GET['id'])?absint($_GET['id']):0;
 $key=isset($_GET['doc'])&&is_string($_GET['doc'])?sanitize_text_field(wp_unslash($_GET['doc'])):'';
 $terms=get_post_meta($id,'sk_order_terms',true);
 if(!sk_doc_order($id)||(!current_user_can('manage_options')&&(!function_exists('softkom_order_customer_access')||!softkom_order_customer_access($id,$terms)||!in_array($terms['state']??'',['issued','accepted','funded','allocated','delivered','closed'],true))))wp_die('Not found','',['response'=>404]);
 foreach(get_post_meta($id,'sk_private_document') as $doc){
 if(!is_array($doc)||($doc['id']??'')!==$key)continue;
 $data=base64_decode($doc['data'],true);if($data===false)break;
 header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');header('Content-Disposition: attachment; filename="document.pdf"');echo $data;exit;
 }
 wp_die('Not found','',['response'=>404]);
});
