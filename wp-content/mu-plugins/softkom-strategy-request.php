<?php
/**
 * Softkom direct strategy-call request endpoint.
 *
 * Lets an assessment prospect request follow-up directly from the results
 * screen, without depending on the WordPress contact-page form.
 *
 * @package Softkom
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the newest Softkom lead for an email address.
 */
function softkom_strategy_request_find_lead( $email ) {
	if ( function_exists( 'softkom_public_acquisition_find_lead_by_email' ) ) {
		return softkom_public_acquisition_find_lead_by_email( $email );
	}

	$email = sanitize_email( $email );
	if ( ! is_email( $email ) ) {
		return 0;
	}

	$ids = get_posts(
		array(
			'post_type'      => 'softkom_lead',
			'post_status'    => 'private',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
			'meta_query'     => array(
				array(
					'key'   => '_softkom_email',
					'value' => $email,
				),
			),
		)
	);

	return $ids ? (int) $ids[0] : 0;
}

/**
 * Add an activity item without requiring the public-acquisition helper.
 */
function softkom_strategy_request_activity( $lead_id, $event, $to = '' ) {
	if ( function_exists( 'softkom_public_acquisition_activity' ) ) {
		softkom_public_acquisition_activity( $lead_id, $event, '', $to );
		return;
	}

	$history = get_post_meta( $lead_id, '_softkom_pipeline_history', true );
	if ( ! is_array( $history ) ) {
		$history = array();
	}

	$history[] = array(
		'timestamp_gmt' => current_time( 'mysql', true ),
		'event'         => sanitize_key( $event ),
		'from'          => '',
		'to'            => sanitize_text_field( $to ),
		'user_id'       => 0,
	);

	update_post_meta( $lead_id, '_softkom_pipeline_history', $history );
}

/**
 * Acquire an atomic, non-autoloaded per-lead lock using the unique option
 * name index. INSERT IGNORE cannot turn a duplicate into an UPDATE. Lock
 * rows are never read through the option cache; a crashed process requires
 * operator reconciliation, not an unsafe timed unlock.
 */
function softkom_strategy_request_lock( $lead_id ) {
	global $wpdb;
	$name  = 'softkom_strategy_request_lock_' . (int) $lead_id;
	$token = wp_generate_uuid4();
	$rows  = $wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
		$name,
		$token
	) );
	return 1 === $rows ? $token : '';
}

/**
 * Release only this caller's token, never a replacement lock.
 */
function softkom_strategy_request_unlock( $lead_id, $token ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s",
		'softkom_strategy_request_lock_' . (int) $lead_id,
		$token
	) );
}

/**
 * Queue at most one bounded retry for an explicitly failed alert.
 * WordPress Cron execution is separately monitored in production.
 */
function softkom_strategy_request_queue_retry( $lead_id, $attempts, $last_attempt ) {
	if ( $attempts >= 3 ) {
		return;
	}
	$args = array( (int) $lead_id );
	if ( ! wp_next_scheduled( 'softkom_strategy_request_retry', $args ) ) {
		if ( ! wp_schedule_single_event( max( time() + 5, $last_attempt + 300 ), 'softkom_strategy_request_retry', $args ) ) {
			softkom_strategy_request_activity( $lead_id, 'strategy_request_retry_schedule_failed' );
		}
	}
}

/**
 * Attempt the alert once while the caller holds a per-lead lock.
 * A true wp_mail result means accepted for sending, not confirmed delivery.
 * Ambiguous legacy/in-flight attempts are never automatically replayed.
 */
