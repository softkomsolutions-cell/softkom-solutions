<?php
/**
 * Run on an isolated WordPress instance with Softkom Reporting active.
 * Example: wp eval-file tests/run-native-reporting-qa.php
 */

use Softkom\Reporting as Reporting;

if ( ! defined( 'ABSPATH' ) || ! function_exists( 'Softkom\Reporting\config' ) ) {
	throw new RuntimeException( 'Load this test through WordPress with Softkom Reporting active.' );
}

function softkom_reporting_qa( $passed, $label ) {
	if ( ! $passed ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

$config = Reporting\config();
$config['pages'] = array( 'assessment' => 'Assessment' );
$config['ga_property'] = '123456789';
$range = array( 'start' => '2026-11-01', 'end' => '2026-11-28' );
$token = 'offline-fixture';
$ga_calls = array();
$http = static function ( $pre, $args, $url ) use ( $token, &$ga_calls ) {
	if ( $token !== substr( $args['headers']['Authorization'] ?? '', 7 ) || 0 !== $args['redirection'] ) {
		throw new RuntimeException( 'Bearer header or redirect policy is incorrect.' );
	}
	$body = json_decode( $args['body'] ?? '', true );
	if ( 0 === strpos( $url, 'https://www.googleapis.com/webmasters/v3/sites/' ) ) {
		$dimensions = $body['dimensions'];
		if ( array( 'date' ) === $dimensions ) {
			$rows = array(
				array( 'keys' => array( '2026-11-28' ), 'clicks' => 3, 'impressions' => 30, 'position' => 4 ),
				array( 'keys' => array( '2026-11-27' ), 'clicks' => 2, 'impressions' => 10, 'position' => 8 ),
			);
		} elseif ( array( 'page' ) === $dimensions ) {
			$regex = $body['dimensionFilterGroups'][0]['filters'][0]['expression'];
			softkom_reporting_qa( (bool) preg_match( '~' . $regex . '~', 'https://softkomsolutions.com/assessment/' ), 'Search Console selects the canonical commercial path' );
			$rows = array( array( 'keys' => array( 'https://softkomsolutions.com/assessment/' ), 'clicks' => 3, 'impressions' => 30 ) );
		} else {
			$rows = array( array( 'keys' => array( '<example>' ), 'clicks' => 3, 'impressions' => 30 ) );
		}
	} elseif ( 'https://analyticsdata.googleapis.com/v1beta/properties/123456789:runReport' === $url ) {
		$dimension = $body['dimensions'][0]['name'] ?? '';
		$metric = $body['metrics'][0]['name'];
		$ga_calls[] = $metric;
		$values = array(
			'sessionDefaultChannelGroup:sessions' => array( array( 'Organic Search', 4 ) ),
			':sessions' => array( array( '', 10 ) ),
			'eventName:eventCount' => array( array( 'generate_lead', 2, 1 ) ),
			'pagePath:screenPageViews' => array( array( '/assessment', 7 ), array( '/assessment/', 8 ) ),
			'pagePath:eventCount' => array( array( '/assessment/', 2 ) ),
		);
		$rows = array_map( static function ( $item ) use ( $dimension ) {
			$label = array_shift( $item );
			return array(
				'dimensionValues' => $dimension ? array( array( 'value' => $label ) ) : array(),
				'metricValues' => array_map( static function ( $number ) { return array( 'value' => (string) $number ); }, $item ),
			);
		}, $values[ "$dimension:$metric" ] );
	} else {
		throw new RuntimeException( 'Unexpected provider endpoint.' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'rows' => $rows ) ) );
};

add_filter( 'pre_http_request', $http, 10, 3 );
try {
	$search = Reporting\search( $config, $range, $token );
	softkom_reporting_qa( 5 === $search['clicks'] && 40 === $search['impressions'] && 12.5 === $search['ctr'] && 5.0 === (float) $search['position'], 'Search Console totals, click-through rate and weighted position' );
	softkom_reporting_qa( '2026-11-28' === $search['latest'] && 3 === $search['pages']['/assessment']['clicks'], 'Search Console latest day and page data' );

	$ga = Reporting\analytics( $config, $range, $token );
	softkom_reporting_qa( 10 === $ga['sessions'] && 4 === $ga['organic'], 'GA4 total and organic sessions' );
	softkom_reporting_qa( array( 2, 1.0 ) === $ga['events']['generate_lead'] && array( 0, 0 ) === $ga['events']['calendly_click'], 'GA4 event counts and confirmed zero rows' );
	softkom_reporting_qa( 15 === $ga['pages']['/assessment']['views'] && 2 === $ga['pages']['/assessment']['leads'], 'GA4 commercial pages combine slash variants' );
	softkom_reporting_qa( 5 === count( $ga_calls ), 'GA4 refresh uses five bounded reports' );

	ob_start();
	Reporting\table( array( 'Query' ), $search['queries'] );
	$html = ob_get_clean();
	softkom_reporting_qa( false !== strpos( $html, '&lt;example&gt;' ) && false === strpos( $html, '<example>' ), 'Reporting escapes text supplied by providers' );
	softkom_reporting_qa( false !== wp_next_scheduled( Reporting\CRON ), 'WordPress schedules automatic reporting on activation' );
} finally {
	remove_filter( 'pre_http_request', $http, 10 );
}

$uuid = 'deadcafe-1234-5678-9876-112233445566';
$type_url = 'https://api.calendly.com/event_types/' . $uuid;
$config['event_type'] = $uuid;
$config['calendly_url'] = 'https://calendly.com/darren-softkomsolutions/30min/';
$config['calendly_file'] = tempnam( sys_get_temp_dir(), 'reporting-test-' );
file_put_contents( $config['calendly_file'], $token );
chmod( $config['calendly_file'], 0600 );

$calendly_http = static function ( $pre, $args, $url ) use ( $type_url, $token ) {
	if ( 'Bearer ' . $token !== ( $args['headers']['Authorization'] ?? '' ) ) {
		throw new RuntimeException( 'Calendly bearer header is missing.' );
	}
	if ( 'https://api.calendly.com/users/me' === $url ) {
		$data = array( 'resource' => array( 'uri' => 'https://api.calendly.com/users/deadcafe-1234-5678-9876-112233445566' ) );
	} elseif ( $type_url === $url ) {
		$data = array( 'resource' => array( 'scheduling_url' => 'https://calendly.com/darren-softkomsolutions/30min' ) );
	} else {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$event = array( 'uri' => 'test-active', 'event_type' => $type_url, 'status' => 'active', 'start_time' => '2026-11-01T08:00:00Z' );
		$second = ! empty( $query['page_token'] );
		$data = array(
			'collection' => $second ? array( $event, array_merge( $event, array( 'uri' => 'test-canceled', 'status' => 'canceled' ) ) )
				: array( $event, array_merge( $event, array( 'uri' => 'test-other-type', 'event_type' => 'other' ) ),
					array_merge( $event, array( 'uri' => 'test-outside-window', 'start_time' => '2026-11-28T22:00:00Z' ) ) ),
			'pagination' => array( 'next_page_token' => $second ? null : 'next' ),
		);
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $data ) );
};
add_filter( 'pre_http_request', $calendly_http, 10, 3 );
try {
	softkom_reporting_qa( array( 'active' => 1, 'canceled' => 1 ) === Reporting\calendly( $config, $range ),
		'Calendly follows pagination and filters the event type, local date boundaries and duplicate rows' );
	$config['calendly_url'] = 'https://calendly.com/softkomsolutions/30mins';
	try {
		Reporting\calendly( $config, $range );
		throw new LogicException( 'Calendly accepted the wrong consultation URL.' );
	} catch ( RuntimeException $error ) {
		softkom_reporting_qa( false !== strpos( $error->getMessage(), 'configured consultation link' ),
			'Calendly rejects an event that has the wrong scheduling URL' );
	}
} finally {
	remove_filter( 'pre_http_request', $calendly_http, 10 );
	unlink( $config['calendly_file'] );
}
