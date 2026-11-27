<?php
/**
 * Extract and apply Bricks translatable strings for a post.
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
 * Walks a Bricks document and reads/writes translatable settings.
 */
class Bricks_I18n {

	const DEFAULT_LANGUAGES = array( 'en', 'ja', 'de', 'nl' );

	const CONTROL_TYPES = array( 'text', 'textarea', 'editor', 'repeater', 'link' );

	const EXCLUDE_KEYS = array(
		'customTag',
		'_gridTemplateColumns',
		'_gridTemplateRows',
		'_cssId',
		'targetSelector',
	);

	const SKIP_ELEMENT_NAMES = array( 'code', 'svg' );

	const CSV_BASE_COLUMNS = array(
		'row_name',
		'row_key',
		'type',
		'element_id',
		'field',
		'element_name',
		'path',
		'notes',
	);

	/**
	 * Extract translatable rows from a post.
	 *
	 * @param int    $post_id     Source post ID.
	 * @param string $area        Bricks area: content, header, or footer.
	 * @param string $source_lang Language code of the post (fills that CSV column).
	 * @param array  $languages   Language column codes to include.
	 * @return array|\WP_Error
	 */
	public static function extract( $post_id, $area = 'content', $source_lang = 'en', $languages = self::DEFAULT_LANGUAGES ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return new \WP_Error( 'mns_bricks_i18n_missing_post', sprintf( 'Post %d was not found.', $post_id ) );
		}

		$languages   = self::normalize_languages( $languages );
		$source_lang = sanitize_key( $source_lang );
		$rows        = array();

		$rows[] = self::make_meta_row(
			'page.title',
			'post_title',
			$post->post_title,
			$source_lang,
			$languages,
			'WordPress post title.'
		);

		$title_meta = get_post_meta( $post_id, '_yoast_wpseo_title', true );
		if ( is_string( $title_meta ) && '' !== $title_meta ) {
			$rows[] = self::make_meta_row(
				'page.seo_title',
				'seo_title',
				$title_meta,
				$source_lang,
				$languages,
				'Yoast SEO title.'
			);
		}

		$desc_meta = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
		if ( is_string( $desc_meta ) && '' !== $desc_meta ) {
			$rows[] = self::make_meta_row(
				'page.seo_desc',
				'seo_desc',
				$desc_meta,
				$source_lang,
				$languages,
				'Yoast meta description.'
			);
		}

		$elements = self::get_elements( $post_id, $area );

		if ( empty( $elements ) ) {
			return new \WP_Error( 'mns_bricks_i18n_empty_document', sprintf( 'Post %d has no Bricks %s data.', $post_id, $area ) );
		}

		$context     = self::build_tree_context( $elements );
		$used_keys   = array();
		$element_map = $context['by_id'];

		foreach ( self::elements_in_visual_order( $elements ) as $element ) {
			$extracted = self::extract_element( $element, $element_map, $context, $source_lang, $languages );

			foreach ( $extracted as $row ) {
				$row['row_key']  = self::unique_row_key( $row['row_key'], $used_keys, $row['element_id'] );
				$row['row_name'] = self::friendly_row_name( $row['row_key'] );
				$rows[]          = $row;
			}
		}

