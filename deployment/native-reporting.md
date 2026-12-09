# Softkom Reporting on Truehost

The regular WordPress plugin lives in `wp-content/plugins/softkom-reporting/`.
It adds **Dashboard → Softkom Reporting** for users with `manage_options`.
It reads existing lead records and provider reports. It adds no public endpoints or tracking code.

## Provider access

- Use a dedicated Google service account in an existing eligible Google Cloud project. Enable the
  Google Search Console API and Google Analytics Data API. Add that account to the exact Search
  Console property with Restricted access and to the corresponding Analytics property with Viewer access.
  Obtain the numeric GA4 property ID from property settings. The web stream measurement ID is a separate identifier.
- Create a Calendly personal access token for the user who owns the website's 30-minute consultation.
  Use the `users:read`, `event_types:read`, and `scheduled_events:read` scopes. Find the consultation
  event type via List User Event Types, matching `https://calendly.com/darren-softkomsolutions/30min`.
  Use the UUID from the event type API URI.
- Place the service account JSON and the Calendly token in separate files outside all document roots,
  owned by the WordPress PHP account with permissions `0600`. Store only the token text in its file.
  Keep both files out of Git, WordPress uploads, and release artifacts. PHP requires OpenSSL and outbound
  HTTPS to Google's APIs and `api.calendly.com`.

## Site configuration

Set these constants before WordPress is loaded from each site's `wp-config.php`. Use each site's
existing private configuration conventions and replace the sample values.

```php
define( 'SOFTKOM_REPORTING_GOOGLE_KEY_FILE', '/home/ACCOUNT/private-reporting/google.json' );
define( 'SOFTKOM_REPORTING_SEARCH_SITE', 'https://softkomsolutions.com/' );
define( 'SOFTKOM_REPORTING_GA4_PROPERTY', 'NUMERIC_PROPERTY_ID' );
define( 'SOFTKOM_REPORTING_GA4_HOST', 'softkomsolutions.com' );
define( 'SOFTKOM_REPORTING_CALENDLY_TOKEN_FILE', '/home/ACCOUNT/private-reporting/calendly.token' );
define( 'SOFTKOM_REPORTING_CALENDLY_EVENT_TYPE', 'EVENT_TYPE_UUID' );
define( 'SOFTKOM_REPORTING_CALENDLY_SCHEDULING_URL', 'https://calendly.com/darren-softkomsolutions/30min' );
define( 'SOFTKOM_REPORTING_EXCLUDED_LEAD_IDS', array() );
```

Use the exclusion list for confirmed legacy test and spam record IDs on each site.
The plugin automatically excludes records tagged with the existing runtime test marker
and counts published, private, draft, and pending lead records. Search Console page
rows use the production hostname and the commercial registry in Softkom Search Discovery.
Set the WordPress timezone to match the GA4 property for window boundaries, or verify
the displayed GA4 date range manually when the two differ.

## Stage, release, and verify

1. Check the staging and production WordPress directories and verify that they use separate
   databases and configuration. From the repository root, package only this plugin with
   `(cd wp-content/plugins && zip -r /tmp/softkom-reporting.zip softkom-reporting)`.
2. Install and activate on the existing staging WordPress site. Check the Dashboard menu
   with an administrator and an editor. Confirm that the editor is denied via a direct
   dashboard URL and that an administrator's refresh POST requires a valid nonce.
3. Enter the private provider configuration using the staging site path. Queue a refresh.
   For WP-CLI, use `wp --path=<staging-root> eval 'Softkom\Reporting\refresh();'`. This runs the report without consuming the scheduled event.
   Confirm all four source statuses and compare the same labeled windows against
   Search Console Performance (Web, site totals and selected pages), GA4 (hostname,
   channel and event filters), WordPress leads, and Calendly's scheduled and canceled
   consultations. Calendly counts consultation start dates in South Africa time.
4. Check that the hourly hook is scheduled and its last successful refresh advances
   on the existing WordPress cron runner. Confirm that a provider error shows the last
   successful data window when one exists, and that an unconfigured source shows no number.
5. Install the same plugin artifact in production after staging passes. Apply only the
   production-specific configuration. Repeat the same verification and confirm that
   the homepage, contact page, and assessment entry load and preserve their existing CTAs.
   Reuse the existing Truehost cron runner. No separate service is required.
6. To roll back, deactivate Softkom Reporting. Both reporting cron hooks are cleared by
   deactivation. The plugin's cached aggregates stay in its own WordPress option.

GA4 event counts, WordPress lead records, and Calendly appointments each have a distinct
definition and date window. Compare them with their respective sources. They are not
deduplicated across providers and do not establish person-level attribution.
