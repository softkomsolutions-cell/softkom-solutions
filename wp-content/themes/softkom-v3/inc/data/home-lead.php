<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

function softkom_v3_home_lead_enqueue() {
    if ( ! is_front_page() ) { return; }
    wp_enqueue_script(
        'softkom-v3-home-lead',
        get_stylesheet_directory_uri() . '/assets/js/home-lead.js',
        array(),
        SOFTKOM_V3_VERSION,
        true
    );
    wp_localize_script(
        'softkom-v3-home-lead',
        'softkomHomeLead',
        array(
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'softkom_home_lead_submit' ),
            'assessmentUrl' => home_url( '/assessment/?utm_source=softkom-home&utm_medium=website&utm_campaign=homepage-consultation' ),
            'calendlyUrl'   => 'https://calendly.com/darren-softkomsolutions/30min',
        )
    );
}
add_action( 'wp_enqueue_scripts', 'softkom_v3_home_lead_enqueue', 40 );

function softkom_v3_home_lead_submit() {
    check_ajax_referer( 'softkom_home_lead_submit', 'nonce' );

    $name = isset( $_POST['name'] ) && is_scalar( $_POST['name'] )
        ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) )
        : '';
    $email = isset( $_POST['email'] ) && is_scalar( $_POST['email'] )
        ? sanitize_email( wp_unslash( (string) $_POST['email'] ) )
        : '';
    $details = isset( $_POST['details'] ) && is_scalar( $_POST['details'] )
        ? sanitize_textarea_field( wp_unslash( (string) $_POST['details'] ) )
        : '';
    $website = isset( $_POST['website'] ) && is_scalar( $_POST['website'] )
        ? trim( (string) wp_unslash( $_POST['website'] ) )
        : '';

    if ( '' !== $website ) {
        wp_send_json_success( array( 'received' => true ) );
    }

    if ( '' === $name || ! is_email( $email ) || strlen( $details ) < 10 ) {
        wp_send_json_error( array( 'message' => 'Please complete your name, email and project details.' ), 400 );
    }

    if ( ! post_type_exists( 'softkom_lead' ) && function_exists( 'softkom_v3_register_lead_post_type' ) ) {
        softkom_v3_register_lead_post_type();
    }

    // Short-lived atomic reservation for identical submissions, including network retries.
    $fingerprint = hash_hmac( 'sha256', wp_json_encode( array( strtolower( $email ), $name, $details ) ), wp_salt( 'nonce' ) );
    $lock_key = 'softkom_home_request_' . $fingerprint;
    $reservation = array( 'expires' => time() + 300, 'lead_id' => 0 );
    $existing = get_option( $lock_key, false );
    if ( is_array( $existing ) && (int) $existing['expires'] <= time() ) {
        delete_option( $lock_key );
    }
    if ( ! add_option( $lock_key, $reservation, '', false ) ) {
        $existing = get_option( $lock_key, false );
        if ( is_array( $existing ) && ! empty( $existing['lead_id'] ) ) {
            wp_send_json_success( array( 'received' => true, 'duplicate' => true,
                'assessmentUrl' => home_url( '/assessment/?utm_source=homepage-enquiry&utm_medium=website&utm_campaign=post-enquiry-assessment' ) ) );
        }
        wp_send_json_error( array( 'message' => 'Your enquiry is being processed. Please retry shortly.' ), 409 );
    }
    wp_schedule_single_event( time() + 600, 'softkom_home_request_cleanup', array( $lock_key ) );

    $lead_id = wp_insert_post(
        array(
            'post_type'   => 'softkom_lead',
            'post_status' => 'private',
            'post_title'  => sprintf( 'Homepage enquiry - %s - %s', $name, current_time( 'Y-m-d H:i' ) ),
        ),
        true
    );

    if ( is_wp_error( $lead_id ) || ! $lead_id ) {
        delete_option( $lock_key );
        wp_send_json_error( array( 'message' => 'We could not save your enquiry. Please try again.' ), 500 );
    }

    $meta = array(
        '_softkom_first_name' => $name,
        '_softkom_email' => $email,
        '_softkom_home_project_details' => $details,
        '_softkom_source' => 'homepage-consultation',
        '_softkom_traffic_source' => 'website',
        '_softkom_utm_source' => 'softkom-homepage',
        '_softkom_utm_medium' => 'website',
        '_softkom_utm_campaign' => 'homepage-conversion',
        '_softkom_lead_temperature' => 'WARM',
        '_softkom_pipeline_stage' => 'new',
        '_softkom_created_at_gmt' => current_time( 'mysql', true ),
    );
    foreach ( $meta as $key => $value ) { update_post_meta( $lead_id, $key, $value ); }

    update_option( $lock_key, array( 'expires' => time() + 300, 'lead_id' => (int) $lead_id ), false );

    $subject = sprintf( '[Softkom Lead] Homepage enquiry - %s', $name );
    $body = "A new enquiry was submitted from the Softkom homepage.\n\n"
        . "Name: {$name}\n"
        . "Email: {$email}\n\n"
        . "Project details:\n{$details}\n\n"
        . 'Open lead: ' . admin_url( 'post.php?post=' . absint( $lead_id ) . '&action=edit' );

    $primary = wp_mail( 'info@softkomsolutions.com', $subject, $body );
    $backup  = wp_mail( 'softkomsolutions@gmail.com', $subject, $body );

    update_post_meta( $lead_id, '_softkom_home_notification_primary', $primary ? 'yes' : 'failed' );
    update_post_meta( $lead_id, '_softkom_home_notification_backup', $backup ? 'yes' : 'failed' );
    update_option(
        'softkom_home_lead_last',
        array(
            'lead_id' => (int) $lead_id,
            'primary_sent' => (bool) $primary,
            'backup_sent' => (bool) $backup,
            'time_gmt' => current_time( 'mysql', true ),
        ),
        false
    );

    wp_send_json_success( array(
        'received' => true,
        'leadId' => (int) $lead_id,
        'assessmentUrl' => home_url( '/assessment/?utm_source=homepage-enquiry&utm_medium=website&utm_campaign=post-enquiry-assessment' ),
    ) );
}
add_action( 'wp_ajax_softkom_home_lead_submit', 'softkom_v3_home_lead_submit' );
add_action( 'wp_ajax_nopriv_softkom_home_lead_submit', 'softkom_v3_home_lead_submit' );

add_action( 'softkom_home_request_cleanup', function ( $key ) {
    if ( ! is_string( $key ) || ! preg_match( '/^softkom_home_request_[a-f0-9]{64}$/D', $key ) ) { return; }
    $record = get_option( $key, false );
    if ( is_array( $record ) && (int) $record['expires'] <= time() ) { delete_option( $key ); }
} );
