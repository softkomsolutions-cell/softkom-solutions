<?php
/**
 * Plugin Name: Softkom Conversion Analytics
 * Description: GA4 funnel instrumentation for confirmed lead actions and booking intent.
 * Version: 1.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'wp_footer', function () {
    if ( is_admin() ) { return; }
    ?>
    <script id="softkom-conversion-analytics">
    (function () {
      'use strict';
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
      document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (!link) return;
        try {
          var url = new URL(link.href);
          if (link.matches('[data-assessment-next-step-link][href="#request-strategy-call"]')) {
            once('softkomAssessmentCalendlyTracked', function () {
              track('calendly_click', { page_path: window.location.pathname });
            });
            return;
          }
          if (url.protocol === 'https:' && url.hostname === 'calendly.com' &&
              url.pathname.replace(/\/$/, '') === '/softkomsolutions/30mins') {
            track('calendly_click', { page_path: window.location.pathname });
          }
        } catch (e) {}
      }, true);
      function check() {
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
