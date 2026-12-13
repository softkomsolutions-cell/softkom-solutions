<?php
/**
 * Plugin Name: Softkom Reporting
 * Description: Administrator reporting for Google Search Console, GA4, WordPress leads and Calendly.
 * Version: 1.0.1
 * Requires PHP: 7.4
 */

namespace Softkom\Reporting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CRON = 'softkom_reporting_refresh';
const OPTION = 'softkom_reporting_snapshot';
const PAGE = 'softkom-reporting';
const EVENTS = array(
	'generate_lead' => 'Lead events',
	'contact_form_submit' => 'Contact form submissions',
	'assessment_completion' => 'Assessment completions',
	'calendly_click' => 'Calendly link clicks',
);

function setting( $name, $default = '' ) {
	$name = 'SOFTKOM_REPORTING_' . $name;
	return defined( $name ) ? constant( $name ) : $default;
}

function config() {
	return array(
		'search_site' => (string) setting( 'SEARCH_SITE', 'https://softkomsolutions.com/' ),
		'ga_property' => (string) setting( 'GA4_PROPERTY' ),
		'ga_host' => (string) setting( 'GA4_HOST', 'softkomsolutions.com' ),
		'google_file' => (string) setting( 'GOOGLE_KEY_FILE' ),
		'calendly_file' => (string) setting( 'CALENDLY_TOKEN_FILE' ),
		'event_type' => (string) setting( 'CALENDLY_EVENT_TYPE' ),
		'calendly_url' => (string) setting( 'CALENDLY_SCHEDULING_URL', 'https://calendly.com/darren-softkomsolutions/30min' ),
		'excluded_leads' => array_map( 'absint', (array) setting( 'EXCLUDED_LEAD_IDS', array() ) ),
		'pages' => function_exists( 'softkom_search_money_pages' ) ? softkom_search_money_pages() : array(),
	);
}

function date_range( $source ) {
	$zone = 'Calendly' === $source ? new \DateTimeZone( 'Africa/Johannesburg' ) : wp_timezone();
	$end = new \DateTimeImmutable( 'today', $zone );
	if ( 'Search Console' === $source ) {
		// Search Console publishes finalized data with a delay and dates it in Pacific time.
		$end = ( new \DateTimeImmutable( 'today', new \DateTimeZone( 'America/Los_Angeles' ) ) )->modify( '-4 days' );
	} elseif ( 'GA4' === $source ) {
		$end = $end->modify( '-1 day' );
	}
	return array( 'start' => $end->modify( '-27 days' )->format( 'Y-m-d' ), 'end' => $end->format( 'Y-m-d' ) );
}

function request( $url, $operation, $token = '', $body = null, $form = false ) {
	$args = array(
		'method' => 'GET',
		'timeout' => 6,
		'redirection' => 0,
		'limit_response_size' => 1048576,
		'headers' => array( 'Accept' => 'application/json' ),
	);
	if ( '' !== $token ) {
		$args['headers']['Authorization'] = 'Bearer ' . $token;
	}
	if ( null !== $body ) {
		$args['method'] = 'POST';
		$args['headers']['Content-Type'] = $form ? 'application/x-www-form-urlencoded' : 'application/json';
		$args['body'] = $form ? http_build_query( $body, '', '&' ) : wp_json_encode( $body );
	}
	$result = wp_safe_remote_request( $url, $args );
	if ( is_wp_error( $result ) ) {
		throw new \RuntimeException( $operation . ' could not reach the provider.' );
	}
	$status = (int) wp_remote_retrieve_response_code( $result );
	if ( 200 !== $status ) {
		throw new \RuntimeException( sprintf( '%s returned HTTP %d.', $operation, $status ) );
	}
	$data = json_decode( wp_remote_retrieve_body( $result ), true );
	if ( ! is_array( $data ) ) {
		throw new \RuntimeException( $operation . ' returned an invalid response.' );
	}
	return $data;
}

function secret( $path ) {
	$file = realpath( $path );
	$document_root = empty( $_SERVER['DOCUMENT_ROOT'] ) ? false : realpath( $_SERVER['DOCUMENT_ROOT'] );
	$roots = array_filter( array( realpath( ABSPATH ), $document_root ) );
	foreach ( $roots as $root ) {
		if ( $file && ( $file === $root || 0 === strpos( $file, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) ) {
			throw new \RuntimeException( 'Credentials must be stored outside the web root.' );
		}
	}
	if ( ! $file || ! is_file( $file ) || ! is_readable( $file ) || ( fileperms( $file ) & 0077 ) ) {
		throw new \RuntimeException( 'Credential file is unavailable or its permissions are too broad. Use mode 0600.' );
	}
	$value = file_get_contents( $file, false, null, 0, 16385 );
	if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 16384 ) {
		throw new \RuntimeException( 'Credential file is empty or invalid.' );
	}
	return trim( $value );
}

