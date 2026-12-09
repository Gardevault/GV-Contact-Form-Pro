# GV Contact Form Pro

A secure, modular, and performance-optimized AJAX contact form plugin for WordPress — now featuring a full visual builder and Gutenberg block integration.

## Overview
**GV Contact Form Pro** handles contact forms, appointment bookings, spam defense and message storage without external services.  
Version 2.0 adds a booking form, works under a strict Content Security Policy, and hardens storage, email and export.

<p align="center">
  <img src="https://raw.githubusercontent.com/Davekrush/GV-Contact-Form-Pro/main/assets/Screenshot_gardevault.eu.png" alt="GV Contact Form Pro Screenshot" width="800">
</p>


## Key Features

### 📅 Bookings (new in 2.0)
- **Booking form:** `[gv_booking_form]` or the **GV Booking Form** block. Customers pick a date and see the free times.
- **Rules:** opening hours per weekday, slot length, people per slot, notice period, booking window and closed dates (GV Forms → Booking settings).
- **No double bookings:** each slot is locked while a booking is saved.
- **Emails:** confirmation with a calendar invite (.ics) and a cancel link; optional approval from GV Forms → Bookings.

### 🧩 Form Building
- **Visual Form Builder:** Add, remove, and reorder fields with an intuitive interface.  
- **Live Preview:** the Builder previews every change; a full-page preview opens from the Embed card.
- **Gutenberg Block:** Insert and configure the form directly in the WordPress block editor.

### 💾 Data Handling
- **CPT Storage:** Submissions stored as private posts (`gv_message`) for clean database management.  
- **CSV Export:** One-click export with nonce verification for admins.

### 🛡️ Security
- **Multi-Layer Spam Defense:** Honeypot, time trap, rate limiting per visitor and optional reCAPTCHA v3.  
- **Strict storage:** only configured fields are saved; messages are readable by administrators only.  
- **No spam relay:** the auto-reply never repeats what a visitor typed.  
- **CSP-friendly:** no inline scripts; works with a strict Content Security Policy.  
- **Nonce Protection:** admin actions and logged-in submissions are nonce-checked; CSV export is formula-injection safe.  
- **GDPR Ready:** Optional consent checkbox with customizable label.

### ⚙️ Styling Options
- **Customizable Visuals:** Control background color / opacity, blur, border width / style / radius / color, padding, shadows, and button presets.  
- **Dynamic Themes:** Combine presets for dark, glass, or minimal form looks.

### ⚡ Performance
- **Optimized Loading:** Scripts and reCAPTCHA load only where needed.  
- **Lightweight Footprint:** No database overhead or third-party tracking.

### 🧠 Developer Notes
- Shortcodes:  
  - `[gv_contact_form]` – contact form  
  - `[gv_booking_form]` – booking form  
- Blocks: `gardevault/contact-form`, `gardevault/booking-form` (editor script `gv-forms-blocks`)  
- AJAX actions: `gv_submit_contact`, `gv_submit_booking`, `gv_booking_slots`  
- CSV action: `gv_forms_export`  
- Filters: `gv_forms_client_ip` (proxy IP), `gv_forms_capability` (who can read messages), `gv_forms_mail_domain`

---

**Author:** GardeVault  
**Website:** [https://gardevault.com](https://gardevault.com)  
**Version:** 2.0.0  
**License:** GPL-2.0-or-later
