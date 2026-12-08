Event Schema Injector
Version 3.0.2
Author: Daniel Titmuss
=====================

OVERVIEW
--------
A WordPress plugin that injects Schema.org structured data (JSON-LD) into event
pages automatically, driven by a CSV file you upload through the WP admin. It was
built to fix specific limitations of SchemaApp:

  - Outputs TheaterEvent (or any sub-type) instead of the generic Event type
  - Embeds offer data directly inside each event node — no broken cross-references
  - Preserves timezone offsets on dates exactly as written in the CSV
  - Automatically generates AggregateOffer when a performance has multiple price tiers
  - Includes validFrom/validThrough so Google recognizes offers as active


HOW IT WORKS
------------
1. You upload a CSV file via Settings > Event Schema in the WP admin.
2. On every page load, the plugin looks up the current page's canonical URL in
   the CSV data.
3. If matching rows are found, it outputs a <script type="application/ld+json">
   block in the <head> containing the structured data for all performances on
   that page.
4. Pages with no matching rows get no output — the plugin is silent for them.

The CSV is loaded using a three-tier cache:
  Tier 1: In-memory (current request only)
  Tier 2: WordPress transient in the database (expires every 12 hours)
  Tier 3: The CSV file itself (read only when both caches are empty)

Use the "Clear Cached Data" button in the admin UI to force an immediate refresh
after uploading a new CSV.


INSTALLATION
------------
1. Upload event-schema-injectorV3.php to /wp-content/plugins/event-schema-injector/
2. Activate the plugin in the WordPress admin under Plugins.
3. Go to Settings > Event Schema to upload your CSV file.


CSV FORMAT
----------
The CSV must have a header row. Column names are case-sensitive.

REQUIRED COLUMNS:
  MainPageURL        - The canonical URL of the WordPress page where schema should
                       be injected. Must exactly match WordPress's canonical URL.
                       Example: https://phoenixtheatre.com/events/come-from-away/

  EventInstanceURL   - A unique URL for each specific performance. Used as the
                       schema @id. If your ticketing system has per-performance
                       URLs, use those.
                       Example: https://tickets.phoenixtheatre.com/17071/17351

  EventName          - Name of this performance (can include date/time).
                       Example: Come From Away: Mar 1 at 7:00PM

  EventStartDate     - ISO 8601 datetime WITH timezone offset. This is a key fix
                       over SchemaApp, which strips timezone offsets.
                       Example: 2026-03-01T19:00:00-07:00

RECOMMENDED COLUMNS:
  EventEndDate           - ISO 8601 datetime with timezone offset
  EventDescription       - Full description of the show
  EventImageURL          - Full URL to a production image
  VenueName              - Name of the venue
  VenueStreetAddress     - Street address
  VenueLocality          - City
  VenueRegion            - State abbreviation (e.g. AZ)
  VenuePostalCode        - Zip/postal code
  VenueCountry           - ISO country code (e.g. US)
  PerformerName          - Name of the performing group or artist
  OrganizerName          - Name of the organizing entity
  OrganizerURL           - URL of the organizing entity
  OfferURL               - Direct purchase/checkout URL (NOT the show info page)
  OfferPrice             - Numeric price only (e.g. 60.00)
  OfferCurrency          - ISO 4217 currency code (e.g. USD)
  OfferAvailability      - Must be InStock for Google's tickets panel
  OfferValidFrom         - When tickets went on sale (ISO 8601 with timezone)
  OfferValidThrough      - When the offer expires, typically = EventStartDate

OPTIONAL COLUMNS:
  EventStatus            - Defaults to EventScheduled. Other values: EventCancelled,
                           EventPostponed, EventRescheduled
  EventAttendanceMode    - Defaults to OfflineEventAttendanceMode
  EventType              - Defaults to TheaterEvent. Also accepts MusicEvent,
                           DanceEvent, ComedyEvent, etc.
  VenueType              - Defaults to Place. Use PerformingArtsTheater for theaters.
  VenueLatitude          - Decimal latitude (helps Google disambiguate venues)
  VenueLongitude         - Decimal longitude
  VenueID                - Stable URI for the venue (@id)
  PerformerType          - Defaults to PerformingGroup. Use TheaterGroup, MusicGroup, etc.
  PerformerID            - Stable URI for the performer (@id)
  OrganizerID            - Stable URI for the organizer (@id)
  OfferName              - Ticket tier label (e.g. General Admission, Student)
  OfferID                - Stable URI for the offer (@id)


MULTIPLE PRICE TIERS (AggregateOffer)
--------------------------------------
To output an AggregateOffer with lowPrice/highPrice, add one row per price tier
for the same EventInstanceURL. All non-offer columns should be identical across
those rows. The plugin automatically calculates lowPrice, highPrice, and offerCount.

Example (three rows for the same performance):

  MainPageURL,EventInstanceURL,EventName,...,OfferName,OfferPrice,OfferCurrency,OfferAvailability,OfferURL,OfferValidThrough
  https://example.com/events/show/,https://tickets.example.com/123,Show: Mar 1,...,Student,35.00,USD,InStock,https://tickets.example.com/123,2026-03-01T19:00:00-07:00
  https://example.com/events/show/,https://tickets.example.com/123,Show: Mar 1,...,General,60.00,USD,InStock,https://tickets.example.com/123,2026-03-01T19:00:00-07:00
  https://example.com/events/show/,https://tickets.example.com/123,Show: Mar 1,...,Premium,95.00,USD,InStock,https://tickets.example.com/123,2026-03-01T19:00:00-07:00

Output: "@type":"AggregateOffer","lowPrice":35,"highPrice":95,"offerCount":3


TIPS
----
- If you export your CSV from Excel, it may add a BOM (Byte Order Mark) character
  to the first column. The plugin strips this automatically.
- Trailing slashes in MainPageURL are handled with a fallback — the plugin tries
  both with and without a trailing slash if an exact match isn't found.
- Date fields are written to the output exactly as they appear in the CSV. Format
  them as: 2026-03-01T19:00:00-07:00
- The uploaded CSV is stored in /wp-content/uploads/event-schema-injector/ with
  an .htaccess file blocking direct web access.
- Uploading a new CSV automatically clears the cache, so the new data is live
  immediately — you don't need to also click "Clear Cached Data".
- On deactivation, the transient cache is cleared but your CSV and settings are
  preserved so reactivating picks up where you left off.


TESTING
-------
After uploading a CSV, visit one of the event pages on your site and use View
Source to verify the JSON-LD block appears in the <head>. Then paste the page
URL into Google's Rich Results Test to validate the structured data:
https://search.google.com/test/rich-results
