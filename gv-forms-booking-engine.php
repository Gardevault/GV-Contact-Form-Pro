<?php
/**
 * GV Forms – Bookings
 * File: gv-forms-booking-engine.php
 *
 * A booking form ([gv_booking_form] / the GV Booking Form block) with
 * weekly opening hours, slot length, capacity per slot, lead time, a
 * booking window and closed dates. Bookings are stored as private
 * gv_message posts (`_gv_form` = booking), so they share the inbox, the
 * CSV export and the anti-spam checks with the contact form.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GV_Forms_Booking {

    const OPT          = 'gv_forms_booking';
    const ACTION       = 'gv_submit_booking';
    const SLOTS_ACTION = 'gv_booking_slots';
    const ADMIN_ACTION = 'gv_booking_status';
    const STATUSES     = array( 'pending', 'confirmed', 'cancelled' );
    const BLOCKS       = 'gv_forms_booking_blocks'; // Times taken off the calendar: [ [ start, end ], … ].
    const BLOCK_ACTION = 'gv_booking_block';
    const DAY_ACTION   = 'gv_booking_day';

    /** @var string Page hook of the admin calendar. */
    private $calendar_hook = '';

    /** @var GV_Forms_Booking */
    private static $instance;

    public static function instance() {
        return self::$instance;
    }

    public function __construct() {
        self::$instance = $this;
        add_shortcode( 'gv_booking_form', array( $this, 'form' ) );
        foreach ( array( '', 'nopriv_' ) as $p ) {
            add_action( 'wp_ajax_' . $p . self::SLOTS_ACTION, array( $this, 'ajax_slots' ) );
            add_action( 'wp_ajax_' . $p . self::ACTION, array( $this, 'handle' ) );
        }
        add_action( 'template_redirect', array( $this, 'cancel_page' ) );
        if ( is_admin() ) {
            add_action( 'admin_menu', array( $this, 'menu' ), 20 );
            add_action( 'admin_init', array( $this, 'register_settings' ) );
            add_action( 'admin_post_' . self::ADMIN_ACTION, array( $this, 'admin_set_status' ) );
            add_action( 'admin_post_' . self::BLOCK_ACTION, array( $this, 'admin_block' ) );
            add_action( 'wp_ajax_' . self::BLOCK_ACTION, array( $this, 'admin_block' ) );
            add_action( 'admin_post_' . self::DAY_ACTION, array( $this, 'admin_day' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'calendar_assets' ) );
            // Booking managers may save Booking settings too (WordPress asks for manage_options by default).
            add_filter( 'option_page_capability_gv_booking_grp', function () { return GV_Contact_Form_Pro::CAP; } );
        }
    }

    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------- */

    public static function defaults() {
        $hours = array();
        for ( $d = 0; $d < 7; $d++ ) {
            // 0 = Sunday … 6 = Saturday (PHP's `w`). Weekdays open 9–17 by default.
            $hours[ $d ] = array( 'open' => ( $d >= 1 && $d <= 5 ) ? 1 : 0, 'start' => '09:00', 'end' => '17:00' );
        }
        return array(
            'title'            => 'Book an appointment',
            'service'          => 'Appointment',
            'slot_minutes'     => 30,
            'capacity'         => 1,
            'lead_hours'       => 2,
            'window_days'      => 60,
            'hours'            => $hours,
            'closed_dates'     => '',
            'require_approval' => 0,
            'phone'            => 'optional',
            'notes'            => 1,
            'location'         => '',
            'submit_text'      => 'Book',
        );
    }

    public function get() {
        $o = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
        $o['hours'] = (array) $o['hours'] + self::defaults()['hours'];
        return $o;
    }

    public function register_settings() {
        register_setting( 'gv_booking_grp', self::OPT, array( 'sanitize_callback' => array( $this, 'sanitize' ) ) );
    }

    public function sanitize( $in ) {
        $d   = self::defaults();
        $in  = (array) $in;
        $time = function ( $v, $fallback ) {
            return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $v ) ? $v : $fallback;
        };
        $hours = array();
        for ( $i = 0; $i < 7; $i++ ) {
            $h = (array) ( $in['hours'][ $i ] ?? array() );
            $start = $time( $h['start'] ?? '', $d['hours'][ $i ]['start'] );
            $end   = $time( $h['end'] ?? '', $d['hours'][ $i ]['end'] );
            $hours[ $i ] = array( 'open' => ! empty( $h['open'] ) ? 1 : 0, 'start' => $start, 'end' => $end > $start ? $end : $d['hours'][ $i ]['end'] );
        }
        $dates = array();
        foreach ( preg_split( '/[\s,]+/', (string) ( $in['closed_dates'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $date ) {
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $dates[] = $date;
        }
        return array(
            'title'            => sanitize_text_field( $in['title'] ?? $d['title'] ),
            'service'          => sanitize_text_field( $in['service'] ?? $d['service'] ) ?: $d['service'],
            'slot_minutes'     => max( 5, min( 480, absint( $in['slot_minutes'] ?? 30 ) ) ),
            'capacity'         => max( 1, min( 500, absint( $in['capacity'] ?? 1 ) ) ),
            'lead_hours'       => max( 0, min( 720, absint( $in['lead_hours'] ?? 2 ) ) ),
            'window_days'      => max( 1, min( 730, absint( $in['window_days'] ?? 60 ) ) ),
            'hours'            => $hours,
            'closed_dates'     => implode( "\n", array_unique( $dates ) ),
            'require_approval' => ! empty( $in['require_approval'] ) ? 1 : 0,
            'phone'            => in_array( $in['phone'] ?? '', array( 'off', 'optional', 'required' ), true ) ? $in['phone'] : 'optional',
            'notes'            => ! empty( $in['notes'] ) ? 1 : 0,
            'location'         => sanitize_text_field( $in['location'] ?? '' ),
            'submit_text'      => sanitize_text_field( $in['submit_text'] ?? $d['submit_text'] ) ?: $d['submit_text'],
        );
    }

    /* ---------------------------------------------------------------------
     * Slots
     * ------------------------------------------------------------------- */

    /** Bookable dates: [first, last] as Y-m-d in the site's time zone. */
    public function date_range() {
        $o   = $this->get();
        $tz  = wp_timezone();
        $now = new DateTimeImmutable( 'now', $tz );
        $first = $now->modify( '+' . (int) $o['lead_hours'] . ' hours' );
        return array( $first->format( 'Y-m-d' ), $now->modify( '+' . (int) $o['window_days'] . ' days' )->format( 'Y-m-d' ) );
    }

    /** Closed dates from the settings, as Y-m-d strings. */
    public function closed_dates() {
        return preg_split( '/\s+/', (string) $this->get()['closed_dates'], -1, PREG_SPLIT_NO_EMPTY );
    }

    /**
     * Every slot of a day by its opening hours alone (no notice, window,
     * closed dates, bookings or blocks): [ [ 'start', 'end', 'label' ], … ].
     */
    public function day_slots( $date ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) return array();
        $o   = $this->get();
        $tz  = wp_timezone();
        $day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $tz );
        if ( ! $day || $day->format( 'Y-m-d' ) !== $date ) return array();
        $h = $o['hours'][ (int) $day->format( 'w' ) ] ?? null;
        if ( ! $h || empty( $h['open'] ) ) return array();

        $open  = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $h['start'], $tz );
        $close = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $h['end'], $tz );
        if ( ! $open || ! $close ) return array();

        $step  = (int) $o['slot_minutes'] * MINUTE_IN_SECONDS;
        $slots = array();
        for ( $t = $open->getTimestamp(); $t + $step <= $close->getTimestamp(); $t += $step ) {
            $slots[] = array( 'start' => $t, 'end' => $t + $step, 'label' => wp_date( 'H:i', $t ) );
        }
        return $slots;
    }

    /**
     * The slots of one day with their remaining places:
     * [ [ 'start' => unix, 'end' => unix, 'label' => '09:00', 'left' => n, 'blocked' => bool ], … ].
     * Returns [] when the day is closed, outside the window or invalid.
     */
    public function slots_for( $date ) {
        $slots = $this->day_slots( $date );
        if ( ! $slots ) return array();
        list( $first, $last ) = $this->date_range();
        if ( $date < $first || $date > $last || in_array( $date, $this->closed_dates(), true ) ) return array();

        $o        = $this->get();
        $earliest = time() + (int) $o['lead_hours'] * HOUR_IN_SECONDS;
        $taken    = $this->taken( $slots[0]['start'], end( $slots )['end'] );
        $blocks   = $this->blocks();
        $out      = array();
        foreach ( $slots as $s ) {
            if ( $s['start'] < $earliest ) continue;
            $s['blocked'] = $this->is_blocked( $s['start'], $s['end'], $blocks );
            $s['left']    = $s['blocked'] ? 0 : max( 0, (int) $o['capacity'] - ( $taken[ $s['start'] ] ?? 0 ) );
            $out[] = $s;
        }
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Blocked times: set on the admin calendar, never offered to customers.
     * ------------------------------------------------------------------- */

    public function blocks() {
        $out = array();
        foreach ( (array) get_option( self::BLOCKS, array() ) as $b ) {
            if ( is_array( $b ) && isset( $b[0], $b[1] ) && (int) $b[1] > (int) $b[0] ) $out[] = array( (int) $b[0], (int) $b[1] );
        }
        return $out;
    }

    public function is_blocked( $start, $end, $blocks = null ) {
        foreach ( $blocks ?? $this->blocks() as $b ) {
            if ( $b[0] < $end && $b[1] > $start ) return true;
        }
        return false;
    }

    /** Block a time, or free it if it is blocked. Returns whether it is blocked now. */
    public function toggle_block( $start, $end ) {
        $blocks = $this->blocks();
        $kept   = array_values( array_filter( $blocks, function ( $b ) use ( $start, $end ) { return ! ( $b[0] < $end && $b[1] > $start ); } ) );
        $now    = count( $kept ) === count( $blocks );
        if ( $now ) $kept[] = array( (int) $start, (int) $end );
        // Forget blocks that ended more than a day ago.
        $kept = array_values( array_filter( $kept, function ( $b ) { return $b[1] > time() - DAY_IN_SECONDS; } ) );
        update_option( self::BLOCKS, $kept, false );
        return $now;
    }

    /** Active bookings per start time between two timestamps. */
    private function taken( $from, $to ) {
        $q = new WP_Query( array(
            'post_type'      => GV_Contact_Form_Pro::CPT,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => array(
                'relation' => 'AND',
                array( 'key' => '_gv_form', 'value' => 'booking' ),
                array( 'key' => '_gv_booking_start', 'value' => array( $from, $to ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
                array( 'key' => '_gv_booking_status', 'value' => array( 'pending', 'confirmed' ), 'compare' => 'IN' ),
            ),
        ) );
        $count = array();
        foreach ( $q->posts as $id ) {
            $start = (int) get_post_meta( $id, '_gv_booking_start', true );
            $count[ $start ] = ( $count[ $start ] ?? 0 ) + 1;
        }
        return $count;
    }

    public function ajax_slots() {
        $date  = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
        $slots = array_values( array_filter( $this->slots_for( $date ), function ( $s ) { return $s['left'] > 0; } ) );
        wp_send_json_success( array(
            'date'  => $date,
            'slots' => array_map( function ( $s ) {
                return array( 'start' => $s['start'], 'label' => $s['label'], 'left' => $s['left'] );
            }, $slots ),
            'capacity' => (int) $this->get()['capacity'],
        ) );
    }

    /* ---------------------------------------------------------------------
     * The form
     * ------------------------------------------------------------------- */

    public function form() {
        $core  = GV_Contact_Form_Pro::instance();
        $o     = $this->get();
        $scope = 'gv-form-booking';
        $core->enqueue_form_assets( $scope, 'gv-booking' );
        list( $first, $last ) = $this->date_range();

        $tcolor = sanitize_hex_color( get_option( 'gv_forms_title_color', '#ffffff' ) ) ?: '#ffffff';
        $align  = in_array( get_option( 'gv_forms_title_align', 'left' ), array( 'left', 'center', 'right' ), true ) ? get_option( 'gv_forms_title_align', 'left' ) : 'left';

        ob_start();
        ?>
        <div class="gv-form-container gv-booking <?php echo esc_attr( $scope ); ?>">
            <?php if ( $o['title'] ) : ?>
                <h3 class="gv-form-title" style="text-align:<?php echo esc_attr( $align ); ?>;color:<?php echo esc_attr( $tcolor ); ?>"><?php echo esc_html( $o['title'] ); ?></h3>
            <?php endif; ?>
            <form class="gv-form gv-booking-form" <?php echo $core->form_attributes( self::ACTION ); // Escaped inside. ?> data-slots-action="<?php echo esc_attr( self::SLOTS_ACTION ); ?>">
                <?php echo $core->hidden_fields( self::ACTION ); // Escaped inside. ?>
                <input type="hidden" name="slot" value="">

                <label><?php esc_html_e( 'Date', 'gv-forms' ); ?>
                    <input type="date" name="booking_date" min="<?php echo esc_attr( $first ); ?>" max="<?php echo esc_attr( $last ); ?>" required>
                </label>
                <fieldset class="gv-slots-field">
                    <legend><?php esc_html_e( 'Time', 'gv-forms' ); ?></legend>
                    <div class="gv-slots" role="radiogroup" data-empty="<?php esc_attr_e( 'Pick a date to see the free times.', 'gv-forms' ); ?>" data-none="<?php esc_attr_e( 'No free times on this day. Please pick another date.', 'gv-forms' ); ?>" data-loading="<?php esc_attr_e( 'Loading times…', 'gv-forms' ); ?>" data-left="<?php esc_attr_e( '%d left', 'gv-forms' ); ?>">
                        <p class="gv-slots-msg"><?php esc_html_e( 'Pick a date to see the free times.', 'gv-forms' ); ?></p>
                    </div>
                    <noscript><p><?php esc_html_e( 'Please enable JavaScript to choose a time.', 'gv-forms' ); ?></p></noscript>
                </fieldset>

                <label><?php esc_html_e( 'Name', 'gv-forms' ); ?>
                    <input type="text" name="name" autocomplete="name" maxlength="200" required>
                </label>
                <label><?php esc_html_e( 'Email', 'gv-forms' ); ?>
                    <input type="email" name="email" autocomplete="email" maxlength="200" required>
                </label>
                <?php if ( $o['phone'] !== 'off' ) : ?>
                    <label><?php echo esc_html( $o['phone'] === 'required' ? __( 'Phone', 'gv-forms' ) : __( 'Phone (optional)', 'gv-forms' ) ); ?>
                        <input type="tel" name="phone" autocomplete="tel" maxlength="40"<?php echo $o['phone'] === 'required' ? ' required' : ''; ?>>
                    </label>
                <?php endif; ?>
                <?php if ( $o['notes'] ) : ?>
                    <label><?php esc_html_e( 'Notes (optional)', 'gv-forms' ); ?>
                        <textarea name="notes" maxlength="2000"></textarea>
                    </label>
                <?php endif; ?>
                <?php echo $core->consent_field(); // Escaped inside. ?>
                <button type="submit" class="gv-submit-btn"><?php echo esc_html( $o['submit_text'] ); ?></button>
                <div class="gv-resp" role="status" aria-live="polite"></div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /* ---------------------------------------------------------------------
     * Submission
     * ------------------------------------------------------------------- */

    public function handle() {
        $core = GV_Contact_Form_Pro::instance();
        $ip   = $core->guard();
        $o    = $this->get();

        $name  = mb_substr( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ), 0, 200 );
        $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
        $phone = $o['phone'] === 'off' ? '' : mb_substr( preg_replace( '/[^0-9+()\-.\s]/', '', sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) ), 0, 40 );
        $notes = $o['notes'] ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ), 0, 2000 ) : '';
        $date  = sanitize_text_field( wp_unslash( $_POST['booking_date'] ?? '' ) );
        $start = absint( $_POST['slot'] ?? 0 );

        if ( $name === '' ) wp_send_json_error( __( 'Please enter your name.', 'gv-forms' ), 400 );
        if ( ! is_email( $email ) ) wp_send_json_error( __( 'Please enter a valid email address.', 'gv-forms' ), 400 );
        if ( $o['phone'] === 'required' && trim( $phone ) === '' ) wp_send_json_error( __( 'Please enter your phone number.', 'gv-forms' ), 400 );
        if ( ! $start ) wp_send_json_error( __( 'Please choose a time.', 'gv-forms' ), 400 );

        // Serialise bookings for this slot so two people cannot take its last place at once.
        global $wpdb;
        $lock = 'gv_booking_' . $start;
        $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );

        $slot = null;
        foreach ( $this->slots_for( $date ) as $s ) {
            if ( $s['start'] === $start ) { $slot = $s; break; }
        }
        if ( ! $slot || $slot['left'] < 1 ) {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            wp_send_json_error( __( 'Sorry, that time was just taken. Please choose another.', 'gv-forms' ), 409 );
        }

        $status = $o['require_approval'] ? 'pending' : 'confirmed';
        $token  = wp_generate_password( 32, false, false );
        $when   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start );
        $post_id = wp_insert_post( array(
            'post_type'    => GV_Contact_Form_Pro::CPT,
            'post_title'   => $name . ' – ' . wp_date( 'Y-m-d H:i', $start ),
            'post_content' => $notes,
            'post_status'  => 'private',
            'meta_input'   => array_merge( $core->context_meta( $ip ), array(
                '_gv_form'           => 'booking',
                '_gv_booking_start'  => $start,
                '_gv_booking_end'    => $slot['end'],
                '_gv_booking_status' => $status,
                '_gv_booking_token'  => $token,
                '_gv_unread'         => 1,
                'name'               => $name,
                'email'              => $email,
                'phone'              => $phone,
                '_gv_payload'        => array_filter( array(
                    __( 'Booking', 'gv-forms' ) => $o['service'] . ' – ' . $when,
                    __( 'Name', 'gv-forms' )    => $name,
                    __( 'Email', 'gv-forms' )   => $email,
                    __( 'Phone', 'gv-forms' )   => $phone,
                    __( 'Notes', 'gv-forms' )   => $notes,
                ), 'strlen' ),
            ) ),
        ), true );
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

        if ( is_wp_error( $post_id ) ) {
            wp_send_json_error( __( 'Could not save your booking. Please try again.', 'gv-forms' ), 500 );
        }

        $this->notify_customer( $post_id, $status === 'pending' ? 'received' : 'confirmed' );
        $core->send_mail(
            $core->admin_recipient(),
            /* translators: 1: date and time, 2: customer name */
            sprintf( __( 'New booking: %1$s – %2$s', 'gv-forms' ), $when, $name ),
            implode( "\n", array(
                $o['service'] . ' – ' . $when,
                __( 'Status', 'gv-forms' ) . ': ' . $status,
                __( 'Name', 'gv-forms' ) . ': ' . $name,
                __( 'Email', 'gv-forms' ) . ': ' . $email,
                $phone !== '' ? __( 'Phone', 'gv-forms' ) . ': ' . $phone : '',
                $notes !== '' ? "\n" . $notes : '',
                '',
                admin_url( 'admin.php?page=gv-bookings' ),
            ) ),
            array( 'Reply-To: ' . $email )
        );

        wp_send_json_success( $status === 'pending'
            /* translators: %s: date and time */
            ? sprintf( __( 'Thank you! We received your request for %s and will confirm it by email.', 'gv-forms' ), $when )
            /* translators: %s: date and time */
            : sprintf( __( 'You are booked for %s. A confirmation is on its way to your inbox.', 'gv-forms' ), $when ) );
    }

    /* ---------------------------------------------------------------------
     * Emails, calendar invite and the customer's cancel link
     * ------------------------------------------------------------------- */

    public function cancel_url( $post_id ) {
        return add_query_arg( array(
            'gv_booking' => (int) $post_id,
            'key'        => get_post_meta( $post_id, '_gv_booking_token', true ),
        ), home_url( '/' ) );
    }

    /** $kind: received (awaiting approval) | confirmed | cancelled. Repeats no free text the customer typed. */
    public function notify_customer( $post_id, $kind ) {
        $core  = GV_Contact_Form_Pro::instance();
        $o     = $this->get();
        $email = get_post_meta( $post_id, 'email', true );
        if ( ! is_email( $email ) ) return;
        $start = (int) get_post_meta( $post_id, '_gv_booking_start', true );
        $when  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start );
        $site  = get_bloginfo( 'name' );

        $subjects = array(
            /* translators: 1: service, 2: date and time */
            'received'  => __( 'Booking request received: %1$s, %2$s', 'gv-forms' ),
            /* translators: 1: service, 2: date and time */
            'confirmed' => __( 'Booking confirmed: %1$s, %2$s', 'gv-forms' ),
            /* translators: 1: service, 2: date and time */
            'cancelled' => __( 'Booking cancelled: %1$s, %2$s', 'gv-forms' ),
        );
        $intro = array(
            'received'  => __( 'Thank you. We received your booking request and will confirm it shortly.', 'gv-forms' ),
            'confirmed' => __( 'Your booking is confirmed. We look forward to seeing you.', 'gv-forms' ),
            'cancelled' => __( 'Your booking has been cancelled.', 'gv-forms' ),
        );
        $lines = array( __( 'Hello,', 'gv-forms' ), '', $intro[ $kind ], '', $o['service'] . ': ' . $when );
        if ( $o['location'] ) $lines[] = __( 'Location', 'gv-forms' ) . ': ' . $o['location'];
        if ( $kind !== 'cancelled' ) {
            $lines[] = '';
            $lines[] = __( 'Need to cancel? Use this link:', 'gv-forms' );
            $lines[] = $this->cancel_url( $post_id );
        }
        $lines[] = '';
        $lines[] = $site;

        $attachments = array();
        if ( $kind === 'confirmed' ) {
            $ics = $this->ics_file( $post_id );
            if ( $ics ) $attachments[] = $ics;
        }
        $core->send_mail( $email, sprintf( $subjects[ $kind ], $o['service'], $when ), implode( "\n", $lines ), array(), $attachments );
        foreach ( $attachments as $file ) @unlink( $file );
    }

    /** A calendar invite (.ics) for the booking, written to a temporary file. */
    private function ics_file( $post_id ) {
        $o     = $this->get();
        $start = (int) get_post_meta( $post_id, '_gv_booking_start', true );
        $end   = (int) get_post_meta( $post_id, '_gv_booking_end', true );
        $esc   = function ( $s ) { return addcslashes( str_replace( array( "\r", "\n" ), ' ', (string) $s ), ',;\\' ); };
        $host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        $ics = implode( "\r\n", array(
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GardeVault//GV Forms//EN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:gv-booking-' . (int) $post_id . '@' . $host,
            'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
            'DTSTART:' . gmdate( 'Ymd\THis\Z', $start ),
            'DTEND:' . gmdate( 'Ymd\THis\Z', $end ),
            'SUMMARY:' . $esc( $o['service'] . ' – ' . get_bloginfo( 'name' ) ),
            $o['location'] ? 'LOCATION:' . $esc( $o['location'] ) : 'LOCATION:' . $esc( home_url() ),
            'END:VEVENT', 'END:VCALENDAR', '',
        ) );
        $file = trailingslashit( get_temp_dir() ) . 'booking-' . (int) $post_id . '-' . wp_generate_password( 6, false ) . '.ics';
        return file_put_contents( $file, $ics ) !== false ? $file : '';
    }

    /**
     * The customer's cancel link opens a small page; cancelling needs a
     * button press (POST), so email link scanners cannot cancel by visiting.
     */
    public function cancel_page() {
        if ( ! isset( $_GET['gv_booking'], $_GET['key'] ) ) return;
        $id    = absint( $_GET['gv_booking'] );
        $key   = sanitize_text_field( wp_unslash( $_GET['key'] ) );
        $token = (string) get_post_meta( $id, '_gv_booking_token', true );
        $valid = $id && $token !== '' && hash_equals( $token, $key ) && get_post_type( $id ) === GV_Contact_Form_Pro::CPT;

        $status = $valid ? get_post_meta( $id, '_gv_booking_status', true ) : '';
        $start  = $valid ? (int) get_post_meta( $id, '_gv_booking_start', true ) : 0;
        $when   = $start ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start ) : '';
        $msg    = '';

        if ( $valid && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['gv_cancel'] )
            && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'gv_cancel_' . $id ) ) {
            if ( $status !== 'cancelled' && $start > time() ) {
                update_post_meta( $id, '_gv_booking_status', 'cancelled' );
                update_post_meta( $id, '_gv_unread', 1 );
                $this->notify_customer( $id, 'cancelled' );
                $core = GV_Contact_Form_Pro::instance();
                /* translators: %s: date and time */
                $core->send_mail( $core->admin_recipient(), sprintf( __( 'Booking cancelled by the customer: %s', 'gv-forms' ), $when ), get_the_title( $id ) . "\n" . admin_url( 'admin.php?page=gv-bookings' ) );
                $status = 'cancelled';
            }
        }

        nocache_headers();
        header( 'X-Robots-Tag: noindex' );
        if ( ! $valid ) {
            $msg = __( 'This link is not valid.', 'gv-forms' );
        } elseif ( $status === 'cancelled' ) {
            /* translators: %s: date and time */
            $msg = sprintf( __( 'Your booking for %s is cancelled.', 'gv-forms' ), $when );
        } elseif ( $start <= time() ) {
            $msg = __( 'This booking has already taken place.', 'gv-forms' );
        }
        status_header( $valid ? 200 : 404 );
        ?><!doctype html>