		return $rows;
	}

	/**
	 * Apply translated CSV rows to a target post.
	 *
	 * @param int    $source_id Source (usually English) post ID.
	 * @param string $to_lang   Target language code.
	 * @param array  $rows      Parsed CSV rows.
	 * @param array  $args      {
	 *     @type string $area             Bricks area.
	 *     @type string $source_lang      Source language column. Default en.
	 *     @type bool   $dry_run          Preview only.
	 *     @type bool   $force            Write even when current value !== source.
	 *     @type bool   $include_dynamic  Write rows typed dynamic_skip.
	 *     @type int    $target_id        Optional explicit target post ID.
	 * }
	 * @return array|\WP_Error Report.
	 */
	public static function apply( $source_id, $to_lang, array $rows, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'area'            => 'content',
				'source_lang'     => 'en',
				'dry_run'         => true,
				'force'           => false,
				'include_dynamic' => false,
				'target_id'       => 0,
			)
		);

		$to_lang     = sanitize_key( $to_lang );
		$source_lang = sanitize_key( $args['source_lang'] );
		$area        = $args['area'];

		$target_id = absint( $args['target_id'] );
		if ( ! $target_id ) {
			$target_id = self::resolve_translation_post( $source_id, $to_lang );
		}

		if ( is_wp_error( $target_id ) ) {
			return $target_id;
		}

		$target = get_post( $target_id );
		if ( ! $target ) {
			return new \WP_Error( 'mns_bricks_i18n_missing_target', sprintf( 'Target post %d was not found.', $target_id ) );
		}

		$elements = self::get_elements( $target_id, $area );
		if ( empty( $elements ) ) {
			return new \WP_Error(
				'mns_bricks_i18n_empty_target',
				sprintf( 'Target post %d has no Bricks %s data. Copy the English Bricks content first.', $target_id, $area )
			);
		}

		$index = self::index_elements( $elements );

		// Polylang / Duplicate Post copies often regenerate every Bricks element ID
		// while keeping the same tree. Alias source IDs onto the target indexes.
		$source_elements = self::get_elements( $source_id, $area );
		$remap_count     = 0;
		if ( ! empty( $source_elements ) ) {
			list( $index, $remap_count ) = self::alias_source_ids( $source_elements, $elements, $index );
		}

		$report = array(
			'source_id'    => (int) $source_id,
			'target_id'    => (int) $target_id,
			'to'           => $to_lang,
			'area'         => $area,
			'dry_run'      => (bool) $args['dry_run'],
			'remapped_ids' => $remap_count,
			'applied'      => array(),
			'skipped'      => array(),
			'failed'       => array(),
		);
		$changed = false;

		foreach ( $rows as $row ) {
			$result = self::apply_row( $row, $elements, $index, $to_lang, $source_lang, $args, $target_id );

			if ( 'applied' === $result['status'] ) {
				$report['applied'][] = $result;
				if ( ! empty( $result['changed'] ) ) {
					$changed = true;
				}
			} elseif ( 'failed' === $result['status'] ) {
				$report['failed'][] = $result;
			} else {
				$report['skipped'][] = $result;
			}
		}

		$repairs = self::repair_invalid_internal_links( $elements );
		foreach ( $repairs as $repair ) {
			$report['skipped'][] = $repair;
		}

		$report['counts'] = array(
			'applied' => count( $report['applied'] ),
			'skipped' => count( $report['skipped'] ),
			'failed'  => count( $report['failed'] ),
		);

		$report['saved']      = false;
		$report['revisionId'] = null;
		$report['save_error'] = null;

		if ( $args['dry_run'] || ! $changed ) {
			return $report;
		}

		$save = self::save_elements( $target_id, $elements, $area );

		if ( is_wp_error( $save ) ) {
			$report['save_error'] = $save->get_error_message();
			$error_data           = $save->get_error_data();
			$report['failed'][]   = array(
				'row_key'    => 'bricks.save',
				'element_id' => is_array( $error_data ) ? (string) ( $error_data['elementId'] ?? '' ) : '',
				'field'      => '',
				'type'       => '',
				'status'     => 'failed',
				'reason'     => $report['save_error'],
			);
			$report['counts']['failed'] = count( $report['failed'] );
			return $report;
		}

		$report['saved']      = ! empty( $save['changed'] );
		$report['revisionId'] = $save['revisionId'] ?? null;

		return $report;
	}

	/**
	 * Write rows to a CSV file (or php://output).
	 *
	 * @param string $path      File path or php://output.
	 * @param array  $rows      Extracted rows.
	 * @param array  $languages Language column codes.
	 * @return true|\WP_Error
	 */
	public static function write_csv( $path, array $rows, array $languages = self::DEFAULT_LANGUAGES ) {
		$languages = self::normalize_languages( $languages );
		$columns   = array_merge( self::CSV_BASE_COLUMNS, $languages );

		$handle = fopen( $path, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new \WP_Error( 'mns_bricks_i18n_csv_write', sprintf( 'Could not write CSV to %s.', $path ) );
		}

		fputcsv( $handle, $columns, ',', '"', '\\' );

		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $columns as $column ) {
				if ( 'row_name' === $column ) {
					$line[] = self::friendly_row_name( $row['row_key'] ?? '' );
					continue;
				}
				$line[] = isset( $row[ $column ] ) ? (string) $row[ $column ] : '';
			}
			fputcsv( $handle, $line, ',', '"', '\\' );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return true;
	}

	/**
	 * Parse a CSV file into row arrays keyed by header.
	 *
	 * @param string $path CSV path.
	 * @return array|\WP_Error
	 */
	public static function read_csv( $path ) {
		if ( ! is_readable( $path ) ) {
			return new \WP_Error( 'mns_bricks_i18n_csv_read', sprintf( 'CSV is not readable: %s', $path ) );
		}

		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new \WP_Error( 'mns_bricks_i18n_csv_read', sprintf( 'Could not open CSV: %s', $path ) );
		}

		$headers = fgetcsv( $handle, 0, ',', '"', '\\' );
		if ( ! is_array( $headers ) || empty( $headers ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new \WP_Error( 'mns_bricks_i18n_csv_headers', 'CSV has no header row.' );
		}

		$headers = array_map( 'trim', $headers );
		$rows    = array();

		while ( ( $data = fgetcsv( $handle, 0, ',', '"', '\\' ) ) !== false ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( 1 === count( $data ) && ( null === $data[0] || '' === $data[0] ) ) {
				continue;
			}

			$row = array();
			foreach ( $headers as $i => $header ) {
				if ( '' === $header ) {
					continue;
				}
				$row[ $header ] = array_key_exists( $i, $data ) ? $data[ $i ] : '';
			}

			if ( '' === ( $row['row_key'] ?? '' ) && '' === ( $row['element_id'] ?? '' ) ) {
				continue;
			}

			$rows[] = $row;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $rows;
	}

	/**
	 * Load Bricks elements for an area.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $area    Area.
	 * @return array
	 */
	private static function get_elements( $post_id, $area ) {
		if ( ! class_exists( '\Bricks\Database' ) ) {
			return array();
		}

		$elements = \Bricks\Database::get_data( $post_id, $area );

		return is_array( $elements ) ? $elements : array();
	}

	/**
	 * Walk elements in Bricks structure-panel order (depth-first).
	 *
	 * Bricks stores a flat list: all root elements first (visual order), then
	 * descendant clusters. Those clusters often run last-section-first, so a
	 * naive foreach puts Gradient CTA copy above Hero Banner.
	 *
	 * Component instances (`cid`) usually have an empty `children` list. Slotted
	 * copy lives in `slotChildren` and as `parent` pointers, so those must be
	 * walked too or they dump at the end of the CSV.
	 *
	 * Apply matches by element_id + field, not row order; this only affects
	 * CSV readability.
	 *
	 * @param array $elements Flat Bricks tree.
	 * @return array
	 */
	private static function elements_in_visual_order( array $elements ) {
		$by_id     = array();
		$by_parent = array();

		foreach ( $elements as $element ) {
			$id = (string) ( $element['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$by_id[ $id ] = $element;
			$parent       = isset( $element['parent'] ) ? (string) $element['parent'] : '0';
			if ( ! isset( $by_parent[ $parent ] ) ) {
				$by_parent[ $parent ] = array();
			}
			$by_parent[ $parent ][] = $id;
		}

		$visited = array();
		$ordered = array();

		$child_ids_of = static function ( array $element ) use ( $by_parent ) {
			$id   = (string) ( $element['id'] ?? '' );
			$ids  = array();
			$seen = array();

			$add = static function ( $child_id ) use ( &$ids, &$seen ) {
				$child_id = (string) $child_id;
				if ( '' === $child_id || isset( $seen[ $child_id ] ) ) {
					return;
				}
				$seen[ $child_id ] = true;
				$ids[]             = $child_id;
			};

			if ( ! empty( $element['children'] ) && is_array( $element['children'] ) ) {
				foreach ( $element['children'] as $child_id ) {
					$add( $child_id );
				}
			}

			if ( ! empty( $element['slotChildren'] ) && is_array( $element['slotChildren'] ) ) {
				foreach ( $element['slotChildren'] as $slot_kids ) {
					if ( ! is_array( $slot_kids ) ) {
						continue;
					}
					foreach ( $slot_kids as $child_id ) {
						$add( $child_id );
					}
				}
			}

			foreach ( $by_parent[ $id ] ?? array() as $child_id ) {
				$add( $child_id );
			}

			return $ids;
		};

		$walk = function ( $id ) use ( &$walk, &$by_id, &$visited, &$ordered, $child_ids_of ) {
			$id = (string) $id;
			if ( '' === $id || isset( $visited[ $id ] ) || ! isset( $by_id[ $id ] ) ) {
				return;
			}

			$visited[ $id ] = true;
			$element        = $by_id[ $id ];
			$ordered[]      = $element;

			foreach ( $child_ids_of( $element ) as $child_id ) {
				$walk( $child_id );
			}
		};

		foreach ( $elements as $element ) {
			$parent = $element['parent'] ?? 0;
			if ( 0 === $parent || '0' === $parent || '' === $parent || null === $parent ) {
				$walk( $element['id'] ?? '' );
			}
		}

		foreach ( $elements as $element ) {
			$id = (string) ( $element['id'] ?? '' );
			if ( '' !== $id && ! isset( $visited[ $id ] ) ) {
				$ordered[]      = $element;
				$visited[ $id ] = true;
			}
		}

		return $ordered;
	}

	/**
	 * Build parent/label context for human row keys.
	 *
	 * @param array $elements Flat Bricks tree.
	 * @return array
	 */
	private static function build_tree_context( array $elements ) {
		$by_id    = array();
		$children = array();

		foreach ( $elements as $element ) {
			$id           = (string) ( $element['id'] ?? '' );
			$parent       = isset( $element['parent'] ) ? (string) $element['parent'] : '0';
			$by_id[ $id ] = $element;
			if ( ! isset( $children[ $parent ] ) ) {
				$children[ $parent ] = array();
			}
			$children[ $parent ][] = $id;
		}

		$section_slugs = array();
		$used_sections = array();

		foreach ( $elements as $element ) {
			if ( 'section' !== ( $element['name'] ?? '' ) ) {
				continue;
			}

			$section_id = (string) $element['id'];
			$slug       = self::slugify( $element['label'] ?? '' );

			if ( '' === $slug ) {
				$heading = self::first_descendant_heading( $section_id, $by_id, $children );
				$slug    = self::slugify( $heading );
			}

			if ( '' === $slug ) {
				$slug = 'section';
			}

			$base = $slug;
			$n    = 2;
			while ( isset( $used_sections[ $slug ] ) ) {
				$slug = $base . '-' . $n;
				++$n;
			}

			$used_sections[ $slug ]    = true;
			$section_slugs[ $section_id ] = $slug;
		}

		return array(
			'by_id'         => $by_id,
			'children'      => $children,
			'section_slugs' => $section_slugs,
		);
	}

	/**
	 * Find the first heading text under a section.
	 *
	 * @param string $section_id Section element ID.
	 * @param array  $by_id      Elements by ID.
	 * @param array  $children   Child ID lists.
	 * @return string
	 */
	private static function first_descendant_heading( $section_id, array $by_id, array $children ) {
		$queue = $children[ $section_id ] ?? array();

		while ( ! empty( $queue ) ) {
			$child_id = array_shift( $queue );
			$child    = $by_id[ $child_id ] ?? null;

			if ( ! $child ) {
				continue;
			}

			if ( 'heading' === ( $child['name'] ?? '' ) ) {
				$text = $child['settings']['text'] ?? '';
				if ( is_string( $text ) && '' !== $text ) {
					return wp_strip_all_tags( $text );
				}
			}

			foreach ( $children[ $child_id ] ?? array() as $grandchild ) {
				$queue[] = $grandchild;
			}
		}

		return '';
	}

	/**
	 * Extract translatable settings from one element.
	 *
	 * @param array  $element      Element.
	 * @param array  $by_id        Elements by ID.
	 * @param array  $context      Tree context.
	 * @param string $source_lang  Source language.
	 * @param array  $languages    Language columns.
	 * @return array
	 */
	private static function extract_element( array $element, array $by_id, array $context, $source_lang, array $languages ) {
		$name = $element['name'] ?? '';
		$id   = (string) ( $element['id'] ?? '' );

		if ( '' === $id || in_array( $name, self::SKIP_ELEMENT_NAMES, true ) ) {
			return array();
		}

		if ( ! class_exists( '\Bricks\Elements' ) ) {
			return array();
		}

		$config   = \Bricks\Elements::get_element( array( 'name' => $name ) );
		$controls = is_array( $config['controls'] ?? null ) ? $config['controls'] : array();
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

		if ( empty( $controls ) || empty( $settings ) ) {
			return array();
		}

		$path     = self::element_path( $element, $by_id, $context['section_slugs'] );
		$section  = self::nearest_section_slug( $element, $by_id, $context['section_slugs'] );
		$base_key = self::element_base_key( $element, $section );
		$rows     = array();

		foreach ( $controls as $key => $control ) {
			$rows = array_merge(
				$rows,
				self::extract_control(
					$key,
					$control,
					$settings,
					$element,
					$path,
					$base_key,
					$source_lang,
					$languages
				)
			);
		}

		return $rows;
	}

	/**
	 * Extract one control, including repeater/link children.
	 *
	 * @param string $key         Control key.
	 * @param array  $control     Control definition.
	 * @param array  $settings    Element settings.
	 * @param array  $element     Element.
	 * @param string $path        Human path.
	 * @param string $base_key    Row key prefix.
	 * @param string $source_lang Source language.
	 * @param array  $languages   Language columns.
	 * @param string $field_prefix Nested field prefix.
	 * @return array
	 */
	private static function extract_control( $key, $control, $settings, $element, $path, $base_key, $source_lang, $languages, $field_prefix = '' ) {
		$control_type = $control['type'] ?? '';
		$exclude      = apply_filters( 'mns_bricks_i18n_exclude_keys', self::EXCLUDE_KEYS, $element, $control, $key );

		if ( in_array( $key, $exclude, true ) ) {
			return array();
		}

		$types = apply_filters( 'mns_bricks_i18n_control_types', self::CONTROL_TYPES, $element, $control, $key );

		if ( ! in_array( $control_type, $types, true ) ) {
			return array();
		}

		$field = $field_prefix ? $field_prefix . '.' . $key : $key;
		$value = $settings[ $key ] ?? null;

		if ( 'repeater' === $control_type ) {
			$rows  = array();
			$items = is_array( $value ) ? $value : array();
			$fields = is_array( $control['fields'] ?? null ) ? $control['fields'] : array();

			foreach ( $items as $index => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				foreach ( $fields as $repeater_key => $repeater_control ) {
					$rows = array_merge(
						$rows,
						self::extract_control(
							$repeater_key,
							$repeater_control,
							$item,
							$element,
							$path . ' / ' . $key . '[' . $index . ']',
							$base_key . '.' . self::slugify( $key ) . '-' . $index,
							$source_lang,
							$languages,
							$field . '.' . $index
						)
					);
				}
			}

			return $rows;
		}

		if ( 'link' === $control_type ) {
			if ( ! is_array( $value ) ) {
				return array();
			}

			$link_type = $value['type'] ?? '';
			if ( 'internal' === $link_type ) {
				$rows    = array();
				$post_id = isset( $value['postId'] ) ? absint( $value['postId'] ) : 0;

				if ( $post_id ) {
					$permalink = get_permalink( $post_id );
					$relative  = $permalink ? wp_make_link_relative( $permalink ) : '';

					if ( $relative ) {
						$rows[] = self::make_bricks_row(
							$base_key . '.url',
							'bricks_internal',
							$element,
							$field . '.postId',
							$path,
							$relative,
							$source_lang,
							$languages,
							sprintf( 'Internal Bricks link (post ID %d). Apply skips this; Polylang should map the post ID.', $post_id )
						);
					}
				}

				$params = $value['urlParams'] ?? '';
				if ( is_string( $params ) && '' !== $params ) {
					$rows[] = self::make_bricks_row(
						$base_key . '.url-params',
						'bricks_internal',
						$element,
						$field . '.urlParams',
						$path,
						$params,
						$source_lang,
						$languages,
						'Internal Bricks link query string. Apply skips this.'
					);
				}

				return $rows;
			}

			$url = $value['url'] ?? '';
			if ( ! is_string( $url ) || '' === $url ) {
				return array();
			}

			return array(
				self::make_bricks_row(
					$base_key . '.url',
					'bricks_url',
					$element,
					$field . '.url',
					$path,
					$url,
					$source_lang,
					$languages,
					''
				),
			);
		}

		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		$classified = self::classify_string( $value, $control_type, $key );

		if ( 'ignore' === $classified['type'] ) {
			return array();
		}

		$row_key = $base_key;
		if ( 'text' !== $key ) {
			$row_key .= '.' . self::slugify( $key );
		}

		return array(
			self::make_bricks_row(
				$row_key,
				$classified['type'],
				$element,
				$field,
				$path,
				$value,
				$source_lang,
				$languages,
				$classified['notes']
			),
		);
	}

	/**
	 * Classify a string value.
	 *
	 * @param string $value        Value.
	 * @param string $control_type Control type.
	 * @param string $key          Control key.
	 * @return array
	 */
	private static function classify_string( $value, $control_type, $key ) {
		$trimmed = trim( $value );

		if ( preg_match( '#^(video|image|audio|application)/#', $trimmed ) ) {
			return array(
				'type'  => 'ignore',
				'notes' => '',
			);
		}

		if ( self::looks_like_dynamic_data( $trimmed ) ) {
			return array(
				'type'  => 'dynamic_skip',
				'notes' => 'Contains a Bricks dynamic tag. Apply skips this unless --include-dynamic.',
			);
		}

		if ( 'editor' === $control_type || false !== strpos( $trimmed, '<' ) ) {
			return array(
				'type'  => 'bricks_html',
				'notes' => '',
			);
		}

		if ( 'url' === $key || (bool) preg_match( '#^https?://#i', $trimmed ) || 0 === strpos( $trimmed, '/' ) ) {
			return array(
				'type'  => 'bricks_url',
				'notes' => '',
			);
		}

		return array(
			'type'  => 'bricks_text',
			'notes' => '',
		);
	}

	/**
	 * Whether a value contains a Bricks dynamic tag.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function looks_like_dynamic_data( $value ) {
		return (bool) preg_match( '/\{[a-zA-Z@][^}]{0,200}\}/', $value );
	}

	/**
	 * Human path for an element.
	 *
	 * @param array $element       Element.
	 * @param array $by_id         Elements by ID.
	 * @param array $section_slugs Section slugs.
	 * @return string
	 */
	private static function element_path( array $element, array $by_id, array $section_slugs ) {
		$parts = array();
		$id    = (string) ( $element['id'] ?? '' );

		while ( $id && isset( $by_id[ $id ] ) ) {
			$current = $by_id[ $id ];
			$label   = trim( (string) ( $current['label'] ?? '' ) );

			if ( '' === $label ) {
				if ( 'section' === ( $current['name'] ?? '' ) && ! empty( $section_slugs[ $id ] ) ) {
					$label = $section_slugs[ $id ];
				} else {
					$label = $current['name'] ?? $id;
				}
			}

			array_unshift( $parts, $label );
			$parent = $current['parent'] ?? 0;
			$id     = ( $parent && '0' !== (string) $parent ) ? (string) $parent : '';
		}

		return implode( ' / ', $parts );
	}

	/**
	 * Slug of the nearest section ancestor.
	 *
	 * @param array $element       Element.
	 * @param array $by_id         Elements by ID.
	 * @param array $section_slugs Section slugs.
	 * @return string
	 */
	private static function nearest_section_slug( array $element, array $by_id, array $section_slugs ) {
		$id = (string) ( $element['id'] ?? '' );

		while ( $id && isset( $by_id[ $id ] ) ) {
			if ( isset( $section_slugs[ $id ] ) ) {
				return $section_slugs[ $id ];
			}

			$parent = $by_id[ $id ]['parent'] ?? 0;
			$id     = ( $parent && '0' !== (string) $parent ) ? (string) $parent : '';
		}

		return 'page';
	}

	/**
	 * Build a human row-key prefix for an element.
	 *
	 * @param array  $element Element.
	 * @param string $section Section slug.
	 * @return string
	 */
	private static function element_base_key( array $element, $section ) {
		$label = self::slugify( $element['label'] ?? '' );
		$name  = self::slugify( $element['name'] ?? 'element' );
		$text  = '';

		if ( isset( $element['settings']['text'] ) && is_string( $element['settings']['text'] ) ) {
			$text = self::slugify( wp_strip_all_tags( $element['settings']['text'] ) );
		}

		$leaf = $label ? $label : ( $text ? $text : $name );

		if ( strlen( $leaf ) > 40 ) {
			$leaf = rtrim( substr( $leaf, 0, 40 ), '-' );
		}

		return $section . '.' . $leaf;
	}

	/**
	 * Ensure row keys are unique.
	 *
	 * @param string $key       Proposed key.
	 * @param array  $used_keys Used keys (by reference).
	 * @param string $element_id Element ID.
	 * @return string
	 */
	private static function unique_row_key( $key, array &$used_keys, $element_id ) {
		$key = $key ? $key : 'item';

		if ( ! isset( $used_keys[ $key ] ) ) {
			$used_keys[ $key ] = true;
			return $key;
		}

		$with_id = $key . '.' . $element_id;
		if ( ! isset( $used_keys[ $with_id ] ) ) {
			$used_keys[ $with_id ] = true;
			return $with_id;
		}

		$n = 2;
		while ( isset( $used_keys[ $key . '-' . $n ] ) ) {
			++$n;
		}

		$final               = $key . '-' . $n;
		$used_keys[ $final ] = true;

		return $final;
	}

	/**
	 * Create a meta (non-Bricks) row.
	 *
	 * @param string $row_key     Key.
	 * @param string $type        Type.
	 * @param string $value       Source value.
	 * @param string $source_lang Source language.
	 * @param array  $languages   Language columns.
	 * @param string $notes       Notes.
	 * @return array
	 */
	private static function make_meta_row( $row_key, $type, $value, $source_lang, array $languages, $notes ) {
		$row = array(
			'row_name'     => self::friendly_row_name( $row_key ),
			'row_key'      => $row_key,
			'type'         => $type,
			'element_id'   => '',
			'field'        => $type,
			'element_name' => '',
			'path'         => 'page',
			'notes'        => $notes,
		);

		foreach ( $languages as $lang ) {
			$row[ $lang ] = ( $lang === $source_lang ) ? $value : '';
		}

		return $row;
	}

	/**
	 * Create a Bricks element row.
	 *
	 * @param string $row_key     Key.
	 * @param string $type        Type.
	 * @param array  $element     Element.
	 * @param string $field       Field path.
	 * @param string $path        Human path.
	 * @param string $value       Source value.
	 * @param string $source_lang Source language.
	 * @param array  $languages   Language columns.
	 * @param string $notes       Notes.
	 * @return array
	 */
	private static function make_bricks_row( $row_key, $type, array $element, $field, $path, $value, $source_lang, array $languages, $notes ) {
		$row = array(
			'row_key'      => $row_key,
			'type'         => $type,
			'element_id'   => (string) ( $element['id'] ?? '' ),
			'field'        => $field,
			'element_name' => (string) ( $element['name'] ?? '' ),
			'path'         => $path,
			'notes'        => $notes,
		);

		foreach ( $languages as $lang ) {
			$row[ $lang ] = ( $lang === $source_lang ) ? $value : '';
		}

		return $row;
	}

	/**
	 * Apply a single CSV row.
	 *
	 * @param array  $row          CSV row.
	 * @param array  $elements     Elements (by reference).
	 * @param array  $index        ID => array index.
	 * @param string $to_lang      Target language.
	 * @param string $source_lang  Source language.
	 * @param array  $args         Apply args.
	 * @param int    $target_id    Target post ID.
	 * @return array
	 */
	private static function apply_row( array $row, array &$elements, array $index, $to_lang, $source_lang, array $args, $target_id ) {
		$type       = $row['type'] ?? '';
		$element_id = $row['element_id'] ?? '';
		$field      = $row['field'] ?? '';
		$row_key    = $row['row_key'] ?? '';
		$source     = isset( $row[ $source_lang ] ) ? (string) $row[ $source_lang ] : '';
		$translated = isset( $row[ $to_lang ] ) ? (string) $row[ $to_lang ] : '';

		$base = array(
			'row_key'    => $row_key,
			'element_id' => $element_id,
			'field'      => $field,
			'type'       => $type,
		);

		if ( '' === $translated ) {
			return array_merge(
				$base,
				array(
					'status' => 'skipped',
					'reason' => 'empty_translation',
				)
			);
		}

		if ( 'dynamic_skip' === $type && empty( $args['include_dynamic'] ) ) {
			return array_merge(
				$base,
				array(
					'status' => 'skipped',
					'reason' => 'dynamic_skip',
				)
			);
		}

		if ( 'bricks_internal' === $type ) {
			return array_merge(
				$base,
				array(
					'status' => 'skipped',
					'reason' => 'internal_link',
				)
			);
		}

		if ( in_array( $type, array( 'post_title', 'seo_title', 'seo_desc' ), true ) ) {
			return self::apply_meta_row( $base, $type, $source, $translated, $target_id, $args );
		}

		if ( '' === $element_id || '' === $field ) {
			return array_merge(
				$base,
				array(
					'status' => 'failed',
					'reason' => 'missing_identity',
				)
			);
		}

		if ( ! isset( $index[ $element_id ] ) ) {
			return array_merge(
				$base,
				array(
					'status' => 'failed',
					'reason' => 'missing_element',
				)
			);
		}

		$i            = $index[ $element_id ];
		$current      = self::get_by_path( $elements[ $i ]['settings'] ?? array(), $field );
		$current_str  = is_scalar( $current ) ? (string) $current : '';
		$translated   = self::maybe_wrap_paragraphs( $translated, $source, $current_str );
		$source_match = ( $current_str === $source );

		if ( ! $source_match && empty( $args['force'] ) ) {
			if ( $current_str === $translated ) {
				return array_merge(
					$base,
					array(
						'status'  => 'skipped',
						'reason'  => 'already_translated',
						'current' => $current_str,
					)
				);
			}

			return array_merge(
				$base,
				array(
					'status'   => 'failed',
					'reason'   => 'source_mismatch',
					'current'  => $current_str,
					'expected' => $source,
				)
			);
		}

		if ( $current_str === $translated ) {
			return array_merge(
				$base,
				array(
					'status'  => 'skipped',
					'reason'  => 'already_translated',
					'changed' => false,
				)
			);
		}

		if ( empty( $args['dry_run'] ) ) {
			if ( ! isset( $elements[ $i ]['settings'] ) || ! is_array( $elements[ $i ]['settings'] ) ) {
				$elements[ $i ]['settings'] = array();
			}
			self::set_by_path( $elements[ $i ]['settings'], $field, $translated );
		}

		return array_merge(
			$base,
			array(
				'status'  => 'applied',
				'changed' => true,
				'from'    => $current_str,
				'to'      => $translated,
			)
		);
	}

	/**
	 * Wrap plain copy in <p> tags when the Bricks value is already paragraph HTML.
	 *
	 * Translators often paste sheet text without tags. If the source or current
	 * value uses <p>, wrap the translation the same way. Line breaks become
	 * extra paragraphs. Existing block HTML is left alone. Plain text controls
	 * (headings, buttons) are not wrapped, so Bricks does not nest <p> in <p>.
	 *
	 * @param string $translated Translation from the CSV.
	 * @param string $source     Source-language value.
	 * @param string $current    Current value on the target element.
	 * @return string
	 */
	private static function maybe_wrap_paragraphs( $translated, $source, $current ) {
		$translated = str_replace( array( "\r\n", "\r" ), "\n", (string) $translated );

		if ( self::has_block_html( $translated ) ) {
			return $translated;
		}

		$reference = self::has_paragraph_html( $source ) ? $source : $current;

		if ( ! self::has_paragraph_html( $reference ) ) {
			return $translated;
		}

		return self::plain_text_to_paragraphs( $translated, $reference );
	}

	/**
	 * Whether a string already contains block-level HTML.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function has_block_html( $text ) {
		return (bool) preg_match( '#<(?:p|h[1-6]|ul|ol|li|div|blockquote|table|pre|section|article|header|footer)(?:\s|>|/>)#i', (string) $text );
	}

	/**
	 * Whether a string uses paragraph tags as its wrapper.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function has_paragraph_html( $text ) {
		return (bool) preg_match( '#<p(?:\s|>|/>)#i', (string) $text );
	}

	/**
	 * Wrap newline-separated plain text (or inline HTML) as paragraphs.
	 *
	 * @param string $text      Translation.
	 * @param string $reference Source or current HTML, used to match </p><p> spacing.
	 * @return string
	 */
	private static function plain_text_to_paragraphs( $text, $reference ) {
		$text = trim( $text );

		if ( '' === $text ) {
			return $text;
		}

		$chunks = preg_split( '/\n+/', $text );
		$paras  = array();

		foreach ( $chunks as $chunk ) {
			$chunk = trim( $chunk );

			if ( '' === $chunk ) {
				continue;
			}

			$paras[] = '<p>' . $chunk . '</p>';
		}

		if ( empty( $paras ) ) {
			return $text;
		}

		$sep = ( false !== strpos( (string) $reference, "</p>\n<p>" ) ) ? "\n" : '';

		return implode( $sep, $paras );
	}

	/**
	 * Apply post title or Yoast meta.
	 *
	 * @param array  $base       Report base.
	 * @param string $type       Type.
	 * @param string $source     Source value.
	 * @param string $translated Translation.
	 * @param int    $target_id  Target post ID.
	 * @param array  $args       Apply args.
	 * @return array
	 */
	private static function apply_meta_row( array $base, $type, $source, $translated, $target_id, array $args ) {
		if ( 'post_title' === $type ) {
			$current = get_post_field( 'post_title', $target_id );
		} elseif ( 'seo_title' === $type ) {
			$current = (string) get_post_meta( $target_id, '_yoast_wpseo_title', true );
		} else {
			$current = (string) get_post_meta( $target_id, '_yoast_wpseo_metadesc', true );
		}

		if ( $current === $translated ) {
			return array_merge(
				$base,
				array(
					'status'  => 'skipped',
					'reason'  => 'already_translated',
					'changed' => false,
				)
			);
		}

		if ( $current !== $source && '' !== $current && empty( $args['force'] ) ) {
			return array_merge(
				$base,
				array(
					'status'   => 'failed',
					'reason'   => 'source_mismatch',
					'current'  => $current,
					'expected' => $source,
				)
			);
		}

		if ( empty( $args['dry_run'] ) ) {
			if ( 'post_title' === $type ) {
				wp_update_post(
					array(
						'ID'         => $target_id,
						'post_title' => $translated,
					)
				);
			} elseif ( 'seo_title' === $type ) {
				update_post_meta( $target_id, '_yoast_wpseo_title', $translated );
			} else {
				update_post_meta( $target_id, '_yoast_wpseo_metadesc', $translated );
			}
		}

		return array_merge(
			$base,
			array(
				'status'  => 'applied',
				'changed' => true,
				'from'    => $current,
				'to'      => $translated,
			)
		);
	}

	/**
	 * Drop empty `link.type = internal` values that Bricks Save_Pipeline rejects.
	 *
	 * Polylang copies often keep `{ "type": "internal" }` on images/headings
	 * with no postId. The builder renders those as non-links; the save
	 * pipeline aborts the whole write. Clearing the type is a no-op on the
	 * frontend and lets translations save.
	 *
	 * @param array $elements Elements (by reference).
	 * @return array Skipped-row style repair records.
	 */
	private static function repair_invalid_internal_links( array &$elements ) {
		$repairs = array();

		foreach ( $elements as &$element ) {
			if ( empty( $element['settings'] ) || ! is_array( $element['settings'] ) ) {
				continue;
			}

			$paths = array();
			self::repair_invalid_internal_links_in( $element['settings'], $paths, '' );

			foreach ( $paths as $path ) {
				$repairs[] = array(
					'row_key'    => 'bricks.link',
					'element_id' => (string) ( $element['id'] ?? '' ),
					'field'      => $path,
					'type'       => 'bricks_internal',
					'status'     => 'skipped',
					'reason'     => 'repaired_invalid_internal_link',
				);
			}
		}

		unset( $element );

		return $repairs;
	}

	/**
	 * Recursively clear internal links that have no postId or dynamic tag.
	 *
	 * @param array  $settings Settings (by reference).
	 * @param array  $paths    Paths repaired (by reference).
	 * @param string $prefix   Dotted path prefix.
	 */
	private static function repair_invalid_internal_links_in( array &$settings, array &$paths, $prefix ) {
		foreach ( $settings as $key => &$value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;

			if ( is_array( $value ) && isset( $value['type'] ) && 'internal' === $value['type']
				&& empty( $value['postId'] ) && empty( $value['useDynamicData'] ) ) {
				unset( $value['type'] );
				$paths[] = $path;
				continue;
			}

			if ( is_array( $value ) ) {
				self::repair_invalid_internal_links_in( $value, $paths, $path );
			}
		}

		unset( $value );
	}

	/**
	 * Persist a mutated Bricks tree.
	 *
	 * Bricks blocks `_bricks_page_content_*` updates unless the current user
	 * can use the builder. WP-CLI usually has no user, so the write is a no-op
	 * unless those hooks are removed for this call. Save_Pipeline can also
	 * false-conflict on Polylang copies; fall back to a direct meta write.
	 *
	 * @param int    $post_id  Post ID.
	 * @param array  $elements Elements.
	 * @param string $area     Area.
	 * @return array|\WP_Error
	 */
	private static function save_elements( $post_id, array $elements, $area ) {
		$can_build = class_exists( '\Bricks\Capabilities' )
			&& \Bricks\Capabilities::current_user_can_use_builder( $post_id );

		if ( $can_build ) {
			return self::save_elements_unlocked( $post_id, $elements, $area );
		}

		return self::without_bricks_meta_lock(
			function () use ( $post_id, $elements, $area ) {
				return self::save_elements_unlocked( $post_id, $elements, $area );
			}
		);
	}

	/**
	 * Save after Bricks meta-guard hooks have been removed.
	 *
	 * @param int    $post_id  Post ID.
	 * @param array  $elements Elements.
	 * @param string $area     Area.
	 * @return array|\WP_Error
	 */
	private static function save_elements_unlocked( $post_id, array $elements, $area ) {
		if ( class_exists( '\Bricks\Abilities\Save_Pipeline' ) ) {
			$save = \Bricks\Abilities\Save_Pipeline::execute_partial( $post_id, $elements, $area );

			if ( ! is_wp_error( $save ) ) {
				if ( ! empty( $save['changed'] ) && ! self::saved_elements_match( $post_id, $area, $elements ) ) {
					return new \WP_Error(
						'mns_bricks_i18n_save_not_persisted',
						'Bricks reported a successful save, but the stored document was unchanged.'
					);
				}

				return $save;
			}

			if ( ! self::is_false_write_conflict( $save ) ) {
				return $save;
			}
		}

		if ( ! class_exists( '\Bricks\Database' ) ) {
			return new \WP_Error( 'mns_bricks_i18n_no_bricks', 'Bricks is not available.' );
		}

		$meta_key = \Bricks\Database::get_bricks_data_key( $area );
		$updated  = update_post_meta( $post_id, $meta_key, $elements );

		if ( false === $updated && ! self::saved_elements_match( $post_id, $area, $elements ) ) {
			return new \WP_Error(
				'mns_bricks_i18n_save_blocked',
				'WordPress refused to write Bricks page content. Pass --user=<admin> or check that Bricks is not blocking CLI meta updates.'
			);
		}

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_modified' => current_time( 'mysql' ),
			)
		);

		if ( ! self::saved_elements_match( $post_id, $area, $elements ) ) {
			return new \WP_Error(
				'mns_bricks_i18n_save_not_persisted',
				'Bricks page content was not persisted. Pass --user=<id> of an account that can use the Bricks builder.'
			);
		}

		return array(
			'changed'    => true,
			'revisionId' => null,
		);
	}

	/**
	 * Run a callback with Bricks' builder-only post-meta guards removed.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private static function without_bricks_meta_lock( callable $callback ) {
		if ( class_exists( '\TextTransmogrifier\BricksMetaGuard' ) ) {
			return \TextTransmogrifier\BricksMetaGuard::without_bricks_post_meta_interference( $callback );
		}

		$removed = array();
		$hooks   = array( 'update_post_metadata' => 'update_bricks_postmeta' );

		if ( defined( 'BRICKS_DB_PAGE_CONTENT' ) ) {
			foreach ( array( BRICKS_DB_PAGE_CONTENT, BRICKS_DB_PAGE_HEADER, BRICKS_DB_PAGE_FOOTER ) as $key ) {
				$hooks[ 'sanitize_post_meta_' . $key ] = 'sanitize_bricks_postmeta';
			}
		}

		foreach ( $hooks as $hook => $method ) {
			if ( empty( $GLOBALS['wp_filter'][ $hook ] ) || ! $GLOBALS['wp_filter'][ $hook ] instanceof \WP_Hook ) {
				continue;
			}

			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'] ?? null;
					if ( is_array( $fn ) && isset( $fn[1] ) && $method === $fn[1] && is_object( $fn[0] ) && $fn[0] instanceof \Bricks\Ajax ) {
						remove_filter( $hook, $fn, (int) $priority );
						$removed[] = array(
							'hook'          => $hook,
							'fn'            => $fn,
							'priority'      => (int) $priority,
							'accepted_args' => (int) ( $cb['accepted_args'] ?? 1 ),
						);
					}
				}
			}
		}

		try {
			return $callback();
		} finally {
			foreach ( $removed as $item ) {
				add_filter( $item['hook'], $item['fn'], $item['priority'], $item['accepted_args'] );
			}
		}
	}

	/**
	 * Whether stored Bricks data includes a sample of the candidate tree.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $area     Area.
	 * @param array  $elements Candidate elements.
	 * @return bool
	 */
	private static function saved_elements_match( $post_id, $area, array $elements ) {
		wp_cache_delete( $post_id, 'post_meta' );
		$stored = self::get_elements( $post_id, $area );

		if ( ! is_array( $stored ) || count( $stored ) !== count( $elements ) ) {
			return false;
		}

		foreach ( $elements as $i => $element ) {
			$expected = $element['settings']['text'] ?? null;
			if ( ! is_string( $expected ) || '' === $expected ) {
				continue;
			}

			$actual = $stored[ $i ]['settings']['text'] ?? null;
			if ( $actual !== $expected ) {
				return false;
			}

			return true;
		}

		return true;
	}

	/**
	 * Whether a Save_Pipeline conflict is a false CAS miss, not a real race.
	 *
	 * @param \WP_Error $error Pipeline error.
	 * @return bool
	 */
	private static function is_false_write_conflict( $error ) {
		if ( 'bricks_conflict_document_write_conflict' !== $error->get_error_code() ) {
			return false;
		}

		$data = $error->get_error_data();
		if ( ! is_array( $data ) ) {
			return true;
		}

		$expected = (string) ( $data['expectedDocumentDigest'] ?? '' );
		$actual   = (string) ( $data['actualDocumentDigest'] ?? '' );

		return ( '' === $expected || '' === $actual || hash_equals( $expected, $actual ) );
	}

	/**
	 * Resolve the Polylang translation of a post.
	 *
	 * @param int    $source_id Source post ID.
	 * @param string $to_lang   Target language.
	 * @return int|\WP_Error
	 */
	private static function resolve_translation_post( $source_id, $to_lang ) {
		if ( ! function_exists( 'pll_get_post' ) ) {
			return new \WP_Error( 'mns_bricks_i18n_no_polylang', 'Polylang is not active.' );
		}

		$source_lang = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $source_id ) : '';

		if ( $source_lang && $source_lang === $to_lang ) {
			return (int) $source_id;
		}

		$translated = pll_get_post( $source_id, $to_lang );

		if ( ! $translated ) {
			return new \WP_Error(
				'mns_bricks_i18n_no_translation',
				sprintf( 'No %s translation is linked to post %d.', $to_lang, $source_id )
			);
		}

		return (int) $translated;
	}

	/**
	 * Alias source-page Bricks IDs onto the target tree when IDs were regenerated.
	 *
	 * When both documents have the same length, match by index + element name.
	 * Remaining source IDs are matched to the first unused target element with
	 * the same name whose `text` setting still equals the source `text`.
	 *
	 * @param array $source_elements Source (usually English) elements.
	 * @param array $target_elements Target elements.
	 * @param array $index           Target id => array index.
	 * @return array {0: updated index, 1: number of source IDs aliased}
	 */
	private static function alias_source_ids( array $source_elements, array $target_elements, array $index ) {
		$map      = array();
		$used_tgt = array();
		$src_n    = count( $source_elements );
		$tgt_n    = count( $target_elements );

		if ( $src_n && $src_n === $tgt_n ) {
			for ( $i = 0; $i < $src_n; $i++ ) {
				$sid   = (string) ( $source_elements[ $i ]['id'] ?? '' );
				$tid   = (string) ( $target_elements[ $i ]['id'] ?? '' );
				$sname = $source_elements[ $i ]['name'] ?? '';
				$tname = $target_elements[ $i ]['name'] ?? '';

				if ( '' === $sid || '' === $tid || $sname !== $tname ) {
					continue;
				}

				$map[ $sid ]    = $tid;
				$used_tgt[ $i ] = true;
			}
		}

		if ( count( $map ) < $src_n ) {
			foreach ( $source_elements as $source_el ) {
				$sid = (string) ( $source_el['id'] ?? '' );

				if ( '' === $sid || isset( $map[ $sid ] ) ) {
					continue;
				}

				$sname = $source_el['name'] ?? '';
				$stext = $source_el['settings']['text'] ?? null;

				if ( ! is_string( $stext ) || '' === $stext ) {
					continue;
				}

				foreach ( $target_elements as $i => $target_el ) {
					if ( ! empty( $used_tgt[ $i ] ) ) {
						continue;
					}

					$tid   = (string) ( $target_el['id'] ?? '' );
					$tname = $target_el['name'] ?? '';
					$ttext = $target_el['settings']['text'] ?? null;

					if ( '' === $tid || $tname !== $sname || $ttext !== $stext ) {
						continue;
					}

					$map[ $sid ]    = $tid;
					$used_tgt[ $i ] = true;
					break;
				}
			}
		}

		foreach ( $map as $source_id => $target_id ) {
			if ( ! isset( $index[ $source_id ] ) && isset( $index[ $target_id ] ) ) {
				$index[ $source_id ] = $index[ $target_id ];
			}
		}

		return array( $index, count( $map ) );
	}

	/**
	 * Map element IDs to indexes.
	 *
	 * @param array $elements Elements.
	 * @return array
	 */
	private static function index_elements( array $elements ) {
		$index = array();

		foreach ( $elements as $i => $element ) {
			if ( ! empty( $element['id'] ) ) {
				$index[ (string) $element['id'] ] = $i;
			}
		}

		return $index;
	}

	/**
	 * Get a nested settings value by dotted path.
	 *
	 * @param array  $settings Settings.
	 * @param string $path     Dotted path.
	 * @return mixed
	 */
	private static function get_by_path( array $settings, $path ) {
		$segments = explode( '.', $path );
		$cursor   = $settings;

		foreach ( $segments as $segment ) {
			if ( is_array( $cursor ) && array_key_exists( $segment, $cursor ) ) {
				$cursor = $cursor[ $segment ];
				continue;
			}

			return null;
		}

		return $cursor;
	}

	/**
	 * Set a nested settings value by dotted path.
	 *
	 * @param array  $settings Settings (by reference).
	 * @param string $path     Dotted path.
	 * @param mixed  $value    Value.
	 */
	private static function set_by_path( array &$settings, $path, $value ) {
		$segments = explode( '.', $path );
		$cursor   =& $settings;

		while ( count( $segments ) > 1 ) {
			$segment = array_shift( $segments );
			if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
				$cursor[ $segment ] = array();
			}
			$cursor =& $cursor[ $segment ];
		}

		$cursor[ $segments[0] ] = $value;
	}

	/**
	 * Normalize language codes.
	 *
	 * @param array $languages Languages.
	 * @return array
	 */
	private static function normalize_languages( array $languages ) {
		$out = array();

		foreach ( $languages as $lang ) {
			$code = sanitize_key( $lang );
			if ( '' !== $code ) {
				$out[] = $code;
			}
		}

		return $out ? array_values( array_unique( $out ) ) : self::DEFAULT_LANGUAGES;
	}

	/**
	 * Human label for a row_key, for the CSV's first column.
	 *
	 * `solutions.learn-more.url` → `Solutions: Learn More: URL`.
	 * Each dotted segment is title-cased, then cut at two words or 20
	 * characters (whichever comes first), with an ellipsis if truncated.
	 *
	 * @param string $row_key Machine key.
	 * @return string
	 */
	private static function friendly_row_name( $row_key ) {
		$parts  = explode( '.', (string) $row_key );
		$labels = array();

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$labels[] = self::friendly_row_segment( $part );
		}

		return implode( ': ', $labels );
	}

	/**
	 * Title-case and truncate one row_key segment.
	 *
	 * @param string $slug Hyphen/underscore slug.
	 * @return string
	 */
	private static function friendly_row_segment( $slug ) {
		$specials = array(
			'url'  => 'URL',
			'id'   => 'ID',
			'seo'  => 'SEO',
			'html' => 'HTML',
			'cta'  => 'CTA',
		);

		$words     = preg_split( '/[-_]+/', $slug, -1, PREG_SPLIT_NO_EMPTY );
		$chosen    = array();
		$length    = 0;
		$truncated = false;

		foreach ( $words as $i => $word ) {
			$word  = strtolower( $word );
			$label = $specials[ $word ] ?? ucfirst( $word );

			if ( $i >= 2 ) {
				$truncated = true;
				break;
			}

			$space = ( 0 === $i ) ? 0 : 1;
			if ( ( $length + $space + strlen( $label ) ) > 20 ) {
				if ( 0 === $i ) {
					$chosen[] = substr( $label, 0, 20 );
				}
				$truncated = true;
				break;
			}

			$chosen[] = $label;
			$length  += $space + strlen( $label );
		}

		$out = implode( ' ', $chosen );

		if ( $truncated ) {
			$out .= '...';
		}

		return $out;
	}

	/**
	 * ASCII slug for keys.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function slugify( $text ) {
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = strtolower( $text );
		$text = preg_replace( '/[^a-z0-9]+/', '-', $text );
		$text = trim( (string) $text, '-' );

		return $text;
	}
}
