<?php
/**
 * Bring-Your-Own Google Drive OAuth 2.0 handler for Simple WP Vault.
 *
 * Uses WordPress native HTTP API (no Composer/Google SDK bloat) and minimal
 * drive.file scope. Stores tokens inside swv_settings without exposing secrets
 * to front-end JavaScript or logs.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages Google Drive OAuth 2.0 authorization, token refresh, and folder verification.
 */
class SWV_GDrive_Auth {

	/**
	 * Minimal OAuth scope allowing access only to files created by this plugin.
	 *
	 * @var string
	 */
	const OAUTH_SCOPE = 'https://www.googleapis.com/auth/drive.file';

	/**
	 * Google OAuth 2.0 authorization endpoint.
	 *
	 * @var string
	 */
	const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';

	/**
	 * Google OAuth 2.0 token endpoint.
	 *
	 * @var string
	 */
	const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

	/**
	 * Google Drive API v3 base URL.
	 *
	 * @var string
	 */
	const DRIVE_API_BASE = 'https://www.googleapis.com/drive/v3';

	/**
	 * Google Drive API v3 upload base URL.
	 *
	 * @var string
	 */
	const DRIVE_UPLOAD_BASE = 'https://www.googleapis.com/upload/drive/v3';

	/**
	 * Short-lived transient key for OAuth CSRF state nonce.
	 *
	 * @var string
	 */
	const OAUTH_STATE_TRANSIENT = 'swv_gdrive_oauth_state';

	/**
	 * Short-lived transient key for post-redirect flash notice.
	 *
	 * @var string
	 */
	const FLASH_NOTICE_TRANSIENT = 'swv_gdrive_flash_notice';

	/**
	 * Masked placeholder shown when a client secret is already saved.
	 *
	 * @var string
	 */
	const SECRET_MASK = '••••••••••••';

	/**
	 * Register the admin_init hook for the standard OAuth redirect callback.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_init', array( $this, 'handle_oauth_callback' ) );
	}

	/**
	 * Return the exact Authorized Redirect URI to register in Google Cloud Console.
	 *
	 * @return string
	 */
	public static function get_redirect_uri() {
		return admin_url( 'admin.php?page=simple-wp-vault&tab=gdrive&swv_gdrive_callback=1' );
	}

	/**
	 * Check whether Google Drive credentials are saved.
	 *
	 * @return bool
	 */
	public static function has_credentials() {
		$settings = SWV_Activator::get_settings();
		return ! empty( $settings['gdrive_client_id'] ) && ! empty( $settings['gdrive_client_secret'] );
	}

	/**
	 * Check whether the site currently holds an active/refreshable Drive connection.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$settings = SWV_Activator::get_settings();

		if ( ! empty( $settings['gdrive_refresh_token'] ) ) {
			return true;
		}

		$expires_at = isset( $settings['gdrive_token_expires_at'] ) ? (int) $settings['gdrive_token_expires_at'] : 0;
		return ! empty( $settings['gdrive_access_token'] ) && $expires_at > time();
	}

	/**
	 * Return safe UI metadata without exposing client_secret or tokens.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_public_status() {
		$settings = SWV_Activator::get_settings();

		return array(
			'connected'       => self::is_connected(),
			'has_credentials' => self::has_credentials(),
			'has_secret'      => ! empty( $settings['gdrive_client_secret'] ),
			'client_id'       => isset( $settings['gdrive_client_id'] ) ? (string) $settings['gdrive_client_id'] : '',
			'folder_id'       => isset( $settings['gdrive_folder_id'] ) ? (string) $settings['gdrive_folder_id'] : '',
			'connected_email' => isset( $settings['gdrive_connected_email'] ) ? (string) $settings['gdrive_connected_email'] : '',
			'redirect_uri'    => self::get_redirect_uri(),
		);
	}

	/**
	 * Extract a clean Google Drive Folder ID even if a full Drive URL was pasted.
	 *
	 * @param string $raw Raw folder ID or URL.
	 * @return string
	 */
	public static function sanitize_folder_id( $raw ) {
		$value = trim( sanitize_text_field( (string) $raw ) );

		if ( preg_match( '#/folders/([a-zA-Z0-9_-]+)#', $value, $matches ) ) {
			return $matches[1];
		}

		return preg_replace( '/[^a-zA-Z0-9_-]/', '', $value );
	}

