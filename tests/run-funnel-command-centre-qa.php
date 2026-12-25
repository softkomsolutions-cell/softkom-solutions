<?php
/* Static contract checks for the Softkom Funnel Command Centre. */
$root=dirname(__DIR__);
$file=$root.'/wp-content/mu-plugins/softkom-funnel-command-centre.php';
$build=$root.'/scripts/build-softkom-live-bundle.ps1';
$errors=array();
if(!is_readable($file))$errors[]='command centre plugin missing';
if(!is_readable($build))$errors[]='bundle script missing';
$php=is_readable($file)?file_get_contents($file):'';
$ps=is_readable($build)?file_get_contents($build):'';
$need=array('softkom_funnel_cc_snapshot','_softkom_estimated_mrr','_softkom_implementation_price_from','_softkom_traffic_source','_softkom_acquisition_channel','_softkom_pipeline_stage','softkom_funnel_cc_priority','Priority Opportunities','Contact now','add_menu_page','Sales Pipeline','_softkom_next_follow_up','softkom_funnel_cc_save_pipeline','wp_verify_nonce','edit_post','Overdue','Due today','Active Pipeline Value','Follow-ups Due','softkom_funnel_cc_stage_probability','Weighted Forecast','Revenue Forecast','Won-stage estimates (not cash received)','Follow-up Action Queue','No follow-ups scheduled','Open lead','_softkom_strategy_call_clicked','Strategy Call Intent','High Intent Uncontacted');
foreach($need as $token){if(false===strpos($php,$token))$errors[]='missing contract: '.$token;}
if(false===strpos($ps,'softkom-funnel-command-centre.php'))$errors[]='production bundle omits command centre';
if($errors){fwrite(STDERR,"Funnel command centre QA FAILED\n - ".implode("\n - ",$errors)."\n");exit(1);}
// Synthetic read-only WordPress query fixture: do not create, delete or change leads.
define('ABSPATH', __DIR__);
define('SOFTKOM_REPORTING_EXCLUDED_LEAD_IDS', array(202));
function absint($value) { return abs((int)$value); }
function add_action(...$args) {}
function get_posts($args) {
    $GLOBALS['qa_lead_query'] = $args;
    // Synthetic genuine-only fixture includes flags, review records, and out-of-scope records.
    $fixture = array(
        101 => array('_softkom_record_classification' => 'genuine'),
        202 => array('_softkom_record_classification' => 'genuine'),
        303 => array('_softkom_record_classification' => 'genuine', '_softkom_runtime_test_marker' => 'qa'),
        404 => array('_softkom_record_classification' => 'internal_test'),
        405 => array('_softkom_record_classification' => 'review_required'),
        406 => array('_softkom_record_classification' => 'suspicious'),
        407 => array('_softkom_record_classification' => 'opted_out'),
        408 => array()
    );
    return array_keys(array_filter($fixture, function($meta, $id) use ($args) {
        if(in_array($id, $args['post__not_in'], true)) return false;
        foreach($args['meta_query'] as $clause) {
            if($clause['compare'] === 'NOT EXISTS' && array_key_exists($clause['key'], $meta)) return false;
            if($clause['compare'] === '=' && ($meta[$clause['key']] ?? null) !== $clause['value']) return false;
        }
        return true;
    }, ARRAY_FILTER_USE_BOTH));
}
require $file;
$ids=softkom_funnel_cc_leads();
$query=$GLOBALS['qa_lead_query'];
if($ids!==array(101) || $query['post__not_in']!==array(202) ||
    $query['meta_query']!==array(
        array('key'=>'_softkom_record_classification','value'=>'genuine','compare'=>'='),
        array('key'=>'_softkom_runtime_test_marker','compare'=>'NOT EXISTS')
    )) {
    fwrite(STDERR,"Commercial lead exclusion fixture failed\n"); exit(1);
}
// Verify every legacy literal mapped in the repository has moved to the current event.
foreach(array(
    'wp-content/mu-plugins/softkom-homepage-conversion.php',
    'wp-content/themes/softkom-v3/inc/data/home-lead.php',
    'wp-content/themes/softkom-v3/inc/data/assessment/funnel-ajax.php',
    'wp-content/mu-plugins/softkom-public-acquisition.js',
    'wp-content/mu-plugins/softkom-organic-growth-pages.php'
) as $booking_file) {
    $source=file_get_contents($root.'/'.$booking_file);
    if(strpos($source,'https://calendly.com/darren-softkomsolutions/30min')===false || strpos($source,'https://calendly.com/softkomsolutions/30mins')!==false) {
        fwrite(STDERR,"Booking destination fixture failed: ".$booking_file."\n"); exit(1);
    }
}
echo "Funnel command centre QA PASS (static contracts, booking paths and synthetic exclusion query)\n";
