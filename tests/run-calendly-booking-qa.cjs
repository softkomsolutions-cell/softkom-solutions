const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = fs.readFileSync(path.join(__dirname, '../wp-content/mu-plugins/softkom-conversion-analytics.php'), 'utf8');
const script = plugin.match(/<script id="softkom-conversion-analytics">([\s\S]+?)<\/script>/)[1];
const bookingUrl = 'https://calendly.com/darren-softkomsolutions/30min';
const legacyBookingUrl = 'https://calendly.com/softkomsolutions/30mins';

function createFixture(dataLayer) {
    const pageEvents = {};
    const windowEvents = {};
    const conversions = [];
    const frameWindow = {};
    const iframe = { contentWindow: frameWindow };
    const fallback = {};
    const existingLink = { href: legacyBookingUrl + '/?utm_source=homepage#calendar' };
    const enquiry = {
        addEventListener(type, callback) { pageEvents['enquiry:' + type] = callback; }
    };
    const status = {};
    let widget;
    const frame = {
        replaceChildren(child) { widget = child; },
        querySelector() { return widget?.iframe; }
    };
    const dialog = {
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; pageEvents.close(); },
        addEventListener(type, callback) { pageEvents[type] = callback; },
        querySelector(selector) { return selector === '[data-softkom-booking-enquiry]' ? enquiry : fallback; }
    };
    const document = {
        readyState: 'complete',
        getElementById(id) { return { 'softkom-booking': dialog, 'softkom-booking-frame': frame, 'softkom-booking-status': status }[id]; },
        createElement() { return { style: {}, isConnected: true, querySelector() { return this.iframe; } }; },
        addEventListener(type, callback) { pageEvents[type] = callback; },
        querySelectorAll() { return [existingLink]; },
        querySelector() { return null; }
    };
    const window = {
        location: { pathname: '/assessment/' }, dataLayer,
        addEventListener(type, callback) { windowEvents[type] = callback; },
        Calendly: { initInlineWidget({ parentElement }) { parentElement.iframe = iframe; } },
        gtag(...event) { conversions.push(event); }
    };
    vm.runInNewContext(script, { document, window, URL });
    return { pageEvents, windowEvents, conversions, frameWindow, fallback, existingLink, dialog, window };
}

async function main() {
    const approved = createFixture([['consent', 'update', { analytics_storage: 'granted' }]]);
    assert.equal(approved.existingLink.href, bookingUrl + '?utm_source=homepage#calendar');
    assert.equal(approved.window.softkomOpenCalendly('https://example.com/'), false);
    assert.equal(approved.window.softkomOpenCalendly(legacyBookingUrl + '2'), false);
    assert.equal(approved.window.softkomOpenCalendly(legacyBookingUrl + '?utm_source=softkom'), true);
    await Promise.resolve();
    assert.equal(approved.fallback.href, bookingUrl + '?utm_source=softkom');
    assert.equal(approved.dialog.open, true);

    const scheduled = { origin: 'https://calendly.com', source: approved.frameWindow, data: { event: 'calendly.event_scheduled', payload: { private: 'never sent to analytics' } } };
    approved.windowEvents.message({ ...scheduled, origin: 'https://example.com' });
    approved.windowEvents.message({ ...scheduled, source: {} });
    approved.windowEvents.message({ ...scheduled, data: { event: 'calendly.date_and_time_selected' } });
    assert.equal(approved.conversions.length, 0);
    approved.windowEvents.message(scheduled);
    approved.windowEvents.message(scheduled);
    assert.equal(JSON.stringify(approved.conversions), JSON.stringify([
        ['event', 'calendly_booking_completed', { page_path: '/assessment/' }]
    ]));
    const enquiryClick = approved.pageEvents['enquiry:click'];
    enquiryClick({ button: 0, ctrlKey: true });
    assert.equal(approved.dialog.open, true);
    enquiryClick({ button: 0, defaultPrevented: true });
    assert.equal(approved.dialog.open, true);
    enquiryClick({ button: 0, preventDefault() { assert.fail('The enquiry link must navigate normally.'); } });
    assert.equal(approved.dialog.open, false);
    assert.equal(approved.conversions.length, 1);

    const denied = createFixture([
        ['consent', 'default', { analytics_storage: 'granted' }],
        { event: 'wpconsent_consent_processed', wpconsentPreferences: { statistics: true, 'google-analytics': false } }
    ]);
    assert.equal(denied.window.softkomOpenCalendly(bookingUrl), true);
    await Promise.resolve();
    denied.windowEvents.message({ ...scheduled, source: denied.frameWindow });
    assert.equal(denied.conversions.length, 0);

    const direct = createFixture([]);
    const link = { href: legacyBookingUrl, hasAttribute() { return false; }, matches() { return false; } };
    const click = { target: { closest() { return link; } }, button: 0, preventDefault() { this.prevented = true; } };
    direct.dialog.showModal = undefined;
    direct.pageEvents.click(click);
    assert.equal(click.prevented, undefined);
    assert.equal(link.href, bookingUrl);
    assert.equal(direct.conversions[0][1], 'calendly_click');

    console.log('Calendly QA passed: trusted iframe, confirmed booking, deduplication, consent, direct booking and enquiry fallbacks.');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