	/**
	 * Save BYO OAuth credentials and target Folder ID inside swv_settings.
	 *
	 * Keeps the existing client_secret if the submitted secret is blank or masked.
	 *
	 * @param string $client_id     Google OAuth Client ID.
	 * @param string $client_secret Google OAuth Client Secret (blank keeps existing).
	 * @param string $folder_id     Google Drive target Folder ID.
	 * @return array<string, mixed> Saved public status.
	 */
	public static function save_credentials( $client_id, $client_secret, $folder_id ) {
		$settings = get_option( SWV_Activator::OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings = array_merge( SWV_Activator::get_default_settings(), $settings );

		$settings['gdrive_client_id'] = trim( sanitize_text_field( (string) $client_id ) );
		$settings['gdrive_folder_id'] = self::sanitize_folder_id( $folder_id );

		$raw_secret = trim( (string) $client_secret );
		if ( '' !== $raw_secret && self::SECRET_MASK !== $raw_secret && false === strpos( $raw_secret, '•' ) ) {
			$settings['gdrive_client_secret'] = sanitize_text_field( $raw_secret );
		}

		update_option( SWV_Activator::OPTION_SETTINGS, $settings, false );
		SWV_Logger::log( 'Google Drive credentials/folder settings updated.', 'INFO' );

		return self::get_public_status();
	}

	/**
	 * Build the Google OAuth 2.0 consent URL with a CSRF state transient.
	 *
	 * @return string|false Consent URL or false when credentials are missing.
	 */
	public static function get_auth_url() {
		$settings = SWV_Activator::get_settings();
		if ( empty( $settings['gdrive_client_id'] ) || empty( $settings['gdrive_client_secret'] ) ) {
			return false;
		}

		try {
			$state = bin2hex( random_bytes( 24 ) );
		} catch ( Exception $e ) {
			$state = md5( uniqid( 'swv_oauth', true ) );
		}

		set_transient( self::OAUTH_STATE_TRANSIENT, $state, 600 );

		$params = array(
			'client_id'     => $settings['gdrive_client_id'],
			'redirect_uri'  => self::get_redirect_uri(),
			'response_type' => 'code',
			'scope'         => self::OAUTH_SCOPE,
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state,
		);

		return add_query_arg( $params, self::AUTH_ENDPOINT );
	}

	/**
	 * Handle the Google OAuth 2.0 callback cleanly on admin_init.
	 *
	 * @return void
	 */
	public function handle_oauth_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- State verified via OAUTH_STATE_TRANSIENT.
		if (
			! isset( $_GET['page'], $_GET['tab'], $_GET['swv_gdrive_callback'] ) ||
			'simple-wp-vault' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ||
			'gdrive' !== sanitize_key( wp_unslash( $_GET['tab'] ) ) ||
			'1' !== sanitize_text_field( wp_unslash( $_GET['swv_gdrive_callback'] ) )
		) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized OAuth callback.', 'simple-wp-vault' ), '', array( 'response' => 403 ) );
		}

		$redirect_back = add_query_arg(
			array(
				'page' => SWV_Admin::PAGE_SLUG,
				'tab'  => 'gdrive',
			),
			admin_url( 'admin.php' )
		);

		if ( isset( $_GET['error'] ) ) {
			$err = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			delete_transient( self::OAUTH_STATE_TRANSIENT );
			self::set_flash_notice(
				sprintf(
					/* translators: %s: Google OAuth error code */
					__( 'Google Drive authorization was declined or failed (%s).', 'simple-wp-vault' ),
					$err
				),
				'error'
			);
			SWV_Logger::log( 'Google Drive OAuth declined/failed: ' . $err, 'WARNING' );
			wp_safe_redirect( $redirect_back );
			exit;
		}

		$incoming_state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$saved_state    = get_transient( self::OAUTH_STATE_TRANSIENT );
		delete_transient( self::OAUTH_STATE_TRANSIENT );

