<?php
/**
 * Plugin Name: Event Schema Injector
 * Plugin URI:  https://github.com/capacityinteractivedan/schema-injector
 * Description: Injects Schema.org Event structured data from a CSV. Fixes SchemaApp limitations: full TheaterEvent type, inline offers with pricing, timezone-aware dates, and AggregateOffer support.
 * Version: 3.0.2
 * Author:      Daniel Titmuss
 * License:     GPL v2 or later
 * Text Domain: event-schema-injector
 */

// Prevent this file from being accessed directly in a browser.
// ABSPATH is a constant WordPress defines when it loads. If it's not defined,
// someone is trying to open this file directly rather than through WordPress.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Register convenient constants for this plugin's URL and file path.
// These aren't used heavily in this plugin but are useful if you ever
// need to enqueue assets (CSS/JS) in a future version.
define( 'ESI_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'ESI_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );

/**
 * Main plugin class. Wrapping everything in a class prevents our function and
 * variable names from colliding with other plugins that might use the same names.
 */
class EventSchemaInjector {

    /**
     * In-memory cache for the current request. Once we load the CSV data from
     * the database cache, we store it here so we don't hit the database again
     * if inject_event_schema() is somehow called more than once per page load.
     */
    private $csv_data_cache = null;

    /**
     * Constructor: called the moment WordPress instantiates this class.
     * We hook into 'init' — a WordPress action that fires early on every
     * page load, after WordPress itself is set up but before any page content
     * is generated. This is the standard safe place to register our own hooks.
     */
    public function __construct() {
        add_action( 'init', array( $this, 'init' ) );
    }

    /**
     * Registers all the hooks this plugin needs.
     * - wp_head: fires when WordPress outputs the <head> section of every page.
     *   We use this to inject our JSON-LD schema script tag.
     * - admin_menu / admin_init: only registered when we're in the WP admin,
     *   to add our settings page under Settings → Event Schema.
     */
    public function init() {
        if ( get_option( 'esi_enabled', 1 ) ) {
            // Priority 5 means we run early in wp_head, before most other plugins.
            // Lower number = earlier execution. Default priority is 10.
            add_action( 'wp_head', array( $this, 'inject_event_schema' ), 5 );
        }
        if ( is_admin() ) {
            add_action( 'admin_menu',  array( $this, 'add_admin_menu' ) );
            add_action( 'admin_init',  array( $this, 'register_settings' ) );
        }
    }

    // -------------------------------------------------------------------------
    // DATA LOADING & CACHING
    // -------------------------------------------------------------------------

    /**
     * Loads and returns all CSV event data, structured as an array keyed by
     * MainPageURL. Uses a three-tier caching strategy to avoid reading the
     * CSV file on every page load:
     *
     *   Tier 1: $this->csv_data_cache — in-memory, lives only for this request.
     *   Tier 2: WordPress transient    — stored in the database, lasts 12 hours.
     *   Tier 3: The CSV file itself    — only read when both caches are empty.
     *
     * This means the CSV file is typically only read once every 12 hours,
     * regardless of how much traffic the site gets.
     */
    private function load_csv_data() {

        // Tier 1: already loaded this request, return immediately.
        if ( $this->csv_data_cache !== null ) {
            return $this->csv_data_cache;
        }

        // Tier 2: check WordPress's transient cache (stored in the database).
        // get_transient() returns false if the key doesn't exist or has expired.
        $cached = get_transient( 'esi_processed_events_data' );
        if ( $cached !== false ) {
            $this->csv_data_cache = $cached;
            return $cached;
        }

        // Tier 3: cache is empty, so read the CSV file from disk.
        $csv_file_path = get_option( 'esi_csv_file_path' );
        if ( ! $csv_file_path || ! file_exists( $csv_file_path ) || ! is_readable( $csv_file_path ) ) {
            return array(); // No file configured or accessible — nothing to do.
        }

        // Read the CSV row by row using PHP's built-in fgetcsv(),
        // which correctly handles quoted fields, commas inside values, etc.
        $event_data = array();
        if ( ( $handle = fopen( $csv_file_path, 'r' ) ) !== false ) {

            // The first row is always the header row (column names).
            $headers = fgetcsv( $handle );
            if ( $headers !== false ) {

                // Strip the BOM (Byte Order Mark) that Excel sometimes silently
                // adds to the start of CSV files. If left in, it corrupts the
                // first column name and nothing matches.
                if ( isset( $headers[0] ) ) {
                    $headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $headers[0] );
                }
                $trimmed_headers = array_map( 'trim', $headers );

                // Read each subsequent row and combine it with the headers
                // to produce an associative array like:
                // [ 'MainPageURL' => '...', 'EventName' => '...', ... ]
                while ( ( $row = fgetcsv( $handle ) ) !== false ) {
                    // Skip malformed rows where the column count doesn't match.
                    if ( count( $trimmed_headers ) === count( $row ) ) {
                        $event_data[] = array_combine( $trimmed_headers, $row );
                    }
                }
            }
            fclose( $handle );
        }

