<?php
/**
 * Plugin Name: Softkom Conversion Analytics
 * Description: GA4 funnel instrumentation and embedded Calendly booking.
 * Version: 1.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'wp_footer', function () {
    if ( is_admin() ) { return; }
    ?>
    <style>
      #softkom-booking { width: min(100% - 1.5rem, 52rem); max-height: 94vh; padding: 1rem; border: 1px solid #b9c2cc; border-radius: .75rem; background: #fff; color: #17253a; }
      #softkom-booking::backdrop { background: rgba(16, 27, 43, .65); }
      #softkom-booking header { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
      #softkom-booking h2 { margin: 0; font-size: 1.25rem; }
      #softkom-booking button { padding: .4rem .75rem; }
      #softkom-booking-frame { height: min(66vh, 44rem); min-height: 17rem; }
      #softkom-booking-frame iframe { width: 100%; height: 100%; border: 0; }
    </style>
    <dialog id="softkom-booking" aria-labelledby="softkom-booking-title">
      <header>
        <h2 id="softkom-booking-title">Book a strategy call</h2>
        <form method="dialog"><button autofocus type="submit">Close</button></form>
      </header>
      <p><a href="https://calendly.com/darren-softkomsolutions/30min" target="_blank" rel="noopener noreferrer" data-softkom-booking-fallback>Open Calendly directly</a></p>
      <p>No suitable time? <a href="<?php echo esc_url( home_url( '/#contact' ) ); ?>" data-softkom-booking-enquiry>Send an enquiry</a>.</p>
      <p id="softkom-booking-status" role="status" hidden></p>
      <div id="softkom-booking-frame"></div>
    </dialog>
    <script id="softkom-conversion-analytics">
    (function () {
      'use strict';
      var calendlyOrigin = 'https://calendly.com';
      var calendlyPath = '/darren-softkomsolutions/30min';
      var legacyCalendlyPath = '/softkomsolutions/30mins';
      var booking = document.getElementById('softkom-booking');
      var bookingFrame = document.getElementById('softkom-booking-frame');
      var bookingStatus = document.getElementById('softkom-booking-status');
      var widgetScript;
      var scheduled = false;

      function track(name, params) {
        try {
          if (typeof window.__gtagTracker === 'function') {
            window.__gtagTracker('event', name, params);
          } else if (typeof window.gtag === 'function') {
            window.gtag('event', name, params);
          }
        } catch (e) { /* Analytics must not interrupt the visitor journey. */ }
      }
      function once(key, fn) {
        if (window[key]) return;
        window[key] = true;
        fn();
      }
      function analyticsConsentGranted() {
        var layer = window.dataLayer || [];
        for (var i = layer.length - 1; i >= 0; i--) {
          var entry = layer[i];
          if (!entry) continue;
          if (entry[0] === 'consent' && entry[2] && typeof entry[2].analytics_storage === 'string') {
            return entry[2].analytics_storage === 'granted';
          }
          if (entry.event === 'wpconsent_consent_processed' && entry.wpconsentPreferences) {
            var preferences = entry.wpconsentPreferences;
            return preferences.statistics === true && preferences['google-analytics'] !== false;
          }
        }
        return false;
      }

      function loadWidget() {
        if (window.Calendly && typeof window.Calendly.initInlineWidget === 'function') return Promise.resolve();
        if (!widgetScript) {
          widgetScript = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = 'https://assets.calendly.com/assets/external/widget.js';
            script.onload = resolve;
            script.onerror = function () { script.remove(); reject(); };
            document.head.appendChild(script);
          }).catch(function (error) {
            widgetScript = null;
            throw error;
          });
        }
        return widgetScript;
      }

      function bookingDestination(url) {
        var destination = new URL(url);
        if (destination.origin !== calendlyOrigin) return null;
        var path = destination.pathname.replace(/\/$/, '');
        if (path !== calendlyPath && path !== legacyCalendlyPath) return null;
        destination.pathname = calendlyPath;
        return destination;
      }

      function openBooking(url) {
        if (!booking || typeof booking.showModal !== 'function') return false;
        var destination = bookingDestination(url);
        if (!destination) return false;
        if (booking.open) return true;
        try { booking.showModal(); } catch (error) { return false; }
        scheduled = false;
        booking.querySelector('[data-softkom-booking-fallback]').href = destination.href;
        bookingStatus.textContent = 'Loading the booking calendar…';
        bookingStatus.hidden = false;
        var widget = document.createElement('div');
        widget.style.height = '100%';
        bookingFrame.replaceChildren(widget);
        loadWidget().then(function () {
          if (!widget.isConnected) return;
          window.Calendly.initInlineWidget({ url: destination.href, parentElement: widget });
          var iframe = widget.querySelector('iframe');
          if (iframe) iframe.title = 'Calendly booking calendar';
          bookingStatus.hidden = true;
        }).catch(function () {
          if (widget.isConnected) bookingStatus.textContent = 'The embedded calendar could not load. Use “Open Calendly directly” to book.';
        });
        return true;
      }

      window.softkomOpenCalendly = openBooking;
      if (booking) {
        booking.querySelector('[data-softkom-booking-enquiry]').addEventListener('click', function (event) {
          if (!event.defaultPrevented && event.button === 0 && !event.metaKey && !event.ctrlKey &&
              !event.shiftKey && !event.altKey) booking.close();
        });
        booking.addEventListener('close', function () {
          if (booking.open) return;
          bookingFrame.replaceChildren();
          bookingStatus.hidden = true;
        });
      }
      window.addEventListener('message', function (event) {
        if (!booking || !booking.open || scheduled || event.origin !== calendlyOrigin ||
            !event.data || event.data.event !== 'calendly.event_scheduled') return;
        var iframe = bookingFrame.querySelector('iframe');
        if (!iframe || event.source !== iframe.contentWindow) return;
        scheduled = true;
        if (analyticsConsentGranted()) {
          track('calendly_booking_completed', { page_path: window.location.pathname });
        }
      });

      document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (!link || link.hasAttribute('data-softkom-booking-fallback')) return;
        try {
          if (link.matches('[data-assessment-next-step-link][href="#request-strategy-call"]')) {
            once('softkomAssessmentCalendlyTracked', function () {
              track('calendly_click', { page_path: window.location.pathname });
            });
            return;
          }
          var destination = bookingDestination(link.href);
          if (destination) {
            link.href = destination.href;
            track('calendly_click', { page_path: window.location.pathname });
            if (!event.defaultPrevented && event.button === 0 && !event.metaKey && !event.ctrlKey &&
                !event.shiftKey && !event.altKey && openBooking(destination.href)) event.preventDefault();
          }
        } catch (e) {}
      }, true);
      function check() {
        document.querySelectorAll('a[href^="' + calendlyOrigin + legacyCalendlyPath + '"]').forEach(function (link) {
          var destination = bookingDestination(link.href);
          if (destination) link.href = destination.href;
        });
        var results = document.querySelector('[data-assessment-results]');
        if (results && !results.hidden && results.getClientRects().length) {
          once('softkomAssessmentCompletionTracked', function () {
            track('assessment_completion', { form_name: 'Business Systems & AI Readiness Assessment', page_path: window.location.pathname });
          });
        }
        if (document.querySelector('#wpforms-confirmation-2501')) {
          once('softkomContactFormTracked', function () {
            var params = { form_name: 'Softkom website enquiry', form_id: '2501', page_path: window.location.pathname };
            track('contact_form_submit', params);
            track('generate_lead', params);
          });
        }
      }
      function init() {
        check();
        if ('MutationObserver' in window) {
          var pending = false;
          new MutationObserver(function () {
            if (pending) return;
            pending = true;
            window.requestAnimationFrame(function () { pending = false; check(); });
          }).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden', 'class'] });
        }
      }
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
      else init();
    }());
    </script>
    <?php
}, 99 );