function base64url( $value ) {
	return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
}

function google_token( $file ) {
	$key = json_decode( secret( $file ), true );
	if ( ! function_exists( 'openssl_sign' ) || 'service_account' !== ( $key['type'] ?? '' ) ||
		! is_email( $key['client_email'] ?? '' ) || empty( $key['private_key'] ) ) {
		throw new \RuntimeException( 'Google service account credentials or PHP OpenSSL are unavailable.' );
	}
	$endpoint = 'https://oauth2.googleapis.com/token';
	$now = time();
	$claims = array(
		'iss' => $key['client_email'], 'aud' => $endpoint, 'iat' => $now, 'exp' => $now + 900,
		'scope' => 'https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly',
	);
	$message = base64url( '{"alg":"RS256","typ":"JWT"}' ) . '.' . base64url( wp_json_encode( $claims ) );
	if ( ! @openssl_sign( $message, $signature, $key['private_key'], OPENSSL_ALGO_SHA256 ) ) {
		throw new \RuntimeException( 'Google service account signing failed.' );
	}
	$data = request( $endpoint, 'Google authorization', '', array(
		'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
		'assertion' => $message . '.' . base64url( $signature ),
	), true );
	if ( empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
		throw new \RuntimeException( 'Google authorization returned no token.' );
	}
	return $data['access_token'];
}

function page_path( $url ) {
	return '/' . trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
}

function search( $config, $range, $token ) {
	$url = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $config['search_site'] ) . '/searchAnalytics/query';
	$base = array( 'startDate' => $range['start'], 'endDate' => $range['end'], 'type' => 'web', 'dataState' => 'final' );
	$daily = request( $url, 'Search Console daily report', $token, $base + array( 'dimensions' => array( 'date' ), 'rowLimit' => 28 ) );
	$queries = request( $url, 'Search Console queries', $token, $base + array( 'dimensions' => array( 'query' ), 'rowLimit' => 20 ) );
	$pages = array();
	if ( $config['pages'] ) {
		$urls = array_map( static function ( $slug ) use ( $config ) {
			return preg_quote( 'https://' . $config['ga_host'] . '/' . $slug, '~' );
		}, array_keys( $config['pages'] ) );
		$report = request( $url, 'Search Console commercial pages', $token, $base + array(
			'dimensions' => array( 'page' ),
			'rowLimit' => 2 * count( $urls ),
			'dimensionFilterGroups' => array( array( 'filters' => array( array(
				'dimension' => 'page', 'operator' => 'includingRegex', 'expression' => '^(?:' . implode( '|', $urls ) . ')/?$',
			) ) ) ),
		) );
		foreach ( $report['rows'] ?? array() as $row ) {
			$path = page_path( $row['keys'][0] );
			$pages[ $path ]['clicks'] = ( $pages[ $path ]['clicks'] ?? 0 ) + (int) $row['clicks'];
			$pages[ $path ]['impressions'] = ( $pages[ $path ]['impressions'] ?? 0 ) + (int) $row['impressions'];
		}
	}
	$rows = $daily['rows'] ?? array();
	$clicks = $impressions = $weighted = 0;
	$latest = '';
	foreach ( $rows as $row ) {
		$clicks += (int) $row['clicks'];
		$impressions += (int) $row['impressions'];
		$weighted += (float) $row['position'] * (int) $row['impressions'];
		$latest = max( $latest, $row['keys'][0] );
	}
	return array(
		'clicks' => $clicks, 'impressions' => $impressions, 'latest' => $latest,
		'ctr' => $impressions ? 100 * $clicks / $impressions : null,
		'position' => $impressions ? $weighted / $impressions : null,
		'queries' => array_map( static function ( $row ) {
			return array( $row['keys'][0], (int) $row['clicks'], (int) $row['impressions'] );
		}, $queries['rows'] ?? array() ),
		'pages' => $pages,
	);
}

function exact_filter( $field, $value ) {
	return array( 'filter' => array( 'fieldName' => $field, 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $value ) ) );
}

function list_filter( $field, $values ) {
	return array( 'filter' => array( 'fieldName' => $field, 'inListFilter' => array( 'values' => $values ) ) );
}

