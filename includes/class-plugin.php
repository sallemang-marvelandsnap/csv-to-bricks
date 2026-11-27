<?php
/**
 * Plugin bootstrap.
 *
 * @package Mns\CsvToBricks
 * @author  Marvel & Snap
 * @license https://www.gnu.org/licenses/gpl-2.0.html GPL v2 or later
 * @link    https://www.marvelandsnap.com
 */

namespace Mns\CsvToBricks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the extract/apply engine and registers WP-CLI.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot the plugin from plugins_loaded.
	 */
	public static function init() {
		self::instance()->boot();
	}

	/**
	 * Load the engine, textdomain, admin meta, and WP-CLI.
	 */
	public function boot() {
		require_once MNS_CSV_TO_BRICKS_DIR . '/includes/class-bricks-i18n.php';

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once MNS_CSV_TO_BRICKS_DIR . '/includes/CLI/class-bricks-i18n-command.php';
			CLI\Bricks_I18n_Command::register();
		}
	}

	/**
	 * Load translations after init (WordPress 6.7+).
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'csv-to-bricks-translation',
			false,
			dirname( MNS_CSV_TO_BRICKS_BASENAME ) . '/languages'
		);
	}

	/**
	 * Point plugin-list users at the WP-CLI command.
	 *
	 * @param string[] $links Plugin row links.
	 * @param string   $file  Plugin basename.
	 * @return string[]
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( MNS_CSV_TO_BRICKS_BASENAME !== $file ) {
			return $links;
		}

		$links[] = 'WP-CLI: <code>wp mns bricks-i18n</code>';

		return $links;
	}
}