<html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title><?php esc_html_e( 'Your booking', 'gv-forms' ); ?></title>
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b1220;color:#e2e8f0;font:16px/1.5 system-ui,sans-serif}main{max-width:420px;padding:2rem;border:1px solid #2b3b52;border-radius:16px;background:#111a2a;text-align:center}button{margin-top:1rem;padding:.75rem 1.4rem;border:0;border-radius:10px;background:#ef4444;color:#fff;font-weight:700;cursor:pointer}a{color:#38bdf8}</style></head>
<body><main>
<h1 style="font-size:1.4rem;margin:0 0 .75rem"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></h1>
<?php if ( $msg ) : ?>
    <p><?php echo esc_html( $msg ); ?></p>
<?php else : ?>
    <p><?php /* translators: 1: service, 2: date and time */ echo esc_html( sprintf( __( 'Cancel your booking for %1$s on %2$s?', 'gv-forms' ), $this->get()['service'], $when ) ); ?></p>
    <form method="post"><?php wp_nonce_field( 'gv_cancel_' . $id ); ?><button type="submit" name="gv_cancel" value="1"><?php esc_html_e( 'Cancel booking', 'gv-forms' ); ?></button></form>
<?php endif; ?>
<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the site', 'gv-forms' ); ?></a></p>
</main></body></html><?php
        exit;
    }

    /* ---------------------------------------------------------------------
     * Admin: Bookings list and Booking settings
     * ------------------------------------------------------------------- */

    public function menu() {
        $cap = GV_Contact_Form_Pro::CAP;
        $this->calendar_hook = (string) add_submenu_page( 'gvforms', __( 'Booking calendar', 'gv-forms' ), __( 'Calendar', 'gv-forms' ), $cap, 'gv-booking-calendar', array( $this, 'page_calendar' ) );
        add_submenu_page( 'gvforms', __( 'Bookings', 'gv-forms' ), __( 'Bookings', 'gv-forms' ), $cap, 'gv-bookings', array( $this, 'page_bookings' ) );
        add_submenu_page( 'gvforms', __( 'Booking settings', 'gv-forms' ), __( 'Booking settings', 'gv-forms' ), $cap, 'gv-booking-settings', array( $this, 'page_settings' ) );
    }

    public function admin_set_status() {
        $id     = absint( $_GET['post_id'] ?? 0 );
        $status = sanitize_key( $_GET['status'] ?? '' );
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) || ! in_array( $status, array( 'confirmed', 'cancelled' ), true ) ) wp_die( 'Denied' );
        check_admin_referer( 'gv_booking_' . $status . '_' . $id );
        if ( get_post_meta( $id, '_gv_form', true ) !== 'booking' ) wp_die( 'Not a booking' );
        if ( get_post_meta( $id, '_gv_booking_status', true ) !== $status ) {
            update_post_meta( $id, '_gv_booking_status', $status );
            $this->notify_customer( $id, $status );
        }
        wp_safe_redirect( add_query_arg( array( 'page' => 'gv-bookings', 'updated' => $status ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private function status_url( $id, $status ) {
        return wp_nonce_url( add_query_arg( array( 'action' => self::ADMIN_ACTION, 'post_id' => $id, 'status' => $status ), admin_url( 'admin-post.php' ) ), 'gv_booking_' . $status . '_' . $id );
    }

    /* ---------------------------------------------------------------------
     * Admin: the week calendar. Free times can be blocked and freed with a
     * click; whole days can be closed. Works without JavaScript too.
     * ------------------------------------------------------------------- */

    public function calendar_assets( $hook ) {
        if ( ! $this->calendar_hook || $hook !== $this->calendar_hook ) return;
        $url = plugin_dir_url( __FILE__ ) . 'assets/';
        wp_enqueue_style( 'gv-booking-calendar', $url . 'gv-booking-calendar.css', array(), GV_Contact_Form_Pro::VERSION );
        wp_enqueue_script( 'gv-booking-calendar', $url . 'gv-booking-calendar.js', array(), GV_Contact_Form_Pro::VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
    }

    private function calendar_url( $date, $args = array() ) {
        return add_query_arg( array_merge( array( 'page' => 'gv-booking-calendar', 'week' => $date ), $args ), admin_url( 'admin.php' ) );
    }

    /** Fails the request in the way the caller expects: JSON for the calendar's script, a page otherwise. */
    private function calendar_fail( $message, $code = 400 ) {
        if ( wp_doing_ajax() ) wp_send_json_error( $message, $code );
        wp_die( esc_html( $message ), '', array( 'response' => $code, 'back_link' => true ) );
    }

    public function admin_block() {
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) ) $this->calendar_fail( __( 'You are not allowed to change the calendar.', 'gv-forms' ), 403 );
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), self::BLOCK_ACTION ) ) {
            $this->calendar_fail( __( 'This page has expired. Please reload it and try again.', 'gv-forms' ), 403 );
        }
        $start = absint( $_POST['start'] ?? 0 );
        $slot  = null;
        foreach ( $this->day_slots( wp_date( 'Y-m-d', $start ) ) as $s ) {
            if ( $s['start'] === $start ) { $slot = $s; break; }
        }
        if ( ! $slot || $slot['end'] <= time() ) $this->calendar_fail( __( 'This time can no longer be changed. Please reload the page.', 'gv-forms' ) );
        $blocked = $this->toggle_block( $slot['start'], $slot['end'] );
        if ( wp_doing_ajax() ) wp_send_json_success( array( 'blocked' => $blocked ) );
        wp_safe_redirect( $this->calendar_url( wp_date( 'Y-m-d', $start ) ) . '#gv-day-' . wp_date( 'Y-m-d', $start ) );
        exit;
    }

    public function admin_day() {
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) ) $this->calendar_fail( __( 'You are not allowed to change the calendar.', 'gv-forms' ), 403 );
        check_admin_referer( self::DAY_ACTION );
        $date = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
        if ( ! $day || $day->format( 'Y-m-d' ) !== $date ) $this->calendar_fail( __( 'That is not a valid date.', 'gv-forms' ) );
        $dates = $this->closed_dates();
        $open  = in_array( $date, $dates, true );
        $dates = $open ? array_diff( $dates, array( $date ) ) : array_merge( $dates, array( $date ) );
        // Days that have passed are no longer needed.
        $today = wp_date( 'Y-m-d' );
        $dates = array_filter( $dates, function ( $d ) use ( $today ) { return $d >= $today; } );
        sort( $dates );
        $o = $this->get();
        $o['closed_dates'] = implode( "\n", array_unique( $dates ) );
        update_option( self::OPT, $o );
        wp_safe_redirect( $this->calendar_url( $date, array( 'updated' => $open ? 'opened' : 'closed', 'day' => $date ) ) . '#gv-day-' . $date );
        exit;
    }

    public function page_calendar() {
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) ) wp_die( 'Denied' );
        $o    = $this->get();
        $tz   = wp_timezone();
        $now  = time();
        $want = sanitize_text_field( wp_unslash( $_GET['week'] ?? '' ) );
        $pick = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $want ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $want, $tz ) : false;
        $pick = $pick ?: new DateTimeImmutable( 'today', $tz );
        $back = ( (int) $pick->format( 'w' ) - (int) get_option( 'start_of_week', 1 ) + 7 ) % 7;
        $week = $pick->modify( '-' . $back . ' days' );
        $days = array();
        for ( $i = 0; $i < 7; $i++ ) $days[] = $week->modify( '+' . $i . ' days' );
        $today = wp_date( 'Y-m-d' );

        // This week's active bookings, by day and start time.
        $q = new WP_Query( array(
            'post_type'      => GV_Contact_Form_Pro::CPT,
            'post_status'    => 'any',
            'posts_per_page' => 500,
            'no_found_rows'  => true,
            'meta_query'     => array(
                array( 'key' => '_gv_form', 'value' => 'booking' ),
                array( 'key' => '_gv_booking_start', 'value' => array( $week->getTimestamp(), $week->modify( '+7 days' )->getTimestamp() - 1 ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
                array( 'key' => '_gv_booking_status', 'value' => array( 'pending', 'confirmed' ), 'compare' => 'IN' ),
            ),
        ) );
        $booked = array();
        foreach ( $q->posts as $p ) {
            $start = (int) get_post_meta( $p->ID, '_gv_booking_start', true );
            $booked[ wp_date( 'Y-m-d', $start ) ][ $start ][] = $p;
        }

        $blocks   = $this->blocks();
        $closed   = $this->closed_dates();
        $capacity = (int) $o['capacity'];
        $earliest = $now + (int) $o['lead_hours'] * HOUR_IN_SECONDS;
        list( , $last ) = $this->date_range();
        $nonce    = wp_create_nonce( self::BLOCK_ACTION );
        $day_nonce = wp_create_nonce( self::DAY_ACTION );
        $n_booked = count( $q->posts );
        $n_block  = 0;
        foreach ( $blocks as $b ) {
            if ( $b[1] > max( $now, $week->getTimestamp() ) && $b[0] < $week->modify( '+7 days' )->getTimestamp() ) $n_block++;
        }
        $state = array(
            'free'    => __( 'Free', 'gv-forms' ),
            'blocked' => __( 'Blocked', 'gv-forms' ),
        );
        $last_day = end( $days );
        $span = $week->format( 'Y-m' ) === $last_day->format( 'Y-m' )
            ? wp_date( 'j', $week->getTimestamp() ) . ' – ' . wp_date( 'j F Y', $last_day->getTimestamp() )
            : wp_date( 'j M', $week->getTimestamp() ) . ' – ' . wp_date( 'j M Y', $last_day->getTimestamp() );
        ?>
        <div class="wrap gv-cal" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-free="<?php echo esc_attr( $state['free'] ); ?>" data-blocked="<?php echo esc_attr( $state['blocked'] ); ?>" data-error="<?php esc_attr_e( 'Could not save the change. Please reload the page and try again.', 'gv-forms' ); ?>">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Booking calendar', 'gv-forms' ); ?></h1>
            <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=gv-bookings' ) ); ?>"><?php esc_html_e( 'List of bookings', 'gv-forms' ); ?></a>
            <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=gv-booking-settings' ) ); ?>"><?php esc_html_e( 'Opening hours and settings', 'gv-forms' ); ?></a>
            <hr class="wp-header-end">
            <?php if ( isset( $_GET['updated'], $_GET['day'] ) ) :
                $d = DateTimeImmutable::createFromFormat( '!Y-m-d', sanitize_text_field( wp_unslash( $_GET['day'] ) ), $tz ); ?>
                <?php if ( $d ) : ?>
                    <div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf(
                        /* translators: %s: date */
                        $_GET['updated'] === 'opened' ? __( '%s is open for bookings again.', 'gv-forms' ) : __( '%s is closed. Customers can no longer book it.', 'gv-forms' ),
                        wp_date( 'l j F', $d->getTimestamp() )
                    ) ); ?></p></div>
                <?php endif; ?>
            <?php endif; ?>
            <div class="notice notice-error inline gv-cal-msg" role="alert" hidden><p></p></div>

            <div class="gv-cal-bar">
                <h2 class="gv-cal-title"><?php echo esc_html( $span ); ?></h2>
                <nav class="gv-cal-nav" aria-label="<?php esc_attr_e( 'Weeks', 'gv-forms' ); ?>">
                    <a class="button" href="<?php echo esc_url( $this->calendar_url( $week->modify( '-7 days' )->format( 'Y-m-d' ) ) ); ?>">&lsaquo; <?php esc_html_e( 'Previous week', 'gv-forms' ); ?></a>
                    <a class="button" href="<?php echo esc_url( $this->calendar_url( $today ) ); ?>"><?php esc_html_e( 'This week', 'gv-forms' ); ?></a>
                    <a class="button" href="<?php echo esc_url( $this->calendar_url( $week->modify( '+7 days' )->format( 'Y-m-d' ) ) ); ?>"><?php esc_html_e( 'Next week', 'gv-forms' ); ?> &rsaquo;</a>
                </nav>
                <form class="gv-cal-jump" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                    <input type="hidden" name="page" value="gv-booking-calendar">
                    <label for="gv-cal-jump"><?php esc_html_e( 'Go to date', 'gv-forms' ); ?></label>
                    <input type="date" id="gv-cal-jump" name="week" value="<?php echo esc_attr( $week->format( 'Y-m-d' ) ); ?>">
                    <button type="submit" class="button"><?php esc_html_e( 'Go', 'gv-forms' ); ?></button>
                </form>
            </div>

            <p class="gv-cal-help"><?php esc_html_e( 'Click a free time to block it, so customers cannot book it. Click a blocked time to open it again. Click a name to see the booking.', 'gv-forms' ); ?></p>
            <ul class="gv-cal-legend">
                <li><span class="gv-cal-key is-free"></span><?php esc_html_e( 'Free', 'gv-forms' ); ?></li>
                <li><span class="gv-cal-key is-blocked"></span><?php esc_html_e( 'Blocked', 'gv-forms' ); ?></li>
                <li><span class="gv-cal-key is-booked"></span><?php esc_html_e( 'Booked', 'gv-forms' ); ?></li>
                <li><span class="gv-cal-key is-pending"></span><?php esc_html_e( 'Awaiting approval', 'gv-forms' ); ?></li>
                <li><span class="gv-cal-key is-past"></span><?php esc_html_e( 'Past or closed', 'gv-forms' ); ?></li>
                <li class="gv-cal-count"><?php printf(
                    /* translators: 1: number of bookings, 2: number of blocked times */
                    esc_html__( 'This week: %1$s bookings, %2$s blocked times', 'gv-forms' ),
                    '<strong>' . (int) $n_booked . '</strong>', '<strong class="gv-cal-nblock">' . (int) $n_block . '</strong>'
                ); ?></li>
            </ul>

            <div class="gv-cal-week">
                <?php foreach ( $days as $day ) :
                    $date      = $day->format( 'Y-m-d' );
                    $ts        = $day->getTimestamp();
                    $slots     = $this->day_slots( $date );
                    $day_off   = in_array( $date, $closed, true );
                    $past_day  = $date < $today;
                    $todays    = $booked[ $date ] ?? array();
                    $starts    = array();
                    foreach ( $slots as $s ) $starts[ $s['start'] ] = $s;
                    foreach ( array_keys( $todays ) as $start ) {
                        if ( ! isset( $starts[ $start ] ) ) $starts[ $start ] = null; // Booked before the opening hours changed.
                    }
                    ksort( $starts );
                    $classes = 'gv-cal-day' . ( $date === $today ? ' is-today' : '' ) . ( $day_off || ! $slots ? ' is-closed' : '' ) . ( $past_day ? ' is-past-day' : '' );
                    $long    = wp_date( 'l j F', $ts );
                    ?>
                    <section class="<?php echo esc_attr( $classes ); ?>" id="gv-day-<?php echo esc_attr( $date ); ?>" aria-label="<?php echo esc_attr( $long ); ?>">
                        <header class="gv-cal-dayhead">
                            <h3><span><?php echo esc_html( wp_date( 'D', $ts ) ); ?></span> <?php echo esc_html( wp_date( 'j M', $ts ) ); ?><?php if ( $date === $today ) : ?> <em><?php esc_html_e( 'Today', 'gv-forms' ); ?></em><?php endif; ?></h3>
                            <?php if ( ! $slots ) : ?>
                                <p class="gv-cal-note"><?php esc_html_e( 'Closed (opening hours)', 'gv-forms' ); ?></p>
                            <?php elseif ( $day_off ) : ?>
                                <p class="gv-cal-note"><?php esc_html_e( 'Day off', 'gv-forms' ); ?></p>
                            <?php endif; ?>
                            <?php if ( $slots && ! $past_day ) : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo ( ! $day_off && $todays ) ? 'data-confirm="' . esc_attr__( 'This day has bookings. Closing it does not cancel them: you can cancel them under Bookings. Close the day?', 'gv-forms' ) . '"' : ''; ?>>
                                    <input type="hidden" name="action" value="<?php echo esc_attr( self::DAY_ACTION ); ?>">
                                    <input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
                                    <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $day_nonce ); ?>">
                                    <button type="submit" class="button button-small gv-cal-daybtn"><?php echo esc_html( $day_off ? __( 'Open this day', 'gv-forms' ) : __( 'Close this day', 'gv-forms' ) ); ?><span class="screen-reader-text"> <?php echo esc_html( $long ); ?></span></button>
                                </form>
                            <?php endif; ?>
                        </header>
                        <?php if ( $starts ) : ?>
                            <ul class="gv-cal-slots">
                                <?php foreach ( $starts as $start => $slot ) :
                                    $people  = $todays[ $start ] ?? array();
                                    $pending = false;
                                    foreach ( $people as $p ) { if ( get_post_meta( $p->ID, '_gv_booking_status', true ) === 'pending' ) $pending = true; }
                                    $end     = $slot ? $slot['end'] : $start;
                                    $time    = wp_date( 'H:i', $start );
                                    $blocked = $slot && $this->is_blocked( $start, $end, $blocks );
                                    $full    = count( $people ) >= $capacity;
                                    $can     = $slot && ! $day_off && $end > $now && ( ! $full || $blocked );
                                    if ( $people && $full ) {
                                        $kind  = $pending ? 'is-pending' : 'is-booked';
                                        $label = $pending ? __( 'Awaiting approval', 'gv-forms' ) : __( 'Booked', 'gv-forms' );
                                    } elseif ( ! $slot || $day_off || $end <= $now ) {
                                        $kind  = 'is-past';
                                        $label = $people ? __( 'Booked', 'gv-forms' ) : ( $day_off ? __( 'Closed', 'gv-forms' ) : '' );
                                    } elseif ( $blocked ) {
                                        $kind  = 'is-blocked';
                                        $label = $state['blocked'];
                                    } else {
                                        $kind  = 'is-free';
                                        $label = $state['free'];
                                    }
                                    $free_label = $people
                                        /* translators: 1: places taken, 2: places in total */
                                        ? sprintf( __( '%1$d of %2$d booked', 'gv-forms' ), count( $people ), $capacity )
                                        : $state['free'];
                                    if ( $kind === 'is-free' ) $label = $free_label;
                                    $hint = '';
                                    if ( $kind === 'is-free' && $start < $earliest ) $hint = __( 'Too soon to book online', 'gv-forms' );
                                    elseif ( $kind === 'is-free' && $date > $last ) $hint = __( 'Not bookable online yet', 'gv-forms' );
                                    ?>
                                    <li>
                                        <?php if ( $can ) : ?>
                                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gv-cal-toggle">
                                                <input type="hidden" name="action" value="<?php echo esc_attr( self::BLOCK_ACTION ); ?>">
                                                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
                                                <input type="hidden" name="start" value="<?php echo (int) $start; ?>">
                                                <button type="submit" class="gv-cal-slot <?php echo esc_attr( $kind ); ?>" aria-pressed="<?php echo $blocked ? 'true' : 'false'; ?>" data-free="<?php echo esc_attr( $free_label ); ?>">
                                                    <span class="screen-reader-text"><?php echo esc_html( $long ); ?>, </span>
                                                    <span class="gv-cal-time"><?php echo esc_html( $time ); ?></span>
                                                    <span class="gv-cal-state"><?php echo esc_html( $label ); ?></span>
                                                    <?php if ( $hint ) : ?><span class="gv-cal-hint"><?php echo esc_html( $hint ); ?></span><?php endif; ?>
                                                </button>
                                            </form>
                                        <?php else : ?>
                                            <div class="gv-cal-slot <?php echo esc_attr( $kind ); ?>">
                                                <span class="gv-cal-time"><?php echo esc_html( $time ); ?></span>
                                                <span class="gv-cal-state"><?php echo esc_html( $label ); ?></span>
                                            </div>
                                        <?php endif; ?>
                                        <?php foreach ( $people as $p ) :
                                            $st = get_post_meta( $p->ID, '_gv_booking_status', true ); ?>
                                            <a class="gv-cal-person<?php echo $st === 'pending' ? ' is-pending' : ''; ?>" href="<?php echo esc_url( get_edit_post_link( $p->ID ) ); ?>" title="<?php echo esc_attr( wp_trim_words( $p->post_content, 30 ) ); ?>"><?php echo esc_html( get_post_meta( $p->ID, 'name', true ) ?: __( '(no name)', 'gv-forms' ) ); ?></a>
                                        <?php endforeach; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    public function page_bookings() {
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) ) wp_die( 'Denied' );
        $view = ( $_GET['view'] ?? '' ) === 'past' ? 'past' : 'upcoming';
        $now  = time();
        $q = new WP_Query( array(
            'post_type'      => GV_Contact_Form_Pro::CPT,
            'post_status'    => 'any',
            'posts_per_page' => 300,
            'no_found_rows'  => true,
            'meta_key'       => '_gv_booking_start',
            'orderby'        => 'meta_value_num',
            'order'          => $view === 'past' ? 'DESC' : 'ASC',
            'meta_query'     => array(
                array( 'key' => '_gv_form', 'value' => 'booking' ),
                array( 'key' => '_gv_booking_start', 'value' => $now - HOUR_IN_SECONDS, 'compare' => $view === 'past' ? '<' : '>=', 'type' => 'NUMERIC' ),
            ),
        ) );
        $labels = array( 'pending' => __( 'Awaiting approval', 'gv-forms' ), 'confirmed' => __( 'Confirmed', 'gv-forms' ), 'cancelled' => __( 'Cancelled', 'gv-forms' ) );
        ?>
        <div class="wrap gv-wrap gv-forms-admin">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Bookings', 'gv-forms' ); ?></h1>
            <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=gv-booking-calendar' ) ); ?>"><?php esc_html_e( 'Calendar', 'gv-forms' ); ?></a>
            <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=gv-booking-settings' ) ); ?>"><?php esc_html_e( 'Booking settings', 'gv-forms' ); ?></a>
            <?php if ( isset( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Booking updated and the customer emailed.', 'gv-forms' ); ?></p></div>
            <?php endif; ?>
            <p class="subsubsub">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=gv-bookings' ) ); ?>" <?php echo $view === 'upcoming' ? 'class="current"' : ''; ?>><?php esc_html_e( 'Upcoming', 'gv-forms' ); ?></a> |
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=gv-bookings&view=past' ) ); ?>" <?php echo $view === 'past' ? 'class="current"' : ''; ?>><?php esc_html_e( 'Past', 'gv-forms' ); ?></a>
            </p>
            <table class="wp-list-table widefat striped" style="margin-top:8px">
                <thead><tr><th><?php esc_html_e( 'When', 'gv-forms' ); ?></th><th><?php esc_html_e( 'Name', 'gv-forms' ); ?></th><th><?php esc_html_e( 'Contact', 'gv-forms' ); ?></th><th><?php esc_html_e( 'Status', 'gv-forms' ); ?></th><th><?php esc_html_e( 'Actions', 'gv-forms' ); ?></th></tr></thead>
                <tbody>
                <?php if ( ! $q->posts ) : ?>
                    <tr><td colspan="5"><?php echo esc_html( $view === 'past' ? __( 'No past bookings.', 'gv-forms' ) : __( 'No upcoming bookings yet. Add the GV Booking Form block or [gv_booking_form] to a page.', 'gv-forms' ) ); ?></td></tr>
                <?php endif; ?>
                <?php foreach ( $q->posts as $p ) :
                    $start  = (int) get_post_meta( $p->ID, '_gv_booking_start', true );
                    $status = get_post_meta( $p->ID, '_gv_booking_status', true );
                    $email  = get_post_meta( $p->ID, 'email', true );
                    $phone  = get_post_meta( $p->ID, 'phone', true );
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html( wp_date( 'D j M Y', $start ) ); ?></strong><br><?php echo esc_html( wp_date( 'H:i', $start ) . '–' . wp_date( 'H:i', (int) get_post_meta( $p->ID, '_gv_booking_end', true ) ) ); ?></td>
                        <td><a href="<?php echo esc_url( get_edit_post_link( $p->ID ) ); ?>"><?php echo esc_html( get_post_meta( $p->ID, 'name', true ) ); ?></a><?php echo $p->post_content !== '' ? '<br><span class="description">' . esc_html( wp_trim_words( $p->post_content, 12 ) ) . '</span>' : ''; ?></td>
                        <td><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a><?php echo $phone ? '<br>' . esc_html( $phone ) : ''; ?></td>
                        <td><?php echo esc_html( $labels[ $status ] ?? $status ); ?></td>
                        <td>
                            <?php if ( $status === 'pending' ) : ?>
                                <a class="button button-primary button-small" href="<?php echo esc_url( $this->status_url( $p->ID, 'confirmed' ) ); ?>"><?php esc_html_e( 'Confirm', 'gv-forms' ); ?></a>
                            <?php endif; ?>
                            <?php if ( $status !== 'cancelled' && $start > $now ) : ?>
                                <a class="button button-small" href="<?php echo esc_url( $this->status_url( $p->ID, 'cancelled' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Cancel this booking and email the customer?', 'gv-forms' ) ); ?>');"><?php esc_html_e( 'Cancel', 'gv-forms' ); ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function page_settings() {
        if ( ! current_user_can( GV_Contact_Form_Pro::CAP ) ) wp_die( 'Denied' );
        $o    = $this->get();
        $name = self::OPT;
        $days = array( 1 => __( 'Monday' ), 2 => __( 'Tuesday' ), 3 => __( 'Wednesday' ), 4 => __( 'Thursday' ), 5 => __( 'Friday' ), 6 => __( 'Saturday' ), 0 => __( 'Sunday' ) );
        ?>
        <div class="wrap gv-wrap gv-forms-admin">
            <h1><?php esc_html_e( 'Booking settings', 'gv-forms' ); ?></h1>
            <p><?php printf(
                /* translators: 1: shortcode, 2: time zone */
                esc_html__( 'Add the GV Booking Form block or %1$s to a page. Times use the site time zone (%2$s), set in Settings → General.', 'gv-forms' ),
                '<code>[gv_booking_form]</code>', esc_html( wp_timezone_string() )
            ); ?>
                <a href="<?php echo esc_url( add_query_arg( 'gv-preview', 'booking', home_url( '/' ) ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview the form', 'gv-forms' ); ?></a></p>
            <form method="post" action="options.php">
                <?php settings_fields( 'gv_booking_grp' ); ?>
                <table class="form-table" role="presentation">
                    <tr><th><?php esc_html_e( 'Form title', 'gv-forms' ); ?></th><td><input class="regular-text" name="<?php echo esc_attr( $name ); ?>[title]" value="<?php echo esc_attr( $o['title'] ); ?>"></td></tr>
                    <tr><th><?php esc_html_e( 'What is booked', 'gv-forms' ); ?></th><td><input class="regular-text" name="<?php echo esc_attr( $name ); ?>[service]" value="<?php echo esc_attr( $o['service'] ); ?>"><p class="description"><?php esc_html_e( 'Shown in emails and the calendar invite, e.g. "Consultation".', 'gv-forms' ); ?></p></td></tr>
                    <tr><th><?php esc_html_e( 'Location', 'gv-forms' ); ?></th><td><input class="regular-text" name="<?php echo esc_attr( $name ); ?>[location]" value="<?php echo esc_attr( $o['location'] ); ?>" placeholder="<?php esc_attr_e( 'Address or video-call link (optional)', 'gv-forms' ); ?>"></td></tr>
                    <tr><th><?php esc_html_e( 'Slot length', 'gv-forms' ); ?></th><td><input type="number" min="5" max="480" step="5" name="<?php echo esc_attr( $name ); ?>[slot_minutes]" value="<?php echo (int) $o['slot_minutes']; ?>" style="width:80px"> <?php esc_html_e( 'minutes', 'gv-forms' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'People per slot', 'gv-forms' ); ?></th><td><input type="number" min="1" max="500" name="<?php echo esc_attr( $name ); ?>[capacity]" value="<?php echo (int) $o['capacity']; ?>" style="width:80px"></td></tr>
                    <tr><th><?php esc_html_e( 'Notice needed', 'gv-forms' ); ?></th><td><input type="number" min="0" max="720" name="<?php echo esc_attr( $name ); ?>[lead_hours]" value="<?php echo (int) $o['lead_hours']; ?>" style="width:80px"> <?php esc_html_e( 'hours before a slot starts', 'gv-forms' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'Bookable ahead', 'gv-forms' ); ?></th><td><input type="number" min="1" max="730" name="<?php echo esc_attr( $name ); ?>[window_days]" value="<?php echo (int) $o['window_days']; ?>" style="width:80px"> <?php esc_html_e( 'days', 'gv-forms' ); ?></td></tr>
                    <tr><th><?php esc_html_e( 'Opening hours', 'gv-forms' ); ?></th><td>
                        <?php foreach ( $days as $i => $label ) : $h = $o['hours'][ $i ]; ?>
                            <div style="display:flex;gap:10px;align-items:center;margin-bottom:6px">
                                <label style="width:130px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[hours][<?php echo (int) $i; ?>][open]" value="1" <?php checked( $h['open'], 1 ); ?>> <?php echo esc_html( $label ); ?></label>
                                <input type="time" name="<?php echo esc_attr( $name ); ?>[hours][<?php echo (int) $i; ?>][start]" value="<?php echo esc_attr( $h['start'] ); ?>"> –
                                <input type="time" name="<?php echo esc_attr( $name ); ?>[hours][<?php echo (int) $i; ?>][end]" value="<?php echo esc_attr( $h['end'] ); ?>">
                            </div>
                        <?php endforeach; ?>
                    </td></tr>
                    <tr><th><?php esc_html_e( 'Closed dates', 'gv-forms' ); ?></th><td><textarea name="<?php echo esc_attr( $name ); ?>[closed_dates]" rows="4" class="regular-text" placeholder="2026-12-24&#10;2026-12-25"><?php echo esc_textarea( $o['closed_dates'] ); ?></textarea><p class="description"><?php esc_html_e( 'One date per line (YYYY-MM-DD): holidays and days off. Easier: "Close this day" on the Calendar.', 'gv-forms' ); ?></p></td></tr>
                    <tr><th><?php esc_html_e( 'Approval', 'gv-forms' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[require_approval]" value="1" <?php checked( $o['require_approval'], 1 ); ?>> <?php esc_html_e( 'I confirm each booking myself (otherwise bookings are confirmed at once)', 'gv-forms' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Phone number', 'gv-forms' ); ?></th><td><select name="<?php echo esc_attr( $name ); ?>[phone]">
                        <?php foreach ( array( 'off' => __( 'Don\'t ask', 'gv-forms' ), 'optional' => __( 'Optional', 'gv-forms' ), 'required' => __( 'Required', 'gv-forms' ) ) as $k => $l ) : ?>
                            <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $o['phone'], $k ); ?>><?php echo esc_html( $l ); ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                    <tr><th><?php esc_html_e( 'Notes field', 'gv-forms' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[notes]" value="1" <?php checked( $o['notes'], 1 ); ?>> <?php esc_html_e( 'Let customers add a note', 'gv-forms' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Button text', 'gv-forms' ); ?></th><td><input class="regular-text" name="<?php echo esc_attr( $name ); ?>[submit_text]" value="<?php echo esc_attr( $o['submit_text'] ); ?>"></td></tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <p class="description"><?php esc_html_e( 'The look (colours, glass, button) comes from GV Forms → Builder, shared with the contact form. Spam protection, consent and rate limits come from GV Forms → Settings.', 'gv-forms' ); ?></p>
        </div>
        <?php
    }
}
