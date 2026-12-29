<?php
/**
 * Isolated strategy-call notification regression. No WordPress DB, actual
 * network, or SMTP. Run PHP CLI from repository root.
 */
define('ABSPATH', __DIR__);
final class JsonResponse extends RuntimeException {
	public $data; public $success; public $http;
	function __construct($success,$data,$http=200){$this->success=$success;$this->data=$data;$this->http=$http;parent::__construct('response');}
}
function add_action(...$args){}
function check_ajax_referer($action,$field){if($action!=='softkom_public_conversion'||$field!=='nonce')throw new RuntimeException('nonce');}
function sanitize_email($value){return filter_var((string)$value,FILTER_SANITIZE_EMAIL);}
function is_email($value){return filter_var($value,FILTER_VALIDATE_EMAIL);}
function sanitize_key($value){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$value));}
function sanitize_text_field($value){return trim(strip_tags((string)$value));}
function wp_unslash($value){return $value;}
function current_time($format,$gmt=false){return '2026-12-29 11:00:00';}
function get_posts($args){return ($args['meta_query'][0]['value']??'')==='test@example.invalid'?[47]:[];}
function get_post_type($id){return $id===47?'softkom_lead':false;}
function get_post_status($id){return $id===47?$GLOBALS['post_status']:false;}
function get_post_meta($id,$key,$single){return $GLOBALS['meta'][$id][$key]??'';}
function update_post_meta($id,$key,$value){if($key===($GLOBALS['failed_key']??''))return false;$GLOBALS['meta'][$id][$key]=$value;return true;}
final class FakeWpdb {
	public $options='wp_options';
	function prepare($sql,...$args){return [$sql,$args];}
	function query($prepared){
		[$sql,$args]=$prepared;[$key,$token]=$args;
		if(str_starts_with($sql,'INSERT IGNORE')){
			if(isset($GLOBALS['options'][$key]))return 0;
			$GLOBALS['options'][$key]=$token;return 1;
		}
		if(str_starts_with($sql,'DELETE FROM')&&($GLOBALS['options'][$key]??null)===$token){unset($GLOBALS['options'][$key]);return 1;}
		return 0;
	}
}
$GLOBALS['wpdb']=new FakeWpdb();
function wp_generate_uuid4(){return bin2hex(random_bytes(16));}
function softkom_sales_notification_email(){return $GLOBALS['recipient'];}
function admin_url($path){return 'https://example.invalid/wp-admin/'.$path;}
function wp_mail($recipient,$subject,$body){$GLOBALS['mails'][]=[$recipient,$subject,$body];$result=array_shift($GLOBALS['mail_results']);if($result==='throw')throw new RuntimeException('unknown transport');return (bool)$result;}
function wp_next_scheduled($hook,$args){return $GLOBALS['schedule'][$hook.':'.json_encode($args)]??false;}
function wp_schedule_single_event($ts,$hook,$args){if($GLOBALS['schedule_failure']??false)return false;$GLOBALS['schedule'][$hook.':'.json_encode($args)]=$ts;return true;}
function wp_send_json_success($data){throw new JsonResponse(true,$data);}
function wp_send_json_error($data,$status){throw new JsonResponse(false,$data,$status);}
require __DIR__.'/../wp-content/mu-plugins/softkom-strategy-request.php';
function reset_fixture($results=[true],$recipient='sales@example.invalid'){
	$GLOBALS['meta']=[47=>['_softkom_email'=>'test@example.invalid','_softkom_company'=>'Synthetic QA']];
	$GLOBALS['options']=[];$GLOBALS['schedule']=[];$GLOBALS['mails']=[];$GLOBALS['mail_results']=$results;$GLOBALS['recipient']=$recipient;$GLOBALS['post_status']='private';$GLOBALS['failed_key']='';$GLOBALS['schedule_failure']=false;
	$_POST=['email'=>'test@example.invalid','industry'=>'softkom','nonce'=>'fixture'];
}
function submit(){try{softkom_strategy_request_submit();}catch(JsonResponse $r){return $r;}throw new RuntimeException('missing response');}
function state(){return get_post_meta(47,'_softkom_strategy_request_notification',true);}
function due(){update_post_meta(47,'_softkom_strategy_notification_last_attempt',time()-301);$GLOBALS['schedule']=[];}
function check($label,$condition){if(!$condition){echo "FAIL: $label\n";$GLOBALS['failed']++;}else{echo "PASS: $label\n";$GLOBALS['passed']++;}}
$GLOBALS['passed']=0;$GLOBALS['failed']=0;
reset_fixture();
$a=submit();$b=submit();
check('First request records intent and accepts one alert',$a->success&&$a->data['recorded']&&$a->data['notification_sent']&&state()==='sent'&&count($GLOBALS['mails'])===1);
check('Dedicated sales recipient and subject',$GLOBALS['mails'][0][0]==='sales@example.invalid'&&str_starts_with($GLOBALS['mails'][0][1],'[Softkom Strategy Call]'));
check('Repeat does not duplicate accepted mail',$b->data['already_requested']&&$b->data['notification_sent']&&count($GLOBALS['mails'])===1);
check('Lock released after acceptance',count($GLOBALS['options'])===0);
reset_fixture([false,true]);
$a=submit();$b=submit();
check('Failure reports truthful status, retains recorded intent',$a->data['recorded']&&!$a->data['notification_sent']&&$a->data['notification_state']==='failed');
check('Failed request queues one retry, rapid repeat does not resend',count($GLOBALS['schedule'])===1&&count($GLOBALS['mails'])===1&&!$b->data['notification_sent']);
due();softkom_strategy_request_retry(47);softkom_strategy_request_retry(47);
check('Scheduled retry attempts exactly once and later repeats skip',state()==='sent'&&count($GLOBALS['mails'])===2);
reset_fixture([false,false,false,true]);submit();due();softkom_strategy_request_retry(47);due();softkom_strategy_request_retry(47);due();softkom_strategy_request_retry(47);
check('Retry ceiling three attempts, no further event',state()==='failed'&&count($GLOBALS['mails'])===3&&count($GLOBALS['schedule'])===0);
reset_fixture([true],'invalid');$a=submit();
check('Invalid dedicated address never claims notification or sends',$a->data['notification_state']==='failed'&&!$a->data['notification_sent']&&count($GLOBALS['mails'])===0);
$GLOBALS['recipient']='sales@example.invalid';due();$b=submit();
check('Explicit failure can retry via normal CTA after cooldown',$b->data['notification_sent']&&count($GLOBALS['mails'])===1);
reset_fixture();
update_post_meta(47,'_softkom_strategy_call_requested','yes');$a=submit();
check('Legacy unknown request never blindly resends',$a->data['notification_state']==='unknown'&&!$a->data['notification_sent']&&count($GLOBALS['mails'])===0);
reset_fixture(['throw',true]);$a=submit();due();$b=submit();
check('Ambiguous transport exception is not retried',state()==='unknown'&&!$a->data['notification_sent']&&!$b->data['notification_sent']&&count($GLOBALS['mails'])===1&&count($GLOBALS['schedule'])===0);
reset_fixture();$GLOBALS['options']['softkom_strategy_request_lock_47']='1';$a=submit();
check('Concurrent initial request returns retryable conflict no mail',!$a->success&&$a->http===409&&count($GLOBALS['mails'])===0);
update_post_meta(47,'_softkom_strategy_call_requested','yes');update_post_meta(47,'_softkom_strategy_request_notification','sending');$a=submit();
check('In-flight duplicate acknowledges prior record but not delivery',$a->success&&$a->data['recorded']&&!$a->data['notification_sent']&&count($GLOBALS['mails'])===0);
reset_fixture();$_POST['email']='invalid';$a=submit();check('Invalid address rejected',!$a->success&&$a->http===400&&count($GLOBALS['mails'])===0);
$_POST['email']='missing@example.invalid';$a=submit();check('Nonexistent lead rejected',!$a->success&&$a->http===404&&count($GLOBALS['mails'])===0);
reset_fixture([false,true]);submit();due();$GLOBALS['post_status']='trash';softkom_strategy_request_retry(47);
check('Deleted or trashed lead is not retried',count($GLOBALS['mails'])===1);
reset_fixture();$GLOBALS['failed_key']='_softkom_strategy_notification_attempts';$a=submit();
check('Failed persistence blocks sending safely',$a->data['notification_state']==='unknown'&&count($GLOBALS['mails'])===0);
reset_fixture([false]);$GLOBALS['schedule_failure']=true;$a=submit();
$events=array_column(get_post_meta(47,'_softkom_pipeline_history',true),'event');
check('Scheduler failure remains visible in activity',in_array('strategy_request_retry_schedule_failed',$events,true)&&!$a->data['notification_sent']);
reset_fixture();$token=softkom_strategy_request_lock(47);$other=softkom_strategy_request_lock(47);
softkom_strategy_request_unlock(47,'wrong-token');
check('Atomic lock rejects contention and foreign release',$token!==''&&$other===''&&($GLOBALS['options']['softkom_strategy_request_lock_47']??'')===$token);
softkom_strategy_request_unlock(47,$token);
check('Owner token releases lock',count($GLOBALS['options'])===0);
echo "RESULT: {$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
if($GLOBALS['failed'])exit(1);
