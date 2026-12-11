/**
 * Beyond Tracking: click and form listeners.
 *
 * Sends each interaction to GA4 (gtag), optionally as a Google Ads conversion (send_to),
 * and to the Meta Pixel when it is present. Every event is sent at most once per page view.
 * Listeners are delegated, so they also work for elements added after page load.
 */
(function ($) {
	'use strict';

	var config = window.beyondTrackingConfig;
	if (!config || typeof window.gtag !== 'function') {
		return;
	}

	var META_STANDARD_EVENTS = [
		'Contact', 'SubmitApplication', 'Lead', 'CompleteRegistration', 'Schedule',
		'FindLocation', 'Subscribe', 'StartTrial', 'Donate', 'CustomizeProduct'
	];

	/**
	 * Links that open WhatsApp. Chat widgets are not listed here: clicking their button usually
	 * opens a greeting bubble, not WhatsApp, so they are counted through their own event instead.
	 */
	var WHATSAPP_LINKS = [
		'a[href*="wa.me"]',
		'a[href*="api.whatsapp.com"]',
		'a[href*="web.whatsapp.com"]',
		'a[href^="whatsapp:"]'
	].join(', ');

	var sent = {};

	function log(message) {
		if (config.debug && window.console) {
			console.log('[Beyond Tracking] ' + message);
		}
	}

	function hasPixel() {
		return typeof window.fbq === 'function';
	}

	/**
	 * Sends a tracked interaction once per page view.
	 *
	 * @param {string}   key      Internal key (whatsapp, call, email, form).
	 * @param {Function} sendMeta Sends the Pixel event.
	 */
	function track(key, sendMeta) {
		if (sent[key]) {
			return;
		}
		sent[key] = true;

		var eventName = config.events[key];
		gtag('event', eventName);
		if (config.sendTo[key]) {
			gtag('event', 'conversion', { send_to: config.sendTo[key] });
		}
		if (hasPixel()) {
			sendMeta(eventName);
		}
		log(key + ' -> ' + eventName);
	}

	function splitList(value) {
		return $.map(String(value || '').split(','), function (item) {
			item = $.trim(item);
			return item ? item : null;
		});
	}

	/**
	 * Contact Form 7 fires "submit" even when validation or the spam filter stops the form,
	 * so for CF7 only the successful-submission event (wpcf7mailsent) is counted.
	 *
	 * @param {string}   selector    Form selector from the settings.
	 * @param {Function} callback    Called once the form was sent.
	 * @param {boolean}  matchTarget For CF7, only count forms matching the selector.
	 */
	function onFormSent(selector, callback, matchTarget) {
		if (selector.indexOf('wpcf7') !== -1) {
			document.addEventListener('wpcf7mailsent', function (e) {
				var $form = $(e.target);
				if (!matchTarget || $form.is(selector) || $form.closest(selector).length) {
					callback();
				}
			}, false);
		} else {
			$(document).on('submit', selector, callback);
		}
	}

	$(function () {
		// WhatsApp counts only when WhatsApp actually opens: a direct link, Joinchat opening it,
		// or an extra selector from the settings (chatbots, custom buttons).
		function trackWhatsApp() {
			track('whatsapp', function () { fbq('track', 'Lead'); });
		}
		var waSelector = WHATSAPP_LINKS;
		if ($.trim(config.whatsappSelector || '')) {
			waSelector += ', ' + $.trim(config.whatsappSelector);
		}
		$(document).on('click', waSelector, trackWhatsApp);

		// Joinchat (5.x and 6.x) fires "joinchat:open" right before opening WhatsApp, and not when
		// it only shows its greeting bubble. The handler returns nothing, so it never cancels it.
		$(document).on('joinchat:open', function () {
			trackWhatsApp();
		});

		// Phone and email links.
		$(document).on('click', 'a[href^="tel"]', function () {
			track('call', function (name) { fbq('trackCustom', name); });
		});
		$(document).on('click', 'a[href^="mailto"]', function () {
			track('email', function (name) { fbq('trackCustom', name); });
		});

		// Lead forms.
		var formSelector = $.trim(config.formSelector || '');
		if (formSelector) {
			onFormSent(formSelector, function () {
				track('form', function () { fbq('track', 'Contact'); });
			}, false);
		} else {
			log('no form selector configured');
		}

		// Meta-only forms (e.g. job applications): Pixel + optional informational GA4 event,
		// never a Google Ads conversion.
		var meta = config.metaForm || {};
		var metaSelector = $.trim(meta.selector || '');
		if (metaSelector) {
			onFormSent(metaSelector, function () {
				if (sent.metaForm) {
					return;
				}
				sent.metaForm = true;

				var events = splitList(meta.events || 'Contact');
				if (hasPixel()) {
					$.each(events, function (i, name) {
						fbq(META_STANDARD_EVENTS.indexOf(name) !== -1 ? 'track' : 'trackCustom', name);
					});
				}
				if (meta.ga4) {
					gtag('event', meta.ga4);
				}
				log('meta-only form -> ' + events.join(', ') + (meta.ga4 ? ' / GA4 ' + meta.ga4 : ''));
			}, true);
		}
	});
})(jQuery);
