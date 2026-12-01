<?php
/**
 * Plugin Name: Softkom Delivery Milestones
 */
defined('ABSPATH') || exit;
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_milestones','Delivery milestones',function ($post) {
        wp_nonce_field('softkom_milestones_save','softkom_milestones_nonce');
        $rows=get_post_meta($post->ID,'_softkom_milestones',true);
        $rows=is_array($rows)?$rows:array();
        echo '<table class="widefat"><thead><tr><th>Milestone</th><th>Deadline</th><th>Status</th><th>Evidence</th></tr></thead><tbody>';
        foreach ($rows as $key=>$row) {
            echo '<tr><td>'.esc_html($row['title']).'</td><td>'.esc_html($row['due']).'</td><td>'.esc_html($row['status']).'</td><td>'.esc_html($row['evidence']).'</td></tr>';
        }
        echo '</tbody></table><p><label>New milestone title <input class="widefat" name="skm_title"></label></p><p><label>Deadline <input type="date" name="skm_due"></label></p>';
        echo '<p><label>Update milestone <select name="skm_id"><option value="">None</option>';
        foreach ($rows as $key=>$row) echo '<option value="'.esc_attr($key).'">'.esc_html($row['title'].' — '.$row['status']).'</option>';
        echo '</select></label> <label>Action <select name="skm_action"><option value="">None</option><option value="submit">Submit for review</option><option value="approve">Approve</option><option value="revise">Request revision</option></select></label></p>';
        echo '<p><label>Evidence or review notes <textarea class="widefat" name="skm_evidence"></textarea></label></p>';
        $key='skm_error_'.get_current_user_id().'_'.$post->ID;
        if ($error=get_transient($key)) { echo '<p class="notice notice-error">'.esc_html($error).'</p>'; delete_transient($key); }
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_milestones_nonce'])||!is_string($_POST['softkom_milestones_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_milestones_nonce'])),'softkom_milestones_save')) return;
    $get=function($key) { return isset($_POST[$key])&&is_string($_POST[$key])?sanitize_textarea_field(wp_unslash($_POST[$key])):''; };
    $fail=function($message) use ($id) { set_transient('skm_error_'.get_current_user_id().'_'.$id,$message,120); };
    $old=get_post_meta($id,'_softkom_milestones',true);
    $rows=is_array($old)?$old:array();
    $title=$get('skm_title'); $key=$get('skm_id'); $action=$get('skm_action'); $evidence=$get('skm_evidence');
    if ($title===''&&$action==='') return;
    if (get_post_meta($id,'_softkom_workflow_state',true)==='completed') { $fail('Completed project milestones are locked.'); return; }
    if ($title!==''&&$action!=='') { $fail('Add or update one milestone at a time.'); return; }
    if ($title!=='') {
        $due=$get('skm_due'); $date=DateTimeImmutable::createFromFormat('!Y-m-d',$due);
        if (!$date||$date->format('Y-m-d')!==$due||count($rows)>=200) { $fail('Valid deadline required; maximum 200 milestones.'); return; }
        $key=wp_generate_uuid4();
        $rows[$key]=array('title'=>$title,'due'=>$due,'status'=>'planned','evidence'=>'');
    } else {
        if (!isset($rows[$key])||trim($evidence)==='') { $fail('Select a milestone and provide evidence.'); return; }
        $transitions=array('planned'=>array('submit'=>'review'),'revision'=>array('submit'=>'review'),'review'=>array('approve'=>'approved','revise'=>'revision'));
        $next=$transitions[$rows[$key]['status']][$action] ?? '';
        if (!$next) { $fail('Invalid milestone transition.'); return; }
        $rows[$key]['status']=$next; $rows[$key]['evidence']=$evidence;
    }
    $changed=$old===''?add_post_meta($id,'_softkom_milestones',$rows,true):update_post_meta($id,'_softkom_milestones',$rows,$old);
    if (!$changed) { $fail('Could not save milestone; refresh and retry.'); return; }
    add_post_meta($id,'_softkom_milestone_event',array('milestone'=>$key,'record'=>$rows[$key],'at'=>gmdate('c'),'by'=>get_current_user_id()));
},35);
