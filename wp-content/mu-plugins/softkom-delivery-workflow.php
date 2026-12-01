<?php
/**
 * Plugin Name: Softkom Delivery Workflow
 */
defined('ABSPATH') || exit;
function softkom_delivery_transitions() {
    return array('planning'=>'allocated','allocated'=>'in_progress','in_progress'=>'quality_review','quality_review'=>'client_review','client_review'=>'completed');
}
add_action('add_meta_boxes_softkom_delivery',function () {
    add_meta_box('softkom_delivery_workflow','Delivery lifecycle',function ($post) {
        wp_nonce_field('softkom_workflow_save','softkom_workflow_nonce');
        $state=get_post_meta($post->ID,'_softkom_workflow_state',true) ?: 'planning';
        $next=softkom_delivery_transitions()[$state] ?? '';
        echo '<p>Current stage: <strong>'.esc_html($state).'</strong></p>';
        if ($next) {
            echo '<p><label>Evidence or milestone reference<textarea class="widefat" name="softkom_workflow_evidence" rows="3"></textarea></label></p>';
            echo '<p><label><input type="checkbox" name="softkom_workflow_advance" value="'.esc_attr($next).'"> Confirm transition to '.esc_html($next).'</label></p>';
            echo '<p>Save only after verifying the relevant acceptance, assignment or review evidence.</p>';
        }
        $error=get_transient('softkom_workflow_error_'.get_current_user_id().'_'.$post->ID);
        if ($error) { echo '<p class="notice notice-error">'.esc_html($error).'</p>'; delete_transient('softkom_workflow_error_'.get_current_user_id().'_'.$post->ID); }
        foreach (array_reverse(get_post_meta($post->ID,'_softkom_workflow_event',false)) as $event) {
            if (!is_array($event)) continue;
            echo '<p>'.esc_html($event['at'].' | '.$event['from'].' → '.$event['to'].' | '.$event['evidence']).'</p>';
        }
    },'softkom_delivery','normal','default');
});
add_action('save_post_softkom_delivery',function ($id) {
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('manage_options')||!current_user_can('edit_post',$id)) return;
    if (!isset($_POST['softkom_workflow_nonce'])||!is_string($_POST['softkom_workflow_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['softkom_workflow_nonce'])),'softkom_workflow_save')) return;
    if (!isset($_POST['softkom_workflow_advance'])||!is_string($_POST['softkom_workflow_advance'])) return;
    $fail=function($message) use ($id) { set_transient('softkom_workflow_error_'.get_current_user_id().'_'.$id,$message,120); };
    $raw=get_post_meta($id,'_softkom_workflow_state',true);
    $state=$raw ?: 'planning';
    $next=softkom_delivery_transitions()[$state] ?? '';
    if (!$next||$_POST['softkom_workflow_advance']!==$next) { $fail('Invalid or stale transition.'); return; }
    $evidence=isset($_POST['softkom_workflow_evidence'])&&is_string($_POST['softkom_workflow_evidence'])?sanitize_textarea_field(wp_unslash($_POST['softkom_workflow_evidence'])):'';
    if (trim($evidence)==='') { $fail('Evidence is required.'); return; }
    $partner=(int)get_post_meta($id,'_softkom_delivery_partner',true);
    if (get_post_type($partner)!=='softkom_partner'||get_post_status($partner)==='trash'||get_post_meta($partner,'_softkom_partner_status',true)!=='approved') { $fail('An approved active partner is required.'); return; }
    $quote=get_post_meta($id,'_softkom_quote_snapshot',true);
    if (!is_array($quote)||get_post_meta($id,'_softkom_quote_status',true)!=='accepted'||!get_post_meta($id,'_softkom_quote_acceptance',true)) { $fail('Recorded client quotation acceptance is required.'); return; }
    foreach (array('lead','currency','revenue','scope') as $key) {
        if ((string)($quote[$key] ?? '')!==(string)get_post_meta($id,'_softkom_delivery_'.$key,true)) { $fail('Project differs from accepted quotation. Resolve before proceeding.'); return; }
    }
    if (in_array($next,array('client_review','completed'),true)) {
        $milestones=get_post_meta($id,'_softkom_milestones',true);
        if (!is_array($milestones)||!$milestones) { $fail('At least one approved milestone is required.'); return; }
        foreach ($milestones as $milestone) {
            if (($milestone['status'] ?? '')!=='approved') { $fail('All milestones must pass internal quality review.'); return; }
        }
    }
    $changed=$raw===''?add_post_meta($id,'_softkom_workflow_state',$next,true):update_post_meta($id,'_softkom_workflow_state',$next,$raw);
    if (!$changed) { $fail('Transition could not be saved. Refresh and retry.'); return; }
    add_post_meta($id,'_softkom_workflow_event',array('from'=>$state,'to'=>$next,'evidence'=>$evidence,'partner'=>$partner,'at'=>gmdate('c'),'by'=>get_current_user_id()));
},40);
