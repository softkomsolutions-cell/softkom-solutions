<?php
/**
 * Plugin Name: Softkom Won Lead Delivery
 * Description: Opens one internal planning project for each saved won CRM lead.
 */

defined( 'ABSPATH' ) || exit;

function softkom_create_won_lead_delivery( $lead_id ) {
    global $wpdb;

    if (
        ! post_type_exists( 'softkom_delivery' ) ||
        ! current_user_can( 'edit_post', $lead_id ) ||
        ! in_array( get_post_status( $lead_id ), array( 'private', 'publish' ), true ) ||
        'won' !== strtolower( (string) get_post_meta( $lead_id, '_softkom_pipeline_stage', true ) )
    ) {
        return;
    }

    // Serialize concurrent saves of the same lead across PHP processes.
    $lock = 'softkom-delivery-' . md5( DB_NAME . ':' . $wpdb->posts . ':' . $lead_id );
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
        return;
    }

    try {
        $statuses = array( 'draft', 'pending', 'private', 'publish', 'future', 'trash' );
        $query = array(
            'post_type'      => 'softkom_delivery',
            'post_status'    => $statuses,
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
        );

        // Existing manual links and trashed projects also count as a handoff.
        if ( get_posts( $query + array( 'meta_key' => '_softkom_delivery_lead', 'meta_value' => $lead_id ) ) ) {
            return;
        }

        $slug = 'crm-lead-' . $lead_id;
        $project = get_posts( $query + array( 'name' => $slug ) );
        if ( $project ) {
            // Finish a previous insertion if it stopped before saving the link.
            add_post_meta( $project[0], '_softkom_delivery_lead', $lead_id, true );
            return;
        }

        wp_insert_post(
            array(
                'post_type'   => 'softkom_delivery',
                'post_status' => 'draft',
                'post_title'  => sprintf( 'CRM lead #%d — delivery planning', $lead_id ),
                'post_name'   => $slug,
                'meta_input'  => array( '_softkom_delivery_lead' => $lead_id ),
            ),
            true
        );
    } finally {
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }
}

// Read the final stage after both CRM pipeline save handlers have run.
add_action( 'save_post_softkom_lead', 'softkom_create_won_lead_delivery', 100 );
