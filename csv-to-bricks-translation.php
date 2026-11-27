<?php
/**
 * Plugin Name:       CSV to Bricks Translation
 * Plugin URI:        https://www.marvelandsnap.com
 * Description:       Extract a Bricks page to CSV and apply translations onto a Polylang copy. WP-CLI only: <code>wp mns bricks-i18n</code>.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Marvel & Snap
 * Author URI:        https://www.marvelandsnap.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       csv-to-bricks-translation
 *
 * @package Mns\CsvToBricks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MNS_CSV_TO_BRICKS_VERSION', '1.0.0' );
define( 'MNS_CSV_TO_BRICKS_FILE', __FILE__ );
define( 'MNS_CSV_TO_BRICKS_DIR', __DIR__ );
define( 'MNS_CSV_TO_BRICKS_BASENAME', plugin_basename( __FILE__ ) );

require_once MNS_CSV_TO_BRICKS_DIR . '/includes/class-plugin.php';

add_action( 'plugins_loaded', array( 'Mns\\CsvToBricks\\Plugin', 'init' ) );
