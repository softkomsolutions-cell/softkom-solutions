<?php
/**
 * Plugin Name: Softkom Enquiry Retry Guard
 * Description: Prevents identical retries from creating another CRM lead or sending another notification through WPForms 2501.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wpforms_process_before_2501', 'softkom_guard_enquiry_retry', 10, 2 );

function softkom_guard_enquiry_retry( $entry, $form_data ) {
	global $wpdb;

	$form_id = 2501;
	$process = wpforms()->process;
	if ( ! empty( $process->errors[ $form_id ] ) ) {
		return;
	}

	$name    = $entry['fields'][0] ?? '';
	$email   = $entry['fields'][1] ?? '';
	$message = $entry['fields'][2] ?? '';
	if ( ! is_string( $name ) || ! is_string( $email ) || ! is_string( $message ) ) {
		return;
	}

	$name    = sanitize_text_field( $name );
	$email   = strtolower( sanitize_email( $email ) );
	$message = sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", $message ) );
	if ( '' === $name || ! is_email( $email ) || '' === $message ) {
		return;
	}

	$fingerprint = hash_hmac(
		'sha256',
		wp_json_encode( array( $wpdb->options, $name, $email, $message ) ),
		wp_salt( 'nonce' )
	);
	// MySQL limits advisory lock names to 64 characters.
	$lock_name = 'softkom_enquiry_' . substr( $fingerprint, 0, 48 );
	$cache_key = 'softkom_enquiry_sent_' . $fingerprint;
	$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );

	if ( '0' === (string) $lock ) {
		$process->errors[ $form_id ]['header'] = 'An identical enquiry is already being processed. Please wait a moment before trying again.';
		return;
	}

	// Keep the existing submission path available if the database cannot take an advisory lock.
	if ( '1' !== (string) $lock ) {
		return;
	}

	add_action( 'shutdown', static function () use ( $wpdb, $lock_name ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	} );

	if ( get_transient( $cache_key ) ) {
		$process->errors[ $form_id ]['header'] = 'We already received this enquiry. You do not need to submit it again.';
		return;
	}

	// Only remember submissions that pass WPForms validation and complete processing.
	add_action( 'wpforms_process_complete_2501', static function () use ( $cache_key ) {
		set_transient( $cache_key, 1, 5 * MINUTE_IN_SECONDS );
	}, PHP_INT_MAX );
}
