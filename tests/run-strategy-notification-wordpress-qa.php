<?php
/**
 * Runtime integration fixture for an ISOLATED, disposable WordPress install.
 * Require from a Playground runPHP step with the two MU plugins installed.
 * Never run against production or copied customer data. Intercepts all wp_mail.
 */
if ( ! defined( 'SOFTKOM_STRATEGY_ISOLATED_QA' ) || true !== SOFTKOM_STRATEGY_ISOLATED_QA ) {
	throw new RuntimeException('Refusing to run outside isolated QA fixture.');
}
require_once '/wordpress/wp-load.php';
if ( ! function_exists( 'softkom_strategy_request_submit' ) || ! function_exists( 'softkom_sales_notification_email' ) ) {
	throw new RuntimeException('Required MU plugins not loaded.');
}
register_post_type('softkom_lead', array('public'=>false,'show_ui'=>true));
add_filter('softkom_sales_notification_email', function(){return 'sink@example.invalid';});
$GLOBALS['qa_mails']=array();
$GLOBALS['qa_results']=array();
add_filter('pre_wp_mail', function($pre, $atts){
	$GLOBALS['qa_mails'][]=$atts;
	$result=array_shift($GLOBALS['qa_results']);
	if('throw'===$result)throw new RuntimeException('synthetic transport exception');
	return (bool)$result;
},PHP_INT_MAX,2);
class SoftkomQaDie extends RuntimeException {}
add_filter('wp_doing_ajax','__return_true');
add_filter('wp_die_ajax_handler',function(){return function(){throw new SoftkomQaDie();};});
$checks=array();
function qa_check($name,$pass){global $checks;$checks[]=array('name'=>$name,'pass'=>(bool)$pass);}
function qa_lead($suffix){
	$email='qa-'.$suffix.'@example.invalid';
	$id=wp_insert_post(array('post_type'=>'softkom_lead','post_status'=>'private','post_title'=>'Synthetic isolated QA '.$suffix,'meta_input'=>array('_softkom_email'=>$email,'_softkom_company'=>'Synthetic QA')),true);
	if(is_wp_error($id))throw new RuntimeException($id->get_error_message());
	return array($id,$email);
}
function qa_submit($email){
	$_POST=array('email'=>$email,'industry'=>'softkom','nonce'=>wp_create_nonce('softkom_public_conversion'));
	$_REQUEST=$_POST;
	ob_start();
	try{do_action('wp_ajax_nopriv_softkom_strategy_request');}
	catch(SoftkomQaDie $e){}
	$out=ob_get_clean();$result=json_decode($out,true);
	if(!is_array($result))throw new RuntimeException('Invalid AJAX JSON: '.substr($out,0,300));
	return $result;
}
function qa_state($id){return get_post_meta($id,'_softkom_strategy_request_notification',true);}
function qa_due($id){
	update_post_meta($id,'_softkom_strategy_notification_last_attempt',time()-301);
	$when=wp_next_scheduled('softkom_strategy_request_retry',array($id));
	if($when)wp_unschedule_event($when,'softkom_strategy_request_retry',array($id));
}
list($id,$email)=qa_lead('success');
$GLOBALS['qa_results']=array(true);
$a=qa_submit($email);$b=qa_submit($email);
qa_check('Real AJAX nonce and lead lookup records request',$a['success']&&$a['data']['recorded']&&get_post_meta($id,'_softkom_strategy_call_requested',true)==='yes');
qa_check('WP mail filter routes to isolated sink',count($GLOBALS['qa_mails'])===1&&$GLOBALS['qa_mails'][0]['to']==='sink@example.invalid');
qa_check('Repeat reports accepted state and prevents duplicate',$b['data']['already_requested']&&$b['data']['notification_sent']&&qa_state($id)==='sent');
$token=softkom_strategy_request_lock($id);$second=softkom_strategy_request_lock($id);softkom_strategy_request_unlock($id,'not-owner');$third=softkom_strategy_request_lock($id);softkom_strategy_request_unlock($id,$token);$new=softkom_strategy_request_lock($id);softkom_strategy_request_unlock($id,$new);
qa_check('Real WP options database unique lock and owner-only release',$token&& !$second && !$third && $new && $new!==$token);
list($id2,$email2)=qa_lead('failure');$GLOBALS['qa_results']=array(false,true);$count=count($GLOBALS['qa_mails']);
$a=qa_submit($email2);$b=qa_submit($email2);
qa_check('False WP mail result is truthful, request preserved',$a['data']['recorded']&&!$a['data']['notification_sent']&&qa_state($id2)==='failed');
qa_check('One real WP-Cron event scheduled, repeat cooldown',wp_next_scheduled('softkom_strategy_request_retry',array($id2))&&count($GLOBALS['qa_mails'])===$count+1&&!$b['data']['notification_sent']);
qa_due($id2);do_action('softkom_strategy_request_retry',$id2);do_action('softkom_strategy_request_retry',$id2);
qa_check('Actual WordPress hook retries once; accepted state remains',qa_state($id2)==='sent'&&count($GLOBALS['qa_mails'])===$count+2);
list($id3,$email3)=qa_lead('unknown');$GLOBALS['qa_results']=array('throw',true);$count=count($GLOBALS['qa_mails']);$a=qa_submit($email3);qa_due($id3);$b=qa_submit($email3);
qa_check('Ambiguous transport result never replayed',qa_state($id3)==='unknown'&&!$b['data']['notification_sent']&&count($GLOBALS['qa_mails'])===$count+1);
list($id4,$email4)=qa_lead('legacy');update_post_meta($id4,'_softkom_strategy_call_requested','yes');$count=count($GLOBALS['qa_mails']);$a=qa_submit($email4);
qa_check('Legacy unknown cannot be wrongly acknowledged or resent',$a['data']['recorded']&&!$a['data']['notification_sent']&&count($GLOBALS['qa_mails'])===$count);
list($id5,$email5)=qa_lead('cap');$GLOBALS['qa_results']=array(false,false,false,true);$count=count($GLOBALS['qa_mails']);qa_submit($email5);qa_due($id5);do_action('softkom_strategy_request_retry',$id5);qa_due($id5);do_action('softkom_strategy_request_retry',$id5);qa_due($id5);do_action('softkom_strategy_request_retry',$id5);
qa_check('Persisted cap limits real retries to three',qa_state($id5)==='failed'&&count($GLOBALS['qa_mails'])===$count+3&&!wp_next_scheduled('softkom_strategy_request_retry',array($id5)));
$payload=array('wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'checks'=>$checks,'passed'=>count(array_filter($checks,function($c){return $c['pass'];})),'failed'=>count(array_filter($checks,function($c){return !$c['pass'];})));
file_put_contents('/results/result-'.get_bloginfo('version').'.json',json_encode($payload,JSON_PRETTY_PRINT));
echo json_encode($payload);
if($payload['failed'])throw new RuntimeException('Runtime tests failed');
