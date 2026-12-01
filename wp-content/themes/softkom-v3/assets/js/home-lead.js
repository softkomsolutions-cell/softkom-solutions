(function () {
    'use strict';

    function normalize(value) {
        return String(value || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function trackLead(source) {
        if (typeof window.gtag === 'function') {
            window.gtag('event', 'generate_lead', { lead_source: source || 'homepage_consultation' });
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var config = window.softkomHomeLead || {};
        if (!config.assessmentUrl || !config.calendlyUrl) return;

        Array.prototype.slice.call(document.querySelectorAll('a')).forEach(function (button) {
            var label = normalize(button.textContent);

            if (label === 'tell us what is not working' || label === 'start a project') {
                button.href = config.assessmentUrl;
                button.textContent = 'Start Free 2-Min Assessment';
            }

            if (label === 'see client work') {
                button.href = config.calendlyUrl;
                button.textContent = 'Book Free 30-Min Review';
            }
        });

        function enhanceWpformsConfirmation() {
            var confirmations = document.querySelectorAll(
                '#wpforms-confirmation-2501'
            );

            Array.prototype.slice.call(confirmations).forEach(function (confirmation) {
                if (confirmation.getAttribute('data-softkom-enhanced') === '1') return;

                confirmation.setAttribute('data-softkom-enhanced', '1');

                var heading = document.createElement('p');
                heading.style.fontWeight = '700';
                heading.style.marginTop = '16px';
                heading.textContent = 'Want useful next steps right now?';

                var copy = document.createElement('p');
                copy.textContent = 'Run the free 2-minute Business Systems & AI Readiness Assessment and get an instant maturity score with practical recommendations.';

                var link = document.createElement('a');
                link.href = config.assessmentUrl;
                link.textContent = 'Start the 2-minute assessment →';
                link.style.display = 'inline-block';
                link.style.marginTop = '8px';
                link.style.fontWeight = '700';

                confirmation.appendChild(heading);
                confirmation.appendChild(copy);
                confirmation.appendChild(link);

                // WPForms conversion tracking is owned by the central analytics plugin.
            });
        }

        enhanceWpformsConfirmation();

        var observer = new MutationObserver(function () {
            enhanceWpformsConfirmation();
        });
        observer.observe(document.body, { childList: true, subtree: true });

        var legacyForm = Array.prototype.slice.call(document.querySelectorAll('form')).find(function (candidate) {
            return candidate.querySelector('.sk-fields') &&
                candidate.querySelector('.sk-thanks') &&
                candidate.querySelector('input[type="email"]') &&
                candidate.querySelector('textarea');
        });

        if (!legacyForm || !config.ajaxUrl || !config.nonce) return;

        legacyForm.removeAttribute('onsubmit');
        legacyForm.onsubmit = null;

        var honeypot = document.createElement('input');
        honeypot.type = 'text';
        honeypot.name = 'website';
        honeypot.tabIndex = -1;
        honeypot.autocomplete = 'off';
        honeypot.setAttribute('aria-hidden', 'true');
        honeypot.style.position = 'absolute';
        honeypot.style.left = '-9999px';
        legacyForm.appendChild(honeypot);

        legacyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            event.stopImmediatePropagation();

            var nameInput = legacyForm.querySelector('input[type="text"]:not([name="website"])');
            var emailInput = legacyForm.querySelector('input[type="email"]');
            var detailsInput = legacyForm.querySelector('textarea');
            var submit = legacyForm.querySelector('button[type="submit"]');
            var fields = legacyForm.querySelector('.sk-fields');
            var thanks = legacyForm.querySelector('.sk-thanks');

            var name = nameInput ? nameInput.value.trim() : '';
            var email = emailInput ? emailInput.value.trim() : '';
            var details = detailsInput ? detailsInput.value.trim() : '';

            if (!name || !email || details.length < 10) return;
            if (legacyForm.getAttribute('data-softkom-pending') === '1') return;
            legacyForm.setAttribute('data-softkom-pending', '1');
            var previousError = legacyForm.querySelector('[data-softkom-submit-error]');
            if (previousError) previousError.remove();

            if (submit) {
                submit.disabled = true;
                submit.textContent = 'SENDING...';
            }

            var payload = new FormData();
            payload.append('action', 'softkom_home_lead_submit');
            payload.append('nonce', config.nonce);
            payload.append('name', name);
            payload.append('email', email);
            payload.append('details', details);
            payload.append('website', honeypot.value || '');

            fetch(config.ajaxUrl, {
                method: 'POST',
                body: payload,
                credentials: 'same-origin'
            })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok || !data || !data.success) throw new Error('submission_failed');
                    return data.data || {};
                });
            })
            .then(function (data) {
                if (fields) fields.style.display = 'none';
                if (thanks) {
                    thanks.style.display = 'block';
                    thanks.innerHTML = '<p style="color:#F28D35;font-size:1.2rem;font-weight:700;">Thank you — your enquiry is in.</p>'
                        + '<p>We have your details. You can also run the free 2-minute Business Systems & AI Readiness Assessment for immediate recommendations.</p>'
                        + '<p><a href="' + (data.assessmentUrl || config.assessmentUrl) + '" style="font-weight:700;">Start the 2-minute assessment →</a></p>';
                }
                if (data.received === true && data.leadId && !data.duplicate) {
                    trackLead('homepage_consultation');
                }
            })
            .catch(function () {
                if (submit) {
                    submit.disabled = false;
                    submit.textContent = 'REQUEST CONSULTATION';
                }
                legacyForm.removeAttribute('data-softkom-pending');
                var error = document.createElement('p');
                error.setAttribute('role', 'alert');
                error.setAttribute('data-softkom-submit-error', '1');
                error.textContent = 'We could not confirm your enquiry. Your details are still here. Please try again, or contact info@softkomsolutions.com.';
                (fields || legacyForm).appendChild(error);
            });
        }, true);
    });
}());
