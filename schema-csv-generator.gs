/**
 * Event Schema CSV Generator
 * ===========================
 * Generates CSVs for the Event Schema Injector WordPress plugin.
 *
 * HOW TO USE:
 *   1. Create a new Google Sheet (one per show is recommended)
 *   2. Open Extensions > Apps Script
 *   3. Delete any existing code, then paste this entire file
 *   4. Save (Ctrl/Cmd+S), then close the script editor
 *   5. Reload the spreadsheet — a "Schema CSV" menu will appear
 *   6. Click  Schema CSV > Setup Sheets  (run this once per new sheet)
 *   7. Fill in your show details in "Show Info"
 *   8. Add performance dates in "Performances"
 *   9. Click  Schema CSV > Generate CSV
 *  10. A download button will appear — click it, then upload the CSV
 *      to WordPress under  Settings > Event Schema
 *
 * TIP: Set this spreadsheet's timezone to match your venue's timezone.
 *      File > Settings > Time zone
 */


// =============================================================================
// MENU
// =============================================================================

function onOpen() {
  SpreadsheetApp.getUi()
    .createMenu('Schema CSV')
    .addItem('▶  Generate CSV', 'generateCSV')
    .addSeparator()
    .addItem('Setup Sheets (run once)', 'setup')
    .addToUi();
}


// =============================================================================
// SETUP — builds the two input sheets
// =============================================================================

function setup() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();

  var infoSheet = getOrCreateSheet(ss, 'Show Info');
  var perfSheet = getOrCreateSheet(ss, 'Performances');

  buildInfoSheet(infoSheet);
  buildPerformancesSheet(perfSheet);

  // Remove the default blank sheet if it still exists and we have other sheets
  var blank = ss.getSheetByName('Sheet1');
  if (blank && ss.getSheets().length > 2) ss.deleteSheet(blank);

  ss.setActiveSheet(infoSheet);

  SpreadsheetApp.getUi().alert(
    'Setup complete!\n\n' +
    '1. Fill in every yellow cell in "Show Info"\n' +
    '2. Add performance dates in "Performances"\n' +
    '3. Use  Schema CSV ▶ Generate CSV  to export\n\n' +
    'Tip: set this file\'s timezone to match your venue:\n' +
    'File ▶ Settings ▶ Time zone'
  );
}

function getOrCreateSheet(ss, name) {
  var sheet = ss.getSheetByName(name);
  if (!sheet) {
    sheet = ss.insertSheet(name);
  } else {
    // Break any existing merged cells before clearing
    try {
      sheet.getMergedRanges().forEach(function(r) { try { r.breakApart(); } catch (e) {} });
    } catch (e) {}
    sheet.clear();
  }
  return sheet;
}


// =============================================================================
// BUILD "Show Info" SHEET
// =============================================================================

