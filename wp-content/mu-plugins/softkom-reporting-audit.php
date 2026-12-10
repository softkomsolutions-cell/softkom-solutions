<?php
/**
 * Plugin Name: Softkom Reporting Audit
 * Description: Administrator-only daily commercial SEO audit. No external paid services.
 */
if (!defined('ABSPATH')) exit;
function skra_audit(){
 if(get_transient('skra_lock')) return;
 set_transient('skra_lock',1,600);
 try {
 $base='https://softkomsolutions.com/';
 $rows=[];$expected=[];$actual=[];$sitemap='Unverified';
 if(!function_exists('softkom_search_money_slugs')) return;
 foreach(softkom_search_money_slugs() as $slug) $expected[]=$base.$slug.'/';
 $res=wp_safe_remote_get($base.'softkom-sitemap.xml',['timeout'=>8,'redirection'=>0,'limit_response_size'=>262144]);
 if(!is_wp_error($res)&&wp_remote_retrieve_response_code($res)===200&&function_exists('simplexml_load_string')){
 $xml=@simplexml_load_string(wp_remote_retrieve_body($res),'SimpleXMLElement',LIBXML_NONET);
 if($xml!==false){foreach($xml->url as $u) $actual[]=(string)$u->loc;
 $sitemap=count($actual)===count($expected)&&!array_diff($expected,$actual)&&!array_diff($actual,$expected)?'Pass':'Mismatch';}
 }
 foreach($expected as $url){
 $r=['url'=>$url,'http'=>'Unverified','final'=>'Unverified','title'=>'Unverified','description'=>'Unverified','canonical'=>'Unverified','robots'=>'Unverified','header'=>'Unverified','result'=>'Unverified'];
 $res=wp_safe_remote_get($url,['timeout'=>8,'redirection'=>0,'limit_response_size'=>2097152]);
 if(!is_wp_error($res)){
 $r['http']=wp_remote_retrieve_response_code($res);
 $r['header']=(string)wp_remote_retrieve_header($res,'x-robots-tag');
 if($r['http']===200){
 $r['final']=$url;
 $body=wp_remote_retrieve_body($res);
 if(class_exists('DOMDocument')&&preg_match('~<head\\b[^>]*>(.*?)</head>~is',$body,$m)){
 $doc=new DOMDocument();@$doc->loadHTML('<html><head>'.$m[1].'</head><body></body></html>',LIBXML_NONET);
 $xp=new DOMXPath($doc);
 $titles=$xp->query('//head/title');
 $descs=$xp->query('//head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
 $cans=$xp->query('//head/link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="canonical"]');
 $robots=$xp->query('//head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="robots" or translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="googlebot"]');
 $r['title']=$titles->length===1?trim($titles->item(0)->textContent):'Count: '.$titles->length;
 $r['description']=$descs->length===1?trim($descs->item(0)->getAttribute('content')):'Count: '.$descs->length;
 $r['canonical']=$cans->length===1?$cans->item(0)->getAttribute('href'):'Count: '.$cans->length;
 $rr=[];foreach($robots as $node)$rr[]=$node->getAttribute('content');$r['robots']=implode('; ',$rr);
 $r['result']=$titles->length===1&&$descs->length===1&&$cans->length===1&&$r['title']!==''&&$r['description']!==''&&$r['canonical']===$url&&!preg_match('/\\b(noindex|none)\\b/i',$r['robots'].' '.$r['header'])&&!preg_match('/Seewhere|andconnect/i',$r['description'])?'Pass':'Review';
 }
 }else{$r['result']='Review';}
 }
 $rows[]=$r;
 }
 update_option('skra_latest',['time'=>gmdate('c'),'sitemap'=>$sitemap,'rows'=>$rows],false);
 }finally{delete_transient('skra_lock');}
}
add_action('skra_daily','skra_audit');
add_action('admin_init',function(){if(current_user_can('manage_options')&&!wp_next_scheduled('skra_daily'))wp_schedule_event(time()+60,'daily','skra_daily');});
add_action('admin_menu',function(){add_management_page('Softkom Reporting','Softkom Reporting','manage_options','softkom-reporting','skra_screen');});
function skra_screen(){
 if(!current_user_can('manage_options'))wp_die('Access denied');
 $data=get_option('skra_latest',[]);
 echo '<div class="wrap"><h1>Softkom Reporting</h1><p>Google Search Console, GA4, Calendly and qualified CRM leads: not connected; figures unavailable.</p>';
 echo '<p>Last audit (UTC): '.esc_html($data['time']??'Awaiting first scheduled run').'</p><p>Sitemap: '.esc_html($data['sitemap']??'Unverified').'</p>';
 echo '<table class="widefat striped"><thead><tr>';
 foreach(['URL','HTTP','Final URL','Title','Description','Canonical','Robots','X-Robots-Tag','Result'] as $h)echo '<th>'.esc_html($h).'</th>';
 echo '</tr></thead><tbody>';
 foreach($data['rows']??[] as $r){echo '<tr>';foreach($r as $v)echo '<td style="overflow-wrap:anywhere">'.esc_html($v===''?'None detected':(string)$v).'</td>';echo '</tr>';}
 echo '</tbody></table></div>';
}