function ga_report( $config, $range, $token, $dimensions, $metrics, $filters = array() ) {
	$url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . $config['ga_property'] . ':runReport';
	$filters = array_merge( array( exact_filter( 'hostName', $config['ga_host'] ) ), $filters );
	$data = request( $url, 'GA4 report (' . implode( ', ', $metrics ) . ')', $token, array(
		'dateRanges' => array( array( 'startDate' => $range['start'], 'endDate' => $range['end'] ) ),
		'dimensions' => array_map( static function ( $name ) { return array( 'name' => $name ); }, $dimensions ),
		'metrics' => array_map( static function ( $name ) { return array( 'name' => $name ); }, $metrics ),
		'dimensionFilter' => count( $filters ) === 1 ? $filters[0] : array( 'andGroup' => array( 'expressions' => $filters ) ),
		'limit' => '500',
	) );
	return array_map( static function ( $row ) {
		return array( array_column( $row['dimensionValues'] ?? array(), 'value' ), array_column( $row['metricValues'], 'value' ) );
	}, $data['rows'] ?? array() );
}

function analytics( $config, $range, $token ) {
	$sessions = ga_report( $config, $range, $token, array( 'sessionDefaultChannelGroup' ), array( 'sessions' ) );
	$totals = ga_report( $config, $range, $token, array(), array( 'sessions' ) );
	$events = ga_report( $config, $range, $token, array( 'eventName' ), array( 'eventCount', 'keyEvents' ), array( list_filter( 'eventName', array_keys( EVENTS ) ) ) );
	$summary = array_fill_keys( array_keys( EVENTS ), array( 0, 0 ) );
	foreach ( $events as list( $dimension, $metric ) ) {
		$summary[ $dimension[0] ] = array( (int) $metric[0], (float) $metric[1] );
	}
	$organic = 0;
	foreach ( $sessions as list( $dimension, $metric ) ) {
		if ( 'Organic Search' === $dimension[0] ) {
			$organic = (int) $metric[0];
		}
	}
	$pages = array();
	$paths = array();
	foreach ( array_keys( $config['pages'] ) as $slug ) {
		$paths[] = '/' . $slug;
		$paths[] = '/' . $slug . '/';
	}
	if ( $paths ) {
		$views = ga_report( $config, $range, $token, array( 'pagePath' ), array( 'screenPageViews' ), array( list_filter( 'pagePath', $paths ) ) );
		foreach ( $views as list( $dimension, $metric ) ) {
			$path = page_path( $dimension[0] );
			$pages[ $path ]['views'] = ( $pages[ $path ]['views'] ?? 0 ) + (int) $metric[0];
		}
		$leads = ga_report( $config, $range, $token, array( 'pagePath' ), array( 'eventCount' ), array(
			list_filter( 'pagePath', $paths ), exact_filter( 'eventName', 'generate_lead' ),
		) );
		foreach ( $leads as list( $dimension, $metric ) ) {
			$path = page_path( $dimension[0] );
			$pages[ $path ]['leads'] = ( $pages[ $path ]['leads'] ?? 0 ) + (int) $metric[0];
		}
	}
	return array(
		'sessions' => (int) ( $totals[0][1][0] ?? 0 ), 'organic' => $organic, 'events' => $summary, 'pages' => $pages,
	);
}