// Row definitions used both for writing the sheet and for reading config back.
// Each entry: [labelText, defaultValue, rowType]
// rowType: 'title' | 'subtitle' | 'section' | 'spacer' | 'field'
var INFO_ROWS = [
  ['Event Schema CSV Generator',                               '',                              'title'],
  ['Fill in every yellow cell. Then add dates in the "Performances" sheet.', '', 'subtitle'],
  ['',                                                         '',                              'spacer'],
  ['SHOW DETAILS',                                             '',                              'section'],
  ['Show Name',                                                '',                              'field'],
  ['Main Page URL',                                            'https://example.com/events/my-show/', 'field'],
  ['Base Ticket URL',                                          'https://tickets.example.com/overview/12345', 'field'],
  ['Offer URL (leave blank to use Base Ticket URL)',           '',                              'field'],
  ['Event Description',                                        '',                              'field'],
  ['Event Image URL',                                          '',                              'field'],
  ['Event Type',                                               'TheaterEvent',                  'field'],
  ['Event Status',                                             'EventScheduled',                'field'],
  ['Event Attendance Mode',                                    'OfflineEventAttendanceMode',    'field'],
  ['Show Duration (minutes)',                                  '120',                           'field'],
  ['Timezone Offset',                                          '-07:00',                        'field'],
  ['',                                                         '',                              'spacer'],
  ['OFFER / TICKETS',                                          '',                              'section'],
  ['Offer Currency',                                           'USD',                           'field'],
  ['Offer Availability',                                       'InStock',                       'field'],
  ['Offer Valid From (ISO, when tickets went on sale)',        '',                              'field'],
  ['',                                                         '',                              'spacer'],
  ['VENUE',                                                    '',                              'section'],
  ['Venue Name',                                               '',                              'field'],
  ['Venue Type',                                               'PerformingArtsTheater',         'field'],
  ['Venue Street Address',                                     '',                              'field'],
  ['Venue City',                                               '',                              'field'],
  ['Venue State (2-letter)',                                   '',                              'field'],
  ['Venue Postal Code',                                        '',                              'field'],
  ['Venue Country (2-letter)',                                 'US',                            'field'],
  ['Venue Latitude (optional)',                                '',                              'field'],
  ['Venue Longitude (optional)',                               '',                              'field'],
  ['Venue ID (optional)',                                      '',                              'field'],
  ['',                                                         '',                              'spacer'],
  ['PERFORMER',                                                '',                              'section'],
  ['Performer Name',                                           '',                              'field'],
  ['Performer Type',                                           'TheaterGroup',                  'field'],
  ['Performer ID (optional)',                                  '',                              'field'],
  ['',                                                         '',                              'spacer'],
  ['ORGANIZER',                                                '',                              'section'],
  ['Organizer Name',                                           '',                              'field'],
  ['Organizer URL',                                            '',                              'field'],
  ['Organizer ID (optional)',                                  '',                              'field'],
];

// Notes to attach to specific field labels (shown on hover)
var INFO_NOTES = {
  'Main Page URL':
    'Must exactly match the WordPress canonical URL for the event page, including any trailing slash.',

  'Base Ticket URL':
    'The ticketing system URL without any date hash.\n' +
    'Example: https://tickets.example.com/overview/12345\n\n' +
    'A date-specific hash (#2026-04-01-1930) is appended automatically for each performance.',

  'Offer URL (leave blank to use Base Ticket URL)':
    'Only fill this in if the "Buy Tickets" link is different from the Base Ticket URL above.\n' +
    'Usually left blank.',

  'Event Type':
    'Schema.org sub-type:\n' +
    'TheaterEvent  (default)\n' +
    'MusicEvent\n' +
    'DanceEvent\n' +
    'ComedyEvent\n' +
    'SportsEvent\n' +
    '(or just "Event" for generic)',

  'Event Status':
    'EventScheduled     (default — show is on)\n' +
    'EventCancelled\n' +
    'EventPostponed\n' +
    'EventRescheduled',

  'Show Duration (minutes)':
    'Used to calculate EventEndDate. Leave 0 or blank to omit EventEndDate from the output.',

  'Timezone Offset':
    'Include the sign, e.g.:\n' +
    '  -07:00  Arizona (no DST — always this)\n' +
    '  -06:00  Central Daylight Time\n' +
    '  -05:00  Eastern Daylight / Central Standard\n' +
    '  -04:00  Eastern Daylight\n' +
    '  +01:00  Central European Time\n\n' +
    'This is written verbatim into every date field in the CSV.',

  'Offer Valid From (ISO, when tickets went on sale)':
    'Format: 2025-09-01T00:00:00-07:00\n' +
    'This is the date/time tickets first went on sale — NOT the show date.\n' +
    'Leave blank if unknown.',

  'Venue Type':
    'PerformingArtsTheater  (best for theaters)\n' +
    'Place  (generic fallback)',

  'Performer Type':
    'TheaterGroup  (default)\n' +
    'MusicGroup\n' +
    'DanceGroup\n' +
    'PerformingGroup  (generic)',
};