		if ( empty( $saved_state ) || '' === $incoming_state || ! hash_equals( (string) $saved_state, $incoming_state ) ) {
			self::set_flash_notice( __( 'Invalid or expired OAuth state token. Please try connecting again.', 'simple-wp-vault' ), 'error' );
			SWV_Logger::log( 'Google Drive OAuth rejected: invalid CSRF state.', 'WARNING' );
			wp_safe_redirect( $redirect_back );
			exit;
		}

		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $code ) {
			self::set_flash_notice( __( 'Google did not return an authorization code.', 'simple-wp-vault' ), 'error' );
			wp_safe_redirect( $redirect_back );
			exit;
		}

		$result = self::exchange_code_for_tokens( $code );
		if ( ! empty( $result['success'] ) ) {
			self::set_flash_notice( $result['message'], 'success' );
		} else {
			self::set_flash_notice( $result['message'], 'error' );
		}

		wp_safe_redirect( $redirect_back );
		exit;
	}

	/**
	 * Exchange an authorization code for access and refresh tokens.
	 *
	 * @param string $code OAuth authorization code.
	 * @return array{success: bool, message: string}
	 */
	public static function exchange_code_for_tokens( $code ) {
		$settings = get_option( SWV_Activator::OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings = array_merge( SWV_Activator::get_default_settings(), $settings );

		if ( empty( $settings['gdrive_client_id'] ) || empty( $settings['gdrive_client_secret'] ) ) {
			return array(
				'success' => false,
				'message' => __( 'Save your Google Client ID and Client Secret before connecting.', 'simple-wp-vault' ),
			);
		}

		$response = wp_remote_post(
			self::TOKEN_ENDPOINT,
			array(
				'timeout' => 20,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $settings['gdrive_client_id'],
					'client_secret' => $settings['gdrive_client_secret'],
					'redirect_uri'  => self::get_redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			SWV_Logger::log( 'Google Drive token exchange failed: ' . $response->get_error_message(), 'ERROR' );
			return array(
				'success' => false,
				'message' => __( 'Could not reach Google OAuth servers: ', 'simple-wp-vault' ) . $response->get_error_message(),
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$body      = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $http_code || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err_desc = is_array( $body ) && ! empty( $body['error_description'] )
				? (string) $body['error_description']
				: ( is_array( $body ) && ! empty( $body['error'] ) ? (string) $body['error'] : 'HTTP ' . $http_code );
			SWV_Logger::log( 'Google Drive token exchange rejected: ' . $err_desc, 'ERROR' );
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %s: error detail */
					__( 'Google Drive token exchange failed: %s', 'simple-wp-vault' ),
					$err_desc
				),
			);
		}

		$expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;

		$settings['gdrive_access_token']     = (string) $body['access_token'];
		$settings['gdrive_token_expires_at'] = time() + max( 60, $expires_in - 60 );
		if ( ! empty( $body['refresh_token'] ) ) {
			$settings['gdrive_refresh_token'] = (string) $body['refresh_token'];
		}

		$email = self::fetch_account_email( $settings['gdrive_access_token'] );
		if ( '' !== $email ) {
			$settings['gdrive_connected_email'] = $email;
		}

		update_option( SWV_Activator::OPTION_SETTINGS, $settings, false );
		SWV_Logger::log(
			'' !== $email
				? sprintf( 'Google Drive connected successfully (%s).', $email )
				: 'Google Drive connected successfully.',
			'INFO'
		);

		return array(
			'success' => true,
			'message' => '' !== $email
				? sprintf(
					/* translators: %s: connected Google email */
					__( 'Connected to Google Drive as %s.', 'simple-wp-vault' ),
					$email
				)
				: __( 'Connected to Google Drive successfully.', 'simple-wp-vault' ),
		);
	}

	/**
	 * Return a valid OAuth access token, auto-refreshing via refresh_token if expired.
	 *
	 * @return string|WP_Error Access token string or WP_Error on failure.
	 */
	public static function get_valid_access_token() {
		$settings = get_option( SWV_Activator::OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings = array_merge( SWV_Activator::get_default_settings(), $settings );

		$access_token = isset( $settings['gdrive_access_token'] ) ? (string) $settings['gdrive_access_token'] : '';
		$expires_at   = isset( $settings['gdrive_token_expires_at'] ) ? (int) $settings['gdrive_token_expires_at'] : 0;

		if ( '' !== $access_token && $expires_at > ( time() + 60 ) ) {
			return $access_token;
		}

		$refresh_token = isset( $settings['gdrive_refresh_token'] ) ? (string) $settings['gdrive_refresh_token'] : '';
		if ( '' === $refresh_token || empty( $settings['gdrive_client_id'] ) || empty( $settings['gdrive_client_secret'] ) ) {
			return new WP_Error( 'swv_gdrive_not_connected', __( 'Google Drive is not connected. Please reconnect in the Google Drive tab.', 'simple-wp-vault' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_ENDPOINT,
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => $settings['gdrive_client_id'],
					'client_secret' => $settings['gdrive_client_secret'],
					'refresh_token' => $refresh_token,
					'grant_type'    => 'refresh_token',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			SWV_Logger::log( 'Google Drive token refresh failed: ' . $response->get_error_message(), 'ERROR' );
			return $response;
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$body      = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $http_code || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err_desc = is_array( $body ) && ! empty( $body['error_description'] )
				? (string) $body['error_description']
				: 'HTTP ' . $http_code;
			SWV_Logger::log( 'Google Drive token refresh rejected: ' . $err_desc, 'ERROR' );
			return new WP_Error( 'swv_gdrive_refresh_failed', __( 'Could not refresh Google Drive token: ', 'simple-wp-vault' ) . $err_desc );
		}

		$expires_in                          = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		$settings['gdrive_access_token']     = (string) $body['access_token'];
		$settings['gdrive_token_expires_at'] = time() + max( 60, $expires_in - 60 );
		update_option( SWV_Activator::OPTION_SETTINGS, $settings, false );

		return (string) $body['access_token'];
	}

	/**
	 * Verify access to the configured Google Drive target Folder ID.
	 *
	 * @param string $folder_id Optional folder ID override.
	 * @return array<string, mixed>
	 */
	public static function test_folder_access( $folder_id = '' ) {
		$settings = SWV_Activator::get_settings();
		$target   = '' !== $folder_id ? self::sanitize_folder_id( $folder_id ) : (string) $settings['gdrive_folder_id'];

		if ( '' === $target ) {
			return array(
				'success' => false,
				'message' => __( 'Please enter and save a Google Drive Folder ID first.', 'simple-wp-vault' ),
			);
		}

		$token = self::get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return array(
				'success' => false,
				'message' => $token->get_error_message(),
			);
		}

		$url = add_query_arg(
			array(
				'fields'            => 'id,name,mimeType',
				'supportsAllDrives' => 'true',
			),
			self::DRIVE_API_BASE . '/files/' . rawurlencode( $target )
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => __( 'Could not reach Google Drive API: ', 'simple-wp-vault' ) . $response->get_error_message(),
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$body      = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $http_code || ! is_array( $body ) || empty( $body['id'] ) ) {
			$err_msg = ( is_array( $body ) && isset( $body['error']['message'] ) )
				? (string) $body['error']['message']
				: 'HTTP ' . $http_code;
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %s: Drive API error message */
					__( 'Folder access check failed: %s', 'simple-wp-vault' ),
					$err_msg
				),
			);
		}

		$mime_type = isset( $body['mimeType'] ) ? (string) $body['mimeType'] : '';
		if ( 'application/vnd.google-apps.folder' !== $mime_type ) {
			return array(
				'success' => false,
				'message' => __( 'The specified Google Drive ID exists, but it is not a folder.', 'simple-wp-vault' ),
			);
		}

		$email       = self::fetch_account_email( $token );
		$folder_name = isset( $body['name'] ) ? (string) $body['name'] : $target;

		if ( '' !== $email && $email !== $settings['gdrive_connected_email'] ) {
			$raw_settings                           = get_option( SWV_Activator::OPTION_SETTINGS, array() );
			$raw_settings                           = is_array( $raw_settings ) ? $raw_settings : array();
			$raw_settings['gdrive_connected_email'] = $email;
			update_option( SWV_Activator::OPTION_SETTINGS, $raw_settings, false );
		}

		return array(
			'success'     => true,
			'folder_id'   => (string) $body['id'],
			'folder_name' => $folder_name,
			'email'       => '' !== $email ? $email : (string) $settings['gdrive_connected_email'],
			'message'     => sprintf(
				/* translators: %s: Google Drive folder name */
				__( 'Success! Connected and verified folder "%s".', 'simple-wp-vault' ),
				$folder_name
			),
		);
	}

	/**
	 * Clear stored OAuth tokens without deleting any files on Google Drive.
	 *
	 * @return void
	 */
	public static function disconnect() {
		$settings = get_option( SWV_Activator::OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings['gdrive_access_token']     = '';
		$settings['gdrive_refresh_token']    = '';
		$settings['gdrive_token_expires_at'] = 0;
		$settings['gdrive_connected_email']  = '';

		update_option( SWV_Activator::OPTION_SETTINGS, $settings, false );
		SWV_Logger::log( 'Google Drive disconnected. Remote backup files remain untouched.', 'INFO' );
	}

	/**
	 * Retrieve and clear the one-time OAuth flash notice.
	 *
	 * @return array{message: string, type: string}|null
	 */
	public static function consume_flash_notice() {
		$notice = get_transient( self::FLASH_NOTICE_TRANSIENT );
		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			delete_transient( self::FLASH_NOTICE_TRANSIENT );
			return $notice;
		}
		return null;
	}

	/**
	 * Fetch the connected user's email address from Drive about endpoint.
	 *
	 * @param string $access_token Valid bearer token.
	 * @return string Email address or empty string if unavailable.
	 */
	private static function fetch_account_email( $access_token ) {
		$response = wp_remote_get(
			self::DRIVE_API_BASE . '/about?fields=user',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) && ! empty( $body['user']['emailAddress'] ) ) {
			return sanitize_email( (string) $body['user']['emailAddress'] );
		}

		return '';
	}

	/**
	 * Store a short-lived flash notice for display after OAuth redirect.
	 *
	 * @param string $message Notice text.
	 * @param string $type    Notice type (success, error, warning).
	 * @return void
	 */
	private static function set_flash_notice( $message, $type ) {
		set_transient(
			self::FLASH_NOTICE_TRANSIENT,
			array(
				'message' => $message,
				'type'    => $type,
			),
			120
		);
	}
}
