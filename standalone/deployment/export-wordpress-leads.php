<?php
/**
 * Run via WP-CLI eval-file. Dry run unless --apply is supplied.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit;
}

$apply = isset( $args[0] ) && '--apply' === $args[0];
$snapshot = isset( $args[0] ) && '--snapshot' === $args[0];
$endpoint = getenv( 'SOFTKOM_OPERATIONS_FUNNEL_URL' );
$key_path = getenv( 'SOFTKOM_OPERATIONS_FUNNEL_KEY_FILE' );
$checkpoint = getenv( 'SOFTKOM_OPERATIONS_FUNNEL_CHECKPOINT' );
$key = $key_path && is_readable( $key_path ) ? trim( file_get_contents( $key_path ) ) : '';
$lock = null;
if ( $apply ) {
    if ( ! $endpoint || 'https' !== wp_parse_url( $endpoint, PHP_URL_SCHEME ) || strlen( $key ) < 32 || ! $checkpoint ) {
        WP_CLI::error( 'Private funnel configuration is required.' );
    }
    $lock = fopen( $checkpoint, 'c+' );
    if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
        WP_CLI::error( 'The export checkpoint is unavailable or another export is running.' );
    }
}

$since = $lock ? (int) stream_get_contents( $lock ) : 0;
global $wpdb;
$ids = $wpdb->get_col( $wpdb->prepare(
    "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('private','publish') AND ID > %d ORDER BY ID" . ( $snapshot ? "" : " LIMIT 100" ),
    'softkom_lead',
    $since
) );
$handled = 0;
$skipped = 0;
$rows = array();
foreach ( $ids as $lead_id ) {
    $email = sanitize_email( get_post_meta( $lead_id, '_softkom_email', true ) );
    $name = trim( get_post_meta( $lead_id, '_softkom_first_name', true ) . ' ' . get_post_meta( $lead_id, '_softkom_last_name', true ) );
    if ( ! is_email( $email ) ) {
        ++$skipped;
    } elseif ( $snapshot ) {
        $rows[] = array(
            'id' => 'wordpress:' . $lead_id,
            'email' => $email,
            'name' => $name ?: $email,
            'company' => (string) get_post_meta( $lead_id, '_softkom_company', true ),
        );
    } elseif ( $apply ) {
        $body = wp_json_encode( array(
            'id' => 'wordpress:' . $lead_id,
            'email' => $email,
            'name' => $name ?: $email,
            'company' => (string) get_post_meta( $lead_id, '_softkom_company', true ),
        ) );
        $timestamp = (string) time();
        $response = wp_safe_remote_post( $endpoint, array(
            'timeout' => 25,
            'redirection' => 0,
            'headers' => array(
                'Content-Type' => 'application/json',
                'X-Softkom-Timestamp' => $timestamp,
                'X-Softkom-Signature' => hash_hmac( 'sha256', $timestamp . '.' . $body, $key ),
            ),
            'body' => $body,
        ) );
        $code = wp_remote_retrieve_response_code( $response );
        $reply = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( is_wp_error( $response ) || $code < 200 || $code >= 300 || empty( $reply['accepted'] ) ) {
            WP_CLI::error( sprintf( 'Operations intake returned %s. The next run will retry this lead.', is_wp_error( $response ) ? $response->get_error_code() : $code ) );
        }
        ++$handled;
    } else {
        ++$handled;
    }
    if ( $lock ) {
        rewind( $lock );
        fwrite( $lock, (string) $lead_id );
        ftruncate( $lock, ftell( $lock ) );
        fflush( $lock );
    }
}

if ( $lock ) {
    fclose( $lock );
}
if ( $snapshot ) {
    WP_CLI::line( wp_json_encode( array( 'leads' => $rows, 'skipped' => $skipped ) ) );
} else {
    WP_CLI::success( sprintf( '%s %d lead(s), %d skipped.', $apply ? 'Acknowledged' : 'Eligible', $handled, $skipped ) );
}