function buildInfoSheet(sheet) {
  var BLUE       = '#1a73e8';
  var LIGHT_BLUE = '#e8f0fe';
  var YELLOW     = '#fff9c4';
  var WHITE      = '#ffffff';
  var GREY       = '#f5f5f5';

  sheet.setColumnWidth(1, 250);
  sheet.setColumnWidth(2, 540);

  for (var i = 0; i < INFO_ROWS.length; i++) {
    var rowNum = i + 1;
    var label  = INFO_ROWS[i][0];
    var value  = INFO_ROWS[i][1];
    var type   = INFO_ROWS[i][2];

    var fullRow  = sheet.getRange(rowNum, 1, 1, 2);
    var labelCell = sheet.getRange(rowNum, 1);
    var valueCell = sheet.getRange(rowNum, 2);

    if (type === 'title') {
      fullRow.merge()
        .setValue(label)
        .setBackground(BLUE).setFontColor(WHITE)
        .setFontSize(13).setFontWeight('bold')
        .setHorizontalAlignment('center').setVerticalAlignment('middle');
      sheet.setRowHeight(rowNum, 40);

    } else if (type === 'subtitle') {
      fullRow.merge()
        .setValue(label)
        .setBackground(GREY).setFontColor('#555555')
        .setFontStyle('italic').setWrap(true);
      sheet.setRowHeight(rowNum, 32);

    } else if (type === 'section') {
      fullRow.merge()
        .setValue(label)
        .setBackground(LIGHT_BLUE).setFontColor(BLUE)
        .setFontWeight('bold');
      sheet.setRowHeight(rowNum, 26);

    } else if (type === 'spacer') {
      sheet.setRowHeight(rowNum, 10);

    } else {
      // Regular input field
      labelCell.setValue(label).setFontWeight('bold');
      valueCell
        .setNumberFormat('@')   // plain text — prevents Sheets misreading "-07:00" as a time, URLs as dates, etc.
        .setValue(value)
        .setBackground(YELLOW)
        .setHorizontalAlignment('left')
        .setWrap(true);

      // Attach hover note if defined
      if (INFO_NOTES[label]) {
        labelCell.setNote(INFO_NOTES[label]);
      }
    }
  }

  sheet.setFrozenRows(1);
}


// =============================================================================
// BUILD "Performances" SHEET
// =============================================================================

var PERF_COLUMNS = [
  { header: 'Date',          width: 130,
    note: 'Enter as M/D/YYYY\nExample: 4/1/2026' },
  { header: 'Start Time',    width: 120,
    note: 'Enter as H:MM AM/PM  (e.g., 7:30 PM)\nor 24-hour  (e.g., 19:30)' },
  { header: 'Offer 1 Name',  width: 160,
    note: 'Ticket tier label — e.g., General, Student, Premium.\nLeave blank to omit offer data entirely.' },
  { header: 'Offer 1 Price', width: 120,
    note: 'Numeric price only — e.g., 60.00\nDo NOT include a $ sign.' },
  { header: 'Offer 2 Name',  width: 160,
    note: 'Second price tier name.\nLeave blank if this show has only one price tier.' },
  { header: 'Offer 2 Price', width: 120,
    note: 'Second tier price.' },
  { header: 'Offer 3 Name',  width: 160,
    note: 'Third price tier name.\nLeave blank if fewer than three tiers.' },
  { header: 'Offer 3 Price', width: 120,
    note: 'Third tier price.' },
];

