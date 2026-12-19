=== GV Contact Form Pro (Forms & Booking) ===
Contributors: gardevault
Donate link: https://gardevault.eu
Tags: contact form, booking, appointments, recaptcha, gdpr
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Contact and booking forms with a visual builder, spam protection, GDPR consent, bookings with opening hours and capacity, and CSV export.

== Description ==

GV Contact Form Pro is a professional-grade contact form plugin built for performance and security.

Features:

* Booking form: opening hours per weekday, slot length, people per slot, notice period, booking window and closed dates
* No double bookings: each slot is locked while a booking is saved
* Booking emails with a calendar invite (.ics) and a cancel link for the customer
* Optional approval: confirm or cancel bookings from GV Forms → Bookings
* AJAX-powered submissions, working under a strict Content Security Policy (no inline scripts)
* Google reCAPTCHA v3 anti-spam
* Honeypot protection
* GDPR consent checkbox
* Time trap (forms sent within 3 seconds are ignored) and rate limiting per visitor
* Visual form builder (drag & drop)
* Live admin preview
* CSV export of submissions
* JSON and EML export per message
* Private storage in a custom post type
* Compatible with Gutenberg and shortcodes

No external SaaS. No tracking. Data stays in WordPress.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/gv-contact-form-pro/`
2. Activate it through the Plugins menu
3. Go to **GV Forms → Builder**
4. Add the **GV Contact Form** block or `[gv_contact_form]`; for bookings, set your hours in **GV Forms → Booking settings** and add the **GV Booking Form** block or `[gv_booking_form]`

== Frequently Asked Questions ==

= Does this use an external database? =
No. All submissions are stored as private WordPress posts.

= Is Google reCAPTCHA required? =
No. It is optional and can be disabled in settings.

= Does it support GDPR? =
Yes. You can enable or disable the consent checkbox and customize the text.

== Screenshots ==

1. Visual form builder
2. Live preview
3. Message inbox
4. CSV export

== Changelog ==

= 2.1.0 =
* New: Booking calendar (GV Forms → Calendar): a week view of free, booked and blocked times. Click a free time to block it, click again to free it; close or reopen a whole day
* New: Booking manager role: sees the calendar, bookings, messages and booking settings, and nothing else in wp-admin. Booking managers start on the calendar after login
* Blocked times are never offered to customers, and a booking for a blocked time is refused
* New: Email sending through Microsoft 365 (GV Forms → Email): app sign-in to Microsoft Graph (client credentials) instead of SMTP passwords, which Microsoft 365 is switching off. All site email or only form and booking email; Cc, Bcc, Reply-To, HTML and attachments (calendar invites included); the secret is stored encrypted or set in wp-config.php; test button, status, clear error messages, and reminders before the secret expires

= 2.0.0 =
* New: booking form with opening hours, capacity, approvals, .ics invites and customer cancel links
* New: Bookings page, unread badge, message type column, phone field type, border controls in the builder
* Security: only configured fields are stored; auto-reply no longer repeats visitor text (no spam relay); time trap; messages readable by administrators only; CSV formula injection fixed; the From address is changed only for this plugin's emails
* Fix: the form now loads without inline scripts (works with a Content Security Policy) and no longer falls back to a GET submit
* Fix: saving the builder no longer resets the border, saves once, and refreshes the preview
* Fix: the block appears in the editor; required fields are checked on the server; works with page caching

= 0.7.3 =
* Security hardening
* Visual builder improvements
* WordPress.org compliance updates
* JSON and EML export
* UI and preview stability

== Upgrade Notice ==

= 0.7.3 =
Security and compliance update. All users should upgrade.

