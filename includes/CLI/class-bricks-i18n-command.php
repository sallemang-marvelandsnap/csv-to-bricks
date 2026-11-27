<?php
/**
 * WP-CLI commands for Bricks page localization.
 *
 * @package Mns\CsvToBricks
 * @author  Marvel & Snap
 * @license https://www.gnu.org/licenses/gpl-2.0.html GPL v2 or later
 * @link    https://www.marvelandsnap.com
 */

namespace Mns\CsvToBricks\CLI;

use Mns\CsvToBricks\Bricks_I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extract a translation CSV from a Bricks page, or apply a filled CSV to a Polylang translation.
 */
class Bricks_I18n_Command {

	/**
	 * Register `wp mns bricks-i18n`.
	 */
	public static function register() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'mns bricks-i18n', self::class );
	}

	/**
	 * Generate a translation CSV from a Bricks page.
	 *
	 * ## OPTIONS
	 *
	 * --post=<id>
	 * : Source post ID (usually the English page).
	 *
	 * [--out=<file>]
	 * : CSV path. Defaults to STDOUT.
	 *
	 * [--area=<area>]
	 * : Bricks area: content, header, or footer. Default content.
	 *
	 * [--source-lang=<code>]
	 * : Language code of --post. Fills that CSV column. Default en.
	 *
	 * [--languages=<list>]
	 * : Comma-separated language columns. Default en,ja,de,nl.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mns bricks-i18n extract --post=123 --out=home-en.csv
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function extract( $args, $assoc_args ) {
		$post_id     = absint( $assoc_args['post'] ?? 0 );
		$area        = sanitize_key( $assoc_args['area'] ?? 'content' );
		$source_lang = sanitize_key( $assoc_args['source-lang'] ?? 'en' );
		$languages   = array_map( 'trim', explode( ',', $assoc_args['languages'] ?? 'en,ja,de,nl' ) );
		$out         = $assoc_args['out'] ?? 'php://output';

		if ( ! $post_id ) {
			\WP_CLI::error( 'Pass --post=<id>.' );
		}

		if ( ! in_array( $area, array( 'content', 'header', 'footer' ), true ) ) {
			\WP_CLI::error( 'Area must be content, header, or footer.' );
		}

		$rows = Bricks_I18n::extract( $post_id, $area, $source_lang, $languages );

		if ( is_wp_error( $rows ) ) {
			\WP_CLI::error( $rows->get_error_message() );
		}

		$written = Bricks_I18n::write_csv( $out, $rows, $languages );

		if ( is_wp_error( $written ) ) {
			\WP_CLI::error( $written->get_error_message() );
		}

		if ( 'php://output' !== $out ) {
			\WP_CLI::success(
				sprintf(
					'Wrote %d rows for post %d (%s) to %s.',
					count( $rows ),
					$post_id,
					$area,
					$out
				)
			);
		}
	}

	/**
	 * Apply a filled translation CSV to a Polylang copy of a Bricks page.
	 *
	 * Matching uses element_id + field from extract. The current value must
	 * still equal the source-language column unless --force is passed.
	 *
	 * Plain translations (no block HTML) are wrapped in <p> when the source or
	 * current Bricks value already uses paragraphs. Line breaks become extra
	 * <p> tags. Headings, buttons, and other plain-text controls are unchanged.
	 *
	 * ## OPTIONS
	 *
	 * --post=<id>
	 * : Source post ID (usually English). The --to language translation is resolved via Polylang.
	 *
	 * --to=<lang>
	 * : Target language code (nl, de, ja, …).
	 *
	 * --file=<path>
	 * : CSV produced by extract, with the target language column filled.
	 *
	 * [--area=<area>]
	 * : Bricks area: content, header, or footer. Default content.
	 *
	 * [--source-lang=<code>]
	 * : Source language column used for mismatch checks. Default en.
	 *
	 * [--target=<id>]
	 * : Explicit target post ID. Skips Polylang lookup.
	 *
	 * [--dry-run]
	 * : Report only. Default true unless --apply is passed.
	 *
	 * [--apply]
	 * : Persist changes.
	 *
	 * [--force]
	 * : Write even when the current value does not match the source column.
	 *
	 * [--include-dynamic]
	 * : Also write rows typed dynamic_skip.
	 *
	 * [--format=<format>]
	 * : table or json. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mns bricks-i18n apply --post=123 --to=nl --file=home.csv
	 *     wp mns bricks-i18n apply --post=123 --to=nl --file=home.csv --apply
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function apply( $args, $assoc_args ) {
		$post_id     = absint( $assoc_args['post'] ?? 0 );
		$to_lang     = sanitize_key( $assoc_args['to'] ?? '' );
		$file        = $assoc_args['file'] ?? '';
		$area        = sanitize_key( $assoc_args['area'] ?? 'content' );
		$source_lang = sanitize_key( $assoc_args['source-lang'] ?? 'en' );
		$format      = $assoc_args['format'] ?? 'table';
		$apply       = isset( $assoc_args['apply'] );

		if ( ! $post_id ) {
			\WP_CLI::error( 'Pass --post=<id>.' );
		}

		if ( '' === $to_lang ) {
			\WP_CLI::error( 'Pass --to=<lang> (e.g. nl).' );
		}

		if ( '' === $file ) {
			\WP_CLI::error( 'Pass --file=<path> to the translation CSV.' );
		}

		$rows = Bricks_I18n::read_csv( $file );

		if ( is_wp_error( $rows ) ) {
			\WP_CLI::error( $rows->get_error_message() );
		}

		$report = Bricks_I18n::apply(
			$post_id,
			$to_lang,
			$rows,
			array(
				'area'            => $area,
				'source_lang'     => $source_lang,
				'dry_run'         => ! $apply,
				'force'           => isset( $assoc_args['force'] ),
				'include_dynamic' => isset( $assoc_args['include-dynamic'] ),
				'target_id'       => absint( $assoc_args['target'] ?? 0 ),
			)
		);

		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}

		if ( 'json' === $format ) {
			\WP_CLI::print_value( $report, array( 'format' => 'json' ) );
			return;
		}

		$this->print_report( $report );
	}

	/**
	 * Print an apply report.
	 *
	 * @param array $report Report.
	 */
	private function print_report( array $report ) {
		if ( ! empty( $report['save_error'] ) ) {
			$mode = 'SAVE FAILED';
		} elseif ( ! empty( $report['dry_run'] ) ) {
			$mode = 'DRY RUN';
		} else {
			$mode = ! empty( $report['saved'] ) ? 'APPLIED' : 'NOT SAVED';
		}

		\WP_CLI::log(
			sprintf(
				'%s  source=%d  target=%d  to=%s  area=%s  remapped_ids=%d',
				$mode,
				$report['source_id'],
				$report['target_id'],
				$report['to'],
				$report['area'],
				(int) ( $report['remapped_ids'] ?? 0 )
			)
		);

		\WP_CLI::log(
			sprintf(
				'applied=%d  skipped=%d  failed=%d',
				$report['counts']['applied'],
				$report['counts']['skipped'],
				$report['counts']['failed']
			)
		);

		if ( ! empty( $report['revisionId'] ) ) {
			\WP_CLI::log( 'revisionId=' . $report['revisionId'] );
		}

		foreach ( array( 'failed', 'skipped', 'applied' ) as $group ) {
			if ( empty( $report[ $group ] ) ) {
				continue;
			}

			\WP_CLI::log( '' );
			\WP_CLI::log( strtoupper( $group ) );

			$items = array_map(
				function ( $item ) {
					return array(
						'row_key'    => (string) ( $item['row_key'] ?? '' ),
						'element_id' => (string) ( $item['element_id'] ?? '' ),
						'field'      => (string) ( $item['field'] ?? '' ),
						'reason'     => (string) ( $item['reason'] ?? $item['status'] ?? '' ),
					);
				},
				$report[ $group ]
			);

			foreach ( $items as $item ) {
				\WP_CLI::log(
					sprintf(
						'  %s  [%s]  %s  %s',
						$item['row_key'],
						$item['element_id'] ? $item['element_id'] : '-',
						$item['field'],
						$item['reason']
					)
				);
			}
		}

		if ( ! empty( $report['save_error'] ) ) {
			\WP_CLI::warning( 'Row changes were prepared but Bricks rejected the save. Nothing was written. See FAILED for the Bricks error.' );
			\WP_CLI::error( $report['save_error'] );
		}

		if ( empty( $report['counts']['applied'] ) && empty( $report['dry_run'] ) ) {
			\WP_CLI::warning( 'Nothing was written. See FAILED rows. missing_element means the Dutch page does not share those Bricks IDs; source_mismatch means the current value is not the English source (pass --force to overwrite).' );
		} elseif ( ! empty( $report['failed'] ) ) {
			\WP_CLI::warning( 'Some rows failed. Re-run after fixing, or pass --force for source mismatches.' );
		}

		if ( ! empty( $report['dry_run'] ) ) {
			\WP_CLI::success( 'Dry run complete. Pass --apply to write.' );
		} elseif ( ! empty( $report['saved'] ) && empty( $report['failed'] ) ) {
			\WP_CLI::success( 'Translation applied.' );
		} elseif ( ! empty( $report['saved'] ) ) {
			\WP_CLI::success( 'Translation applied, with some rows skipped or failed.' );
		}
	}
}