function buildPerformancesSheet(sheet) {
  var BLUE  = '#1a73e8';
  var WHITE = '#ffffff';

  // Set column widths and write header row
  var headerValues = PERF_COLUMNS.map(function(c) { return c.header; });

  PERF_COLUMNS.forEach(function(col, i) {
    sheet.setColumnWidth(i + 1, col.width);
    sheet.getRange(1, i + 1)
      .setValue(col.header)
      .setBackground(BLUE).setFontColor(WHITE)
      .setFontWeight('bold').setHorizontalAlignment('center')
      .setNote(col.note);
  });

  sheet.setFrozenRows(1);
  sheet.setRowHeight(1, 32);

  // Sample data (mirrors the Phoenix Theatre example)
  var sample = [
    ['4/1/2026', '7:30 PM', 'General', '60.00', '', '', '', ''],
    ['4/2/2026', '7:30 PM', 'General', '60.00', '', '', '', ''],
    ['4/3/2026', '7:30 PM', 'General', '60.00', '', '', '', ''],
    ['4/4/2026', '2:00 PM', 'General', '60.00', '', '', '', ''],
    ['4/4/2026', '7:30 PM', 'General', '60.00', '', '', '', ''],
  ];
  sheet.getRange(2, 1, sample.length, PERF_COLUMNS.length).setValues(sample);

  // Alternating row colors for data rows (covers up to 500 performances)
  for (var r = 2; r <= 501; r++) {
    sheet.getRange(r, 1, 1, PERF_COLUMNS.length)
      .setBackground(r % 2 === 0 ? '#f8f9fa' : '#ffffff');
  }
}


// =============================================================================
// GENERATE CSV — main export function
// =============================================================================

// Exact column order required by the plugin
var CSV_HEADER = [
  'MainPageURL', 'EventInstanceURL', 'EventName', 'EventStartDate', 'EventEndDate',
  'EventDescription', 'EventImageURL', 'EventStatus', 'EventAttendanceMode', 'EventType',
  'VenueName', 'VenueType', 'VenueStreetAddress', 'VenueLocality', 'VenueRegion',
  'VenuePostalCode', 'VenueCountry', 'VenueLatitude', 'VenueLongitude', 'VenueID',
  'PerformerName', 'PerformerType', 'PerformerID',
  'OrganizerName', 'OrganizerURL', 'OrganizerID',
  'OfferName', 'OfferPrice', 'OfferCurrency', 'OfferAvailability', 'OfferURL',
  'OfferValidFrom', 'OfferValidThrough', 'OfferID',
].join(',');

function generateCSV() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var ui = SpreadsheetApp.getUi();

  var infoSheet = ss.getSheetByName('Show Info');
  var perfSheet = ss.getSheetByName('Performances');

  if (!infoSheet || !perfSheet) {
    ui.alert('Sheets not found. Run  Schema CSV > Setup Sheets  first.');
    return;
  }

  var config = readConfig(infoSheet);

  var errors = validateConfig(config);
  if (errors.length > 0) {
    ui.alert('Please fix these issues before generating:\n\n• ' + errors.join('\n• '));
    return;
  }

  var tz = ss.getSpreadsheetTimeZone();
  var performances = readPerformances(perfSheet, tz);
  if (performances.length === 0) {
    ui.alert(
      'No valid performances found.\n\n' +
      'Check that the "Performances" sheet has dates in column A and times in column B.'
    );
    return;
  }

  var csvRows = buildAllRows(config, performances, tz);

  var csvContent = CSV_HEADER + '\r\n' + csvRows.join('\r\n');
  var fileName = sanitizeFilename(config.showName) + '-schema.csv';

  // Save to the same Drive folder as this spreadsheet
  var folder;
  try {
    folder = DriveApp.getFileById(ss.getId()).getParents().next();
  } catch (e) {
    folder = DriveApp.getRootFolder();
  }

  // Replace any previous file with the same name
  var existing = folder.getFilesByName(fileName);
  while (existing.hasNext()) { existing.next().setTrashed(true); }

  var file = folder.createFile(fileName, csvContent, MimeType.CSV);
  var downloadUrl = 'https://drive.google.com/uc?export=download&id=' + file.getId();

  showSuccessDialog(downloadUrl, fileName, csvRows.length);
}

