<?php
/**
 * GV Forms – Admin (Visual Builder, Settings, & Messages)
 * File: gv-forms-admin.php
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class GV_Contact_Form_Admin {

    /* -----------------------------
     * Constants (Option Keys)
     * --------------------------- */
    const OPT_FIELDS        = 'gv_forms_fields';
    const OPT_LABEL_COLOR   = 'gv_forms_label_color';

    // Title + Visuals
    const OPT_TITLE_TEXT    = 'gv_forms_title_text';
    const OPT_TITLE_ALIGN   = 'gv_forms_title_align';
    const OPT_TITLE_COLOR   = 'gv_forms_title_color';
    const OPT_BG_COLOR      = 'gv_forms_bg_color';
    const OPT_BG_OPACITY    = 'gv_forms_bg_opacity';
    const OPT_GLASS_BLUR    = 'gv_forms_glass_blur';
    const OPT_BORDER_WIDTH  = 'gv_forms_border_width';
    const OPT_BORDER_STYLE  = 'gv_forms_border_style';
    const OPT_BORDER_COLOR  = 'gv_forms_border_color';

    // Dimensions
    const OPT_PADDING       = 'gv_forms_padding';
    const OPT_BORDER_RADIUS = 'gv_forms_border_radius';
    const OPT_SHADOW        = 'gv_forms_shadow';

    // Button + Presets
    const OPT_BTN_COLOR     = 'gv_forms_button_color';
    const OPT_BG_PRESET     = 'gv_forms_bg_preset';
    const OPT_BTN_PRESET    = 'gv_forms_btn_preset';
    
    // Localization
    const OPT_GDPR_TEXT     = 'gv_forms_consent_text';
    const OPT_SUBMIT_TEXT   = 'gv_forms_submit_text';

    /* -----------------------------
     * Constructor
     * --------------------------- */
    public function __construct() {
        // Admin Menu & Settings Registration
        add_action( 'admin_menu', [ $this, 'menu' ] );
        add_action( 'admin_menu', [ $this, 'menu_cleanup' ], 99 );
        add_action( 'admin_menu', [ $this, 'menu_reorder' ], 100 );
        add_action( 'admin_menu', [ $this, 'menu_unread_badge' ], 101 );
        add_action( 'load-post.php', [ $this, 'mark_read' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_init', [ $this, 'maybe_activation_redirect' ] );

        // Assets
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );

        // AJAX Handlers (Builder)
        add_action( 'wp_ajax_gv_save_fields',     [ $this, 'ajax_save_fields' ] );
        add_action( 'wp_ajax_gv_preview_reload', [ $this, 'ajax_preview_reload' ] );

        // Message Post Type UI (Columns, Meta Boxes)
        add_filter( 'manage_edit-gv_message_columns',             [ $this, 'cols' ] );
        add_action( 'manage_gv_message_posts_custom_column',      [ $this, 'col_content' ], 10, 2 );
        add_action( 'add_meta_boxes_gv_message',                  [ $this, 'add_message_metaboxes' ] );
        add_action( 'admin_head',                                 [ $this, 'remove_publish_box' ] );
        add_filter( 'post_row_actions',                           [ $this, 'remove_row_actions' ], 10, 2 );
        add_action( 'admin_footer-edit.php',                      [ $this, 'customize_messages_page' ] );

        // Single Message Exports
        add_action( 'admin_post_gv_msg_export_eml', [ $this, 'export_eml' ] );
        add_action( 'admin_post_gv_msg_copy_json',  [ $this, 'export_json' ] );
    }

    /* ---------------------------------------------------------
     * 1. MENU & SETTINGS
     * --------------------------------------------------------- */
    public function menu() {
        // Booking managers need the menu itself for Messages; the Builder page below stays administrator-only.
        add_menu_page('GV Forms', 'GV Forms', GV_Contact_Form_Pro::CAP, 'gvforms', [ $this, 'page_builder' ], 'dashicons-feedback', 57);
        add_submenu_page('gvforms', 'Builder', 'Builder', 'manage_options', 'gvforms', [ $this, 'page_builder' ]);
        add_submenu_page('gvforms', 'Settings', 'Settings', 'manage_options', 'gv-contact-settings', [ $this, 'page_settings' ]);
    }

    public function menu_cleanup() {
        remove_submenu_page( 'options-general.php', 'gv_contact_settings' );
    }

    /** Count of unread messages and bookings on the GV Forms menu. */
    public function menu_unread_badge() {
        global $menu, $submenu;
        $n = $this->unread_count();
        if ( ! $n ) return;
        $badge = ' <span class="awaiting-mod"><span class="pending-count">' . (int) $n . '</span></span>';
        foreach ( (array) $menu as $i => $item ) {
            if ( isset( $item[2] ) && $item[2] === 'gvforms' ) $menu[ $i ][0] .= $badge;
        }
        foreach ( (array) ( $submenu['gvforms'] ?? [] ) as $i => $item ) {
            if ( isset( $item[2] ) && $item[2] === 'edit.php?post_type=gv_message' ) $submenu['gvforms'][ $i ][0] .= $badge;
        }
    }

    private function unread_count() {
        $q = new WP_Query( [ 'post_type' => 'gv_message', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids',
            'meta_key' => '_gv_unread', 'meta_value' => '1' ] );
        return (int) $q->found_posts;
    }

    public function mark_read() {
        $id = absint( $_GET['post'] ?? 0 );
        if ( $id && get_post_type( $id ) === 'gv_message' && current_user_can( 'edit_post', $id ) ) delete_post_meta( $id, '_gv_unread' );
    }

    public function menu_reorder() {
        global $submenu;
        if ( empty( $submenu['gvforms'] ) ) return;
        // Builder first; then the booking pages, so a booking manager (who cannot open the builder) lands on the calendar.
        $order = [ 'gvforms', 'gv-booking-calendar', 'gv-bookings', 'edit.php?post_type=gv_message', 'gv-booking-settings', 'gv-contact-settings', 'gv-forms-email' ];
        $rank  = function ( $item ) use ( $order ) { $i = array_search( $item[2] ?? '', $order, true ); return $i === false ? count( $order ) : $i; };
        $items = array_values( $submenu['gvforms'] );
        $keys  = array_keys( $items );
        usort( $keys, function ( $a, $b ) use ( $items, $rank ) { return ( $rank( $items[ $a ] ) <=> $rank( $items[ $b ] ) ) ?: $a <=> $b; } );
        $submenu['gvforms'] = array_map( function ( $k ) use ( $items ) { return $items[ $k ]; }, $keys );
    }

    public function register_settings() {
        register_setting( 'gv_contact_grp', GV_Contact_Form_Pro::OPT_KEY, [
            'sanitize_callback' => function ($input) {
                return [
                    'admin_email'       => sanitize_email( $input['admin_email'] ?? '' ),
                    'rate_limit'        => absint( $input['rate_limit'] ?? 5 ),
                    'csv_delim'         => in_array( $input['csv_delim'] ?? ',', [',',';'] ) ? $input['csv_delim'] : ',',
                    'auto_reply'        => !empty( $input['auto_reply'] ) ? 1 : 0,
                    'gdpr'              => !empty( $input['gdpr'] ) ? 1 : 0,
                    'recaptcha_enabled' => !empty( $input['recaptcha_enabled'] ) ? 1 : 0,
                    'recaptcha_key'     => sanitize_text_field( $input['recaptcha_key'] ?? '' ),
                    'recaptcha_secret'  => sanitize_text_field( $input['recaptcha_secret'] ?? '' ),
                    'recaptcha_score'   => max( 0.1, min( 0.9, round( (float) ( $input['recaptcha_score'] ?? 0.5 ), 1 ) ) ),
                    'store_ip'          => !empty( $input['store_ip'] ) ? 1 : 0,
                ];
            }
        ]);
        add_settings_section( 'gv_main', 'General Settings', null, 'gv-contact-settings' );
        add_settings_field( 'admin_email', 'Admin Email', [ $this, 'field_admin_email' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'rate_limit',  'Rate Limit',  [ $this, 'field_rate' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'csv_delim',   'CSV Delimiter', [ $this, 'field_csv' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'auto_reply',  'Auto Reply',  [ $this, 'field_auto' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'gdpr',        'GDPR Consent', [ $this, 'field_gdpr' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'store_ip',    'Visitor IP',   [ $this, 'field_store_ip' ], 'gv-contact-settings', 'gv_main' );
        add_settings_field( 'recaptcha',   'reCAPTCHA v3', [ $this, 'field_recaptcha' ], 'gv-contact-settings', 'gv_main' );
    }

    private function get_global_opt( $key ) {
        $opts = get_option( GV_Contact_Form_Pro::OPT_KEY, [] );
        return $opts[ $key ] ?? null;
    }

    public function page_settings() { ?>
        <div class="wrap">
            <h1>GV Contact – Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields( 'gv_contact_grp' ); do_settings_sections( 'gv-contact-settings' ); submit_button(); ?>
            </form>
        </div>
    <?php }

    public function field_admin_email() { printf( '<input type="email" name="%s[admin_email]" value="%s" class="regular-text" placeholder="Defaults to WP Admin Email">', GV_Contact_Form_Pro::OPT_KEY, esc_attr( $this->get_global_opt( 'admin_email' ) ) ); }
    public function field_rate() { printf( '<input type="number" name="%s[rate_limit]" value="%d" min="1" style="width:70px"> submissions per visitor per hour (contact and booking together)', GV_Contact_Form_Pro::OPT_KEY, intval( $this->get_global_opt( 'rate_limit' ) ?? 5 ) ); }
    public function field_store_ip() { $v = $this->get_global_opt( 'store_ip' ); printf( '<label><input type="checkbox" name="%s[store_ip]" value="1" %s> Store the sender\'s IP address with each message (useful against abuse; personal data under GDPR)</label>', GV_Contact_Form_Pro::OPT_KEY, checked( $v === null ? 1 : $v, 1, false ) ); }
    public function field_csv() { 
        $sel = $this->get_global_opt( 'csv_delim' );
        echo '<select name="' . GV_Contact_Form_Pro::OPT_KEY . '[csv_delim]"><option value="," '.selected($sel,',',false).'>Comma (,)</option><option value=";" '.selected($sel,';',false).'>Semicolon (;)</option></select>';
    }
    public function field_auto() { printf( '<label><input type="checkbox" name="%s[auto_reply]" value="1" %s> Send confirmation email to user</label>', GV_Contact_Form_Pro::OPT_KEY, checked( $this->get_global_opt( 'auto_reply' ), 1, false ) ); }
    public function field_gdpr() { printf( '<label><input type="checkbox" name="%s[gdpr]" value="1" %s> Require "I consent" checkbox</label>', GV_Contact_Form_Pro::OPT_KEY, checked( $this->get_global_opt( 'gdpr' ), 1, false ) ); }
    public function field_recaptcha() { 
        printf( '<label><input type="checkbox" name="%s[recaptcha_enabled]" value="1" %s> Enable Google reCAPTCHA v3</label><br><br>', GV_Contact_Form_Pro::OPT_KEY, checked( $this->get_global_opt( 'recaptcha_enabled' ), 1, false ) );
        printf( '<input type="text" name="%s[recaptcha_key]" value="%s" placeholder="Site Key" class="regular-text"><br>', GV_Contact_Form_Pro::OPT_KEY, esc_attr( $this->get_global_opt( 'recaptcha_key' ) ) );
        printf( '<input type="text" name="%s[recaptcha_secret]" value="%s" placeholder="Secret Key" class="regular-text"><br><br>', GV_Contact_Form_Pro::OPT_KEY, esc_attr( $this->get_global_opt( 'recaptcha_secret' ) ) );
        printf( '<label>Minimum score <input type="number" step="0.1" min="0.1" max="0.9" name="%s[recaptcha_score]" value="%s" style="width:70px"></label><p class="description">reCAPTCHA runs only when it is enabled and both keys are filled in. It loads a script from google.com: if your theme sends a Content Security Policy, allow https://www.google.com and https://www.gstatic.com in it.</p>', GV_Contact_Form_Pro::OPT_KEY, esc_attr( $this->get_global_opt( 'recaptcha_score' ) ?? 0.5 ) );
    }

    /* ---------------------------------------------------------
     * 2. MESSAGES CPT (Columns & Meta Boxes)
     * --------------------------------------------------------- */
    public function cols( $cols ) { return [ 'cb' => $cols['cb'], 'title' => 'Sender', 'email' => 'Email', 'gv_type' => 'Type', 'date' => 'Received' ]; }
    public function col_content( $col, $post_id ) {
        if ( 'email' === $col ) { echo esc_html( get_post_meta( $post_id, 'email', true ) ); }
        if ( 'gv_type' === $col ) {
            if ( get_post_meta( $post_id, '_gv_form', true ) === 'booking' ) {
                $start = (int) get_post_meta( $post_id, '_gv_booking_start', true );
                echo esc_html( 'Booking · ' . wp_date( 'j M H:i', $start ) . ' · ' . get_post_meta( $post_id, '_gv_booking_status', true ) );
            } else {
                echo 'Message';
            }
            if ( get_post_meta( $post_id, '_gv_unread', true ) ) echo ' <strong style="color:#38bdf8">· new</strong>';
        }
    }
    public function remove_publish_box() { remove_meta_box( 'submitdiv', 'gv_message', 'side' ); }
    public function remove_row_actions( $actions, $post ) { if ( $post->post_type === 'gv_message' ) { unset( $actions['inline hide-if-no-js'], $actions['view'] ); } return $actions; }
    public function customize_messages_page() {
        if ( get_current_screen()->id !== 'edit-gv_message' ) return;
        $url = wp_nonce_url( admin_url( 'admin-post.php?action=gv_forms_export' ), 'gv_forms_export' );
        ?>
        <script>jQuery(function($){ $('<a href="<?php echo esc_url($url); ?>" class="page-title-action">Export CSV</a>').insertAfter('.wp-heading-inline'); });</script>
        <?php
    }

    public function add_message_metaboxes() {
        add_meta_box( 'gv_msg_sender', 'Sender Details', [ $this, 'box_sender' ], 'gv_message', 'normal', 'high' );
        add_meta_box( 'gv_msg_payload', 'Form Data', [ $this, 'box_payload' ], 'gv_message', 'normal', 'default' );
        add_meta_box( 'gv_msg_tech', 'Technical Info', [ $this, 'box_technical' ], 'gv_message', 'side', 'default' );
        add_meta_box( 'gv_msg_actions', 'Actions', [ $this, 'box_actions' ], 'gv_message', 'side', 'high' );
    }

    private function server( $key, $default = '' ) { return sanitize_text_field( wp_unslash( $_SERVER[ $key ] ?? $default ) ); }

    private function gv_msg_collect( $post ) {
        $m = function($k, $d=null) use ($post) { $v = get_post_meta($post->ID, $k, true); return $v !== '' ? $v : $d; };
        $out = [ 'name' => $m('_gv_name') ?: $m('name'), 'email' => $m('_gv_email') ?: $m('email'), 'company' => $m('_gv_company') ?: $m('company'), 'phone' => $m('_gv_phone') ?: $m('phone'), 'ip' => $m('_gv_ip'), 'ua' => $m('_gv_ua'), 'referer' => $m('_gv_referer') ?: $m('referer'), 'page' => $m('_gv_page') ?: $m('page_url'), 'score' => $m('_gv_spam_score'), 'honeypot' => $m('_gv_honeypot') ? 'tripped' : '', 'attachments' => (array) $m('_gv_files', []) ];
        $payload = $m('_gv_payload');
        if (!$payload) { $raw = trim((string)$post->post_content); $j = json_decode($raw, true); if (is_array($j)) $payload = $j; }
        if (!is_array($payload)) $payload = [];
        foreach (['name','email','company','phone','message'] as $k) { if (empty($out[$k]) && isset($payload[$k])) $out[$k] = $payload[$k]; }
        return [$out, $payload];
    }

    public function box_sender( $post ) {
        list($d,) = $this->gv_msg_collect($post);
        echo '<div class="gv-msg-grid">';
        printf('<div><span class="lbl">Name</span><span class="val">%s</span></div>', esc_html($d['name'] ?: '—'));
        printf('<div><span class="lbl">Email</span><span class="val"><a href="mailto:%s">%s</a></span></div>', esc_attr($d['email']), esc_html($d['email']));
        if($d['company']) printf('<div><span class="lbl">Company</span><span class="val">%s</span></div>', esc_html($d['company']));
        printf('<div><span class="lbl">Received</span><span class="val">%s</span></div>', esc_html($post->post_date));
        echo '</div>';
    }

    public function box_payload( $post ) {
        list($d, $payload) = $this->gv_msg_collect($post);
        if (!$payload) { echo '<p>No structured data.</p><pre>'.esc_html($post->post_content).'</pre>'; return; }
        echo '<table class="widefat fixed striped"><tbody>';
        foreach ($payload as $k=>$v) { echo '<tr><th scope="row" style="width:120px">' . esc_html(ucfirst($k)) . '</th><td>' . esc_html(is_array($v) ? implode(', ', $v) : $v) . '</td></tr>'; }
        echo '</tbody></table>';
    }

    public function box_technical( $post ) {
        list($d,) = $this->gv_msg_collect($post);
        echo '<ul>';
        echo '<li><strong>IP:</strong> <code>' . esc_html( $d['ip'] ?: 'not stored' ) . '</code></li>';
        if ( $d['ua'] ) echo '<li><strong>Browser:</strong> <code title="' . esc_attr( $d['ua'] ) . '">' . esc_html( mb_substr( $d['ua'], 0, 40 ) ) . '…</code></li>';
        if ( $d['page'] ) echo '<li><strong>Sent from:</strong> <a href="' . esc_url( $d['page'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( wp_parse_url( $d['page'], PHP_URL_PATH ) ?: '/' ) . '</a></li>';
        $consent = get_post_meta( $post->ID, '_gv_consent', true );
        if ( is_array( $consent ) ) echo '<li><strong>Consent:</strong> ' . esc_html( $consent['time'] . ' UTC' ) . '<br><em>' . esc_html( $consent['text'] ) . '</em></li>';
        if ( $d['score'] ) echo '<li><strong>Spam Score:</strong> ' . esc_html( $d['score'] ) . '</li>';
        echo '</ul>';
    }

    public function box_actions( $post ) {
        if ( get_post_meta( $post->ID, '_gv_form', true ) === 'booking' && class_exists( 'GV_Forms_Booking' ) ) {
            $start  = (int) get_post_meta( $post->ID, '_gv_booking_start', true );
            $status = get_post_meta( $post->ID, '_gv_booking_status', true );
            echo '<p><strong>' . esc_html( wp_date( 'l j F Y, H:i', $start ) ) . '</strong><br>Status: ' . esc_html( $status ) . '</p>';
            echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=gv-bookings' ) ) . '">Manage bookings</a></p>';
        }
        $eml = wp_nonce_url(admin_url('admin-post.php?action=gv_msg_export_eml&post_id='.$post->ID), 'gv_msg_export_eml_'.$post->ID);
        $json = wp_nonce_url(admin_url('admin-post.php?action=gv_msg_copy_json&post_id='.$post->ID), 'gv_msg_copy_json_'.$post->ID);
        echo '<p><a class="button button-primary button-hero" href="mailto:'.esc_attr(sanitize_email(get_post_meta($post->ID,'email',true))).'">Reply via Email</a></p>';
        echo '<p><a class="button" href="'.esc_url($eml).'">Download .eml</a> <a class="button" href="'.esc_url($json).'">Export JSON</a></p>';
    }

    /* ---------------------------------------------------------
     * 3. VISUAL BUILDER (Assets & Page)
     * --------------------------------------------------------- */
    public function assets( $hook ) {
        $valid_hooks = ['toplevel_page_gvforms', 'gv-forms_page_gv-contact-settings', 'gv-forms_page_gv-bookings', 'gv-forms_page_gv-booking-settings', 'post.php', 'post-new.php'];
        if ( in_array( $hook, $valid_hooks ) || $hook === 'edit.php' ) {
            $ver = GV_Contact_Form_Pro::VERSION; $dir = plugin_dir_url(__FILE__);
            wp_enqueue_style( 'wp-color-picker' );
            wp_enqueue_style( 'gv-forms-admin', $dir.'assets/gv-forms-admin.css', [], $ver );
            if ( get_post_type() === 'gv_message' && $hook !== 'edit.php' ) { wp_enqueue_style('gv-forms-message-edit', $dir.'assets/gv-forms-message-edit.css', [], $ver); }
            if ( $hook === 'edit.php' && ( $_GET['post_type'] ?? '' ) === 'gv_message' ) { wp_enqueue_style('gv-forms-messages', $dir.'assets/gv-forms-messages.css', [], $ver); }
            if ( $hook === 'toplevel_page_gvforms' ) {
                wp_enqueue_script( 'jquery-ui-sortable' ); wp_enqueue_script( 'wp-color-picker' );
                wp_enqueue_script( 'gv-forms-admin', $dir.'assets/gv-forms-admin.js', ['jquery','jquery-ui-sortable','wp-color-picker'], $ver, true );
                $frontend_css = ''; $css_file = plugin_dir_path(__FILE__) . 'assets/gv-forms.css';
                if ( file_exists( $css_file ) ) $frontend_css = file_get_contents( $css_file );
                wp_localize_script( 'gv-forms-admin', 'gvFormsAdmin', [
                    'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                    'nonce'   => wp_create_nonce( 'gv_forms_admin' ),
                    'fields'  => $this->get_fields(),
                    'title'   => [ 'text' => get_option( self::OPT_TITLE_TEXT, '' ), 'align' => get_option( self::OPT_TITLE_ALIGN, 'left' ), 'color' => get_option( self::OPT_TITLE_COLOR, '#ffffff' ) ],
                    'previewCss' => $frontend_css
                ]);
            }
        }
    }

    public function page_builder() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Permission denied' );
        $c_txt = get_option( self::OPT_GDPR_TEXT, 'I consent to having this site store my submitted information.' );
        $s_txt = get_option( self::OPT_SUBMIT_TEXT, 'Send' );
        ?>
        <div class="wrap gv-wrap gv-compact gv-forms-admin gv-split">
          <div class="gv-head" style="display: flex; justify-content: space-between; align-items: center;">
            <div class="gv-head-left"><h1>GV Forms — Builder</h1><span class="gv-badge">Forms</span></div>
            <div class="gv-head-actions"><span class="spinner" style="float:none;margin:0 8px;"></span><span id="gv-save-msg" style="vertical-align:middle; margin-right: 10px;"></span><button id="gv-save" type="button" class="button button-primary button-hero">Save changes</button></div>
          </div>
          <div class="gv-split-grid">
            <div class="gv-editor">
              <div class="gv-card" style="margin-bottom:12px">
                <h2>Global styling</h2>
                <div class="gv-row"><label for="gv-label-color" class="gv-lbl">Label color</label><input id="gv-label-color" type="text" value="<?php echo esc_attr(get_option(self::OPT_LABEL_COLOR, '#ffffff')); ?>"></div>
                <div class="gv-row"><label for="gv-bg-preset" class="gv-lbl">Background preset</label><?php $bg_preset = get_option(self::OPT_BG_PRESET, 'none'); ?><select id="gv-bg-preset" style="min-width:180px"><?php $presets = ['none'=>'None','teal'=>'Teal ocean','purple'=>'Purple fade','sunset'=>'Sunset','mint'=>'Mint','steel'=>'Steel']; foreach($presets as $k=>$label){ echo '<option value="'.esc_attr($k).'" '.selected($bg_preset,$k,false).'>'.esc_html($label).'</option>'; } ?></select></div>
                <div class="gv-row"><label for="gv-bg-color" class="gv-lbl">Solid Color</label><input id="gv-bg-color" type="text" value="<?php echo esc_attr(get_option(self::OPT_BG_COLOR, '#000000')); ?>"></div>
                <div class="gv-row"><label for="gv-bg-opacity" class="gv-lbl">Opacity</label><?php $bg_op = (int) get_option(self::OPT_BG_OPACITY, 75); ?><input id="gv-bg-opacity" type="range" min="0" max="100" step="1" value="<?php echo esc_attr($bg_op); ?>"><span id="gv-bg-opacity-val"><?php echo esc_html($bg_op); ?>%</span></div>
                <div class="gv-row"><label for="gv-glass-blur" class="gv-lbl">Blur strength</label><input id="gv-glass-blur" type="range" min="0" max="30" step="1" value="<?php echo esc_attr(get_option(self::OPT_GLASS_BLUR, '20')); ?>"><span id="gv-glass-blur-val"><?php echo esc_html(get_option(self::OPT_GLASS_BLUR, '20')); ?>px</span></div>
                <div class="gv-row"><label for="gv-padding" class="gv-lbl">Padding</label><input id="gv-padding" type="number" step="0.1" value="<?php echo esc_attr(get_option(self::OPT_PADDING, '2.5')); ?>" style="width:70px"> rem</div>
                <div class="gv-row"><label for="gv-border-radius" class="gv-lbl">Radius</label><input id="gv-border-radius" type="number" value="<?php echo esc_attr(get_option(self::OPT_BORDER_RADIUS, '16')); ?>" style="width:70px"> px</div>
                <div class="gv-row"><label for="gv-border-width" class="gv-lbl">Border</label><input id="gv-border-width" type="number" min="0" max="10" step="0.5" value="<?php echo esc_attr(get_option(self::OPT_BORDER_WIDTH, '1')); ?>" style="width:70px"> px <select id="gv-border-style"><?php foreach (['solid','dashed','dotted','double'] as $bs) { echo '<option value="'.esc_attr($bs).'" '.selected(get_option(self::OPT_BORDER_STYLE,'solid'),$bs,false).'>'.esc_html(ucfirst($bs)).'</option>'; } ?></select></div>
                <div class="gv-row"><label for="gv-border-color" class="gv-lbl">Border color</label><input id="gv-border-color" type="text" value="<?php echo esc_attr(get_option(self::OPT_BORDER_COLOR, '#22293d')); ?>"></div>
                <div class="gv-row"><label for="gv-shadow-toggle" class="gv-lbl">3D shadow</label><label><input id="gv-shadow-toggle" type="checkbox" value="1" <?php checked(get_option(self::OPT_SHADOW, '1')); ?>> Enable shadow</label></div>
                <div class="gv-row"><label for="gv-btn-preset" class="gv-lbl">Button style</label><?php $btn_preset = get_option(self::OPT_BTN_PRESET, 'none'); ?><select id="gv-btn-preset" style="min-width:180px"><?php foreach($presets as $k=>$label){ echo '<option value="'.esc_attr($k).'" '.selected($btn_preset,$k,false).'>'.esc_html($label).'</option>'; } ?></select></div>
                <div class="gv-row"><label for="gv-btn-color" class="gv-lbl">Button color</label><input id="gv-btn-color" type="text" value="<?php echo esc_attr(get_option(self::OPT_BTN_COLOR, '#1e88ff')); ?>"></div>
                <div class="gv-form-title-controls" style="margin-top:16px; border-top:1px dashed #444; padding-top:12px;">
                  <label for="gv-title-text" class="gv-lbl">Form title</label><input id="gv-title-text" type="text" placeholder="Form title (optional)" value="<?php echo esc_attr(get_option(self::OPT_TITLE_TEXT, '')); ?>" class="regular-text">
                  <div class="button-group"><button type="button" class="button gv-align <?php echo get_option(self::OPT_TITLE_ALIGN,'left')==='left'?'button-primary':''; ?>" data-align="left">L</button><button type="button" class="button gv-align <?php echo get_option(self::OPT_TITLE_ALIGN,'center')==='center'?'button-primary':''; ?>" data-align="center">C</button><button type="button" class="button gv-align <?php echo get_option(self::OPT_TITLE_ALIGN,'right')==='right'?'button-primary':''; ?>" data-align="right">R</button></div>
                  <input id="gv-title-align" type="hidden" value="<?php echo esc_attr(get_option(self::OPT_TITLE_ALIGN,'left')); ?>">
                  <div style="margin-top:5px;"><label for="gv-title-color" class="gv-lbl">Title color</label><input id="gv-title-color" type="text" value="<?php echo esc_attr(get_option(self::OPT_TITLE_COLOR,'#ffffff')); ?>"></div>
                </div>
              </div>
              <div class="gv-card">
                <h2>Localization</h2>
                <div class="gv-row"><label for="gv-consent-text" class="gv-lbl">Consent text</label><input id="gv-consent-text" type="text" class="regular-text" value="<?php echo esc_attr($c_txt); ?>"></div>
                <div class="gv-row"><label for="gv-submit-text" class="gv-lbl">Button text</label><input id="gv-submit-text" type="text" class="regular-text" value="<?php echo esc_attr($s_txt); ?>"></div>
              </div>
              <div class="gv-card"><h2>Fields</h2><div id="gv-field-list" class="gv-field-list"></div><p class="submit"><button id="gv-add" type="button" class="button">Add field</button></p></div>
              <div class="gv-card gv-card-embed">
                <h2>Embed</h2>
                <div class="gv-code-row"><label>Shortcode</label><input id="gv-sc" class="gv-code" type="text" readonly value="[gv_contact_form]"></div>
                <div class="gv-code-row"><label>Booking</label><input class="gv-code" type="text" readonly value="[gv_booking_form]"></div>
                <div class="gv-code-row"><label>PHP</label><input id="gv-php" class="gv-code" type="text" readonly value="<?php echo esc_attr("<?php echo do_shortcode('[gv_contact_form]'); ?>"); ?>"></div>
                <div class="gv-code-actions"><a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( add_query_arg('gv-preview','1', home_url('/')) ); ?>">Open Full Page Preview</a></div>
              </div>
            </div>
            <aside class="gv-preview"><div class="gv-preview-sticky"><div class="gv-card"><h2>Live preview</h2><p><label for="gv-preview-backdrop">Preview background </label><select id="gv-preview-backdrop"><option value="grid">Grid</option><option value="gradient">Gradient</option><option value="scene">Scene</option><option value="site">Black</option></select></p><iframe id="gv-live-frame" style="width:100%; min-height:550px; border:none;" scrolling="no"></iframe></div></div></aside>
          </div>
        </div>
        <?php
    }

    /* ---------------------------------------------------------
     * 4. AJAX SAVING & PREVIEW
     * --------------------------------------------------------- */
    public function ajax_save_fields() {
        $post = wp_unslash( $_POST );
        if ( ! current_user_can('manage_options') ) wp_send_json_error('forbidden', 403);
        if ( empty($post['nonce']) || ! wp_verify_nonce( sanitize_text_field($post['nonce']), 'gv_forms_admin' ) ) wp_send_json_error('bad nonce', 403);

        $arr = json_decode($post['fields'] ?? '[]', true); $clean = [];
        if (is_array($arr)) {
            foreach ($arr as $f) { if ( ! is_array( $f ) || sanitize_key( $f['slug'] ?? '' ) === '' || in_array( sanitize_key( $f['slug'] ), [ 'action', 'hp', 'consent', 'gv_t', 'gv_nonce', 'recaptcha_token', 'slot', '_page', '_ref' ], true ) ) continue; $clean[] = [ 'label' => sanitize_text_field($f['label'] ?? ''), 'slug' => sanitize_key($f['slug'] ?? ''), 'type' => in_array($f['type'] ?? '', ['text','email','tel','textarea'], true) ? $f['type'] : 'text', 'required' => !empty($f['required']) ? 1 : 0, 'placeholder' => sanitize_text_field($f['placeholder'] ?? ''), ]; }
        }

        $data = [
            self::OPT_FIELDS => $clean, self::OPT_LABEL_COLOR => sanitize_hex_color($post['label_color'] ?? '#ffffff'), self::OPT_TITLE_TEXT => sanitize_text_field($post['title_text'] ?? ''), self::OPT_TITLE_ALIGN => in_array($post['title_align'] ?? '', ['left','center','right'], true) ? $post['title_align'] : 'left', self::OPT_TITLE_COLOR => sanitize_hex_color($post['title_color'] ?? '#ffffff'), self::OPT_BG_COLOR => sanitize_hex_color($post['bg_color'] ?? '#000000'), self::OPT_BG_OPACITY => absint($post['bg_opacity'] ?? 75), self::OPT_GLASS_BLUR => absint($post['glass_blur'] ?? 20), self::OPT_PADDING => (string) max(0, min(6, (float) ($post['padding'] ?? 2.5))), self::OPT_BORDER_RADIUS => absint($post['border_radius'] ?? 16), self::OPT_SHADOW => !empty($post['shadow']) ? '1' : '0', self::OPT_BG_PRESET => $this->preset($post['bg_preset'] ?? 'none'), self::OPT_BTN_PRESET => $this->preset($post['btn_preset'] ?? 'none'), self::OPT_BTN_COLOR => sanitize_hex_color($post['btn_color'] ?? '#1e88ff'), self::OPT_GDPR_TEXT => sanitize_text_field($post['consent_text'] ?? ''), self::OPT_SUBMIT_TEXT => sanitize_text_field($post['submit_text'] ?? ''),
            self::OPT_BORDER_WIDTH => max(0, min(10, floatval($post['border_width'] ?? 1))), self::OPT_BORDER_STYLE => in_array($post['border_style'] ?? '', ['solid','dashed','dotted','double'], true) ? $post['border_style'] : 'solid', self::OPT_BORDER_COLOR => sanitize_hex_color($post['border_color'] ?? '#22293d'),
        ];

        if ( isset($post['preview_only']) ) {
            $p_data = [ 'fields' => $clean, 'title_text' => $data[self::OPT_TITLE_TEXT], 'title_align' => $data[self::OPT_TITLE_ALIGN], 'title_color' => $data[self::OPT_TITLE_COLOR], 'label_color' => $data[self::OPT_LABEL_COLOR], 'bg_color' => $data[self::OPT_BG_COLOR], 'bg_opacity' => $data[self::OPT_BG_OPACITY], 'glass_blur' => $data[self::OPT_GLASS_BLUR], 'border_width' => $data[self::OPT_BORDER_WIDTH], 'border_style' => $data[self::OPT_BORDER_STYLE], 'border_color' => $data[self::OPT_BORDER_COLOR], 'padding' => $data[self::OPT_PADDING], 'border_radius' => $data[self::OPT_BORDER_RADIUS], 'shadow' => $data[self::OPT_SHADOW], 'btn_color' => $data[self::OPT_BTN_COLOR], 'bg_preset' => $data[self::OPT_BG_PRESET], 'btn_preset' => $data[self::OPT_BTN_PRESET], 'gdpr_text' => $data[self::OPT_GDPR_TEXT], 'submit_text' => $data[self::OPT_SUBMIT_TEXT], ];
            wp_send_json_success([ 'html' => $this->render_preview_markup($p_data) ]);
        }

        foreach($data as $key => $val) { update_option($key, $val); }
        wp_send_json_success(['ok' => 1]);
    }

    private function preset( $key ) {
        return in_array( $key, [ 'none', 'teal', 'purple', 'sunset', 'mint', 'steel' ], true ) ? $key : 'none';
    }

    public function ajax_preview_reload() { check_ajax_referer( 'gv_forms_admin', 'nonce' ); if ( ! current_user_can( 'manage_options' ) ) wp_die(); echo $this->render_preview_markup(); wp_die(); }

    /* ---------------------------------------------------------
     * 5. HELPER: PREVIEW RENDERER
     * --------------------------------------------------------- */
    public function render_preview_markup( $data = null ) {
        $defaults = [ 'fields' => $this->get_fields(), 'title_text' => get_option(self::OPT_TITLE_TEXT), 'title_align' => get_option(self::OPT_TITLE_ALIGN), 'title_color' => get_option(self::OPT_TITLE_COLOR), 'label_color' => get_option(self::OPT_LABEL_COLOR), 'bg_color' => get_option(self::OPT_BG_COLOR), 'bg_opacity' => get_option(self::OPT_BG_OPACITY), 'glass_blur' => get_option(self::OPT_GLASS_BLUR), 'border_width' => get_option(self::OPT_BORDER_WIDTH), 'border_style' => get_option(self::OPT_BORDER_STYLE), 'border_color' => get_option(self::OPT_BORDER_COLOR), 'padding' => get_option(self::OPT_PADDING), 'border_radius' => get_option(self::OPT_BORDER_RADIUS), 'shadow' => get_option(self::OPT_SHADOW), 'btn_color' => get_option(self::OPT_BTN_COLOR), 'bg_preset' => get_option(self::OPT_BG_PRESET), 'btn_preset' => get_option(self::OPT_BTN_PRESET), 'gdpr_text' => get_option(self::OPT_GDPR_TEXT), 'submit_text' => get_option(self::OPT_SUBMIT_TEXT) ];
        $p = $data ? array_merge($defaults, $data) : $defaults;

        $alpha = max(0, min(100, (int)$p['bg_opacity'])) / 100.0;
        $bg_css = ($p['bg_preset'] && $p['bg_preset'] !== 'none') ? $this->gradient_css($p['bg_preset'], $alpha, 'bg') : $this->hex_to_rgba($p['bg_color'], $alpha);
        
        $btn_is_grad = ($p['btn_preset'] && $p['btn_preset'] !== 'none');
        $btn_bg_css  = $btn_is_grad ? $this->gradient_css($p['btn_preset'], 1.0, 'btn') : $p['btn_color'];

        $border_css = (float)$p['border_width'] > 0 ? sprintf('%spx %s %s', $p['border_width'], $p['border_style'], $p['border_color']) : 'none';
        $shadow_css = !empty($p['shadow']) ? '0 24px 166px 0 rgb(0 20 60 / 55%), 0 2px 4px 0 rgba(0,0,0,.05)' : 'none';

        ob_start(); ?>
        <style>
            .gv-form label { color: <?php echo esc_attr($p['label_color']); ?> !important; }
            .gv-form-title { margin: 0 0 1rem; font-size: 1.5rem; line-height: 1.2; font-weight: 600; }
            .gv-form { background: <?php echo esc_attr( $bg_css ); ?> !important; backdrop-filter: blur(<?php echo intval($p['glass_blur']); ?>px) saturate(1.2); padding: <?php echo esc_attr($p['padding']); ?>rem; border-radius: <?php echo esc_attr($p['border_radius']); ?>px; border: <?php echo esc_attr($border_css); ?>; box-shadow: <?php echo esc_attr($shadow_css); ?>; margin-bottom: 2em; }
            
            /* PATTERN FIX: Force override of background-image for button templates */
            .gv-form button[type=submit].gv-submit-btn {
                display: inline-block; padding: .75rem 1.25rem; border: 0; border-radius: 12px; font-weight: 600; color: #fff; cursor: pointer;
                background-image: none !important;
                <?php if ($btn_is_grad): ?>
                    background: <?php echo esc_attr( $btn_bg_css ); ?> !important;
                <?php else: ?>
                    background-color: <?php echo esc_attr($p['btn_color']); ?> !important;
                <?php endif; ?>
            }
            .gv-form .gv-consent { display: flex; gap: 0.75rem; margin-top: 0.5rem; }
        </style>
        <form class="gv-form" onsubmit="return false">
            <?php if (!empty($p['title_text'])): ?><h3 class="gv-form-title" style="text-align:<?php echo esc_attr($p['title_align']); ?>; color:<?php echo esc_attr($p['title_color']); ?>"><?php echo esc_html($p['title_text']); ?></h3><?php endif; ?>
            <?php foreach ($p['fields'] as $f): $type = in_array($f['type'], ['text','email','tel','textarea'], true) ? $f['type'] : 'text'; ?>
                <label><?php echo esc_html($f['label']); ?> <?php if ($type === 'textarea'): ?><textarea placeholder="<?php echo esc_attr($f['placeholder']); ?>"></textarea><?php else: ?><input type="text" placeholder="<?php echo esc_attr($f['placeholder']); ?>"><?php endif; ?></label>
            <?php endforeach; ?>
            <?php if (!empty($p['gdpr_text'])): ?><label class="gv-consent"><input type="checkbox"> <span><?php echo esc_html($p['gdpr_text']); ?></span></label><?php endif; ?>
            <button type="submit" class="gv-submit-btn"><?php echo esc_html($p['submit_text']); ?></button>
        </form>
        <?php return ob_get_clean();
    }

    /* --- Utilities --- */
    public function hex_to_rgba($hex, $alpha = 1.0) {
        $hex = ltrim((string)$hex, '#');
        if (strlen($hex) === 3) { $r = hexdec($hex[0].$hex[0]); $g = hexdec($hex[1].$hex[1]); $b = hexdec($hex[2].$hex[2]); }
        else { $r = hexdec(substr($hex,0,2)); $g = hexdec(substr($hex,2,2)); $b = hexdec(substr($hex,4,2)); }
        return "rgba($r,$g,$b,$alpha)";
    }

    public function gradient_css($key, $alpha = 1.0, $context = 'bg') {
        $c = function($hex) use ($alpha, $context) { return $this->hex_to_rgba($hex, ($context === 'bg' ? $alpha : 1.0)); };
        switch ($key) {
            case 'teal':   return "linear-gradient(135deg, {$c('#0ea5e9')} 0%, {$c('#22d3ee')} 50%, {$c('#14b8a6')} 100%)";
            case 'purple': return "linear-gradient(135deg, {$c('#7c3aed')} 0%, {$c('#a855f7')} 50%, {$c('#ec4899')} 100%)";
            case 'sunset': return "linear-gradient(135deg, {$c('#f97316')} 0%, {$c('#ef4444')} 50%, {$c('#dc2626')} 100%)";
            case 'mint':   return "linear-gradient(135deg, {$c('#22c55e')} 0%, {$c('#10b981')} 50%, {$c('#06b6d4')} 100%)";
            case 'steel':  return "linear-gradient(135deg, {$c('#1f2937')} 0%, {$c('#334155')} 50%, {$c('#475569')} 100%)";
            default:       return ($context === 'btn') ? 'none' : "rgba(0,0,0,$alpha)";
        }
    }

    private function export_file($type) {
        $id = absint( $_GET['post_id'] ?? 0 );
        if ( !$id || !current_user_can('edit_post', $id) ) wp_die('Denied');
        $p = get_post($id); if (!$p) wp_die('Not found');
        header('Content-Type: application/' . ($type === 'json' ? 'json' : 'octet-stream'));
        header("Content-Disposition: attachment; filename=\"gv-message-$id.$type\"");
        if ($type === 'json') {
            $meta = get_post_meta($p->ID);
            unset($meta['_gv_booking_token'], $meta['_edit_lock'], $meta['_edit_last']);
            echo wp_json_encode([ 'id' => $id, 'date' => $p->post_date, 'content' => $p->post_content, 'meta' => $meta ], JSON_PRETTY_PRINT);
        } else {
            $from = sanitize_email( get_post_meta( $id, 'email', true ) );
            echo 'Subject: ' . str_replace( ["\r", "\n"], ' ', $p->post_title ) . "\r\n";
            echo 'Date: ' . get_post_time( 'r', true, $p ) . "\r\n";
            if ( $from ) echo 'From: ' . $from . "\r\n";
            echo "Content-Type: text/plain; charset=utf-8\r\n\r\n" . $p->post_content;
        }
        exit;
    }

    public function export_eml() { check_admin_referer('gv_msg_export_eml_'.absint($_GET['post_id'] ?? 0)); $this->export_file('eml'); }
    public function export_json() { check_admin_referer('gv_msg_copy_json_'.absint($_GET['post_id'] ?? 0)); $this->export_file('json'); }
    public function maybe_activation_redirect() { if ( get_transient( '_gv_forms_activation' ) ) { delete_transient( '_gv_forms_activation' ); if ( ! isset( $_GET['activate-multi'] ) ) { wp_safe_redirect( admin_url( 'admin.php?page=gvforms' ) ); exit; } } }
    public function get_fields() { $stored = get_option( self::OPT_FIELDS, [] ); if ( empty( $stored ) || ! is_array( $stored ) ) { return [ [ 'label' => 'Name', 'slug' => 'name', 'type' => 'text', 'required' => 1 ], [ 'label' => 'Email', 'slug' => 'email', 'type' => 'email', 'required' => 1 ], [ 'label' => 'Message', 'slug' => 'message', 'type' => 'textarea', 'required' => 1 ] ]; } return $stored; }
}