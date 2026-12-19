<?php
/**
 * GV Forms – sending email through Microsoft 365 (Microsoft Graph).
 *
 * Microsoft 365 no longer accepts password logins for SMTP, and mail the web
 * server sends "from" the company's own domain is junked or rejected. This
 * sends WordPress email through Microsoft Graph instead, signed in as an app
 * (client credentials), from one real mailbox.
 *
 * Settings: GV Forms → Email. The IDs and secret can also be set in
 * wp-config.php: GV_FORMS_GRAPH_TENANT_ID, GV_FORMS_GRAPH_CLIENT_ID,
 * GV_FORMS_GRAPH_CLIENT_SECRET, GV_FORMS_GRAPH_SENDER.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GV_Forms_Mail {

    const OPT         = 'gv_forms_mail';
    const STATUS      = 'gv_forms_mail_status';
    const CRON        = 'gv_forms_mail_check';
    const SAVE_ACTION = 'gv_forms_mail_save';
    const TEST_ACTION = 'gv_forms_mail_test';
    const PAGE        = 'gv-forms-email';
    const MAX_ATTACH  = 3145728; // Graph takes up to 3 MB of attachments in one request.

    /** @var int While above 0, wp_mail() is sending one of this plugin's own emails. */
    public static $ours = 0;

    /** @var GV_Forms_Mail */
    private static $instance;

    public static function instance() {
        return self::$instance;
    }

    public function __construct() {
        self::$instance = $this;
        add_filter( 'pre_wp_mail', array( $this, 'pre_wp_mail' ), 10, 2 );
        add_action( self::CRON, array( $this, 'check_expiry' ) );
        add_action( 'init', array( $this, 'schedule' ) );
        if ( is_admin() ) {
            add_action( 'admin_menu', array( $this, 'menu' ), 30 );
            add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
            add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'send_test' ) );
            add_action( 'admin_notices', array( $this, 'notices' ) );
        }
    }

    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------- */

    public static function defaults() {
        return array(
            'enabled'        => 0,
            'scope'          => 'plugin', // plugin: only GV Forms emails; all: every email from the site.
            'tenant_id'      => '',
            'client_id'      => '',
            'client_secret'  => '',       // Encrypted, see seal().
            'sender'         => '',
            'save_sent'      => 1,
            'secret_expires' => '',       // Y-m-d, for the reminders.
            'reminded'       => array(),
        );
    }

    public function get() {
        return wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
    }

    /** A setting, with wp-config.php constants taking precedence. */
    public function value( $key ) {
        $constants = array( 'tenant_id' => 'GV_FORMS_GRAPH_TENANT_ID', 'client_id' => 'GV_FORMS_GRAPH_CLIENT_ID', 'client_secret' => 'GV_FORMS_GRAPH_CLIENT_SECRET', 'sender' => 'GV_FORMS_GRAPH_SENDER' );
        if ( isset( $constants[ $key ] ) && defined( $constants[ $key ] ) ) return trim( (string) constant( $constants[ $key ] ) );
        $o = $this->get();
        return $key === 'client_secret' ? $this->unseal( $o['client_secret'] ) : $o[ $key ];
    }

    public function from_config( $key ) {
        $constants = array( 'tenant_id' => 'GV_FORMS_GRAPH_TENANT_ID', 'client_id' => 'GV_FORMS_GRAPH_CLIENT_ID', 'client_secret' => 'GV_FORMS_GRAPH_CLIENT_SECRET', 'sender' => 'GV_FORMS_GRAPH_SENDER' );
        return isset( $constants[ $key ] ) && defined( $constants[ $key ] );
    }

    public function ready() {
        return (bool) $this->get()['enabled'] && $this->value( 'tenant_id' ) !== '' && $this->value( 'client_id' ) !== ''
            && $this->value( 'client_secret' ) !== '' && is_email( $this->value( 'sender' ) );
    }

    /* The secret is stored encrypted with a key from the site's salts, so a copy of the database alone does not reveal it. */

    private function key() {
        return sodium_crypto_generichash( wp_salt( 'auth' ) . '|gv-forms-mail', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
    }

    private function seal( $plain ) {
        if ( $plain === '' ) return '';
        if ( ! function_exists( 'sodium_crypto_secretbox' ) ) return 'plain:' . base64_encode( $plain );
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        return 'box:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->key() ) );
    }

    private function unseal( $stored ) {
        $stored = (string) $stored;
        if ( strpos( $stored, 'plain:' ) === 0 ) return (string) base64_decode( substr( $stored, 6 ) );
        if ( strpos( $stored, 'box:' ) !== 0 || ! function_exists( 'sodium_crypto_secretbox_open' ) ) return '';
        $raw = base64_decode( substr( $stored, 4 ) );
        if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) return '';
        $plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );
        return $plain === false ? '' : $plain;
    }

    /** Saved but unreadable: the site's salts changed since it was saved. */
    private function secret_lost() {
        $o = $this->get();
        return ! $this->from_config( 'client_secret' ) && $o['client_secret'] !== '' && $this->unseal( $o['client_secret'] ) === '';
    }

    /* ---------------------------------------------------------------------
     * Sending
     * ------------------------------------------------------------------- */

    /** Takes over wp_mail() when Graph sending is on: true when sent, false when not. */
    public function pre_wp_mail( $return, $atts ) {
        if ( $return !== null || ! $this->ready() ) return $return;
        if ( $this->get()['scope'] !== 'all' && self::$ours < 1 ) return $return;

        $sent = $this->send( $atts );
        if ( is_wp_error( $sent ) ) {
            $this->status( false, $sent->get_error_message() );
            $data = $atts;
            $data['phpmailer_exception_code'] = $sent->get_error_code();
            do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $sent->get_error_message(), $data ) );
            return false;
        }
        $this->status( true, '' );
        do_action( 'wp_mail_succeeded', $atts );
        return true;
    }

    /** @return true|WP_Error */
    public function send( $atts ) {
        $headers = $this->headers( $atts['headers'] ?? array() );
        $to      = $this->addresses( $atts['to'] ?? array() );
        if ( ! $to && ! $headers['cc'] && ! $headers['bcc'] ) return new WP_Error( 'gv_mail_to', __( 'The email has no valid recipient.', 'gv-forms' ) );

        $type = $headers['type'] ?: apply_filters( 'wp_mail_content_type', 'text/plain' );
        $message = array(
            'subject'       => (string) ( $atts['subject'] ?? '' ),
            'body'          => array( 'contentType' => stripos( $type, 'html' ) !== false ? 'HTML' : 'Text', 'content' => (string) ( $atts['message'] ?? '' ) ),
            'toRecipients'  => $to,
        );
        if ( $headers['cc'] ) $message['ccRecipients'] = $headers['cc'];
        if ( $headers['bcc'] ) $message['bccRecipients'] = $headers['bcc'];
        if ( $headers['reply_to'] ) $message['replyTo'] = $headers['reply_to'];

        $files = $this->attachments( $atts['attachments'] ?? array() );
        if ( is_wp_error( $files ) ) return $files;
        if ( $files ) $message['attachments'] = $files;

        $body = wp_json_encode( array( 'message' => $message, 'saveToSentItems' => (bool) $this->get()['save_sent'] ) );
        $url  = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode( $this->value( 'sender' ) ) . '/sendMail';

        for ( $try = 0; $try < 2; $try++ ) {
            $token = $this->token( $try > 0 );
            if ( is_wp_error( $token ) ) return $token;
            $res = wp_remote_post( $url, array(
                'timeout' => 20,
                'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
                'body'    => $body,
            ) );
            if ( is_wp_error( $res ) ) return new WP_Error( 'gv_mail_http', sprintf( __( 'Could not reach Microsoft 365: %s', 'gv-forms' ), $res->get_error_message() ) );
            $code = (int) wp_remote_retrieve_response_code( $res );
            if ( $code === 202 || $code === 200 ) return true;
            // An expired or revoked token: get a new one once.
            if ( $code === 401 && $try === 0 ) continue;
            $err = json_decode( wp_remote_retrieve_body( $res ), true );
            return $this->graph_error( $code, $err['error']['code'] ?? '', $err['error']['message'] ?? '' );
        }
        return new WP_Error( 'gv_mail_auth', __( 'Microsoft 365 did not accept the sign-in.', 'gv-forms' ) );
    }

    /** An app-only access token, cached until shortly before it expires. */
    private function token( $fresh = false ) {
        $tenant = $this->value( 'tenant_id' );
        $client = $this->value( 'client_id' );
        $secret = $this->value( 'client_secret' );
        $key    = 'gv_graph_token_' . md5( $tenant . '|' . $client . '|' . $secret );
        if ( ! $fresh ) {
            $cached = get_transient( $key );
            if ( is_string( $cached ) && $cached !== '' ) return $cached;
        }
        $res = wp_remote_post( 'https://login.microsoftonline.com/' . rawurlencode( $tenant ) . '/oauth2/v2.0/token', array(
            'timeout' => 15,
            'body'    => array(
                'grant_type'    => 'client_credentials',
                'client_id'     => $client,
                'client_secret' => $secret,
                'scope'         => 'https://graph.microsoft.com/.default',
            ),
        ) );
        if ( is_wp_error( $res ) ) return new WP_Error( 'gv_mail_http', sprintf( __( 'Could not reach Microsoft 365: %s', 'gv-forms' ), $res->get_error_message() ) );
        $js = json_decode( wp_remote_retrieve_body( $res ), true );
        if ( empty( $js['access_token'] ) ) return $this->signin_error( (string) ( $js['error_description'] ?? '' ), (string) ( $js['error'] ?? '' ) );
        set_transient( $key, $js['access_token'], max( 60, (int) ( $js['expires_in'] ?? 3600 ) - 300 ) );
        return $js['access_token'];
    }

    /** Microsoft's sign-in errors, in words an administrator can act on. */
    private function signin_error( $description, $error ) {
        $map = array(
            'AADSTS7000222' => __( 'The client secret has expired. Create a new secret for the app in Microsoft Entra and enter it here.', 'gv-forms' ),
            'AADSTS7000215' => __( 'The client secret is wrong. Copy the secret\'s Value (not its Secret ID) from Microsoft Entra.', 'gv-forms' ),
            'AADSTS700016'  => __( 'Microsoft 365 does not know this Application (client) ID in this tenant. Check both IDs.', 'gv-forms' ),
            'AADSTS90002'   => __( 'The Directory (tenant) ID was not found. Check it in Microsoft Entra → Overview.', 'gv-forms' ),
            'AADSTS900023'  => __( 'The Directory (tenant) ID is not valid. Check it in Microsoft Entra → Overview.', 'gv-forms' ),
            'AADSTS7000112' => __( 'The app is disabled in Microsoft Entra.', 'gv-forms' ),
        );
        foreach ( $map as $code => $text ) {
            if ( strpos( $description, $code ) !== false ) return new WP_Error( 'gv_mail_auth', $text . ' (' . $code . ')' );
        }
        $short = trim( strtok( $description, "\r\n" ) ?: $error );
        return new WP_Error( 'gv_mail_auth', sprintf( __( 'Microsoft 365 refused the sign-in: %s', 'gv-forms' ), $short ?: __( 'no reason given', 'gv-forms' ) ) );
    }

    private function graph_error( $status, $code, $message ) {
        $sender = $this->value( 'sender' );
        if ( $status === 403 || $code === 'ErrorAccessDenied' || $code === 'Authorization_RequestDenied' ) {
            /* translators: %s: mailbox */
            $text = sprintf( __( 'The app may not send as %s. In Microsoft Entra give the app the Microsoft Graph application permission Mail.Send with admin consent, or, if it is limited to certain mailboxes, include this one.', 'gv-forms' ), $sender );
        } elseif ( $status === 404 || $code === 'ErrorInvalidUser' || $code === 'ResourceNotFound' ) {
            /* translators: %s: mailbox */
            $text = sprintf( __( 'Microsoft 365 has no mailbox %s. Use the address of a real user or shared mailbox.', 'gv-forms' ), $sender );
        } elseif ( $code === 'MailboxNotEnabledForRESTAPI' ) {
            /* translators: %s: mailbox */
            $text = sprintf( __( 'The mailbox %s cannot send through Microsoft Graph (it has no Exchange Online mailbox).', 'gv-forms' ), $sender );
        } elseif ( $status === 429 || $code === 'ErrorExceededMessageLimit' ) {
            $text = __( 'Microsoft 365 is limiting how much this mailbox sends. Try again later.', 'gv-forms' );
        } else {
            /* translators: 1: HTTP status, 2: Microsoft's message */
            $text = sprintf( __( 'Microsoft 365 did not send the email (%1$d): %2$s', 'gv-forms' ), $status, $message ?: $code );
        }
        return new WP_Error( 'gv_mail_graph', $text . ( $code ? ' (' . $code . ')' : '' ) );
    }

    /** Graph recipients from "a@b.c", "Name <a@b.c>", comma lists or arrays. */
    private function addresses( $list ) {
        if ( ! is_array( $list ) ) $list = explode( ',', (string) $list );
        $out = array();
        foreach ( $list as $item ) {
            $item = trim( (string) $item );
            if ( $item === '' ) continue;
            $name = '';
            if ( preg_match( '/^(.*)<\s*([^>]+)\s*>\s*$/', $item, $m ) ) {
                $name = trim( trim( $m[1] ), '"\' ' );
                $item = trim( $m[2] );
            }
            if ( ! is_email( $item ) ) continue;
            $address = array( 'address' => $item );
            if ( $name !== '' ) $address['name'] = $name;
            $out[] = array( 'emailAddress' => $address );
        }
        return $out;
    }

    private function headers( $headers ) {
        $out = array( 'cc' => array(), 'bcc' => array(), 'reply_to' => array(), 'type' => '' );
        if ( ! is_array( $headers ) ) $headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
        foreach ( $headers as $line ) {
            if ( strpos( (string) $line, ':' ) === false ) continue;
            list( $name, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
            switch ( strtolower( $name ) ) {
                case 'cc':           $out['cc'] = array_merge( $out['cc'], $this->addresses( $value ) ); break;
                case 'bcc':          $out['bcc'] = array_merge( $out['bcc'], $this->addresses( $value ) ); break;
                case 'reply-to':     $out['reply_to'] = array_merge( $out['reply_to'], $this->addresses( $value ) ); break;
                case 'content-type': $out['type'] = strtolower( trim( explode( ';', $value )[0] ) ); break;
            }
        }
        return $out;
    }

    private function attachments( $files ) {
        if ( ! is_array( $files ) ) $files = array_filter( explode( "\n", str_replace( "\r\n", "\n", (string) $files ) ) );
        $out = array();
        $size = 0;
        foreach ( $files as $name => $path ) {
            if ( ! is_string( $path ) || ! is_readable( $path ) ) continue;
            $data = file_get_contents( $path );
            if ( $data === false ) continue;
            $size += strlen( $data );
            if ( $size > self::MAX_ATTACH ) return new WP_Error( 'gv_mail_size', __( 'The attachments are larger than the 3 MB Microsoft Graph accepts in one email.', 'gv-forms' ) );
            $file = is_string( $name ) && $name !== '' ? $name : basename( $path );
            $type = wp_check_filetype( $file );
            $out[] = array(
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => $file,
                'contentType'  => preg_match( '/\.ics$/i', $file ) ? 'text/calendar' : ( $type['type'] ?: 'application/octet-stream' ),
                'contentBytes' => base64_encode( $data ),
            );
        }
        return $out;
    }

    private function status( $ok, $message ) {
        $old = (array) get_option( self::STATUS, array() );
        // A success only needs saving when the last result was a failure, or now and then for the "last sent" line.
        if ( $ok && ! empty( $old['ok'] ) && time() - (int) ( $old['time'] ?? 0 ) < HOUR_IN_SECONDS ) return;
        update_option( self::STATUS, array( 'ok' => $ok ? 1 : 0, 'time' => time(), 'message' => $message ), false );
    }

    /* ---------------------------------------------------------------------
     * Secret expiry: reminders by email and in wp-admin
     * ------------------------------------------------------------------- */

    /** Whole days until the secret expires (negative when it has), or null when no date is set. */
    public function days_left() {
        $date = $this->get()['secret_expires'];
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) return null;
        $end   = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
        $today = new DateTimeImmutable( 'today', wp_timezone() );
        return $end ? (int) $today->diff( $end )->format( '%r%a' ) : null;
    }

    public function schedule() {
        $on = (bool) $this->get()['enabled'];
        $next = wp_next_scheduled( self::CRON );
        if ( $on && ! $next ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
        if ( ! $on && $next ) wp_clear_scheduled_hook( self::CRON );
    }

    public function check_expiry() {
        $left = $this->days_left();
        if ( $left === null || $left > 30 ) return;
        $mark = 'expired';
        foreach ( array( 1, 7, 14, 30 ) as $m ) {
            if ( $left >= 0 && $left <= $m ) { $mark = (string) $m; break; }
        }
        $o = $this->get();
        if ( in_array( $mark, (array) $o['reminded'], true ) ) return;
        $o['reminded'][] = $mark;
        update_option( self::OPT, $o, false );

        $to = array_unique( array_filter( array( GV_Contact_Form_Pro::instance()->admin_recipient(), get_option( 'admin_email' ) ), 'is_email' ) );
        $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $subject = $left < 0
            /* translators: %s: site name */
            ? sprintf( __( '%s: website email has stopped (Microsoft 365 secret expired)', 'gv-forms' ), $site )
            /* translators: 1: site name, 2: days */
            : sprintf( _n( '%1$s: website email stops in %2$d day', '%1$s: website email stops in %2$d days', $left, 'gv-forms' ), $site, $left );
        $body = implode( "\n", array(
            __( 'Hello,', 'gv-forms' ),
            '',
            /* translators: %s: date */
            sprintf( __( 'The client secret this website uses to send email through Microsoft 365 expires on %s. After that, booking confirmations and form notifications are not sent.', 'gv-forms' ), wp_date( get_option( 'date_format' ), strtotime( $o['secret_expires'] . ' 12:00' ) ) ),
            '',
            __( 'To renew it: Microsoft Entra admin center → App registrations → the website app → Certificates & secrets → New client secret. Copy its Value and enter it, with its new expiry date, here:', 'gv-forms' ),
            admin_url( 'admin.php?page=' . self::PAGE ),
            '',
            $site,
        ) );
        foreach ( $to as $address ) wp_mail( $address, $subject, $body );
    }

    public function notices() {
        if ( ! current_user_can( 'manage_options' ) || ! $this->get()['enabled'] ) return;
        $link = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'GV Forms → Email', 'gv-forms' ) . '</a>';
        $left = $this->days_left();
        if ( $this->secret_lost() ) {
            echo '<div class="notice notice-error"><p>' . wp_kses_post( sprintf( __( 'Website email is not sent: the saved Microsoft 365 secret can no longer be read (the site\'s security keys changed). Enter it again in %s.', 'gv-forms' ), $link ) ) . '</p></div>';
        } elseif ( $left !== null && $left < 0 ) {
            echo '<div class="notice notice-error"><p>' . wp_kses_post( sprintf( __( 'Website email has stopped: the Microsoft 365 client secret expired. Enter a new one in %s.', 'gv-forms' ), $link ) ) . '</p></div>';
        } elseif ( $left !== null && $left <= 30 ) {
            /* translators: 1: days, 2: link */
            echo '<div class="notice notice-warning"><p>' . wp_kses_post( sprintf( _n( 'The Microsoft 365 client secret for website email expires in %1$d day. Renew it in %2$s.', 'The Microsoft 365 client secret for website email expires in %1$d days. Renew it in %2$s.', $left, 'gv-forms' ), $left, $link ) ) . '</p></div>';
        }
        $st = (array) get_option( self::STATUS, array() );
        if ( isset( $st['ok'] ) && ! $st['ok'] && time() - (int) $st['time'] < 3 * DAY_IN_SECONDS ) {
            /* translators: 1: time ago, 2: error, 3: link */
            echo '<div class="notice notice-error"><p>' . wp_kses_post( sprintf( __( 'An email could not be sent %1$s ago: %2$s See %3$s.', 'gv-forms' ), esc_html( human_time_diff( (int) $st['time'] ) ), esc_html( $st['message'] ), $link ) ) . '</p></div>';
        }
    }

    /* ---------------------------------------------------------------------
     * Admin page
     * ------------------------------------------------------------------- */

    public function menu() {
        add_submenu_page( 'gvforms', __( 'Email sending', 'gv-forms' ), __( 'Email', 'gv-forms' ), 'manage_options', self::PAGE, array( $this, 'page' ) );
    }

    public function save() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Denied' );
        check_admin_referer( self::SAVE_ACTION );
        $in  = wp_unslash( (array) ( $_POST['gv_mail'] ?? array() ) );
        $o   = $this->get();
        $old_expiry = $o['secret_expires'];
        $id  = function ( $v ) { return preg_replace( '/[^A-Za-z0-9.\-]/', '', trim( (string) $v ) ); };

        $o['enabled']   = ! empty( $in['enabled'] ) ? 1 : 0;
        $o['scope']     = ( $in['scope'] ?? '' ) === 'all' ? 'all' : 'plugin';
        $o['save_sent'] = ! empty( $in['save_sent'] ) ? 1 : 0;
        if ( ! $this->from_config( 'tenant_id' ) ) $o['tenant_id'] = $id( $in['tenant_id'] ?? '' );
        if ( ! $this->from_config( 'client_id' ) ) $o['client_id'] = $id( $in['client_id'] ?? '' );
        if ( ! $this->from_config( 'sender' ) )    $o['sender'] = sanitize_email( $in['sender'] ?? '' );
        if ( ! $this->from_config( 'client_secret' ) ) {
            $secret = trim( (string) ( $in['client_secret'] ?? '' ) );
            if ( ! empty( $in['forget_secret'] ) ) $o['client_secret'] = '';
            elseif ( $secret !== '' ) $o['client_secret'] = $this->seal( $secret );
        }
        $exp = sanitize_text_field( $in['secret_expires'] ?? '' );
        $o['secret_expires'] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $exp ) ? $exp : '';
        if ( $o['secret_expires'] !== $old_expiry ) $o['reminded'] = array();
        update_option( self::OPT, $o, false );
        $this->schedule();
        wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'saved' => 1 ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public function send_test() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Denied' );
        check_admin_referer( self::TEST_ACTION );
        $to = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) );
        $back = array( 'page' => self::PAGE );
        if ( ! is_email( $to ) ) {
            $back['test'] = 'bad';
        } elseif ( ! $this->ready() ) {
            $back['test'] = 'off';
        } else {
            $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
            $ok = $this->send( array(
                'to'          => $to,
                /* translators: %s: site name */
                'subject'     => sprintf( __( 'Test email from %s', 'gv-forms' ), $site ),
                'message'     => __( 'This test was sent through Microsoft 365. Booking confirmations and form notifications will arrive the same way.', 'gv-forms' ) . "\n\n" . home_url( '/' ),
                'headers'     => array(),
                'attachments' => array(),
            ) );
            $this->status( $ok === true, is_wp_error( $ok ) ? $ok->get_error_message() : '' );
            $back['test'] = $ok === true ? 'ok' : 'fail';
            $back['to'] = rawurlencode( $to );
        }
        wp_safe_redirect( add_query_arg( $back, admin_url( 'admin.php' ) ) );
        exit;
    }

    private function field( $key, $label, $type = 'text', $placeholder = '', $help = '' ) {
        $from = $this->from_config( $key );
        $value = $key === 'client_secret' ? '' : (string) $this->value( $key );
        printf( '<tr><th scope="row"><label for="gv-mail-%1$s">%2$s</label></th><td>', esc_attr( $key ), esc_html( $label ) );
        printf(
            '<input type="%1$s" id="gv-mail-%2$s" name="gv_mail[%2$s]" value="%3$s" class="regular-text" placeholder="%4$s" autocomplete="off" spellcheck="false"%5$s>',
            esc_attr( $type ), esc_attr( $key ), esc_attr( $value ), esc_attr( $placeholder ), $from ? ' disabled' : ''
        );
        if ( $from ) echo '<p class="description">' . esc_html__( 'Set in wp-config.php.', 'gv-forms' ) . '</p>';
        elseif ( $help ) echo '<p class="description">' . wp_kses_post( $help ) . '</p>';
        echo '</td></tr>';
    }

    public function page() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Denied' );
        $o    = $this->get();
        $st   = (array) get_option( self::STATUS, array() );
        $left = $this->days_left();
        $has_secret = $this->value( 'client_secret' ) !== '';
        $test = sanitize_key( $_GET['test'] ?? '' );
        ?>
        <div class="wrap gv-forms-admin">
            <h1><?php esc_html_e( 'Email sending', 'gv-forms' ); ?></h1>
            <p style="max-width:62em"><?php esc_html_e( 'Send this site\'s email through Microsoft 365 (Microsoft Graph), from a real mailbox of the company. Microsoft 365 no longer accepts password logins for sending, and email the web server sends in the company\'s name is usually junked or rejected.', 'gv-forms' ); ?></p>

            <?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'gv-forms' ); ?></p></div><?php endif; ?>
            <?php if ( $test === 'ok' ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( __( 'Test email sent to %s. Check that inbox (and its junk folder).', 'gv-forms' ), sanitize_email( wp_unslash( $_GET['to'] ?? '' ) ) ) ); ?></p></div><?php endif; ?>
            <?php if ( $test === 'fail' ) : ?><div class="notice notice-error"><p><?php echo esc_html( sprintf( __( 'The test email was not sent: %s', 'gv-forms' ), $st['message'] ?? '' ) ); ?></p></div><?php endif; ?>
            <?php if ( $test === 'off' ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'Switch sending on and fill in all fields before testing.', 'gv-forms' ); ?></p></div><?php endif; ?>
            <?php if ( $test === 'bad' ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'Enter a valid address for the test email.', 'gv-forms' ); ?></p></div><?php endif; ?>

            <h2><?php esc_html_e( 'Status', 'gv-forms' ); ?></h2>
            <p>
                <?php if ( ! $o['enabled'] ) : ?>
                    <strong><?php esc_html_e( 'Off.', 'gv-forms' ); ?></strong> <?php esc_html_e( 'Email is sent by the web server.', 'gv-forms' ); ?>
                <?php elseif ( ! $this->ready() ) : ?>
                    <strong style="color:#b32d2e"><?php esc_html_e( 'Not ready:', 'gv-forms' ); ?></strong> <?php echo esc_html( $this->secret_lost() ? __( 'the saved secret can no longer be read; enter it again.', 'gv-forms' ) : __( 'fill in all fields below.', 'gv-forms' ) ); ?>
                <?php elseif ( isset( $st['ok'] ) && ! $st['ok'] ) : ?>
                    <strong style="color:#b32d2e"><?php esc_html_e( 'Last email failed', 'gv-forms' ); ?></strong> (<?php echo esc_html( sprintf( __( '%s ago', 'gv-forms' ), human_time_diff( (int) $st['time'] ) ) ); ?>): <?php echo esc_html( $st['message'] ); ?>
                <?php elseif ( isset( $st['ok'] ) ) : ?>
                    <strong style="color:#00a32a"><?php esc_html_e( 'Working.', 'gv-forms' ); ?></strong> <?php echo esc_html( sprintf( __( 'Last email sent %s ago.', 'gv-forms' ), human_time_diff( (int) $st['time'] ) ) ); ?>
                <?php else : ?>
                    <strong><?php esc_html_e( 'On.', 'gv-forms' ); ?></strong> <?php esc_html_e( 'Nothing sent yet: send a test below.', 'gv-forms' ); ?>
                <?php endif; ?>
                <?php if ( $o['enabled'] && $left !== null ) : ?>
                    <br><?php echo esc_html( $left < 0 ? __( 'The client secret has expired.', 'gv-forms' ) : sprintf( _n( 'The client secret expires in %d day.', 'The client secret expires in %d days.', $left, 'gv-forms' ), $left ) ); ?>
                <?php endif; ?>
            </p>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
                <?php wp_nonce_field( self::SAVE_ACTION ); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><?php esc_html_e( 'Send through Microsoft 365', 'gv-forms' ); ?></th><td>
                        <label><input type="checkbox" name="gv_mail[enabled]" value="1" <?php checked( $o['enabled'], 1 ); ?>> <?php esc_html_e( 'On', 'gv-forms' ); ?></label>
                    </td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Which emails', 'gv-forms' ); ?></th><td><fieldset>
                        <label><input type="radio" name="gv_mail[scope]" value="all" <?php checked( $o['scope'], 'all' ); ?>> <?php esc_html_e( 'All email from this site (forms, bookings, password resets and other plugins)', 'gv-forms' ); ?></label><br>
                        <label><input type="radio" name="gv_mail[scope]" value="plugin" <?php checked( $o['scope'], 'plugin' ); ?>> <?php esc_html_e( 'Only form and booking emails (when another plugin sends the rest)', 'gv-forms' ); ?></label>
                    </fieldset></td></tr>
                    <?php
                    $this->field( 'tenant_id', __( 'Directory (tenant) ID', 'gv-forms' ), 'text', '00000000-0000-0000-0000-000000000000', __( 'Microsoft Entra admin center → App registrations → your app → Overview.', 'gv-forms' ) );
                    $this->field( 'client_id', __( 'Application (client) ID', 'gv-forms' ), 'text', '00000000-0000-0000-0000-000000000000', __( 'Same page.', 'gv-forms' ) );
                    $this->field( 'client_secret', __( 'Client secret', 'gv-forms' ), 'password', $has_secret ? __( 'Saved. Leave empty to keep it.', 'gv-forms' ) : '', __( 'Certificates &amp; secrets → the secret\'s <strong>Value</strong> (not its Secret ID). It is stored encrypted.', 'gv-forms' ) );
                    ?>
                    <?php if ( $has_secret && ! $this->from_config( 'client_secret' ) ) : ?>
                        <tr><th scope="row"></th><td><label><input type="checkbox" name="gv_mail[forget_secret]" value="1"> <?php esc_html_e( 'Delete the saved secret', 'gv-forms' ); ?></label></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row"><label for="gv-mail-exp"><?php esc_html_e( 'Secret expires on', 'gv-forms' ); ?></label></th><td>
                        <input type="date" id="gv-mail-exp" name="gv_mail[secret_expires]" value="<?php echo esc_attr( $o['secret_expires'] ); ?>">
                        <p class="description"><?php esc_html_e( 'Shown next to the secret in Microsoft Entra ("Expires"). The site emails the administrator 30, 14, 7 and 1 days before, and warns in wp-admin.', 'gv-forms' ); ?></p>
                    </td></tr>
                    <?php $this->field( 'sender', __( 'Send from', 'gv-forms' ), 'email', 'noreply@example.com', __( 'A real mailbox in this Microsoft 365 tenant; a shared mailbox (free, no licence) is ideal. Emails show its display name. Replies to booking emails still go to the customer.', 'gv-forms' ) ); ?>
                    <tr><th scope="row"><?php esc_html_e( 'Sent Items', 'gv-forms' ); ?></th><td>
                        <label><input type="checkbox" name="gv_mail[save_sent]" value="1" <?php checked( $o['save_sent'], 1 ); ?>> <?php esc_html_e( 'Keep a copy of each email in that mailbox\'s Sent Items', 'gv-forms' ); ?></label>
                    </td></tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e( 'Send a test email', 'gv-forms' ); ?></h2>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>">
                <?php wp_nonce_field( self::TEST_ACTION ); ?>
                <label for="gv-mail-test" class="screen-reader-text"><?php esc_html_e( 'Send the test to', 'gv-forms' ); ?></label>
                <input type="email" id="gv-mail-test" name="to" class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>">
                <?php submit_button( __( 'Send test', 'gv-forms' ), 'secondary', 'submit', false ); ?>
            </form>

            <h2><?php esc_html_e( 'Setting up the app in Microsoft 365', 'gv-forms' ); ?></h2>
            <ol style="max-width:62em">
                <li><?php esc_html_e( 'Microsoft Entra admin center → App registrations → New registration (single tenant; no redirect URI needed). An existing app for website email can be reused.', 'gv-forms' ); ?></li>
                <li><?php esc_html_e( 'API permissions → Add a permission → Microsoft Graph → Application permissions → Mail.Send → Grant admin consent.', 'gv-forms' ); ?></li>
                <li><?php esc_html_e( 'Certificates & secrets → New client secret. Copy the Value at once (it is shown only once) and note the expiry date.', 'gv-forms' ); ?></li>
                <li><?php esc_html_e( 'Fill in the fields above, save, and send a test.', 'gv-forms' ); ?></li>
            </ol>
            <details style="max-width:62em">
                <summary><strong><?php esc_html_e( 'Recommended: let the app send only from this one mailbox', 'gv-forms' ); ?></strong></summary>
                <p><?php esc_html_e( 'With the Mail.Send permission alone, the app may send as anyone in the company, so a stolen secret could send email in the CEO\'s name. Exchange Online can limit it to the sender mailbox (RBAC for Applications). In Exchange Online PowerShell:', 'gv-forms' ); ?></p>
                <pre style="white-space:pre-wrap;background:#fff;border:1px solid #dcdcde;padding:10px">Connect-ExchangeOnline
New-ServicePrincipal -AppId &lt;Application (client) ID&gt; -ObjectId &lt;Object ID from Enterprise applications&gt; -DisplayName "Website email"
New-ManagementScope -Name "Website sender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq '<?php echo esc_html( $this->value( 'sender' ) ?: 'noreply@example.com' ); ?>'"
New-ManagementRoleAssignment -App &lt;Application (client) ID&gt; -Role "Application Mail.Send" -CustomResourceScope "Website sender"
Test-ServicePrincipalAuthorization -Identity &lt;Application (client) ID&gt; -Resource <?php echo esc_html( $this->value( 'sender' ) ?: 'noreply@example.com' ); ?></pre>
                <p><?php esc_html_e( 'Then remove the Mail.Send permission (and its admin consent) from the app in Microsoft Entra: permissions granted there apply to every mailbox and would override the limit. Send a test afterwards.', 'gv-forms' ); ?></p>
            </details>
        </div>
        <?php
    }
}