function showSuccessDialog(downloadUrl, fileName, rowCount) {
  var html = HtmlService.createHtmlOutput(
    '<div style="font-family:Arial,sans-serif;padding:20px 22px;">' +
    '<h3 style="color:#1a73e8;margin:0 0 12px">CSV generated ✓</h3>' +
    '<p style="margin:0 0 6px"><strong>' + rowCount + '</strong> performance row' +
      (rowCount !== 1 ? 's' : '') + ' written.</p>' +
    '<p style="margin:0 0 18px;color:#555;font-size:13px;">' +
      'Saved as <code style="background:#f1f3f4;padding:2px 5px;border-radius:3px;">' +
      fileName + '</code> in the same Google Drive folder as this spreadsheet.</p>' +
    '<a href="' + downloadUrl + '" target="_blank" ' +
      'style="display:inline-block;background:#1a73e8;color:#fff;padding:11px 24px;' +
             'border-radius:6px;text-decoration:none;font-weight:bold;font-size:14px;">' +
      'Download CSV' +
    '</a>' +
    '<p style="margin:18px 0 0;color:#888;font-size:12px;line-height:1.5;">' +
      'Upload this file in WordPress under<br>' +
      '<strong>Settings &gt; Event Schema</strong>.' +
    '</p>' +
    '</div>'
  ).setWidth(400).setHeight(240);

  SpreadsheetApp.getUi().showModalDialog(html, 'Export Complete');
}


// =============================================================================
// CONFIG READING
// =============================================================================

function readConfig(sheet) {
  var data = sheet.getDataRange().getValues();

  // Build a label → value lookup from column A → column B
  var map = {};
  data.forEach(function(row) {
    var label = String(row[0] || '').trim();
    if (label) map[label] = String(row[1] !== null && row[1] !== undefined ? row[1] : '').trim();
  });

  function get(label) { return map[label] || ''; }

  var config = {
    showName:       get('Show Name'),
    mainPageURL:    get('Main Page URL'),
    baseTicketURL:  get('Base Ticket URL'),
    offerURL:       get('Offer URL (leave blank to use Base Ticket URL)'),
    description:    get('Event Description'),
    imageURL:       get('Event Image URL'),
    eventType:      get('Event Type')            || 'TheaterEvent',
    eventStatus:    get('Event Status')          || 'EventScheduled',
    attendanceMode: get('Event Attendance Mode') || 'OfflineEventAttendanceMode',
    duration:       parseInt(get('Show Duration (minutes)'), 10) || 0,
    tzOffset:       get('Timezone Offset')       || '-07:00',

    currency:       get('Offer Currency')        || 'USD',
    availability:   get('Offer Availability')    || 'InStock',
    offerValidFrom: get('Offer Valid From (ISO, when tickets went on sale)'),

    venueName:      get('Venue Name'),
    venueType:      get('Venue Type')            || 'Place',
    venueStreet:    get('Venue Street Address'),
    venueCity:      get('Venue City'),
    venueRegion:    get('Venue State (2-letter)'),
    venuePostal:    get('Venue Postal Code'),
    venueCountry:   get('Venue Country (2-letter)') || 'US',
    venueLat:       get('Venue Latitude (optional)'),
    venueLng:       get('Venue Longitude (optional)'),
    venueID:        get('Venue ID (optional)'),

    performerName:  get('Performer Name'),
    performerType:  get('Performer Type')        || 'PerformingGroup',
    performerID:    get('Performer ID (optional)'),

    organizerName:  get('Organizer Name'),
    organizerURL:   get('Organizer URL'),
    organizerID:    get('Organizer ID (optional)'),
  };

  // offerURL falls back to baseTicketURL when left blank
  if (!config.offerURL) config.offerURL = config.baseTicketURL;

  // Normalize timezone offset: accept -7:00, -7:00:00, -07:00:00 → -07:00
  config.tzOffset = normalizeTzOffset(config.tzOffset);

  return config;
}

/**
 * Normalize common timezone offset variants to ±HH:MM.
 * Accepts: "-7:00", "+1:00", "-07:00:00", "-7:00:00", "-07:00" (already correct)
 * Returns the normalized string, or the original if it can't be parsed.
 */
function normalizeTzOffset(raw) {
  if (!raw) return raw;
  var m = String(raw).trim().match(/^([+-])(\d{1,2}):(\d{2})(?::\d{2})?$/);
  if (!m) return raw;
  return m[1] + pad2(parseInt(m[2], 10)) + ':' + m[3];
}