function calendly( $config, $range ) {
	$token = secret( $config['calendly_file'] );
	$account = request( 'https://api.calendly.com/users/me', 'Calendly account', $token );
	$user = $account['resource']['uri'] ?? '';
	if ( ! preg_match( '~^https://api\.calendly\.com/users/[a-f0-9-]+$~i', $user ) ) {
		throw new \RuntimeException( 'Calendly returned no user identifier.' );
	}
	$event_type = 'https://api.calendly.com/event_types/' . strtolower( $config['event_type'] );
	$type = request( $event_type, 'Calendly consultation event type', $token );
	$expected_url = untrailingslashit( $config['calendly_url'] );
	if ( '' === $expected_url || $expected_url !== untrailingslashit( $type['resource']['scheduling_url'] ?? '' ) ) {
		throw new \RuntimeException( 'Calendly event type does not match the configured consultation link.' );
	}
	$zone = new \DateTimeZone( 'Africa/Johannesburg' );
	$start = new \DateTimeImmutable( $range['start'], $zone );
	$end = ( new \DateTimeImmutable( $range['end'], $zone ) )->modify( '+1 day' );
	$filters = array(
		'user' => $user, 'count' => 100, 'min_start_time' => gmdate( 'c', $start->getTimestamp() - 1 ),
		'max_start_time' => gmdate( 'c', $end->getTimestamp() ), 'sort' => 'start_time:asc',
	);
	$counts = array( 'active' => 0, 'canceled' => 0 );
	$seen = array();
	for ( $page = 0; $page < 10; ++$page ) {
		$data = request( add_query_arg( $filters, 'https://api.calendly.com/scheduled_events' ), 'Calendly scheduled events', $token );
		if ( ! isset( $data['collection'], $data['pagination'] ) ) {
			throw new \RuntimeException( 'Calendly returned an incomplete event list.' );
		}
		foreach ( $data['collection'] as $event ) {
			$uri = $event['uri'];
			$when = strtotime( $event['start_time'] );
			if ( $event_type === $event['event_type'] && ! isset( $seen[ $uri ] ) &&
				isset( $counts[ $event['status'] ] ) && $when >= $start->getTimestamp() && $when < $end->getTimestamp() ) {
				$seen[ $uri ] = true;
				++$counts[ $event['status'] ];
			}
		}
		if ( empty( $data['pagination']['next_page_token'] ) ) {
			return $counts;
		}
		$filters['page_token'] = $data['pagination']['next_page_token'];
	}
	throw new \RuntimeException( 'Calendly returned more events than the refresh can process.' );
}

function leads( $config, $range ) {
	if ( ! post_type_exists( 'softkom_lead' ) ) {
		throw new \RuntimeException( 'The Softkom lead repository is unavailable.' );
	}
	$ids = get_posts( array(
		'post_type' => 'softkom_lead',
		'post_status' => array( 'publish', 'private', 'draft', 'pending' ),
		'posts_per_page' => -1,
		'fields' => 'ids',
		'post__not_in' => $config['excluded_leads'],
		'date_query' => array( array( 'after' => $range['start'], 'before' => $range['end'], 'inclusive' => true ) ),
		'meta_query' => array( array( 'key' => '_softkom_runtime_test_marker', 'compare' => 'NOT EXISTS' ) ),
	) );
	update_meta_cache( 'post', $ids );
	$counts = array( 'total' => count( $ids ), 'qualified' => null, 'organic' => 0 );
	if ( function_exists( 'softkom_funnel_cc_is_qualified' ) ) {
		$counts['qualified'] = count( array_filter( $ids, 'softkom_funnel_cc_is_qualified' ) );
	}
	foreach ( $ids as $id ) {
		if ( 'organic' === strtolower( trim( (string) get_post_meta( $id, '_softkom_traffic_medium', true ) ) ) ) {
			++$counts['organic'];
		}
	}
	return $counts;
}

function source_hash( $source, $config ) {
	$keys = array(
		'Search Console' => array( 'search_site', 'ga_host', 'google_file', 'pages' ),
		'GA4' => array( 'ga_property', 'ga_host', 'google_file', 'pages' ),
		'WordPress leads' => array( 'excluded_leads' ),
		'Calendly' => array( 'calendly_file', 'event_type', 'calendly_url' ),
	);
	return hash( 'sha256', wp_json_encode( array_intersect_key( $config, array_flip( $keys[ $source ] ) ) ) );
}

function sources() {
	return array( 'Search Console', 'GA4', 'WordPress leads', 'Calendly' );
}

function read_source( $source, $config, $range, &$google ) {
	if ( 'WordPress leads' === $source ) {
		return leads( $config, $range );
	}
	if ( 'Calendly' === $source ) {
		if ( '' === $config['calendly_file'] || ! preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $config['event_type'] ) ) {
			throw new \RuntimeException( 'Configure the Calendly token file and consultation event type UUID.' );
		}
		return calendly( $config, $range );
	}
	if ( 'GA4' === $source && ! preg_match( '/^[1-9][0-9]*$/', $config['ga_property'] ) ) {
		throw new \RuntimeException( 'Configure the numeric GA4 property ID.' );
	}
	if ( '' === $config['google_file'] ) {
		throw new \RuntimeException( 'Configure the Google service account credential file.' );
	}
	if ( null === $google ) {
		try {
			$google = google_token( $config['google_file'] );
		} catch ( \RuntimeException $problem ) {
			$google = $problem;
		}
	}
	if ( $google instanceof \RuntimeException ) {
		throw $google;
	}
	return 'GA4' === $source ? analytics( $config, $range, $google ) : search( $config, $range, $google );
}