function softkom_strategy_request_notify( $lead_id, $email, $industry, $is_new ) {
	$status = (string) get_post_meta( $lead_id, '_softkom_strategy_request_notification', true );
	if ( 'sent' === $status || 'sending' === $status || 'unknown' === $status ) {
		return $status;
	}
	if ( '' === $status && ! $is_new ) {
		return 'unknown';
	}
	if ( '' !== $status && 'failed' !== $status ) {
		return 'unknown';
	}

	$attempts = (int) get_post_meta( $lead_id, '_softkom_strategy_notification_attempts', true );
	$last     = (int) get_post_meta( $lead_id, '_softkom_strategy_notification_last_attempt', true );
	if ( $attempts >= 3 ) {
		return 'failed';
	}
	if ( 'failed' === $status && $last > time() - 300 ) {
		softkom_strategy_request_queue_retry( $lead_id, $attempts, $last );
		return 'failed';
	}

	// Persist the attempt before contacting SMTP. If the process dies, do not
	// assume the message was rejected and risk sending it a second time.
	update_post_meta( $lead_id, '_softkom_strategy_request_notification', 'sending' );
	if ( 'sending' !== get_post_meta( $lead_id, '_softkom_strategy_request_notification', true ) ) {
		return 'unknown';
	}
	$attempts++;
	$last = time();
	update_post_meta( $lead_id, '_softkom_strategy_notification_attempts', $attempts );
	update_post_meta( $lead_id, '_softkom_strategy_notification_last_attempt', $last );
	if ( $attempts !== (int) get_post_meta( $lead_id, '_softkom_strategy_notification_attempts', true )
		|| $last !== (int) get_post_meta( $lead_id, '_softkom_strategy_notification_last_attempt', true ) ) {
		update_post_meta( $lead_id, '_softkom_strategy_request_notification', 'unknown' );
		softkom_strategy_request_activity( $lead_id, 'strategy_request_notification_unknown' );
		return 'unknown';
	}

	$first       = (string) get_post_meta( $lead_id, '_softkom_first_name', true );
	$last_name   = (string) get_post_meta( $lead_id, '_softkom_last_name', true );
	$company     = (string) get_post_meta( $lead_id, '_softkom_company', true );
	$temperature = (string) get_post_meta( $lead_id, '_softkom_lead_temperature', true );
	$score       = (int) get_post_meta( $lead_id, '_softkom_score_overall_lead', true );
	$source      = (string) get_post_meta( $lead_id, '_softkom_traffic_source', true );
	$campaign    = (string) get_post_meta( $lead_id, '_softkom_utm_campaign', true );
	$recipient   = function_exists( 'softkom_sales_notification_email' ) ? softkom_sales_notification_email() : '';

	$name = trim( $first . ' ' . $last_name );
	$subject = sprintf(
		'[Softkom Strategy Call] %s%s',
		$company ? $company : ( $name ? $name : $email ),
		$temperature ? ' - ' . $temperature : ''
	);
	$body = implode(
		"\n",
		array(
			'A prospect has requested a Softkom strategy call from their assessment results.',
			'',
			'Name: ' . ( $name ? $name : '-' ),
			'Company: ' . ( $company ? $company : '-' ),
			'Email: ' . $email,
			'Lead temperature: ' . ( $temperature ? $temperature : '-' ),
			'Lead score: ' . $score . '/100',
			'Industry profile: ' . ( $industry ? $industry : 'softkom' ),
			'Traffic source: ' . ( $source ? $source : 'direct/unknown' ),
			'Campaign: ' . ( $campaign ? $campaign : '-' ),
			'',
			'Open lead: ' . admin_url( 'post.php?post=' . (int) $lead_id . '&action=edit' ),
		)
	);

	try {
		$result = is_email( $recipient ) && wp_mail( $recipient, $subject, $body );
		$status = $result ? 'sent' : 'failed';
	} catch ( Throwable $error ) {
		// Unexpected exceptions do not establish whether SMTP accepted mail.
		$status = 'unknown';
	}
	update_post_meta( $lead_id, '_softkom_strategy_request_notification', $status );
	softkom_strategy_request_activity( $lead_id, 'strategy_request_notification_' . $status, $recipient );
	if ( 'failed' === $status ) {
		softkom_strategy_request_queue_retry( $lead_id, $attempts, $last );
	}
	return $status;
}

/**
 * Retry only a lead with an explicit failed status, never a legacy request.
 */
