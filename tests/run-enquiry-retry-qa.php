<?php
/** Isolated regression checks for the WPForms 2501 retry guard. */

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );

class Softkom_Test_Database {
	public $options = 'wp_options';
	public $locked = false;
	public $available = true;

	public function prepare( $sql, $value ) {
		return sprintf( $sql, $value );
	}

	public function get_var( $sql ) {
		if ( ! $this->available ) {
			return null;
		}
		if ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
			$this->locked = false;
			return '1';
		}
		if ( $this->locked ) {
			return '0';
		}
		$this->locked = true;
		return '1';
	}
}

$wpdb = new Softkom_Test_Database();
$form = (object) array( 'process' => (object) array( 'errors' => array() ) );
$hooks = array();
$transients = array();

function wpforms() { return $GLOBALS['form']; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['hooks'][ $hook ][] = $callback;
}
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_email( $value ) { return trim( $value ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_salt( $scheme ) { return 'isolated-qa-key'; }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ][0] ?? false; }
function set_transient( $key, $value, $duration ) {
	$GLOBALS['transients'][ $key ] = array( $value, $duration );
}

require __DIR__ . '/../wp-content/mu-plugins/softkom-enquiry-retry-guard.php';

function submit_enquiry( $fields, $complete = true ) {
	$GLOBALS['form']->process->errors = array();
	$callback = $GLOBALS['hooks']['wpforms_process_before_2501'][0];
	$callback( array( 'fields' => $fields ), array( 'id' => 2501 ) );
	$error = $GLOBALS['form']->process->errors[2501]['header'] ?? '';

	if ( $complete && '' === $error ) {
		foreach ( $GLOBALS['hooks']['wpforms_process_complete_2501'] ?? array() as $finish ) {
			$finish();
		}
	}
	foreach ( $GLOBALS['hooks']['shutdown'] ?? array() as $shutdown ) {
		$shutdown();
	}
	unset( $GLOBALS['hooks']['wpforms_process_complete_2501'], $GLOBALS['hooks']['shutdown'] );
	return $error;
}

$fields = array( 'Internal QA', 'qa@example.com', "First line\r\nSecond line" );
$results = array();
$results['First valid enquiry reaches WPForms completion'] = '' === submit_enquiry( $fields ) && 1 === count( $transients );
$results['Completed fingerprint expires after five minutes'] = array( 1, 300 ) === reset( $transients );
$retry = array( 'Internal QA', 'QA@example.com', "First line\nSecond line" );
$results['Identical retry stops before CRM, mail and confirmation'] = false !== strpos( submit_enquiry( $retry ), 'already received' ) && 1 === count( $transients );
$changed = array( 'Internal QA', 'qa@example.com', 'A different enquiry' );
$results['Different enquiry using the same email is accepted'] = '' === submit_enquiry( $changed ) && 2 === count( $transients );
$failed = array( 'Internal QA', 'qa@example.com', 'An enquiry that fails validation later' );
$results['Incomplete processing releases the reservation without marking success'] = '' === submit_enquiry( $failed, false ) && ! $wpdb->locked && 2 === count( $transients );
$results['A corrected retry can complete after a processing failure'] = '' === submit_enquiry( $failed ) && 3 === count( $transients );
$wpdb->locked = true;
$results['Concurrent retry is stopped while another request holds the lock'] = false !== strpos( submit_enquiry( $fields ), 'already being processed' );
$wpdb->locked = false;
$wpdb->available = false;
$results['Lock infrastructure failure leaves regular submission available'] = '' === submit_enquiry( $fields );

foreach ( $results as $label => $passed ) {
	echo ( $passed ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
}
exit( in_array( false, $results, true ) ? 1 : 0 );