function refresh() {
	global $wpdb;
	$lock = 'softkom_reporting_' . md5( DB_NAME . ':' . $wpdb->options );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		return;
	}
	try {
		$config = config();
		$snapshot = get_option( OPTION, array() );
		$google = null;
		foreach ( sources() as $source ) {
			$range = date_range( $source );
			$hash = source_hash( $source, $config );
			$record = $snapshot[ $source ] ?? array();
			if ( ( $record['config'] ?? '' ) !== $hash ) {
				$record = array( 'config' => $hash );
			}
			$record['attempt'] = time();
			try {
				$record['data'] = read_source( $source, $config, $range, $google );
				$record['range'] = $range;
				$record['updated'] = time();
				unset( $record['error'] );
			} catch ( \RuntimeException $problem ) {
				$record['error'] = $problem->getMessage();
			} catch ( \Throwable $problem ) {
				$record['error'] = 'The report encountered an unexpected error.';
			}
			$snapshot[ $source ] = $record;
			update_option( OPTION, $snapshot, false );
		}
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

function activate() {
	if ( ! wp_next_scheduled( CRON ) ) {
		$result = wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', CRON, array(), true );
		if ( true !== $result ) {
			wp_die( esc_html( 'Softkom Reporting could not schedule automatic refresh.' ) );
		}
	}
}

function deactivate() {
	wp_clear_scheduled_hook( CRON );
	wp_clear_scheduled_hook( CRON . '_manual' );
}

function require_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html( 'Administrator access is required.' ), '', array( 'response' => 403 ) );
	}
}

function queue_refresh() {
	require_admin();
	check_admin_referer( CRON );
	$queued = wp_next_scheduled( CRON . '_manual' ) ||
		wp_schedule_single_event( time(), CRON . '_manual' );
	wp_safe_redirect( add_query_arg( 'refresh', $queued ? 'queued' : 'failed', admin_url( 'index.php?page=' . PAGE ) ) );
	exit;
}

function value( $number, $decimals = 0, $suffix = '' ) {
	return null === $number ? '—' : number_format_i18n( $number, $decimals ) . $suffix;
}

