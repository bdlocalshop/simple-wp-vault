<?php
/**
 * Class autoloader for Simple WP Vault.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps SWV_* class names to includes/class-swv-*.php files.
 */
class SWV_Autoloader {

	/**
	 * Prefix for all classes managed by this autoloader.
	 *
	 * @var string
	 */
	const PREFIX = 'SWV_';

	/**
	 * Register the autoloader with SPL.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'autoload' ) );
	}

	/**
	 * Load a class file matching the SWV_* prefix.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function autoload( $class_name ) {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$filename = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
		$filepath = wp_normalize_path( SWV_PLUGIN_DIR . 'includes/' . basename( $filename ) );

		if ( is_readable( $filepath ) ) {
			require_once $filepath;
		}
	}
}
