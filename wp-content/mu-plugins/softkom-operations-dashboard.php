<?php
/**
 * Plugin Name: Softkom Operations Dashboard
 */
defined('ABSPATH') || exit;
add_action('admin_menu',function () {
    add_menu_page('Softkom Operations','Softkom Operations','manage_options','softkom-operations','softkom_operations_render','dashicons-chart-area',26);
});
function softkom_operations_render() {
    if (!current_user_can('manage_options')) wp_die('Access denied.');
    echo '<div class="wrap"><h1>Softkom Operations</h1>';
    if (!function_exists('softkom_delivery_amount')) { echo '<p>Delivery project module required.</p></div>'; return; }
    $states=array(); $totals=array(); $renewals=array(); $invalid=0; $count=0;
    $today=wp_date('Y-m-d'); $limit=wp_date('Y-m-d',time()+30*DAY_IN_SECONDS);
    $page=1;
    do {
        $q=new WP_Query(array('post_type'=>'softkom_delivery','post_status'=>array('publish','private'),'fields'=>'ids','posts_per_page'=>200,'paged'=>$page,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true));
        foreach ($q->posts as $id) {
            $count++;
            $state=get_post_meta($id,'_softkom_workflow_state',true) ?: 'planning';
            $states[$state]=($states[$state] ?? 0)+1;
            $quote=get_post_meta($id,'_softkom_quote_snapshot',true);
            $accepted=is_array($quote)&&get_post_meta($id,'_softkom_quote_status',true)==='accepted';
            $finance=get_post_meta($id,'_softkom_finance_record',true);
            $retainer=get_post_meta($id,'_softkom_retainer',true);
            $records=array();
            if ($accepted) $records[]=array($quote['currency'] ?? '',array('accepted_value'=>$quote['revenue'] ?? ''));
            if (is_array($finance)) $records[]=array($finance['currency'] ?? '',array('invoiced'=>$finance['invoice_total'] ?? '', 'received'=>$finance['received'] ?? '', 'partner_invoiced'=>$finance['partner_total'] ?? '', 'partner_paid'=>$finance['partner_paid'] ?? ''));
            if (is_array($retainer)&&($retainer['status'] ?? '')==='active') {
                $records[]=array($retainer['currency'] ?? '',array('mrr'=>$retainer['monthly_revenue'] ?? '', 'monthly_cost'=>$retainer['monthly_cost'] ?? ''));
                if (!empty($retainer['renewal'])&&$retainer['renewal']<=$limit) $renewals[]=array($id,$retainer['renewal']);
            }
            foreach ($records as $record) {
                list($currency,$values)=$record;
                if (!is_string($currency)||!preg_match('/^[A-Z]{3}$/D',$currency)) { $invalid++; continue; }
                $parsed=array_map('softkom_delivery_amount',$values);
                if (in_array(null,$parsed,true)) { $invalid++; continue; }
                foreach ($parsed as $key=>$amount) $totals[$currency][$key]=($totals[$currency][$key] ?? 0)+$amount;
            }
        }
        $page++;
    } while (count($q->posts)===200);
    echo '<p>Published and private delivery projects: '.esc_html((string)$count).'. Drafts excluded.</p>';
    echo '<p><a href="'.esc_url(admin_url('edit.php?post_type=softkom_partner')).'">Delivery partners</a> | <a href="'.esc_url(admin_url('edit.php?post_type=softkom_delivery')).'">Delivery projects</a> | <a href="'.esc_url(admin_url('edit.php?post_type=softkom_lead')).'">CRM leads</a></p>';
    echo '<h2>Delivery stages</h2><table class="widefat striped"><thead><tr><th>Stage</th><th>Projects</th></tr></thead><tbody>';
    foreach ($states as $state=>$n) echo '<tr><td>'.esc_html($state).'</td><td>'.esc_html((string)$n).'</td></tr>';
    echo '</tbody></table><h2>Commercial overview</h2><p>Accepted quote values and recurring fees exclude tax. Invoice and payment figures include tax. These are internal records, not accounting statements.</p>';
    $labels=array('accepted_value'=>'Accepted quote value','invoiced'=>'Client invoiced','received'=>'Client received','client_balance'=>'Client outstanding','partner_balance'=>'Partner outstanding','mrr'=>'Active monthly recurring revenue','monthly_cost'=>'Monthly direct costs','monthly_profit'=>'Expected monthly gross profit');
    foreach ($totals as $currency=>$v) {
        $v['client_balance']=($v['invoiced'] ?? 0)-($v['received'] ?? 0);
        $v['partner_balance']=($v['partner_invoiced'] ?? 0)-($v['partner_paid'] ?? 0);
        $v['monthly_profit']=($v['mrr'] ?? 0)-($v['monthly_cost'] ?? 0);
        echo '<h3>'.esc_html($currency).'</h3><table class="widefat striped"><tbody>';
        foreach ($labels as $key=>$label) echo '<tr><th>'.esc_html($label).'</th><td>'.esc_html(number_format(($v[$key] ?? 0)/100,2)).'</td></tr>';
        echo '</tbody></table>';
    }
    if (!$totals) echo '<p>No eligible financial records.</p>';
    if ($invalid) echo '<p class="notice notice-warning">'.esc_html((string)$invalid).' invalid financial records excluded.</p>';
    usort($renewals,function($a,$b){return strcmp($a[1],$b[1]);});
    echo '<h2>Overdue and next 30-day renewals</h2><ul>';
    foreach ($renewals as $r) echo '<li><a href="'.esc_url(get_edit_post_link($r[0])).'">'.esc_html(get_the_title($r[0])).'</a> — '.esc_html($r[1]).($r[1]<$today?' (overdue)':'').'</li>';
    echo '</ul></div>';
}