function table( $headings, $rows ) {
	echo '<table class="widefat striped"><thead><tr>';
	foreach ( $headings as $heading ) {
		echo '<th scope="col">' . esc_html( $heading ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ( $rows as $row ) {
		echo '<tr>';
		foreach ( array_values( $row ) as $index => $cell ) {
			echo 0 === $index ? '<th scope="row">' . esc_html( $cell ) . '</th>' : '<td>' . esc_html( $cell ) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table>';
}

function render() {
	require_admin();
	$config = config();
	$snapshot = get_option( OPTION, array() );
	$reports = array();
	$status = array();
	foreach ( sources() as $source ) {
		$entry = $snapshot[ $source ] ?? array();
		if ( ( $entry['config'] ?? '' ) !== source_hash( $source, $config ) ) {
			$entry = array();
		}
		$reports[ $source ] = $entry['data'] ?? null;
		$note = $entry['error'] ?? ( isset( $entry['updated'] ) ? 'OK' : 'Awaiting first refresh' );
		if ( isset( $entry['updated'] ) && ( isset( $entry['error'] ) || $entry['range'] !== date_range( $source ) || $entry['updated'] < time() - 2 * HOUR_IN_SECONDS ) ) {
			$note = 'Showing last successful data. ' . ( $entry['error'] ?? 'Refresh overdue.' );
		}
		$status[] = array(
			$source, $note,
			isset( $entry['range'] ) ? $entry['range']['start'] . ' to ' . $entry['range']['end'] : '—',
			isset( $entry['updated'] ) ? wp_date( 'Y-m-d H:i T', $entry['updated'] ) : '—',
		);
	}
	$gsc = $reports['Search Console'];
	$ga = $reports['GA4'];
	$wp = $reports['WordPress leads'];
	$cal = $reports['Calendly'];
	$queued = $_GET['refresh'] ?? '';
	$next = wp_next_scheduled( CRON );
	?>
	<div class="wrap">
		<h1>Softkom Reporting</h1>
		<p>Hourly refresh. The 28-day windows end today for leads and bookings, yesterday for GA4, and four days back for finalized Search Console data.</p>
		<?php if ( 'queued' === $queued ) : ?>
			<div class="notice notice-info"><p>Refresh queued. Reload after the WordPress cron runner has processed it.</p></div>
		<?php elseif ( 'failed' === $queued || ! $next ) : ?>
			<div class="notice notice-error"><p>WordPress could not schedule the reporting refresh.</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( CRON ); ?>">
			<?php wp_nonce_field( CRON ); ?>
			<?php submit_button( 'Queue refresh', 'secondary' ); ?>
		</form>
		<h2>Data sources</h2>
		<?php table( array( 'Source', 'Status', 'Data window', 'Last refreshed' ), $status ); ?>
		<h2>Organic search and conversions</h2>
		<?php
		$summary = array(
			array( 'Google web search clicks', value( $gsc['clicks'] ?? null ), 'Search Console' ),
			array( 'Google web search impressions', value( $gsc['impressions'] ?? null ), 'Search Console' ),
			array( 'Google web search click-through rate', value( $gsc['ctr'] ?? null, 2, '%' ), 'Search Console' ),
			array( 'Google web search average position', value( $gsc['position'] ?? null, 1 ), 'Search Console' ),
			array( 'Website sessions', value( $ga['sessions'] ?? null ), 'GA4' ),
			array( 'Organic Search sessions', value( $ga['organic'] ?? null ), 'GA4' ),
			array( 'New lead records', value( $wp['total'] ?? null ), 'WordPress' ),
			array( 'Sales-qualified lead records', value( $wp['qualified'] ?? null ), 'WordPress' ),
			array( 'Lead records tagged organic', value( $wp['organic'] ?? null ), 'WordPress' ),
			array( 'Active consultation bookings', value( $cal['active'] ?? null ), 'Calendly' ),
			array( 'Canceled consultation bookings', value( $cal['canceled'] ?? null ), 'Calendly' ),
		);
		table( array( 'Metric', 'Count or rate', 'Source' ), $summary );
		?>
		<p>Calendly counts use the consultation start date in South Africa time. GA4 and WordPress use their configured reporting time zones. Each source reports its own counts, with no person-level attribution.</p>
		<h2>GA4 funnel events</h2>
		<?php
		$rows = array();
		foreach ( EVENTS as $event => $label ) {
			$rows[] = array( $label, value( $ga['events'][ $event ][0] ?? null ), value( $ga['events'][ $event ][1] ?? null, 2 ) );
		}
		table( array( 'Event', 'Events', 'Key events in GA4' ), $rows );
		?>
		<p>A single submission can trigger multiple GA4 events. Calendly link clicks measure booking intent.</p>
		<h2>Commercial page performance</h2>
		<?php if ( ! $config['pages'] ) : ?>
			<p>The Softkom commercial page registry is unavailable on this installation.</p>
		<?php else : ?>
			<?php
			$rows = array();
			foreach ( $config['pages'] as $slug => $label ) {
				$path = '/' . $slug;
				$rows[] = array(
					$label,
					value( null === $gsc ? null : ( $gsc['pages'][ $path ]['clicks'] ?? 0 ) ),
					value( null === $gsc ? null : ( $gsc['pages'][ $path ]['impressions'] ?? 0 ) ),
					value( null === $ga ? null : ( $ga['pages'][ $path ]['views'] ?? 0 ) ),
					value( null === $ga ? null : ( $ga['pages'][ $path ]['leads'] ?? 0 ) ),
				);
			}
			table( array( 'Page', 'Google clicks', 'Google impressions', 'GA4 views', 'GA4 lead events' ), $rows );
			?>
		<?php endif; ?>
		<h2>Top Google search queries</h2>
		<?php if ( ! empty( $gsc['queries'] ) ) : ?>
			<p>Latest day returned by Search Console <?php echo esc_html( $gsc['latest'] ?: '—' ); ?>.</p>
			<?php table( array( 'Query', 'Clicks', 'Impressions' ), $gsc['queries'] ); ?>
		<?php else : ?>
			<p><?php echo esc_html( null === $gsc ? 'Search Console data is unavailable.' : 'Search Console returned no query rows for this window.' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

register_activation_hook( __FILE__, __NAMESPACE__ . '\activate' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\deactivate' );
add_action( CRON, __NAMESPACE__ . '\refresh' );
add_action( CRON . '_manual', __NAMESPACE__ . '\refresh' );
add_action( 'admin_post_' . CRON, __NAMESPACE__ . '\queue_refresh' );
add_action( 'admin_menu', static function () {
	add_dashboard_page( 'Softkom Reporting', 'Softkom Reporting', 'manage_options', PAGE, __NAMESPACE__ . '\render' );
} );