        // Re-structure the flat array of rows into a lookup table keyed by
        // MainPageURL. This is the key performance optimisation: instead of
        // looping through every row on every page load to find matches, we
        // do one O(1) array key lookup. Think of it like an index in a database.
        //
        // Result looks like:
        // [
        //   'https://example.com/events/show-a/' => [ row1, row2, row3 ],
        //   'https://example.com/events/show-b/' => [ row4, row5 ],
        // ]
        $processed = array();
        foreach ( $event_data as $row ) {
            if ( ! empty( $row['MainPageURL'] ) ) {
                $url = trim( $row['MainPageURL'] );
                if ( ! isset( $processed[ $url ] ) ) {
                    $processed[ $url ] = array();
                }
                $processed[ $url ][] = $row;
            }
        }

        // Store the processed data in the database transient for 12 hours.
        // After 12 hours WordPress automatically expires it and the next
        // page load will re-read the CSV. Use the "Clear Cache" button in
        // the admin UI to force an immediate refresh.
        set_transient( 'esi_processed_events_data', $processed, 12 * HOUR_IN_SECONDS );
        $this->csv_data_cache = $processed;
        return $processed;
    }

    /**
     * Finds all CSV rows matching the current page's canonical URL.
     * Tries an exact match first, then retries with/without a trailing slash
     * as a fallback, since CSV authors sometimes omit it inconsistently.
     */
    private function find_events_for_url( $processed_data, $canonical_url ) {
        if ( isset( $processed_data[ $canonical_url ] ) ) {
            return $processed_data[ $canonical_url ];
        }
        // Fallback: try both trailing-slash variants.
        $alt = rtrim( $canonical_url, '/' );
        return $processed_data[ $alt ] ?? $processed_data[ $alt . '/' ] ?? array();
    }

    // -------------------------------------------------------------------------
    // SCHEMA GENERATION
    // -------------------------------------------------------------------------

    /**
     * Recursively removes null values, empty strings, and empty arrays from
     * a schema node before it's encoded as JSON.
     *
     * This keeps the JSON-LD output clean — Google's Rich Results Test
     * can flag empty properties as warnings, so we only output fields
     * that actually have values.
     */
    private function clean( $array ) {
        foreach ( $array as $key => &$value ) {
            if ( is_array( $value ) ) {
                $value = $this->clean( $value ); // Recurse into nested arrays.
            }
        }
        return array_filter( $array, function ( $v ) {
            return ! is_null( $v ) && $v !== '' && ( ! is_array( $v ) || ! empty( $v ) );
        } );
    }

    /**
     * Core schema builder. Takes all the CSV rows for a single WordPress page
     * and returns an array of Schema.org Event nodes — one per performance.
     *
     * The key insight is that one page (e.g. /events/come-from-away/) typically
     * has many individual performances. Each unique EventInstanceURL in the CSV
     * becomes its own Event node in the output JSON-LD.
     *
     * Why this beats SchemaApp for our use case:
     *  1. @type is TheaterEvent (not just generic Event)
     *  2. Offers are embedded directly inside each event node — no broken
     *     cross-references via @id that get cut off at nesting level 3
     *  3. Multiple price tiers automatically produce an AggregateOffer
     *  4. startDate/endDate timezone offsets are preserved exactly as typed in CSV
     *  5. validFrom/validThrough are included so Google knows offers are current
     */
    private function generate_schema( $event_rows ) {
        if ( empty( $event_rows ) ) {
            return null;
        }

        // Group all rows by their EventInstanceURL (i.e. individual performance URL).
        // Each unique EventInstanceURL = one Event node in the final schema.
        // Multiple rows with the same EventInstanceURL = multiple price tiers
        // for that same performance (which become an AggregateOffer).
        $grouped = array();
        foreach ( $event_rows as $row ) {
            $key = ! empty( $row['EventInstanceURL'] ) ? trim( $row['EventInstanceURL'] ) : null;
            if ( ! $key ) {
                continue; // Skip rows with no instance URL — can't build a valid event node.
            }
            if ( ! isset( $grouped[ $key ] ) ) {
                $grouped[ $key ] = array();
            }
            $grouped[ $key ][] = $row;
        }

        $schema_items = array();

        foreach ( $grouped as $instance_url => $rows ) {
            // All rows for the same performance share the same event metadata.
            // We only need the first row for event-level fields; the full $rows
            // array is passed to build_offers() to handle multiple price tiers.
            $first = $rows[0];

            // Allow the event type to be overridden per-row in the CSV.
            // Defaults to TheaterEvent, which is more specific than Event
            // and signals to Google this is a stage production.
            $event_type = ! empty( $first['EventType'] ) ? trim( $first['EventType'] ) : 'TheaterEvent';

            // Build the offers structure separately (may be Offer or AggregateOffer
            // depending on how many price tiers are in the CSV for this performance).
            $offers = $this->build_offers( $rows, $instance_url );

            // Assemble the complete Event node. The @context and @type tell
            // Google's crawler this is a Schema.org structured data object.
            // The @id is a unique identifier for this specific performance —
            // ideally the ticketing URL for that date/time.
            $event = array(
                '@context'            => 'https://schema.org',
                '@type'               => $event_type,
                '@id'                 => $instance_url,
                'name'                => $first['EventName'] ?? null,
                'description'         => $first['EventDescription'] ?? null,

                // Dates are written to the output EXACTLY as they appear in the CSV.
                // This is how we preserve timezone offsets that SchemaApp was stripping.
                // Format your CSV dates as: 2026-03-01T19:00:00-07:00
                // Arizona (no DST) is always -07:00.
                'startDate'           => $first['EventStartDate'] ?? null,
                'endDate'             => $first['EventEndDate'] ?? null,

                'url'                 => $instance_url,

                // Schema.org requires the full URI for enumeration values.
                // We store just the suffix in the CSV (e.g. "EventScheduled")
                // and prepend the base URI here, defaulting to EventScheduled
                // if the column is empty.
                'eventStatus'         => ! empty( $first['EventStatus'] )
                                            ? 'https://schema.org/' . trim( $first['EventStatus'] )
                                            : 'https://schema.org/EventScheduled',

                'eventAttendanceMode' => ! empty( $first['EventAttendanceMode'] )
                                            ? 'https://schema.org/' . trim( $first['EventAttendanceMode'] )
                                            : 'https://schema.org/OfflineEventAttendanceMode',

                'image'               => $first['EventImageURL'] ?? null,

                // These sub-objects are built by dedicated methods to keep this
                // method readable. Each returns null if data is missing,
                // and clean() will strip nulls before JSON encoding.
                'location'            => $this->build_location( $first ),
                'performer'           => $this->build_performer( $first ),
                'organizer'           => $this->build_organizer( $first ),
                'offers'              => $offers,
            );

            // Strip any empty fields and add this event to the output list.
            $schema_items[] = $this->clean( $event );
        }

        return empty( $schema_items ) ? null : $schema_items;
    }

    /**
     * Builds the offers portion of the schema for a single performance.
     *
     * If the CSV has one row for this EventInstanceURL → outputs a single Offer.
     * If the CSV has multiple rows (different price tiers) → outputs an
     * AggregateOffer with lowPrice, highPrice, and offerCount automatically
     * calculated from the individual rows.
     *
     * The OfferURL must point to the actual purchase/checkout page — NOT the
     * show info page. This is the URL Google uses to populate the
     * "Tickets & information" panel in search results.
     */
    private function build_offers( $rows, $instance_url ) {
        $offers_data = array();

        foreach ( $rows as $row ) {
            // filter_var with FILTER_VALIDATE_FLOAT ensures the price is a valid
            // number. Returns null if the value is empty or non-numeric, which
            // clean() will later strip from the output.
            $price    = isset( $row['OfferPrice'] ) ? filter_var( $row['OfferPrice'], FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE ) : null;
            $currency = ! empty( $row['OfferCurrency'] ) ? trim( $row['OfferCurrency'] ) : null;

            // If a row has no price or currency, it has no offer data — skip it.
            if ( $price === null && $currency === null ) {
                continue;
            }

            $offer = array(
                'price'         => $price,
                'priceCurrency' => $currency,
                'name'          => ! empty( $row['OfferName'] )   ? trim( $row['OfferName'] )  : null,
                'url'           => ! empty( $row['OfferURL'] )    ? trim( $row['OfferURL'] )   : null,

                // Availability must be the full schema.org URI.
                // CSV stores just the suffix, e.g. "InStock".
                // Google requires InStock to show the event in the tickets panel.
                'availability'  => ! empty( $row['OfferAvailability'] )
                                        ? 'https://schema.org/' . trim( $row['OfferAvailability'] )
                                        : null,

                // validFrom/validThrough tell Google the offer is currently active.
                // Without these, Google may treat the offer as unverified and
                // prefer reseller listings that do include them.
                'validFrom'     => ! empty( $row['OfferValidFrom'] )    ? trim( $row['OfferValidFrom'] )    : null,
                'validThrough'  => ! empty( $row['OfferValidThrough'] ) ? trim( $row['OfferValidThrough'] ) : null,
            );

            // OfferID is optional — only add it if the CSV provides one.
            if ( ! empty( $row['OfferID'] ) ) {
                $offer['@id'] = trim( $row['OfferID'] );
            }

            $offers_data[] = $offer;
        }

        if ( empty( $offers_data ) ) {
            return null; // No offer data found for this performance.
        }

        // Single price tier: output a plain Offer node.
        if ( count( $offers_data ) === 1 ) {
            return array_merge( array( '@type' => 'Offer' ), $this->clean( $offers_data[0] ) );
        }

        // Multiple price tiers: collapse into an AggregateOffer.
        // Extract all numeric prices so we can calculate min/max.
        $prices   = array_filter( array_column( $offers_data, 'price' ), 'is_numeric' );
        $currency = $offers_data[0]['priceCurrency'] ?? null;

        // Use the first OfferURL we find — all tiers typically share the same
        // purchase page, so the first one is fine.
        $offer_url = null;
        foreach ( $offers_data as $o ) {
            if ( ! empty( $o['url'] ) ) {
                $offer_url = $o['url'];
                break;
            }
        }

        // For AggregateOffer, use the earliest validFrom across all tiers
        // and the latest validThrough — so the window covers all tiers.
        $valid_froms    = array_filter( array_column( $offers_data, 'validFrom' ) );
        $valid_throughs = array_filter( array_column( $offers_data, 'validThrough' ) );

        $aggregate = array(
            '@type'         => 'AggregateOffer',
            'url'           => $offer_url,
            'priceCurrency' => $currency,
            'lowPrice'      => ! empty( $prices ) ? min( $prices ) : null,
            'highPrice'     => ! empty( $prices ) ? max( $prices ) : null,
            'offerCount'    => count( $offers_data ), // Total number of price tiers.
            'availability'  => $offers_data[0]['availability'] ?? null,
            'validFrom'     => ! empty( $valid_froms )    ? min( $valid_froms )    : null,
            'validThrough'  => ! empty( $valid_throughs ) ? max( $valid_throughs ) : null,
        );

        return $this->clean( $aggregate );
    }

    /**
     * Builds the location node for an event.
     * Defaults to Place but accepts PerformingArtsTheater or any other
     * schema.org sub-type via the VenueType column.
     * Optionally adds geo coordinates if VenueLatitude/VenueLongitude are present.
     */
    private function build_location( $row ) {
        $location_type = ! empty( $row['VenueType'] ) ? trim( $row['VenueType'] ) : 'Place';

        $location = array(
            '@type'   => $location_type,
            'name'    => $row['VenueName'] ?? null,
            'address' => $this->clean( array(
                '@type'           => 'PostalAddress',
                'streetAddress'   => $row['VenueStreetAddress'] ?? null,
                'addressLocality' => $row['VenueLocality'] ?? null,   // City
                'addressRegion'   => $row['VenueRegion'] ?? null,     // State abbreviation, e.g. AZ
                'postalCode'      => $row['VenuePostalCode'] ?? null,
                'addressCountry'  => $row['VenueCountry'] ?? null,    // ISO code, e.g. US
            ) ),
        );

        // Geo coordinates are optional but help Google disambiguate venues
        // with similar names. Only add if both values are present.
        if ( ! empty( $row['VenueLatitude'] ) && ! empty( $row['VenueLongitude'] ) ) {
            $location['geo'] = array(
                '@type'     => 'GeoCoordinates',
                'latitude'  => $row['VenueLatitude'],
                'longitude' => $row['VenueLongitude'],
            );
        }

        // @id gives the venue a stable, reusable identifier across all events.
        // Use a consistent URL fragment like https://yoursite.com/#VenueName.
        if ( ! empty( $row['VenueID'] ) ) {
            $location['@id'] = trim( $row['VenueID'] );
        }

        return $this->clean( $location );
    }

    /**
     * Builds the performer node. Returns null if no performer name is provided,
     * which clean() will strip from the parent event node.
     */
    private function build_performer( $row ) {
        if ( empty( $row['PerformerName'] ) ) {
            return null;
        }
        $performer = array(
            '@type' => ! empty( $row['PerformerType'] ) ? trim( $row['PerformerType'] ) : 'PerformingGroup',
            'name'  => trim( $row['PerformerName'] ),
        );
        if ( ! empty( $row['PerformerID'] ) ) {
            $performer['@id'] = trim( $row['PerformerID'] );
        }
        return $performer;
    }

    /**
     * Builds the organizer node. Returns null if no organizer name is provided.
     */
    private function build_organizer( $row ) {
        if ( empty( $row['OrganizerName'] ) ) {
            return null;
        }
        $organizer = array(
            '@type' => 'Organization',
            'name'  => trim( $row['OrganizerName'] ),
            'url'   => ! empty( $row['OrganizerURL'] ) ? trim( $row['OrganizerURL'] ) : null,
        );
        if ( ! empty( $row['OrganizerID'] ) ) {
            $organizer['@id'] = trim( $row['OrganizerID'] );
        }
        return $this->clean( $organizer );
    }

    // -------------------------------------------------------------------------
    // INJECTION
    // -------------------------------------------------------------------------

    /**
     * The main entry point called by wp_head on every page load.
     *
     * Gets the current page's canonical URL, looks it up in the cached CSV data,
     * and if matches are found, generates and outputs the JSON-LD schema block.
     * On pages with no matching CSV rows (e.g. the homepage, blog posts),
     * this returns immediately and outputs nothing.
     */
    public function inject_event_schema() {

        // wp_get_canonical_url() returns the definitive URL for this page as
        // WordPress understands it — same value used in the <link rel="canonical">
        // tag. We use this as the lookup key into our CSV data.
        $canonical_url = wp_get_canonical_url();
        if ( ! $canonical_url ) {
            return;
        }

        $csv_data = $this->load_csv_data();
        if ( empty( $csv_data ) ) {
            return; // No CSV uploaded yet.
        }

        $matching_rows = $this->find_events_for_url( $csv_data, $canonical_url );
        if ( empty( $matching_rows ) ) {
            return; // This page has no events in the CSV — output nothing.
        }

        $schema = $this->generate_schema( $matching_rows );
        if ( empty( $schema ) ) {
            return;
        }

        // Output the JSON-LD script block. This is the standard way to embed
        // structured data — it's invisible to users but readable by Google.
        // wp_json_encode is WordPress's safe wrapper around json_encode.
        // JSON_UNESCAPED_SLASHES keeps URLs readable (no \/ escaping).
        // JSON_PRETTY_PRINT makes the output human-readable for debugging.
        // JSON_HEX_TAG and JSON_HEX_AMP encode < > & as < > &.
        // This is a SECURITY requirement, not cosmetic: without it, a CSV value
        // containing "</script>" would close this tag early and let whatever
        // follows run as JavaScript on the public page. Search engines decode
        // these escapes back to the original characters, so the schema is unchanged.
        echo "\n" . '<script type="application/ld+json">' . "\n";
        echo wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP );
        echo "\n" . '</script>' . "\n";
    }

    // -------------------------------------------------------------------------
    // ADMIN
    // -------------------------------------------------------------------------

    /**
     * Registers the settings page under Settings → Event Schema in the WP admin.
     * manage_options is the capability required to access it (i.e. admins only).
     */
    public function add_admin_menu() {
        add_options_page(
            'Event Schema Settings',  // Page <title>
            'Event Schema',           // Menu label
            'manage_options',         // Required capability
            'event-schema-injector',  // URL slug: /wp-admin/options-general.php?page=event-schema-injector
            array( $this, 'admin_page' )
        );
    }

    /**
     * Registers our settings with WordPress so they can be safely saved.
     * Any option saved via the settings API is automatically sanitized.
     */
    public function register_settings() {
        register_setting( 'esi_settings', 'esi_csv_file_path' );
        register_setting( 'esi_settings', 'esi_enabled' );
    }

    /**
     * Renders the admin settings page HTML.
     * Handles both the form display and form submission (save + CSV upload).
     */
    public function admin_page() {

        // Process form submission. wp_verify_nonce() checks the hidden nonce
        // token to confirm this POST came from our own form, not a forged
        // cross-site request. This is standard WordPress CSRF protection.
        if (
            isset( $_POST['submit'] ) &&
            isset( $_POST['esi_csv_upload_nonce'] ) &&
            wp_verify_nonce( $_POST['esi_csv_upload_nonce'], 'esi_csv_upload_action' )
        ) {
            update_option( 'esi_enabled', isset( $_POST['esi_enabled'] ) ? 1 : 0 );
            if ( isset( $_FILES['esi_csv_file'] ) && $_FILES['esi_csv_file']['error'] === UPLOAD_ERR_OK ) {
                $this->handle_csv_upload();
            }
            add_settings_error( 'esi_messages', 'esi_message', 'Settings saved!', 'success' );
        }

        settings_errors( 'esi_messages' );

        $current_file = get_option( 'esi_csv_file_path' );
        ?>
        <div class="wrap">
            <h1>Event Schema Injector</h1>
            <p>Upload a CSV to automatically inject Schema.org <code>TheaterEvent</code> structured data with full offer details. <a href="#esi-csv-format">See required CSV format below.</a></p>

            <form method="post" action="" enctype="multipart/form-data">
                <?php
                // wp_nonce_field outputs a hidden input with a one-time security
                // token tied to this specific form action. Verified on submission above.
                wp_nonce_field( 'esi_csv_upload_action', 'esi_csv_upload_nonce' );
                ?>
                <table class="form-table">
                    <tbody>
                        <tr>
                            <th scope="row">Enable Plugin</th>
                            <td>
                                <input type="checkbox" id="esi_enabled" name="esi_enabled" value="1" <?php checked( 1, get_option( 'esi_enabled', 1 ) ); ?> />
                                <label for="esi_enabled">Enable automatic schema injection</label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Upload CSV File</th>
                            <td>
                                <input type="file" name="esi_csv_file" accept=".csv" />
                                <?php if ( $current_file && file_exists( $current_file ) ) : ?>
                                    <p><strong>Current file:</strong> <?php echo esc_html( basename( $current_file ) ); ?></p>
                                    <?php $this->render_csv_preview( $current_file ); ?>
                                <?php else : ?>
                                    <p><em>No CSV file uploaded yet.</em></p>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Clear Cache</th>
                            <td>
                                <?php
                                // Handle the separate "Clear Cache" button submission.
                                // check_admin_referer() verifies the nonce and halts
                                // execution if it fails (more aggressive than wp_verify_nonce).
                                if ( isset( $_POST['esi_clear_cache'] ) && check_admin_referer( 'esi_csv_upload_action', 'esi_csv_upload_nonce' ) ) {
                                    delete_transient( 'esi_processed_events_data' );
                                    $this->csv_data_cache = null;
                                    echo '<div class="notice notice-success inline"><p>Cache cleared.</p></div>';
                                }
                                ?>
                                <button type="submit" name="esi_clear_cache" value="1" class="button">Clear Cached Data</button>
                                <p class="description">Force the plugin to re-read the CSV immediately (cache normally refreshes every 12 hours).</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php submit_button(); ?>
            </form>

            <hr id="esi-csv-format" />
            <h2>Required CSV Column Reference</h2>
            <p>Your CSV must use a header row. Column names are case-sensitive. Columns marked <strong>Required</strong> must be present; all others are optional but strongly recommended.</p>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Column</th>
                        <th>Required?</th>
                        <th>Notes</th>
                        <th>Example value</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $columns = array(
                        // Core routing
                        array( 'MainPageURL',          'Required', 'The canonical URL of the WordPress page where schema should be injected. Must exactly match WordPress\'s canonical URL.', 'https://phoenixtheatre.com/events/come-from-away/' ),
                        array( 'EventInstanceURL',     'Required', 'Unique URL for this specific performance. Used as the @id. If your ticketing system has per-performance URLs, use those.', 'https://tickets.phoenixtheatre.com/17071/17351' ),
                        // Event fields
                        array( 'EventName',            'Required', 'Name of this performance (can include date/time).', 'Come From Away: Mar 1 at 7:00PM' ),
                        array( 'EventStartDate',       'Required', 'ISO 8601 datetime WITH timezone offset. SchemaApp strips this; the CSV preserves it.', '2026-03-01T19:00:00-07:00' ),
                        array( 'EventEndDate',         'Recommended', 'ISO 8601 datetime WITH timezone offset.', '2026-03-01T21:30:00-07:00' ),
                        array( 'EventDescription',     'Recommended', 'Full description of the show.', 'A story of kindness in the face of tragedy...' ),
                        array( 'EventImageURL',        'Recommended', 'Full URL to a production image.', 'https://phoenixtheatre.com/wp-content/uploads/...' ),
                        array( 'EventStatus',          'Optional', 'Schema.org EventStatusType suffix. Defaults to EventScheduled.', 'EventScheduled' ),
                        array( 'EventAttendanceMode',  'Optional', 'Defaults to OfflineEventAttendanceMode.', 'OfflineEventAttendanceMode' ),
                        array( 'EventType',            'Optional', 'Schema type. Defaults to TheaterEvent. Other valid values: MusicEvent, DanceEvent, ComedyEvent.', 'TheaterEvent' ),
                        // Venue
                        array( 'VenueName',            'Recommended', 'Name of the venue.', 'Stephenson Theatre at Phoenix Theatre' ),
                        array( 'VenueType',            'Optional', 'Defaults to Place. Use PerformingArtsTheater for extra specificity.', 'PerformingArtsTheater' ),
                        array( 'VenueStreetAddress',   'Recommended', '', '1825 N Central Ave' ),
                        array( 'VenueLocality',        'Recommended', 'City.', 'Phoenix' ),
                        array( 'VenueRegion',          'Recommended', 'State abbreviation.', 'AZ' ),
                        array( 'VenuePostalCode',      'Recommended', '', '85004' ),
                        array( 'VenueCountry',         'Recommended', 'ISO 3166-1 alpha-2 country code.', 'US' ),
                        array( 'VenueLatitude',        'Optional', '', '33.467082' ),
                        array( 'VenueLongitude',       'Optional', '', '-112.072279' ),
                        array( 'VenueID',              'Optional', 'Stable URI for the venue, used as schema @id.', 'https://phoenixtheatre.com/#StephensonTheatre' ),
                        // Performer
                        array( 'PerformerName',        'Recommended', 'Name of the performing group or artist.', 'The Phoenix Theatre Company' ),
                        array( 'PerformerType',        'Optional', 'Defaults to PerformingGroup. Use TheaterGroup, MusicGroup, etc.', 'TheaterGroup' ),
                        array( 'PerformerID',          'Optional', 'Stable URI for the performer.', 'https://phoenixtheatre.com/#Organization' ),
                        // Organizer
                        array( 'OrganizerName',        'Recommended', '', 'The Phoenix Theatre Company' ),
                        array( 'OrganizerURL',         'Recommended', '', 'https://phoenixtheatre.com/' ),
                        array( 'OrganizerID',          'Optional', '', 'https://phoenixtheatre.com/#Organization' ),
                        // Offer — KEY FIXES
                        array( 'OfferURL',             'Required for tickets panel', 'MUST be the direct purchase/checkout URL, not the show info page. This is what appears in Google\'s "Tickets & information" panel.', 'https://tickets.phoenixtheatre.com/17071/17351' ),
                        array( 'OfferPrice',           'Required for tickets panel', 'Numeric price only. For multiple tiers, add one row per tier — the plugin auto-generates AggregateOffer.', '60.00' ),
                        array( 'OfferCurrency',        'Required for tickets panel', 'ISO 4217 currency code.', 'USD' ),
                        array( 'OfferAvailability',    'Strongly recommended', 'Schema.org ItemAvailability suffix. Must be InStock for Google to show in tickets panel.', 'InStock' ),
                        array( 'OfferValidFrom',       'Strongly recommended', 'When tickets went on sale. ISO 8601 with timezone.', '2025-09-01T00:00:00-07:00' ),
                        array( 'OfferValidThrough',    'Strongly recommended', 'When offer expires (typically = EventStartDate). ISO 8601 with timezone.', '2026-03-01T19:00:00-07:00' ),
                        array( 'OfferName',            'Optional', 'Ticket tier label.', 'General Admission' ),
                        array( 'OfferID',              'Optional', 'Stable URI for the offer.', 'https://tickets.phoenixtheatre.com/17071/17351#offer' ),
                    );
                    foreach ( $columns as $col ) :
                        $req_class = $col[1] === 'Required' ? 'color:red;font-weight:bold;' : ( strpos($col[1], 'Recommended') !== false ? 'color:#b45309;' : '' );
                    ?>
                    <tr>
                        <td><code><?php echo esc_html( $col[0] ); ?></code></td>
                        <td style="<?php echo $req_class; ?>"><?php echo esc_html( $col[1] ); ?></td>
                        <td><?php echo esc_html( $col[2] ); ?></td>
                        <td><small><?php echo esc_html( $col[3] ); ?></small></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <h3 style="margin-top:20px;">Multiple price tiers (generates AggregateOffer)</h3>
            <p>To output an AggregateOffer with lowPrice/highPrice, add <strong>one row per price tier</strong> for the same <code>EventInstanceURL</code>. All other columns should be identical across those rows.</p>
            <pre style="background:#f6f7f7;padding:12px;overflow-x:auto;">
MainPageURL,EventInstanceURL,EventName,...,OfferName,OfferPrice,OfferCurrency,OfferAvailability,OfferURL,OfferValidThrough
https://phoenixtheatre.com/events/come-from-away/,https://tickets.phoenixtheatre.com/17071/17351,Come From Away: Mar 1 at 7:00PM,...,Student,35.00,USD,InStock,https://tickets.phoenixtheatre.com/17071/17351,2026-03-01T19:00:00-07:00
https://phoenixtheatre.com/events/come-from-away/,https://tickets.phoenixtheatre.com/17071/17351,Come From Away: Mar 1 at 7:00PM,...,General,60.00,USD,InStock,https://tickets.phoenixtheatre.com/17071/17351,2026-03-01T19:00:00-07:00
https://phoenixtheatre.com/events/come-from-away/,https://tickets.phoenixtheatre.com/17071/17351,Come From Away: Mar 1 at 7:00PM,...,Premium,95.00,USD,InStock,https://tickets.phoenixtheatre.com/17071/17351,2026-03-01T19:00:00-07:00
            </pre>
            <p>The above produces: <code>"@type":"AggregateOffer","lowPrice":35,"highPrice":95,"offerCount":3</code></p>
        </div>
        <?php
    }

    /**
     * Renders a collapsible preview table showing the first 5 rows of the
     * uploaded CSV directly in the admin UI. Lets you quickly verify that
     * columns were read correctly after uploading a new file.
     */
    private function render_csv_preview( $csv_file_path ) {
        if ( ! file_exists( $csv_file_path ) ) return;
        $rows    = array();
        $headers = array();
        if ( ( $handle = fopen( $csv_file_path, 'r' ) ) !== false ) {
            $h = fgetcsv( $handle );
            if ( $h ) {
                $h[0]    = preg_replace( '/^\xEF\xBB\xBF/', '', $h[0] ); // Strip BOM
                $headers = array_map( 'trim', $h );
                $count   = 0;
                while ( ( $row = fgetcsv( $handle ) ) !== false && $count < 5 ) {
                    $rows[] = $row;
                    $count++;
                }
            }
            fclose( $handle );
        }
        if ( empty( $headers ) ) return;

        // <details>/<summary> is a native HTML disclosure widget — no JS needed.
        echo '<details style="margin-top:10px;"><summary style="cursor:pointer;font-weight:bold;">Preview first 5 rows</summary>';
        echo '<div style="overflow-x:auto;margin-top:8px;">';
        echo '<table class="widefat" style="font-size:11px;">';
        echo '<thead><tr>';
        foreach ( $headers as $h ) {
            // esc_html prevents any HTML in the CSV from being rendered as markup.
            echo '<th>' . esc_html( $h ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $row ) {
            echo '<tr>';
            foreach ( $row as $cell ) {
                echo '<td>' . esc_html( $cell ) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></details>';
    }

    /**
     * Handles the uploaded CSV file after form submission.
     * Validates the file, moves it to a protected directory, clears the
     * cache so the new data is picked up immediately.
     */
    private function handle_csv_upload() {

        // --- Security check 1: File extension ---
        // Check the original filename the user uploaded. Must end in .csv.
        // This is a fast, obvious first gate.
        $file_ext = strtolower( pathinfo( $_FILES['esi_csv_file']['name'], PATHINFO_EXTENSION ) );
        if ( $file_ext !== 'csv' ) {
            add_settings_error( 'esi_messages', 'esi_message', 'Invalid file type. Please upload a .csv file.', 'error' );
            return;
        }

        // --- Security check 2: MIME type ---
        // Inspect the actual file contents (not just the name) to confirm it
        // looks like a text/CSV file. Combined with the extension check above,
        // this makes it much harder to sneak in a non-CSV file.
        $file_mime = mime_content_type( $_FILES['esi_csv_file']['tmp_name'] );
        $allowed   = array( 'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel' );

        if ( ! in_array( $file_mime, $allowed, true ) ) {
            add_settings_error( 'esi_messages', 'esi_message', 'Invalid file type. Please upload a CSV file.', 'error' );
            return;
        }

        // Store the CSV in a dedicated subdirectory of WordPress's uploads folder.
        // wp_upload_dir() returns the correct path regardless of how the site
        // is configured (subdirectory installs, custom upload paths, etc.).
        $upload_dir = wp_upload_dir();
        $plugin_dir = $upload_dir['basedir'] . '/event-schema-injector/';

        if ( ! file_exists( $plugin_dir ) ) {
            wp_mkdir_p( $plugin_dir ); // Create directory recursively if needed.
        }

        // Write an .htaccess file that blocks direct web access to this folder.
        // Without this, the CSV would be publicly downloadable at a predictable URL.
        // This only applies to Apache servers — on Nginx this has no effect,
        // but the file is still not linked to from anywhere so it's obscure.
        if ( ! file_exists( $plugin_dir . '.htaccess' ) ) {
            file_put_contents( $plugin_dir . '.htaccess', "deny from all\n" );
        }

        // Give the file a unique timestamped name to avoid caching issues
        // if a file with the same name was previously uploaded.
        $file_name   = 'events-' . time() . '.csv';
        $target_path = $plugin_dir . $file_name;

        if ( move_uploaded_file( $_FILES['esi_csv_file']['tmp_name'], $target_path ) ) {

            // Delete the previous CSV file to avoid orphaned files piling up.
            $old = get_option( 'esi_csv_file_path' );
            if ( $old && $old !== $target_path && file_exists( $old ) ) {
                @unlink( $old ); // @ suppresses errors if the file is already gone.
            }

            // Save the new file path and immediately expire the cached data
            // so the next page load reads the fresh CSV.
            update_option( 'esi_csv_file_path', $target_path );
            delete_transient( 'esi_processed_events_data' );
            $this->csv_data_cache = null;

            add_settings_error( 'esi_messages', 'esi_message', 'CSV uploaded and cache cleared.', 'updated' );
        } else {
            add_settings_error( 'esi_messages', 'esi_message', 'Failed to move uploaded file.', 'error' );
        }
    }
}

// Instantiate the plugin. This triggers the constructor which registers
// the 'init' hook, and everything else cascades from there.
new EventSchemaInjector();

// -------------------------------------------------------------------------
// ACTIVATION / DEACTIVATION
// -------------------------------------------------------------------------

/**
 * Runs once when the plugin is activated in the WP admin.
 * Sets the default "enabled" option and creates the protected upload directory.
 */
register_activation_hook( __FILE__, 'esi_activate' );
function esi_activate() {
    add_option( 'esi_enabled', 1 );
    $upload_dir = wp_upload_dir();
    $plugin_dir = $upload_dir['basedir'] . '/event-schema-injector/';
    if ( ! file_exists( $plugin_dir ) ) {
        wp_mkdir_p( $plugin_dir );
    }
    if ( ! file_exists( $plugin_dir . '.htaccess' ) ) {
        file_put_contents( $plugin_dir . '.htaccess', "deny from all\n" );
    }
}

/**
 * Runs when the plugin is deactivated (but NOT deleted).
 * Clears the transient cache so stale schema data isn't left in the database.
 * Note: plugin options and the uploaded CSV are intentionally preserved here
 * so that reactivating the plugin picks up where it left off.
 * If you want to fully clean up on deletion, add an uninstall hook instead.
 */
register_deactivation_hook( __FILE__, 'esi_deactivate' );
function esi_deactivate() {
    delete_transient( 'esi_processed_events_data' );
}
