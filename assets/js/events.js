/**
 * Beyond Tracking: click and form listeners.
 *
 * Sends each interaction to GA4 (gtag), optionally as a Google Ads conversion (send_to),
 * to the Meta Pixel and to the ChatGPT Ads pixel when they are present. With the Conversions API
 * on, the same event goes to the server with the same event ID, so Meta counts it once. Every event is sent at most
 * once per page view.
 *
 * Plain JavaScript with no dependencies: it works even when an optimization plugin delays
 * jQuery until the first interaction. Listeners are delegated to the document, so they also
 * catch links and forms added after page load (popups, AJAX content).
 */
(function () {
	'use strict';

	var config = window.beyondTrackingConfig;
	if (!config) {
		return;
	}

	function log(message) {
		if (config.debug && window.console) {
			console.log('[Beyond Tracking] ' + message);
		}
	}

	function cookie(name) {
		var m = document.cookie.match('(?:^|; )' + name.replace(/[-.$]/g, '\\$&') + '=([^;]*)');
		return m ? decodeURIComponent(m[1]) : '';
	}

	function trim(value) {
		return String(value === undefined || value === null ? '' : value).replace(/^\s+|\s+$/g, '');
	}

	function splitList(value) {
		return trim(value).split(',').map(trim).filter(Boolean);
	}

	/**
	 * Closest element matching a selector typed in the settings. An invalid selector is
	 * ignored instead of breaking the rest of the tracking.
	 */
	function closest(el, selector) {
		if (!el || !el.closest || !selector) {
			return null;
		}
		try {
			return el.closest(selector);
		} catch (e) {
			return null;
		}
	}

	/* ------------------------------------------------------------------
	 * Lead source: where the visitor came from (campaign, click ID, referrer), kept for 90 days
	 * in a first-party cookie. The server adds it to the form emails.
	 * ------------------------------------------------------------------ */

	function leadSource() {
		var params = new URLSearchParams(window.location.search);
		var get = function (key) { return (params.get(key) || '').slice(0, 100); };
		var src = null;

		var clickId = get('gclid') || get('gbraid') || get('wbraid');
		if (get('utm_source') || clickId || get('fbclid') || get('msclkid')) {
			src = {
				s: get('utm_source') || (clickId ? 'google' : (get('fbclid') ? 'facebook' : 'bing')),
				m: get('utm_medium') || (clickId || get('msclkid') ? 'cpc' : 'social'),
				c: get('utm_campaign'),
				t: get('utm_term'),
				n: get('utm_content'),
				g: clickId,
				f: get('fbclid') ? 'yes' : ''
			};
		} else if (!cookie('bt_src')) {
			var ref = document.referrer ? new URL(document.referrer).hostname.replace(/^www\./, '') : '';
			var own = window.location.hostname.replace(/^www\./, '');
			if (ref && ref !== own) {
				var search = /(^|\.)(google|bing|yahoo|duckduckgo|ecosia|yandex|baidu)\./.test(ref + '.');
				src = { s: ref, m: search ? 'organic' : 'referral' };
			} else {
				src = { s: '(direct)', m: '(none)' };
			}
		}

		if (src) {
			Object.keys(src).forEach(function (key) {
				if (!src[key]) {
					delete src[key];
				}
			});
			src.l = window.location.pathname.slice(0, 100);
			src.d = new Date().toISOString().slice(0, 10);
			document.cookie = 'bt_src=' + encodeURIComponent(JSON.stringify(src)) + ';path=/;max-age=7776000;SameSite=Lax';
			log('lead source -> ' + src.s + ' / ' + src.m);
		}
	}

	if (config.leadSource) {
		try { leadSource(); } catch (e) {}
	}

	if (!config.track || typeof window.gtag !== 'function') {
		return;
	}

	/* ------------------------------------------------------------------
	 * Tracking
	 * ------------------------------------------------------------------ */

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

	var PHONE_FIELD = /(^|[^a-z])(tel|phone|fono|telefono|teléfono|celular|movil|móvil|whatsapp|cel)([^a-z]|$)/i;

	var sent = {};

	function hasPixel() {
		return typeof window.fbq === 'function';
	}

	function newId(key) {
		return 'bt_' + key + '_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
	}

	function consentGiven() {
		return !config.consent || cookie('bt_consent') === '1';
	}

	/**
	 * Phone in international format for Google (+56987654321). Empty when it does not look like one.
	 */
	function intlPhone(raw) {
		raw = trim(raw);
		var plus = raw.charAt(0) === '+' || raw.indexOf('00') === 0;
		var digits = raw.replace(/\D+/g, '').replace(/^00/, '');
		var cc = String(config.phoneCountry || '');
		if (!plus && cc && digits.indexOf(cc) !== 0) {
			digits = cc + digits.replace(/^0+/, '');
		}
		return digits.length >= 8 && digits.length <= 15 ? '+' + digits : '';
	}

	/**
	 * Email and phone typed in a form. Fields are found by type (email, tel) or by name.
	 *
	 * @param {Array} fields List of {name, value, type}.
	 */
	function contactFrom(fields) {
		var out = { email: '', phone: '' };
		(fields || []).forEach(function (f) {
			var value = trim(f.value);
			var name = String(f.name || '');
			if (!value) {
				return;
			}
			if (!out.email && (f.type === 'email' || /mail/i.test(name)) && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
				out.email = value.toLowerCase();
			} else if (!out.phone && (f.type === 'tel' || PHONE_FIELD.test(name))) {
				out.phone = value;
			}
		});
		return out;
	}

	function fieldsOf(form) {
		var list = [];
		if (!form || !form.querySelectorAll) {
			return list;
		}
		Array.prototype.forEach.call(form.querySelectorAll('input, select, textarea'), function (el) {
			if (el.type !== 'password' && el.type !== 'hidden' && el.type !== 'file') {
				list.push({ name: el.name || el.id || '', value: el.value, type: el.type });
			}
		});
		return list;
	}

	/**
	 * Same event to the Conversions API, through this site's server. keepalive lets the request
	 * finish even if the page changes (a link to WhatsApp, a form redirect).
	 */
	function toServer(id, names, contact) {
		if (!config.capi || !names.length || !window.fetch) {
			return;
		}
		try {
			window.fetch(config.capi, {
				method: 'POST',
				keepalive: true,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					id: id,
					events: names,
					url: window.location.href,
					email: contact ? contact.email : '',
					phone: contact ? contact.phone : '',
					consent: consentGiven() ? 1 : 0
				})
			}).catch(function () {});
		} catch (e) {}
	}

	/* ChatGPT Ads (OpenAI) pixel. Standard events only for leads; calls and email links go as
	 * custom events with the GA4 name (llamada, mail_to). */
	var OPENAI_STANDARD = ['appointment_scheduled', 'checkout_started', 'contents_viewed', 'custom', 'items_added',
		'lead_created', 'order_created', 'page_viewed', 'registration_completed', 'subscription_created', 'trial_started'];

	function openaiName(key) {
		if (key === 'whatsapp' || key === 'form') {
			return { type: 'lead_created' };
		}
		var name = String(config.events[key] || '').replace(/[^A-Za-z0-9_-]+/g, '_').toLowerCase().slice(0, 64).replace(/^[_-]+|[_-]+$/g, '');
		return name && OPENAI_STANDARD.indexOf(name) === -1 ? { type: 'custom', name: name } : null;
	}

	function openai(key, id) {
		if (!config.openai || typeof window.oaiq !== 'function') {
			return '';
		}
		var ev = openaiName(key);
		if (!ev) {
			return '';
		}
		if (ev.type === 'custom') {
			window.oaiq('measure', 'custom', { type: 'custom' }, { custom_event_name: ev.name, event_id: id });
			return ev.name;
		}
		window.oaiq('measure', ev.type, { type: 'customer_action' }, { event_id: id });
		return ev.type;
	}

	function pixel(names, id) {
		if (!hasPixel()) {
			return;
		}
		names.forEach(function (name, i) {
			var method = META_STANDARD_EVENTS.indexOf(name) !== -1 ? 'track' : 'trackCustom';
			window.fbq(method, name, {}, { eventID: i === 0 ? id : id + '_' + i });
		});
	}

	/**
	 * Sends a tracked interaction once per page view.
	 *
	 * @param {string} key       Internal key (whatsapp, call, email, form).
	 * @param {Array}  metaNames Pixel events.
	 * @param {Object} contact   Optional {email, phone} typed in a form.
	 */
	function track(key, metaNames, contact) {
		if (sent[key]) {
			return;
		}
		sent[key] = true;

		var eventName = config.events[key];
		var id = newId(key);

		if (contact && config.enhanced && (contact.email || contact.phone)) {
			var userData = {};
			if (contact.email) { userData.email = contact.email; }
			var phone = intlPhone(contact.phone);
			if (phone) { userData.phone_number = phone; }
			window.gtag('set', 'user_data', userData);
		}

		window.gtag('event', eventName);
		if (config.sendTo[key]) {
			window.gtag('event', 'conversion', { send_to: config.sendTo[key] });
		}
		pixel(metaNames, id);
		toServer(id, metaNames, contact);
		var oa = openai(key, id);
		log(key + ' -> ' + eventName + (config.capi ? ' (+ Conversions API)' : '') + (oa ? ' / ChatGPT Ads ' + oa : ''));
	}

	/**
	 * Contact Form 7 fires "submit" even when validation or the spam filter stops the form,
	 * so for CF7 only the successful-submission event (wpcf7mailsent) is counted.
	 *
	 * @param {string}   selector    Form selector from the settings.
	 * @param {Function} callback    Called once the form was sent, with the fields typed.
	 * @param {boolean}  matchTarget For CF7, only count forms matching the selector.
	 */
	function onFormSent(selector, callback, matchTarget) {
		if (selector.indexOf('wpcf7') !== -1) {
			document.addEventListener('wpcf7mailsent', function (e) {
				var target = e.target;
				var inside = target && target.querySelector ? (function () {
					try { return target.querySelector(selector); } catch (x) { return null; }
				}()) : null;
				if (!matchTarget || closest(target, selector) || inside) {
					var inputs = (e.detail && e.detail.inputs) ? e.detail.inputs : [];
					callback(contactFrom(inputs.length ? inputs : fieldsOf(target)));
				}
			}, false);
		} else {
			document.addEventListener('submit', function (e) {
				var form = closest(e.target, selector);
				if (form) {
					callback(contactFrom(fieldsOf(e.target)));
				}
			}, true);
		}
	}

	function start() {
		// WhatsApp counts only when WhatsApp actually opens: a direct link, Joinchat opening it,
		// or an extra selector from the settings (chatbots, custom buttons).
		var waSelector = WHATSAPP_LINKS;
		if (trim(config.whatsappSelector)) {
			waSelector += ', ' + trim(config.whatsappSelector);
		}
		function trackWhatsApp() {
			track('whatsapp', ['Lead']);
		}

		// Capture phase: runs even if another script stops the click from bubbling.
		document.addEventListener('click', function (e) {
			if (closest(e.target, waSelector) || (waSelector !== WHATSAPP_LINKS && closest(e.target, WHATSAPP_LINKS))) {
				trackWhatsApp();
			} else if (closest(e.target, 'a[href^="tel"]')) {
				track('call', [config.events.call]);
			} else if (closest(e.target, 'a[href^="mailto"]')) {
				track('email', [config.events.email]);
			}
		}, true);

		// Joinchat (5.x and 6.x) fires the jQuery event "joinchat:open" right before opening
		// WhatsApp, and not when it only shows its greeting bubble. jQuery may load late.
		var joinchatBound = false;
		function bindJoinchat() {
			if (!joinchatBound && window.jQuery) {
				joinchatBound = true;
				window.jQuery(document).on('joinchat:open', function () {
					trackWhatsApp();
				});
			}
		}
		bindJoinchat();
		window.addEventListener('load', bindJoinchat);

		// Lead forms.
		var formSelector = trim(config.formSelector);
		if (formSelector) {
			onFormSent(formSelector, function (contact) {
				track('form', ['Contact'], contact);
			}, false);
		} else {
			log('no form selector configured');
		}

		// Meta-only forms (e.g. job applications): Pixel + optional informational GA4 event,
		// never a Google Ads conversion.
		var meta = config.metaForm || {};
		var metaSelector = trim(meta.selector);
		if (metaSelector) {
			onFormSent(metaSelector, function (contact) {
				if (sent.metaForm) {
					return;
				}
				sent.metaForm = true;

				var events = splitList(meta.events || 'Contact');
				var id = newId('metaform');
				pixel(events, id);
				toServer(id, events, contact);
				if (meta.ga4) {
					window.gtag('event', meta.ga4);
				}
				log('meta-only form -> ' + events.join(', ') + (meta.ga4 ? ' / GA4 ' + meta.ga4 : ''));
			}, true);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