function validateConfig(config) {
  var errors = [];
  if (!config.showName)      errors.push('"Show Name" is required');
  if (!config.mainPageURL)   errors.push('"Main Page URL" is required');
  if (!config.baseTicketURL) errors.push('"Base Ticket URL" is required');
  if (!config.tzOffset)      errors.push('"Timezone Offset" is required');
  if (!/^[+-]\d{2}:\d{2}$/.test(config.tzOffset)) {
    errors.push('"Timezone Offset" must be in the format +/-HH:MM  (e.g., -07:00) — got: "' + config.tzOffset + '"');
  }
  return errors;
}


// =============================================================================
// PERFORMANCES READING
// =============================================================================

function readPerformances(sheet, tz) {
  var data = sheet.getDataRange().getValues();
  var performances = [];

  for (var i = 1; i < data.length; i++) { // row 0 is the header
    var row     = data[i];
    var rawDate = row[0];

    // Google Sheets stores time values as Date objects (not strings).
    // When the user types "7:00 PM", the cell contains a Date object
    // with date Dec 30 1899. We format it back to "HH:mm" for parseTime.
    var rawTime;
    if (row[1] instanceof Date && !isNaN(row[1].getTime())) {
      rawTime = Utilities.formatDate(row[1], tz || Session.getScriptTimeZone(), 'HH:mm');
    } else {
      rawTime = String(row[1] || '').trim();
    }

    // Skip empty rows
    if (!rawDate && !rawTime) continue;

    var dateObj = toDate(rawDate);
    if (!dateObj) continue;

    var parsedTime = parseTime(rawTime);
    if (!parsedTime) {
      Logger.log('Row ' + (i + 1) + ': could not parse time "' + rawTime + '" — row skipped.');
      continue;
    }

    // Collect up to three offer tiers from columns 3–8
    var offers = [];
    for (var t = 0; t < 3; t++) {
      var offerName  = String(row[2 + t * 2] || '').trim();
      var offerPrice = String(row[3 + t * 2] || '').trim();
      if (offerName || offerPrice) {
        offers.push({ name: offerName, price: offerPrice });
      }
    }
    // If no offer tiers were specified, output one row with empty offer fields
    if (offers.length === 0) offers.push({ name: '', price: '' });

    performances.push({ date: dateObj, parsedTime: parsedTime, offers: offers });
  }

  return performances;
}

/** Safely coerce a spreadsheet cell value to a JS Date */
function toDate(val) {
  if (val instanceof Date && !isNaN(val.getTime())) return val;
  if (!val) return null;
  var d = new Date(String(val));
  return isNaN(d.getTime()) ? null : d;
}


// =============================================================================
// CSV ROW BUILDING
// =============================================================================

function buildAllRows(config, performances, tz) {
  var rows = [];

  performances.forEach(function(perf) {
    var startISO    = buildISO(perf.date, perf.parsedTime, config.tzOffset, tz);
    var endISO      = config.duration > 0
                        ? buildEndISO(perf.date, perf.parsedTime, config.duration, config.tzOffset, tz)
                        : '';
    var hash        = buildHash(perf.date, perf.parsedTime, tz);
    var instanceURL = config.baseTicketURL + hash;
    var eventName   = buildEventName(config.showName, perf.date, perf.parsedTime, tz);

    perf.offers.forEach(function(offer, idx) {
      // Single-tier: use "-offer" suffix (no number) to match the plugin's expected format.
      // Multi-tier: append "-1", "-2", "-3" to keep IDs unique.
      var offerID = perf.offers.length === 1
        ? instanceURL + '-offer'
        : instanceURL + '-offer-' + (idx + 1);

      var fields = [
        config.mainPageURL,
        instanceURL,
        eventName,
        startISO,
        endISO,
        config.description,
        config.imageURL,
        config.eventStatus,
        config.attendanceMode,
        config.eventType,
        config.venueName,
        config.venueType,
        config.venueStreet,
        config.venueCity,
        config.venueRegion,
        config.venuePostal,
        config.venueCountry,
        config.venueLat,
        config.venueLng,
        config.venueID,
        config.performerName,
        config.performerType,
        config.performerID,
        config.organizerName,
        config.organizerURL,
        config.organizerID,
        offer.name,
        offer.price,
        config.currency,
        config.availability,
        config.offerURL,
        config.offerValidFrom,
        startISO,   // OfferValidThrough = EventStartDate (offer expires when the show begins)
        offerID,
      ];

      rows.push(fields.map(escapeCsv).join(','));
    });
  });

  return rows;
}