function softkom_strategy_request_retry( $lead_id ) {
	$lead_id = (int) $lead_id;
	if ( $lead_id <= 0 || 'softkom_lead' !== get_post_type( $lead_id )
		|| 'private' !== get_post_status( $lead_id ) ) {
		return;
	}
	$lock = softkom_strategy_request_lock( $lead_id );
	if ( ! $lock ) {
		return;
	}
	try {
		if ( 'yes' !== get_post_meta( $lead_id, '_softkom_strategy_call_requested', true )
			|| 'failed' !== get_post_meta( $lead_id, '_softkom_strategy_request_notification', true ) ) {
			return;
		}
		$email = sanitize_email( get_post_meta( $lead_id, '_softkom_email', true ) );
		if ( ! is_email( $email ) ) {
			return;
		}
		$industry = sanitize_key( get_post_meta( $lead_id, '_softkom_conversion_industry', true ) );
		softkom_strategy_request_notify( $lead_id, $email, $industry, false );
	} finally {
		softkom_strategy_request_unlock( $lead_id, $lock );
	}
}
add_action( 'softkom_strategy_request_retry', 'softkom_strategy_request_retry', 10, 1 );

/**
 * Handle a direct strategy-call request from assessment results.
 */
function softkom_strategy_request_submit() {
	check_ajax_referer( 'softkom_public_conversion', 'nonce' );

	$email = isset( $_POST['email'] ) && is_scalar( $_POST['email'] )
		? sanitize_email( wp_unslash( (string) $_POST['email'] ) )
		: '';
	$industry = isset( $_POST['industry'] ) && is_scalar( $_POST['industry'] )
		? sanitize_key( wp_unslash( (string) $_POST['industry'] ) )
		: 'softkom';

	if ( ! is_email( $email ) ) {
		wp_send_json_error( array( 'message' => 'A valid email address is required.' ), 400 );
	}
	$lead_id = softkom_strategy_request_find_lead( $email );
	if ( ! $lead_id ) {
		wp_send_json_error( array( 'message' => 'We could not match your assessment. Please try again.' ), 404 );
	}

	$lock = softkom_strategy_request_lock( $lead_id );
	if ( ! $lock ) {
		$recorded = 'yes' === get_post_meta( $lead_id, '_softkom_strategy_call_requested', true );
		if ( ! $recorded ) {
			wp_send_json_error( array( 'message' => 'Your request is being processed. Please try again shortly.' ), 409 );
		}
		$status = (string) get_post_meta( $lead_id, '_softkom_strategy_request_notification', true );
		$already_requested = true;
	} else {
		try {
			$already_requested = 'yes' === get_post_meta( $lead_id, '_softkom_strategy_call_requested', true );
			if ( ! $already_requested ) {
				update_post_meta( $lead_id, '_softkom_strategy_call_requested', 'yes' );
				update_post_meta( $lead_id, '_softkom_strategy_call_requested_time_gmt', current_time( 'mysql', true ) );
				update_post_meta( $lead_id, '_softkom_conversion_industry', $industry );
				update_post_meta( $lead_id, '_softkom_last_conversion_event', 'strategy_call_requested' );
				update_post_meta( $lead_id, '_softkom_last_conversion_time_gmt', current_time( 'mysql', true ) );
				if ( 'yes' === get_post_meta( $lead_id, '_softkom_strategy_call_requested', true ) ) {
					softkom_strategy_request_activity( $lead_id, 'strategy_call_requested', $industry );
				}
			}
			$recorded = 'yes' === get_post_meta( $lead_id, '_softkom_strategy_call_requested', true );
			$status = $recorded ? softkom_strategy_request_notify( $lead_id, $email, $industry, ! $already_requested ) : 'unknown';
		} finally {
			softkom_strategy_request_unlock( $lead_id, $lock );
		}
	}

	if ( ! $recorded ) {
		wp_send_json_error( array( 'message' => 'We could not save your request. Please try again.' ), 503 );
	}
	wp_send_json_success(
		array(
			'recorded'          => true,
			'already_requested' => $already_requested,
			'notification_sent' => 'sent' === $status,
			'notification_state' => $status ? $status : 'unknown',
			'message'           => 'Your strategy call request has been received. Softkom will contact you shortly.',
		)
	);
}
add_action( 'wp_ajax_softkom_strategy_request', 'softkom_strategy_request_submit' );
add_action( 'wp_ajax_nopriv_softkom_strategy_request', 'softkom_strategy_request_submit' );
