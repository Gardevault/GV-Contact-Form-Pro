<?php
/*
Plugin Name: GV Contact Form Pro
Description: Contact and booking forms with honeypot, time trap, reCAPTCHA v3, GDPR consent, rate limiting, a visual builder, bookings with opening hours and slot capacity, CSV export and private storage.
Version: 2.0.0
Author: Gardevault
Author URI: https://gardevault.eu
Plugin URI: https://gardevault.eu/plugins/gv-forms
Requires at least: 6.4
Requires PHP: 7.4
Text Domain: gv-forms
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if ( ! defined( 'ABSPATH' ) ) exit;

register_activation_hook( __FILE__, function () {
    set_transient( '_gv_forms_activation', 1, 30 );
    GV_Contact_Form_Pro::add_role();
} );
register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'gv_forms_mail_check' );
} );

class GV_Contact_Form_Pro {

    const VERSION     = '2.1.0';
    const CPT         = 'gv_message';
    const CAP         = 'gv_manage_bookings'; // Bookings, the booking calendar and messages.
    const ROLE        = 'gv_booking_manager';
    const NONCE_KEY   = 'gv_forms';
    const ACTION      = 'gv_submit_contact';
    const OPT_KEY     = 'gv_forms_opts';
    const CSV_ACTION  = 'gv_forms_export';
    const MIN_SECONDS = 3;      // A human needs at least this long to fill a form.
    const MAX_FIELD   = 5000;   // Characters per field.

    /** @var GV_Contact_Form_Pro */
    private static $instance;

    private $defaults = array(
        'admin_email'       => '',
        'rate_limit'        => 5,
        'csv_delim'         => ',',
        'auto_reply'        => 1,
        'gdpr'              => 1,
        'store_ip'          => 1,
        'recaptcha_enabled' => 0,
        'recaptcha_key'     => '',
        'recaptcha_secret'  => '',
        'recaptcha_score'   => 0.5,
        'gdpr_text'         => 'I consent to having this site store my submitted information.',
        'submit_text'       => 'Send',
    );

    public static function instance() {
        return self::$instance;
    }

    public function __construct() {
        self::$instance = $this;
        add_action( 'init',                 array( $this, 'register_cpt' ) );
        add_action( 'init',                 array( $this, 'register_assets' ) );
        add_action( 'init',                 array( $this, 'register_blocks' ) );
        add_action( 'wp_enqueue_scripts',   array( $this, 'maybe_enqueue_early' ) );
        add_shortcode( 'gv_contact_form',   array( $this, 'form' ) );
        add_action( 'wp_ajax_' . self::ACTION,        array( $this, 'handle' ) );
        add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle' ) );
        add_action( 'template_redirect',    array( $this, 'handle_preview_request' ) );
        add_action( 'init',                 array( __CLASS__, 'add_role' ) );
        add_filter( 'user_has_cap',         array( $this, 'admins_manage_bookings' ) );
        add_filter( 'login_redirect',       array( $this, 'manager_login_redirect' ), 10, 3 );

        if ( is_admin() ) {
            add_action( 'admin_post_' . self::CSV_ACTION, array( $this, 'export_csv' ) );
        }
    }

    public function opt( $key ) {
        $opts = wp_parse_args( get_option( self::OPT_KEY, array() ), $this->defaults );
        return $opts[ $key ] ?? null;
    }

    /* ---------------------------------------------------------------------
     * Storage: messages and bookings are private posts only admins can see.
     * ------------------------------------------------------------------- */

    /* ---------------------------------------------------------------------
     * The Booking manager role: bookings, the calendar and messages, and
     * nothing else in wp-admin. Administrators can always do the same.
     * ------------------------------------------------------------------- */

    public static function add_role() {
        if ( ! get_role( self::ROLE ) ) {
            add_role( self::ROLE, __( 'Booking manager', 'gv-forms' ), array( 'read' => true, self::CAP => true ) );
        }
    }

    public function admins_manage_bookings( $allcaps ) {
        if ( ! empty( $allcaps['manage_options'] ) ) $allcaps[ self::CAP ] = true;
        return $allcaps;
    }

    /** Booking managers start on the calendar instead of an empty dashboard. */
    public function manager_login_redirect( $to, $requested, $user ) {
        if ( $user instanceof WP_User && $user->has_cap( self::CAP ) && ! $user->has_cap( 'manage_options' )
            && ( $requested === '' || $requested === admin_url() || $to === admin_url() ) ) {
            return admin_url( 'admin.php?page=gv-booking-calendar' );
        }
        return $to;
    }

    public function register_cpt() {
        $cap = apply_filters( 'gv_forms_capability', self::CAP );
        register_post_type( self::CPT, array(
            'labels'          => array(
                'name'          => __( 'Messages', 'gv-forms' ),
                'singular_name' => __( 'Message', 'gv-forms' ),
                'all_items'     => __( 'Messages', 'gv-forms' ),
                'edit_item'     => __( 'Message', 'gv-forms' ),
                'search_items'  => __( 'Search messages', 'gv-forms' ),
                'not_found'     => __( 'No messages yet.', 'gv-forms' ),
            ),
            'public'          => false,
            'show_ui'         => true,
            'show_in_menu'    => 'gvforms',
            'show_in_rest'    => false,
            'supports'        => array( 'title' ),
            'map_meta_cap'    => false,
            // Personal data: only administrators and booking managers (not editors or authors) can read it.
            'capabilities'    => array(
                'edit_post'              => $cap,
                'read_post'              => $cap,
                'delete_post'            => $cap,
                'edit_posts'             => $cap,
                'edit_others_posts'      => $cap,
                'edit_private_posts'     => $cap,
                'edit_published_posts'   => $cap,
                'delete_posts'           => $cap,
                'delete_others_posts'    => $cap,
                'delete_private_posts'   => $cap,
                'delete_published_posts' => $cap,
                'publish_posts'          => $cap,
                'read_private_posts'     => $cap,
                'create_posts'           => 'do_not_allow',
            ),
        ) );
    }

    /* ---------------------------------------------------------------------
     * Assets: no inline scripts, so the form works under a strict
     * Content Security Policy.
     * ------------------------------------------------------------------- */

    public function register_assets() {
        $url = plugin_dir_url( __FILE__ ) . 'assets/';
        wp_register_style( 'gv-forms', $url . 'gv-forms.css', array(), self::VERSION );
        wp_register_script( 'gv-forms', $url . 'gv-forms.js', array(), self::VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
        wp_register_script( 'gv-booking', $url . 'gv-booking.js', array( 'gv-forms' ), self::VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
    }

    /** Load the stylesheet in <head> on pages that contain a form, to avoid a flash of unstyled content. */
    public function maybe_enqueue_early() {
        if ( ! is_singular() ) return;
        $post = get_post();
        if ( ! $post ) return;
        $c = (string) $post->post_content;
        if ( has_shortcode( $c, 'gv_contact_form' ) || has_shortcode( $c, 'gv_booking_form' )
            || has_block( 'gardevault/contact-form', $post ) || has_block( 'gardevault/booking-form', $post ) ) {
            wp_enqueue_style( 'gv-forms' );
        }
    }

    public function register_blocks() {
        if ( ! function_exists( 'register_block_type' ) ) return;
        wp_register_script(
            'gv-forms-blocks',
            plugin_dir_url( __FILE__ ) . 'assets/block-contact-form.js',
            array( 'wp-blocks', 'wp-element', 'wp-server-side-render', 'wp-block-editor' ),
            self::VERSION,
            true
        );
        register_block_type( 'gardevault/contact-form', array(
            'editor_script'   => 'gv-forms-blocks',
            'render_callback' => function () { return $this->form(); },
            'title'           => 'GV Contact Form',
            'category'        => 'widgets',
            'icon'            => 'feedback',
        ) );
        register_block_type( 'gardevault/booking-form', array(
            'editor_script'   => 'gv-forms-blocks',
            'render_callback' => function () { return class_exists( 'GV_Forms_Booking' ) ? GV_Forms_Booking::instance()->form() : ''; },
            'title'           => 'GV Booking Form',
            'category'        => 'widgets',
            'icon'            => 'calendar-alt',
        ) );
    }

    public function handle_preview_request() {
        if ( ! isset( $_GET['gv-preview'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        show_admin_bar( false );
        status_header( 200 );
        nocache_headers();
        wp_enqueue_style( 'gv-forms' );
        $which = sanitize_key( wp_unslash( $_GET['gv-preview'] ) ) === 'booking' ? '[gv_booking_form]' : '[gv_contact_form]';
        echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        wp_head();
        echo '</head><body style="margin:0;background:#000;display:flex;align-items:center;justify-content:center;min-height:560px;padding:40px;">';
        echo '<div style="max-width:580px;width:100%;">' . do_shortcode( $which ) . '</div>';
        wp_footer();
        echo '</body></html>';
        exit;
    }

    /* ---------------------------------------------------------------------
     * Shared look and shared form chrome
     * ------------------------------------------------------------------- */

    /** The builder's visual settings as CSS for one form container. */
    public function style_css( $scope ) {
        $admin = class_exists( 'GV_Contact_Form_Admin' ) ? new GV_Contact_Form_Admin() : null;

        $opacity = max( 0, min( 100, (int) get_option( 'gv_forms_bg_opacity', 75 ) ) ) / 100;
        $bg_preset = (string) get_option( 'gv_forms_bg_preset', 'none' );
        if ( $bg_preset !== 'none' && $admin ) {
            $bg = $admin->gradient_css( $bg_preset, $opacity, 'bg' );
        } else {
            $bg = $this->rgba( get_option( 'gv_forms_bg_color', '#000000' ), $opacity );
        }

        $btn_preset  = (string) get_option( 'gv_forms_btn_preset', 'none' );
        $btn_is_grad = $btn_preset !== 'none' && $admin;
        $btn_css     = $btn_is_grad ? $admin->gradient_css( $btn_preset, 1.0, 'btn' ) : ( sanitize_hex_color( get_option( 'gv_forms_button_color', '#1e88ff' ) ) ?: '#1e88ff' );

        $blur    = max( 0, min( 40, (int) get_option( 'gv_forms_glass_blur', 20 ) ) );
        $bw      = max( 0, min( 10, (float) get_option( 'gv_forms_border_width', 1 ) ) );
        $bstyle  = in_array( get_option( 'gv_forms_border_style', 'solid' ), array( 'solid', 'dashed', 'dotted', 'double' ), true ) ? get_option( 'gv_forms_border_style', 'solid' ) : 'solid';
        $bcolor  = sanitize_hex_color( get_option( 'gv_forms_border_color', '#22293d' ) ) ?: '#22293d';
        $padding = max( 0, min( 6, (float) get_option( 'gv_forms_padding', 2.5 ) ) );
        $radius  = max( 0, min( 60, (int) get_option( 'gv_forms_border_radius', 16 ) ) );
        $shadow  = get_option( 'gv_forms_shadow', '1' ) === '1' ? '0 24px 166px 0 rgb(0 20 60 / 55%), 0 2px 4px 0 rgba(0,0,0,.05)' : 'none';
        $label   = sanitize_hex_color( get_option( 'gv_forms_label_color', '#ffffff' ) ) ?: '#ffffff';
        $border  = $bw > 0 ? "{$bw}px {$bstyle} {$bcolor}" : 'none';

        $s = '.' . sanitize_html_class( $scope );
        return "{$s} .gv-form label,{$s} .gv-form legend{color:{$label}!important}"
            . "{$s} .gv-form{background:{$bg}!important;border:{$border};backdrop-filter:blur({$blur}px) saturate(1.2);-webkit-backdrop-filter:blur({$blur}px) saturate(1.2);padding:{$padding}rem;border-radius:{$radius}px;box-shadow:{$shadow}}"
            . "{$s} .gv-form button[type=submit].gv-submit-btn{background-image:none!important;" . ( $btn_is_grad ? "background:{$btn_css}!important" : "background-color:{$btn_css}!important" ) . "}"
            . "{$s} .gv-slot input:checked+span{border-color:{$label}}";
    }

    public function rgba( $hex, $alpha ) {
        $hex = ltrim( (string) ( sanitize_hex_color( $hex ) ?: '#000000' ), '#' );
        if ( strlen( $hex ) === 3 ) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        return sprintf( 'rgba(%d,%d,%d,%s)', hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ), $alpha );
    }

    /** Load the form's CSS/JS and its scoped style once per container. */
    public function enqueue_form_assets( $scope, $script = 'gv-forms' ) {
        wp_enqueue_style( 'gv-forms' );
        wp_add_inline_style( 'gv-forms', $this->style_css( $scope ) );
        wp_enqueue_script( $script );
    }

    /** Hidden fields every form carries: action, honeypot, signed render time, nonce, reCAPTCHA slot. */
    public function hidden_fields( $action ) {
        $t = time();
        $out  = '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
        $out .= '<input type="hidden" name="gv_t" value="' . esc_attr( $t . '.' . $this->sign( (string) $t ) ) . '">';
        $out .= '<div class="gv-hp" aria-hidden="true"><label>Leave this empty <input type="text" name="hp" tabindex="-1" autocomplete="off"></label></div>';
        if ( is_user_logged_in() ) {
            $out .= wp_nonce_field( self::NONCE_KEY, 'gv_nonce', true, false );
        }
        if ( $this->recaptcha_site_key() ) {
            $out .= '<input type="hidden" name="recaptcha_token" value="">';
        }
        return $out;
    }

    public function form_attributes( $action ) {
        return sprintf(
            'method="post" action="%s" data-action="%s" data-ajax-url="%s" data-recaptcha-key="%s"',
            esc_url( admin_url( 'admin-ajax.php' ) ),
            esc_attr( $action ),
            esc_url( admin_url( 'admin-ajax.php' ) ),
            esc_attr( $this->recaptcha_site_key() )
        );
    }

    public function consent_field() {
        if ( (int) $this->opt( 'gdpr' ) !== 1 ) return '';
        $text = get_option( 'gv_forms_consent_text', $this->defaults['gdpr_text'] );
        return '<label class="gv-consent checkbox-container"><input type="checkbox" name="consent" value="1" required><span class="label-text">' . esc_html( $text ) . '</span></label>';
    }

    private function recaptcha_site_key() {
        return ( $this->opt( 'recaptcha_enabled' ) && $this->opt( 'recaptcha_key' ) && $this->opt( 'recaptcha_secret' ) ) ? (string) $this->opt( 'recaptcha_key' ) : '';
    }

    private function sign( $value ) {
        return substr( hash_hmac( 'sha256', $value, wp_salt( 'nonce' ) ), 0, 20 );
    }

    /* ---------------------------------------------------------------------
     * Contact form
     * ------------------------------------------------------------------- */

    public function form() {
        $scope = 'gv-form-contact';
        $this->enqueue_form_assets( $scope );

        $title  = get_option( 'gv_forms_title_text', '' );
        $align  = in_array( get_option( 'gv_forms_title_align', 'left' ), array( 'left', 'center', 'right' ), true ) ? get_option( 'gv_forms_title_align', 'left' ) : 'left';
        $tcolor = sanitize_hex_color( get_option( 'gv_forms_title_color', '#ffffff' ) ) ?: '#ffffff';
        $submit = get_option( 'gv_forms_submit_text', 'Send' ) ?: __( 'Send', 'gv-forms' );
        $fields = class_exists( 'GV_Contact_Form_Admin' ) ? ( new GV_Contact_Form_Admin() )->get_fields() : array();

        ob_start();
        ?>
        <div class="gv-form-container <?php echo esc_attr( $scope ); ?>">
            <?php if ( $title ) : ?>
                <h3 class="gv-form-title" style="text-align:<?php echo esc_attr( $align ); ?>;color:<?php echo esc_attr( $tcolor ); ?>"><?php echo esc_html( $title ); ?></h3>
            <?php endif; ?>
            <form class="gv-form" <?php echo $this->form_attributes( self::ACTION ); // Escaped inside. ?>>
                <?php echo $this->hidden_fields( self::ACTION ); // Escaped inside. ?>
                <?php foreach ( $fields as $f ) :
                    $type = in_array( $f['type'], array( 'email', 'textarea', 'text', 'tel' ), true ) ? $f['type'] : 'text';
                    $req  = ! empty( $f['required'] ) ? ' required' : '';
                    $ph   = esc_attr( $f['placeholder'] ?? '' );
                    $name = esc_attr( $f['slug'] );
                    $auto = array( 'name' => 'name', 'email' => 'email', 'phone' => 'tel', 'company' => 'organization' )[ $f['slug'] ] ?? 'on';
                    ?>
                    <label><?php echo esc_html( $f['label'] ); ?>
                        <?php if ( $type === 'textarea' ) : ?>
                            <textarea name="<?php echo $name; ?>" placeholder="<?php echo $ph; ?>" maxlength="<?php echo (int) self::MAX_FIELD; ?>"<?php echo $req; ?>></textarea>
                        <?php else : ?>
                            <input type="<?php echo esc_attr( $type ); ?>" name="<?php echo $name; ?>" placeholder="<?php echo $ph; ?>" autocomplete="<?php echo esc_attr( $auto ); ?>" maxlength="300"<?php echo $req; ?>>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
                <?php echo $this->consent_field(); // Escaped inside. ?>
                <button type="submit" class="gv-submit-btn"><?php echo esc_html( $submit ); ?></button>
                <div class="gv-resp" role="status" aria-live="polite"></div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Anti-spam checks shared by every form. Ends the request with an error
     * (or a silent fake success for bots) when a check fails; returns the
     * client IP when it passes.
     */
    public function guard() {
        if ( is_user_logged_in() ) {
            $nonce = isset( $_POST['gv_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['gv_nonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, self::NONCE_KEY ) ) {
                wp_send_json_error( __( 'Your session expired. Please reload the page.', 'gv-forms' ), 403 );
            }
        }
        // Honeypot: tell the bot it worked and store nothing.
        if ( ! empty( $_POST['hp'] ) ) {
            wp_send_json_success( __( 'Thank you.', 'gv-forms' ) );
        }
        // Time trap: the form must have been on screen for a few seconds.
        $t = isset( $_POST['gv_t'] ) ? sanitize_text_field( wp_unslash( $_POST['gv_t'] ) ) : '';
        $parts = explode( '.', $t, 2 );
        if ( count( $parts ) !== 2 || ! hash_equals( $this->sign( $parts[0] ), $parts[1] ) ) {
            wp_send_json_error( __( 'Please reload the page and try again.', 'gv-forms' ), 400 );
        }
        if ( time() - (int) $parts[0] < self::MIN_SECONDS ) {
            wp_send_json_success( __( 'Thank you.', 'gv-forms' ) );
        }
        if ( (int) $this->opt( 'gdpr' ) === 1 && empty( $_POST['consent'] ) ) {
            wp_send_json_error( __( 'Please tick the consent box.', 'gv-forms' ), 400 );
        }

        $ip = $this->client_ip();
        $key = 'gv_rate_' . md5( $ip );
        $count = (int) get_transient( $key );
        if ( $count >= max( 1, (int) $this->opt( 'rate_limit' ) ) ) {
            wp_send_json_error( __( 'Too many messages. Please try again later.', 'gv-forms' ), 429 );
        }
        set_transient( $key, $count + 1, HOUR_IN_SECONDS );

        if ( $this->recaptcha_site_key() ) {
            $token = isset( $_POST['recaptcha_token'] ) ? sanitize_text_field( wp_unslash( $_POST['recaptcha_token'] ) ) : '';
            $resp = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', array(
                'timeout' => 10,
                'body'    => array( 'secret' => $this->opt( 'recaptcha_secret' ), 'response' => $token, 'remoteip' => $ip ),
            ) );
            $json  = is_wp_error( $resp ) ? null : json_decode( wp_remote_retrieve_body( $resp ), true );
            $score = (float) $this->opt( 'recaptcha_score' );
            if ( empty( $json['success'] ) || ( isset( $json['score'] ) && (float) $json['score'] < $score )
                || ( isset( $json['action'] ) && $json['action'] !== 'submit' ) ) {
                wp_send_json_error( __( 'Spam check failed. Please try again.', 'gv-forms' ), 403 );
            }
        }
        return $ip;
    }

    /** The visitor's IP. Behind a proxy, filter `gv_forms_client_ip` (e.g. with Cloudflare's header). */
    public function client_ip() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
        return (string) apply_filters( 'gv_forms_client_ip', $ip );
    }

    /** Request context stored with a message: IP (optional), browser, page. */
    public function context_meta( $ip ) {
        $meta = array(
            '_gv_ua'      => substr( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '', 0, 300 ),
            '_gv_page'    => esc_url_raw( wp_unslash( $_POST['_page'] ?? '' ) ),
            '_gv_referer' => esc_url_raw( wp_unslash( $_POST['_ref'] ?? '' ) ),
        );
        if ( $this->opt( 'store_ip' ) ) {
            $meta['_gv_ip'] = $ip;
        }
        if ( (int) $this->opt( 'gdpr' ) === 1 ) {
            $meta['_gv_consent'] = array(
                'text' => get_option( 'gv_forms_consent_text', $this->defaults['gdpr_text'] ),
                'time' => current_time( 'mysql', true ),
            );
        }
        return $meta;
    }

    public function handle() {
        $ip     = $this->guard();
        $fields = class_exists( 'GV_Contact_Form_Admin' ) ? ( new GV_Contact_Form_Admin() )->get_fields() : array();

        // Only the configured fields are read; anything else in the request is ignored.
        $values = array(); $payload = array(); $email = ''; $name = ''; $message = '';
        foreach ( $fields as $f ) {
            $slug = $f['slug'];
            $raw  = isset( $_POST[ $slug ] ) && is_string( $_POST[ $slug ] ) ? wp_unslash( $_POST[ $slug ] ) : '';
            $val  = $f['type'] === 'textarea' ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );
            $val  = mb_substr( $val, 0, self::MAX_FIELD );
            if ( ! empty( $f['required'] ) && $val === '' ) {
                /* translators: %s: field label */
                wp_send_json_error( sprintf( __( '%s is required.', 'gv-forms' ), $f['label'] ), 400 );
            }
            if ( $f['type'] === 'email' && $val !== '' ) {
                $val = sanitize_email( $val );
                if ( ! is_email( $val ) ) wp_send_json_error( __( 'Please enter a valid email address.', 'gv-forms' ), 400 );
                if ( $email === '' ) $email = $val;
            }
            if ( $slug === 'name' || ( $name === '' && $f['type'] === 'text' ) ) $name = $val;
            if ( $slug === 'message' || ( $message === '' && $f['type'] === 'textarea' ) ) $message = $val;
            $values[ $slug ]       = $val;
            $payload[ $f['label'] ] = $val;
        }

        $meta = array_merge( $values, $this->context_meta( $ip ), array(
            '_gv_form'    => 'contact',
            '_gv_payload' => $payload,
            '_gv_unread'  => 1,
        ) );
        $post_id = wp_insert_post( array(
            'post_type'    => self::CPT,
            'post_title'   => ( $name !== '' ? $name : __( 'Message', 'gv-forms' ) ) . ' – ' . current_time( 'mysql' ),
            'post_content' => $message,
            'post_status'  => 'private',
            'meta_input'   => $meta,
        ), true );
        if ( is_wp_error( $post_id ) ) {
            wp_send_json_error( __( 'Could not save your message. Please try again.', 'gv-forms' ), 500 );
        }

        $lines = array();
        foreach ( $payload as $label => $val ) $lines[] = $label . ': ' . $val;
        $lines[] = '';
        $lines[] = admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' );
        $this->send_mail(
            $this->admin_recipient(),
            /* translators: 1: sender name, 2: site name */
            sprintf( __( 'New message from %1$s – %2$s', 'gv-forms' ), $name !== '' ? $name : __( 'a visitor', 'gv-forms' ), get_bloginfo( 'name' ) ),
            implode( "\n", $lines ),
            $email ? array( 'Reply-To: ' . $email ) : array()
        );

        // The auto-reply repeats nothing the visitor typed, so the form cannot be used to send spam.
        if ( $email && $this->opt( 'auto_reply' ) ) {
            $this->send_mail(
                $email,
                /* translators: %s: site name */
                sprintf( __( 'We received your message – %s', 'gv-forms' ), get_bloginfo( 'name' ) ),
                /* translators: %s: site name */
                sprintf( __( "Hello,\n\nThank you for contacting %s. We received your message and will reply as soon as we can.\n\nThis is an automatic confirmation.", 'gv-forms' ), get_bloginfo( 'name' ) )
            );
        }

        wp_send_json_success( __( 'Thank you for your message.', 'gv-forms' ) );
    }

    public function admin_recipient() {
        $to = $this->opt( 'admin_email' );
        return is_email( $to ) ? $to : get_option( 'admin_email' );
    }

    /**
     * Send one of this plugin's emails from wordpress@<site domain>. The From
     * address is changed only for these emails, not for the rest of the site.
     */
    public function send_mail( $to, $subject, $body, $headers = array(), $attachments = array() ) {
        $use_from = ! defined( 'GV_FORMS_DISABLE_FROM_FILTERS' ) || ! GV_FORMS_DISABLE_FROM_FILTERS;
        if ( $use_from ) {
            add_filter( 'wp_mail_from', array( $this, 'filter_mail_from' ) );
            add_filter( 'wp_mail_from_name', array( $this, 'filter_mail_from_name' ) );
        }
        GV_Forms_Mail::$ours++; // Lets Microsoft 365 sending take this email even when it handles only the plugin's own.
        $sent = wp_mail( $to, wp_specialchars_decode( $subject, ENT_QUOTES ), $body, $headers, $attachments );
        GV_Forms_Mail::$ours--;
        if ( $use_from ) {
            remove_filter( 'wp_mail_from', array( $this, 'filter_mail_from' ) );
            remove_filter( 'wp_mail_from_name', array( $this, 'filter_mail_from_name' ) );
        }
        return $sent;
    }

    private function mail_domain() {
        $host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
        return apply_filters( 'gv_forms_mail_domain', $host ?: 'localhost' );
    }
    public function filter_mail_from( $f ) { return 'wordpress@' . $this->mail_domain(); }
    public function filter_mail_from_name( $n ) { return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ); }

    /* ---------------------------------------------------------------------
     * CSV export: quoted cells, a header row, and no spreadsheet formulas.
     * ------------------------------------------------------------------- */

    private function csv_cell( $value ) {
        $value = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
        // A cell starting with = + - @ would run as a formula in Excel or Sheets.
        return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
    }

    public function export_csv() {
        if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::CSV_ACTION ) ) wp_die( 'Denied' );
        $delim  = ( $this->opt( 'csv_delim' ) === ';' ) ? ';' : ',';
        $fields = class_exists( 'GV_Contact_Form_Admin' ) ? ( new GV_Contact_Form_Admin() )->get_fields() : array();

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=gv-messages-' . gmdate( 'Y-m-d' ) . '.csv' );
        $out = fopen( 'php://output', 'w' );
        fwrite( $out, "\xEF\xBB\xBF" );

        $head = array( 'Date', 'Form' );
        foreach ( $fields as $f ) $head[] = $f['label'];
        array_push( $head, 'Booking', 'Booking status', 'Phone', 'Notes' );
        fputcsv( $out, $head, $delim );

        $q = new WP_Query( array( 'post_type' => self::CPT, 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => true ) );
        foreach ( $q->posts as $p ) {
            $form = get_post_meta( $p->ID, '_gv_form', true ) ?: 'contact';
            $row  = array( get_the_date( 'Y-m-d H:i', $p ), $form );
            foreach ( $fields as $f ) {
                $row[] = $f['slug'] === 'message' && $form !== 'booking' ? $p->post_content : get_post_meta( $p->ID, $f['slug'], true );
            }
            $start = (int) get_post_meta( $p->ID, '_gv_booking_start', true );
            $row[] = $start ? wp_date( 'Y-m-d H:i', $start ) : '';
            $row[] = get_post_meta( $p->ID, '_gv_booking_status', true );
            $row[] = get_post_meta( $p->ID, 'phone', true );
            $row[] = $form === 'booking' ? $p->post_content : '';
            fputcsv( $out, array_map( array( $this, 'csv_cell' ), $row ), $delim );
        }
        fclose( $out );
        exit;
    }
}

require_once plugin_dir_path( __FILE__ ) . 'gv-forms-admin.php';
require_once plugin_dir_path( __FILE__ ) . 'gv-forms-booking-engine.php';
require_once plugin_dir_path( __FILE__ ) . 'gv-forms-mail.php';
new GV_Contact_Form_Pro();
new GV_Forms_Booking();
new GV_Forms_Mail();
if ( is_admin() ) new GV_Contact_Form_Admin();