// =============================================================================
// DATE / TIME HELPERS
// =============================================================================

/**
 * Parse a time string into { hours, minutes } using 24-hour values.
 * Handles: "7:30 PM", "19:30", "7:30PM", "2:00 am", "14:00", "7 PM"
 */
function parseTime(str) {
  str = (str || '').trim();
  if (!str) return null;

  var upper = str.toUpperCase();
  var isPM  = upper.indexOf('PM') !== -1;
  var isAM  = upper.indexOf('AM') !== -1;

  // Strip the AM/PM marker
  var clean = str.replace(/\s*(am|pm)/i, '').trim();
  var parts = clean.split(':');
  var h = parseInt(parts[0], 10);
  var m = parts.length > 1 ? parseInt(parts[1], 10) : 0;

  if (isNaN(h)) return null;
  if (isNaN(m)) m = 0;

  if (isPM && h !== 12) h += 12;
  if (isAM && h === 12) h = 0;

  return { hours: h, minutes: m };
}

/** Build an ISO 8601 datetime: 2026-04-01T19:30:00-07:00 */
function buildISO(dateObj, t, tzOffset, tz) {
  var ymd = Utilities.formatDate(dateObj, tz, 'yyyy-MM-dd');
  return ymd + 'T' + pad2(t.hours) + ':' + pad2(t.minutes) + ':00' + tzOffset;
}

/** Build an ISO 8601 end datetime by adding durationMins to the start time */
function buildEndISO(dateObj, t, durationMins, tzOffset, tz) {
  var totalMins = t.hours * 60 + t.minutes + durationMins;
  var endH = Math.floor(totalMins / 60) % 24;  // ignores midnight-crossing edge case
  var endM = totalMins % 60;
  var ymd  = Utilities.formatDate(dateObj, tz, 'yyyy-MM-dd');
  return ymd + 'T' + pad2(endH) + ':' + pad2(endM) + ':00' + tzOffset;
}

/** Build the EventInstanceURL hash fragment: #2026-04-01-1930 */
function buildHash(dateObj, t, tz) {
  var ymd = Utilities.formatDate(dateObj, tz, 'yyyy-MM-dd');
  return '#' + ymd + '-' + pad2(t.hours) + pad2(t.minutes);
}

/** Build event name: "My Show: Apr 1 at 7:30PM" */
function buildEventName(showName, dateObj, t, tz) {
  var mon  = Utilities.formatDate(dateObj, tz, 'MMM');
  var day  = parseInt(Utilities.formatDate(dateObj, tz, 'd'), 10);
  var h12  = t.hours % 12 || 12;
  var ampm = t.hours >= 12 ? 'PM' : 'AM';
  return showName + ': ' + mon + ' ' + day + ' at ' + h12 + ':' + pad2(t.minutes) + ampm;
}

function pad2(n) {
  return n < 10 ? '0' + n : String(n);
}


// =============================================================================
// CSV UTILITIES
// =============================================================================

/** RFC 4180 CSV escaping: wrap in double-quotes if needed, escape internal quotes */
function escapeCsv(val) {
  if (val === null || val === undefined) return '';
  var s = String(val);
  if (s.indexOf(',') !== -1 || s.indexOf('"') !== -1 || s.indexOf('\n') !== -1) {
    return '"' + s.replace(/"/g, '""') + '"';
  }
  return s;
}

function sanitizeFilename(name) {
  return String(name).toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}
