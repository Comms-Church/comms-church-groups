<?php
/**
 * CCGRP_OAuth — "Connect to Planning Center".
 *
 * Planning Center's developer terms require OAuth, not Personal Access Tokens, for
 * anything used by more than one church.
 *
 * Planning Center only sends approvals to addresses registered in advance, so they go
 * to a page on comms.church (/pco-connect/), which hands them to this site. The
 * connection itself is made and renewed from here: this is a "public" OAuth app with
 * PKCE, so there is no shared secret, and tokens never leave this site.
 *
 * PCO Registrations, PCO Groups and Church Links each carry a copy of this class,
 * written from one template (shared/pco-oauth in the suite folder). Change the template
 * and rerun make-oauth.py rather than editing a copy. PCO Events Sync has its own version.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CCGRP_OAuth {

    const OPTION   = 'ccgrp_oauth';
    const BASE     = 'https://api.planningcenteronline.com/oauth';
    const PAGE     = 'ccgrp-settings';
    const PRODUCT  = 'Groups';
    const SCOPE    = 'openid groups'; // openid: who connected, and for which church
    const PROBE    = 'https://api.planningcenteronline.com/groups/v2/groups?per_page=1'; // proves the person can open PRODUCT

    /** The Comms.Church app at Planning Center. Also needed by uninstall(), when nothing has run init(). */
    private static function app() {
        // The Comms.Church app at Planning Center. The ID isn't a secret. Both can be set in
        // wp-config.php for testing; an empty ID hides "Connect to Planning Center".
        if ( ! defined( 'CCGRP_OAUTH_CLIENT_ID' ) )    define( 'CCGRP_OAUTH_CLIENT_ID', '28de647b8922b3b0bc671c0935ffbe8c7e6c78a46bf2b686bfb30f4aadd91733' );
        if ( ! defined( 'CCGRP_OAUTH_REDIRECT_URI' ) ) define( 'CCGRP_OAUTH_REDIRECT_URI', 'https://comms.church/pco-connect/' );
    }

    public static function init() {
        self::app();
        add_action( 'admin_post_ccgrp_oauth_start',      array( __CLASS__, 'start' ) );
        add_action( 'admin_post_ccgrp_oauth_return',     array( __CLASS__, 'finish' ) );
        add_action( 'admin_post_ccgrp_oauth_disconnect', array( __CLASS__, 'disconnect' ) );
        add_action( 'admin_notices',                      array( __CLASS__, 'notices' ) );
    }

    // ---- State --------------------------------------------------------------

    public static function client_id() {
        return (string) apply_filters( 'ccgrp_oauth_client_id', CCGRP_OAUTH_CLIENT_ID );
    }

    private static function redirect_uri() {
        return (string) apply_filters( 'ccgrp_oauth_redirect_uri', CCGRP_OAUTH_REDIRECT_URI );
    }

    /** 'none' (never connected), 'connected', or 'lost' (needs someone to reconnect). */
    public static function status() {
        if ( ! get_option( self::OPTION ) ) return 'none';
        $c = self::load();
        return $c && empty( $c['lost'] ) && ! self::moved( $c ) ? 'connected' : 'lost';
    }

    /** This site's address, ignoring http or https and www. */
    private static function site() {
        $u = wp_parse_url( (string) get_option( 'home' ) );
        return preg_replace( '/^www\./', '', strtolower( $u['host'] ?? '' ) ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . rtrim( $u['path'] ?? '', '/' );
    }

    /**
     * Was this connection made at another address? Then this site is probably a copy (staging,
     * say), and using, renewing or canceling the connection could cut off the original.
     */
    private static function moved( $c ) {
        return ! empty( $c['site'] ) && $c['site'] !== self::site();
    }

    /** Pasted tokens: the only way in until Connect is available, then just for sites still on one. */
    public static function show_token_fields( $has_token ) {
        return 'none' === self::status() && ( $has_token || '' === self::client_id() );
    }

    private static function action_url( $action ) {
        return wp_nonce_url( admin_url( 'admin-post.php?action=ccgrp_oauth_' . $action ), 'ccgrp_oauth_' . $action );
    }

    // ---- Storage, encrypted at rest as the developer terms require ----------

    private static function key() {
        return hash( 'sha256', self::OPTION . wp_salt( 'auth' ), true );
    }

    private static function load() {
        $raw = base64_decode( (string) get_option( self::OPTION, '' ), true );
        $len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ( ! $raw || strlen( $raw ) <= $len ) return null;
        $json = sodium_crypto_secretbox_open( substr( $raw, $len ), substr( $raw, 0, $len ), self::key() );
        $data = false === $json ? null : json_decode( $json, true );
        return is_array( $data ) ? $data : null;
    }

    private static function save( $data ) {
        $data['site'] = self::site();
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $box   = sodium_crypto_secretbox( wp_json_encode( $data ), $nonce, self::key() );
        update_option( self::OPTION, base64_encode( $nonce . $box ), false );
    }

    // ---- Using the connection -----------------------------------------------

    /**
     * The Authorization header: this site's connection, or its pasted token until it connects.
     *
     * @return string|WP_Error
     */
    public static function authorization( $app_id, $secret, $renew = false ) {
        if ( 'none' === self::status() ) return 'Basic ' . base64_encode( $app_id . ':' . $secret );
        $token = self::access_token( $renew );
        return is_wp_error( $token ) ? $token : 'Bearer ' . $token;
    }

    /** Planning Center can end a token early; a new one may still work. */
    public static function can_retry( $code, $msg ) {
        return 401 === (int) $code && false === strpos( $msg, 'TRASH_PANDA' ) && 'connected' === self::status();
    }

    /** Planning Center's error, in plain words where we know them. */
    public static function explain( $msg ) {
        // Planning Center's code for "this person can't open that product".
        if ( false === strpos( $msg, 'TRASH_PANDA' ) ) return $msg;
        /* translators: %s: Planning Center product, such as "Groups" */
        return sprintf( __( 'The Planning Center account used here doesn\'t have access to %s. Give it access in Planning Center, or connect as someone who has it. (TRASH_PANDA)', 'comms-church-groups' ), self::PRODUCT );
    }

    /**
     * A working access token, renewed first if it's about to expire.
     *
     * @param bool $renew Renew even if it hasn't expired (Planning Center refused it).
     * @return string|WP_Error
     */
    public static function access_token( $renew = false ) {
        $c = self::load();
        if ( ! $c || ! empty( $c['lost'] ) || self::moved( $c ) ) return self::lost_error();
        if ( ! $renew && $c['expires'] > time() + 5 * MINUTE_IN_SECONDS ) return $c['access'];

        $new = self::request_token( array( 'grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'] ) );
        if ( ! is_wp_error( $new ) ) {
            self::save( array_merge( $c, $new ) );
            return $new['access'];
        }

        // Anything but a flat refusal (an outage, a rate limit) may work next time.
        $data = $new->get_error_data();
        if ( 'invalid_grant' !== ( $data['error'] ?? '' ) ) return $new;

        // Another request may be renewing it this moment, retiring ours. Let it finish.
        sleep( 2 );
        wp_cache_delete( self::OPTION, 'options' );
        $now = self::load();
        if ( $now && empty( $now['lost'] ) && $now['refresh'] !== $c['refresh'] ) return $now['access'];

        self::save( array( 'lost' => true ) );
        return self::lost_error();
    }

    private static function lost_error() {
        return new WP_Error( 'ccgrp_oauth_lost', __( 'Planning Center is disconnected. Reconnect it under Settings → PCO Groups.', 'comms-church-groups' ) );
    }

    /** @return array|WP_Error access, refresh, expires. */
    private static function request_token( $params ) {
        $response = wp_remote_post( self::BASE . '/token', array(
            'headers' => array( 'Accept' => 'application/json' ),
            'body'    => $params + array( 'client_id' => self::client_id() ),
            'timeout' => 20,
        ) );
        if ( is_wp_error( $response ) ) return $response;

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body['access_token'] ) || empty( $body['refresh_token'] ) ) {
            return new WP_Error(
                'ccgrp_oauth_failed',
                /* translators: %s: error code */
                sprintf( __( 'Planning Center didn\'t complete the connection (%s). Please try again.', 'comms-church-groups' ), $body['error'] ?? 'HTTP ' . wp_remote_retrieve_response_code( $response ) ),
                array( 'error' => $body['error'] ?? '' )
            );
        }
        return array(
            'access'  => $body['access_token'],
            'refresh' => $body['refresh_token'],
            'expires' => time() + (int) ( $body['expires_in'] ?? 0 ),
        );
    }

    // ---- Connecting ---------------------------------------------------------

    private static function b64url( $bytes ) {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }

    // Named so the plugin's cache clearing (ccgrp*) leaves it alone while someone is
    // over at Planning Center approving.
    private static function pending_key() {
        return 'pcooauth_ccgrp_' . get_current_user_id();
    }

    private static function authorize_request( $action = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'You can\'t manage this connection.', 'comms-church-groups' ), 403 );
        if ( $action ) check_admin_referer( 'ccgrp_oauth_' . $action );
    }

    private static function done( $type, $msg ) {
        set_transient( 'ccgrp_oauth_notice', array( 'type' => $type, 'msg' => $msg ), 60 );
        wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
        exit;
    }

    public static function start() {
        self::authorize_request( 'start' );

        $verifier = self::b64url( random_bytes( 48 ) );
        $nonce    = self::b64url( random_bytes( 24 ) );
        set_transient( self::pending_key(), array( 'verifier' => $verifier, 'nonce' => $nonce ), 15 * MINUTE_IN_SECONDS );

        wp_redirect( self::BASE . '/authorize?' . http_build_query( array(
            'client_id'             => self::client_id(),
            'redirect_uri'          => self::redirect_uri(),
            'response_type'         => 'code',
            'scope'                 => self::SCOPE,
            'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
            // comms.church reads this to know which site to hand the approval to.
            'state'                 => self::b64url( wp_json_encode( array(
                'r' => admin_url( 'admin-post.php?action=ccgrp_oauth_return' ),
                'n' => $nonce,
            ), JSON_UNESCAPED_SLASHES ) ),
        ) ) );
        exit;
    }

    public static function finish() {
        self::authorize_request(); // Arrives from comms.church, so the nonce below stands in for WordPress's.

        $pending = get_transient( self::pending_key() );
        $nonce   = isset( $_GET['n'] ) && is_string( $_GET['n'] ) ? $_GET['n'] : '';
        if ( ! is_array( $pending ) || ! hash_equals( $pending['nonce'], $nonce ) ) {
            self::done( 'warning', __( 'That connection attempt expired. Click Connect to Planning Center to try again.', 'comms-church-groups' ) );
        }
        delete_transient( self::pending_key() );

        $code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wp_unslash( $_GET['code'] ) : '';
        if ( '' === $code ) {
            self::done( 'warning', __( 'Planning Center wasn\'t connected.', 'comms-church-groups' ) );
        }

        $token = self::request_token( array(
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'code_verifier' => $pending['verifier'],
            'redirect_uri'  => self::redirect_uri(),
        ) );
        if ( is_wp_error( $token ) ) self::done( 'warning', $token->get_error_message() );

        // Whatever already works stays in place unless this person can open the product.
        $probe = self::fetch( self::PROBE, $token['access'] );
        if ( is_wp_error( $probe ) ) {
            self::revoke( $token['refresh'] );
            self::done( 'warning', __( 'Not connected.', 'comms-church-groups' ) . ' ' . $probe->get_error_message() );
        }

        $who = self::fetch( self::BASE . '/userinfo', $token['access'] );
        $who = is_wp_error( $who ) ? array() : $who;
        self::save( $token + array(
            'name' => sanitize_text_field( $who['name'] ?? '' ),
            'org'  => sanitize_text_field( $who['organization_name'] ?? '' ),
        ) );
        do_action( 'ccgrp_oauth_changed', 'connected' );
        self::done( 'success', __( 'Planning Center is connected.', 'comms-church-groups' ) );
    }

    private static function fetch( $url, $access ) {
        $response = wp_remote_get( $url, array( 'headers' => array( 'Authorization' => 'Bearer ' . $access ), 'timeout' => 20 ) );
        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( 200 === $code && is_array( $body ) ) return $body;
        return new WP_Error( 'ccgrp_oauth_failed', self::explain( $body['errors'][0]['detail'] ?? 'HTTP ' . $code ) );
    }

    private static function revoke( $refresh ) {
        wp_remote_post( self::BASE . '/revoke', array(
            'body' => array( 'token' => $refresh, 'token_type_hint' => 'refresh_token', 'client_id' => self::client_id() ),
        ) );
    }

    /** Cancel this site's access at Planning Center and forget it. A copy only forgets. */
    private static function remove() {
        $c = self::load();
        if ( ! empty( $c['refresh'] ) && ! self::moved( $c ) ) self::revoke( $c['refresh'] );
        delete_option( self::OPTION );
    }

    /** For uninstall.php. */
    public static function uninstall() {
        self::app();
        self::remove();
    }

    public static function disconnect() {
        self::authorize_request( 'disconnect' );
        self::remove();
        do_action( 'ccgrp_oauth_changed', 'disconnected' );
        self::done( 'success', __( 'Planning Center is disconnected.', 'comms-church-groups' ) );
    }

    // ---- On screen ----------------------------------------------------------

    public static function notices() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $notice = get_transient( 'ccgrp_oauth_notice' );
        if ( $notice ) {
            delete_transient( 'ccgrp_oauth_notice' );
            echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
        }

        if ( 'lost' === self::status() ) {
            printf(
                '<div class="notice notice-error ccgrp-oauth-lost"><p>%s <a href="%s">%s</a></p></div>',
                self::moved( (array) self::load() )
                    ? esc_html__( 'This site has a new address or is a copy of another one, so it isn\'t using the Planning Center connection it came with. The original site isn\'t affected.', 'comms-church-groups' )
                    : esc_html__( 'Planning Center is disconnected, so groups on your site have stopped updating.', 'comms-church-groups' ),
                esc_url( self::action_url( 'start' ) ),
                esc_html__( 'Reconnect', 'comms-church-groups' )
            );
        }
    }

    /** The connection box on the settings page. $has_token: the site still uses a pasted one. */
    public static function card( $has_token ) {
        $status = self::status();
        if ( 'none' === $status && '' === self::client_id() ) return;
        ?>
        <div class="ccgrp-connection">
        <?php if ( 'connected' === $status ) : $c = self::load(); ?>
            <p><?php
            if ( ! empty( $c['org'] ) && ! empty( $c['name'] ) ) {
                /* translators: 1: church name, 2: person's name */
                printf( esc_html__( 'Connected to %1$s by %2$s.', 'comms-church-groups' ), '<strong>' . esc_html( $c['org'] ) . '</strong>', esc_html( $c['name'] ) );
            } else {
                esc_html_e( 'Connected.', 'comms-church-groups' );
            }
            ?></p>
            <p class="description"><?php esc_html_e( 'This uses that person\'s access. If they leave or lose access in Planning Center, someone else will need to connect.', 'comms-church-groups' ); ?></p>
            <p><a class="button" href="<?php echo esc_url( self::action_url( 'disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'comms-church-groups' ); ?></a></p>
        <?php else : ?>
            <p><?php
            if ( 'none' === $status && $has_token ) {
                esc_html_e( 'This site still uses the Personal Access Token below. Planning Center now asks plugins to connect this way instead. Connecting replaces and removes the token.', 'comms-church-groups' );
            } else {
                /* translators: %s: Planning Center product, such as "Groups" */
                printf( esc_html__( 'Sign in as someone who can see your church\'s %s in Planning Center.', 'comms-church-groups' ), esc_html( self::PRODUCT ) );
            }
            ?></p>
            <p><a class="button button-primary" href="<?php echo esc_url( self::action_url( 'start' ) ); ?>"><?php
                'lost' === $status ? esc_html_e( 'Reconnect to Planning Center', 'comms-church-groups' ) : esc_html_e( 'Connect to Planning Center', 'comms-church-groups' );
            ?></a></p>
        <?php endif; ?>
        </div>
        <?php
    }
}
