<?php
/**
 * Turns structured block trees into post content and back.
 *
 * @package MCPContent
 */

declare(strict_types=1);

namespace Procoders\McpContent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block markup, post fields, terms, and media.
 */
final class Content {

	private const MAX_BLOCKS = 400;

	private const MAX_DEPTH = 8;

	private const MAX_REPEATER_ROWS = 100;

	/**
	 * Custom HTML blocks of the post being updated, by ref. Filled for one call.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $existing_refs = array();

	/**
	 * @param array<int, mixed> $blocks          Block tree from the ability input.
	 * @param string            $post_type       Post type the blocks will be saved on.
	 * @param string            $current_content Saved content, so {"ref": "…"} can keep an existing Custom HTML block as is.
	 */
	public static function blocks_to_html( array $blocks, string $post_type, string $current_content = '' ): string {
		$parsed = array();
		$count  = 0;

		self::$existing_refs = array();
		self::collect_refs( parse_blocks( $current_content ) );

		try {
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) ) {
					throw new Content_Exception( 'Each block must be an object.' );
				}

				$parsed[] = self::to_parsed_block( $block, $post_type, null, 1, $count );
			}
		} finally {
			self::$existing_refs = array();
		}

		return serialize_blocks( $parsed );
	}

	/**
	 * Short, stable ID for a Custom HTML block, based on its markup.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 */
	private static function block_ref( array $block ): string {
		return substr( md5( (string) ( $block['innerHTML'] ?? '' ) ), 0, 12 );
	}

	/**
	 * @param array<int, mixed> $blocks Parsed blocks.
	 */
	private static function collect_refs( array $blocks ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
				continue;
			}

			if ( 'core/html' === $block['blockName'] ) {
				self::$existing_refs[ self::block_ref( $block ) ] = $block;
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_refs( $block['innerBlocks'] );
			}
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function html_to_blocks( string $html, string $post_type ): array {
		$parsed = parse_blocks( $html );
		$blocks = array();

		foreach ( $parsed as $block ) {
			if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
				continue;
			}

			$blocks[] = self::from_parsed_block( $block, $post_type );
		}

		return $blocks;
	}

	/**
	 * @param array<string, mixed> $fields Field name to value.
	 */
	public static function update_post_fields( int $post_id, string $post_type, array $fields ): void {
		if ( array() === $fields ) {
			return;
		}

		if ( ! function_exists( 'update_field' ) ) {
			throw new Content_Exception( 'ACF is not active, so post fields cannot be saved.' );
		}

		$allowed = array();

		foreach ( Catalog::post_field_schema( $post_type ) as $field ) {
			$allowed[ $field['name'] ] = $field;
		}

		// Validate every field first, so one bad value does not leave the post half saved.
		$pending = array();

		foreach ( $fields as $name => $value ) {
			$name = (string) $name;

			if ( ! isset( $allowed[ $name ] ) ) {
				throw new Content_Exception( sprintf( 'Field "%s" is not on this post type.', $name ) );
			}

			$pending[ $name ] = self::store_value( $allowed[ $name ], $value );
		}

		foreach ( $pending as $name => $stored ) {
			$key = (string) ( $allowed[ $name ]['key'] ?? '' );
			update_field( '' !== $key ? $key : $name, $stored, $post_id );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function read_post_fields( int $post_id, string $post_type ): array {
		if ( ! function_exists( 'get_field' ) ) {
			return array();
		}

		$values = array();

		foreach ( Catalog::post_field_schema( $post_type ) as $field ) {
			$raw = get_field( $field['name'], $post_id, false );

			if ( null === $raw || false === $raw || '' === $raw ) {
				continue;
			}

			$values[ $field['name'] ] = self::raw_to_names( $field, $raw );
		}

		return $values;
	}

	/**
	 * Unformatted repeater and group values are keyed by field key. Return them
	 * keyed by sub field name, the same shape update-post accepts.
	 *
	 * @param array<string, mixed> $field Schema field.
	 */
	private static function raw_to_names( array $field, mixed $raw ): mixed {
		$type = (string) $field['type'];

		if ( ! in_array( $type, array( 'repeater', 'group' ), true ) || ! is_array( $raw ) ) {
			return $raw;
		}

		$by_key = array();

		foreach ( $field['sub_fields'] ?? array() as $sub ) {
			if ( is_array( $sub ) ) {
				$by_key[ (string) $sub['key'] ]  = $sub;
				$by_key[ (string) $sub['name'] ] = $sub;
			}
		}

		$rows = 'group' === $type ? array( $raw ) : array_values( $raw );
		$out  = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$named = array();

			foreach ( $row as $key => $value ) {
				$sub = $by_key[ (string) $key ] ?? null;

				if ( null !== $sub ) {
					$named[ $sub['name'] ] = self::raw_to_names( $sub, $value );
				}
			}

			$out[] = $named;
		}

		return 'group' === $type ? ( $out[0] ?? array() ) : $out;
	}

	/**
	 * @param array<string, mixed> $terms Taxonomy => list of IDs, names, or {name, parent} objects.
	 */
	public static function assign_terms( int $post_id, string $post_type, array $terms, bool $create_missing ): void {
		foreach ( $terms as $taxonomy => $raw_terms ) {
			$taxonomy = sanitize_key( (string) $taxonomy );
			$tax      = get_taxonomy( $taxonomy );

			if ( ! $tax || ! in_array( $post_type, (array) $tax->object_type, true ) ) {
				throw new Content_Exception( sprintf( 'Taxonomy "%s" is not registered for this post type.', $taxonomy ) );
			}

			if ( ! current_user_can( $tax->cap->assign_terms ) ) {
				throw new Content_Exception( sprintf( 'You cannot assign %s terms.', $taxonomy ) );
			}

			if ( ! is_array( $raw_terms ) ) {
				throw new Content_Exception( sprintf( 'Terms for "%s" must be a list.', $taxonomy ) );
			}

			$ids = array();

			foreach ( $raw_terms as $term ) {
				$ids[] = self::resolve_term( $taxonomy, $term, $create_missing, $tax );
			}

			$result = wp_set_object_terms( $post_id, $ids, $taxonomy, false );

			if ( is_wp_error( $result ) ) {
				throw new Content_Exception( $result->get_error_message() );
			}
		}
	}

	/**
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function read_terms( int $post_id ): array {
		$taxonomies = get_object_taxonomies( get_post_type( $post_id ), 'names' );
		$assigned   = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = wp_get_post_terms( $post_id, $taxonomy );

			if ( is_wp_error( $terms ) || array() === $terms ) {
				continue;
			}

			$assigned[ $taxonomy ] = array();

			foreach ( $terms as $term ) {
				$assigned[ $taxonomy ][] = array(
					'id'   => (int) $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				);
			}
		}

		return $assigned;
	}

	/**
	 * @return array{id: int, url: string, mime: string}
	 */
	public static function upload_from_url( string $url, string $title, string $alt ): array {
		if ( ! Access::allows_media_upload() ) {
			throw new Content_Exception( 'Media upload from URL is turned off.' );
		}

		if ( ! current_user_can( 'upload_files' ) ) {
			throw new Content_Exception( 'You cannot upload files.' );
		}

		$url = esc_url_raw( $url );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			throw new Content_Exception( 'That URL cannot be downloaded.' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url );

		if ( is_wp_error( $tmp ) ) {
			throw new Content_Exception( $tmp->get_error_message() );
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = sanitize_file_name( basename( $path ) );

		if ( '' === $name ) {
			$name = 'upload';
		}

		$file = array(
			'name'     => $name,
			'tmp_name' => $tmp,
		);
		$id   = media_handle_sideload( $file, 0, $title );

		if ( is_wp_error( $id ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- download_url temp file.
			throw new Content_Exception( $id->get_error_message() );
		}

		$mime = (string) get_post_mime_type( $id );
		$file = (string) get_attached_file( $id );
		$ext  = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );

		if ( ! self::mime_allowed( $mime, 'file' ) || self::extension_blocked( $ext ) ) {
			wp_delete_attachment( $id, true );
			throw new Content_Exception( 'Only images, videos, and PDFs can be uploaded.' );
		}

		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}

		return array(
			'id'   => (int) $id,
			'url'  => (string) wp_get_attachment_url( $id ),
			'mime' => $mime,
		);
	}

	/**
	 * @param array<string, mixed> $node   One block from the ability input.
	 * @return array<string, mixed>
	 */
	private static function to_parsed_block( array $node, string $post_type, ?string $parent, int $depth, int &$count ): array {
		++$count;

		if ( $count > self::MAX_BLOCKS ) {
			throw new Content_Exception( 'Too many blocks in one post.' );
		}

		if ( $depth > self::MAX_DEPTH ) {
			throw new Content_Exception( 'Blocks are nested too deeply.' );
		}
		if ( ! isset( $node['name'] ) || ! is_scalar( $node['name'] ) ) {
			throw new Content_Exception( 'A block is missing its name.' );
		}

		$name = sanitize_text_field( (string) $node['name'] );

		if ( '' === $name ) {
			throw new Content_Exception( 'A block is missing its name.' );
		}

		if ( ! Access::block_allowed( $post_type, $name ) ) {
			throw new Content_Exception( sprintf( 'Block "%s" is not enabled for this post type.', $name ) );
		}

		// Keep an existing Custom HTML block byte for byte, without resending it.
		if ( 'core/html' === $name && isset( $node['ref'] ) && ! isset( $node['html'] ) && ! isset( $node['text'] ) ) {
			$ref = is_scalar( $node['ref'] ) ? (string) $node['ref'] : '';

			if ( ! isset( self::$existing_refs[ $ref ] ) ) {
				throw new Content_Exception( sprintf( 'No Custom HTML block with ref "%s" in the saved post.', $ref ) );
			}

			return self::$existing_refs[ $ref ];
		}

		$parents = Catalog::parents_of( $name );

		if ( array() !== $parents && ( null === $parent || ! in_array( $parent, $parents, true ) ) ) {
			throw new Content_Exception( sprintf( 'Block "%s" can only be placed inside %s.', $name, implode( ', ', $parents ) ) );
		}

		$inner_nodes = array();

		if ( isset( $node['inner_blocks'] ) && is_array( $node['inner_blocks'] ) ) {
			$inner_nodes = $node['inner_blocks'];
		} elseif ( 'core/list' === $name && isset( $node['items'] ) && is_array( $node['items'] ) ) {
			foreach ( $node['items'] as $item ) {
				if ( ! is_scalar( $item ) ) {
					throw new Content_Exception( 'List items must be text.' );
				}

				$inner_nodes[] = array(
					'name' => 'core/list-item',
					'text' => (string) $item,
				);
			}
		}

		$inner = array();

		foreach ( $inner_nodes as $child ) {
			if ( ! is_array( $child ) ) {
				throw new Content_Exception( sprintf( 'Inner blocks of "%s" must be objects.', $name ) );
			}

			$inner[] = self::to_parsed_block( $child, $post_type, $name, $depth + 1, $count );
		}

		if ( str_starts_with( $name, 'core/' ) ) {
			return self::core_block( $name, $node, $inner, $post_type );
		}

		$schema = Catalog::block_field_schema( $name );
		$fields = isset( $node['fields'] ) && is_array( $node['fields'] ) ? $node['fields'] : array();
		$data   = self::flatten_fields( $schema, $fields );
		$attrs  = array(
			'name' => $name,
			'data' => $data,
			'mode' => 'preview',
		);

		if ( ! empty( $node['anchor'] ) ) {
			$attrs['anchor'] = sanitize_title( (string) $node['anchor'] );
		}

		$inner_content = array();

		if ( array() !== $inner ) {
			$inner_content[] = "\n";

			foreach ( $inner as $unused ) {
				unset( $unused );
				$inner_content[] = null;
				$inner_content[] = "\n";
			}
		}

		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $inner,
			'innerHTML'    => '',
			'innerContent' => $inner_content,
		);
	}

	/**
	 * @param array<string, mixed>              $node  Input node.
	 * @param array<int, array<string, mixed>>  $inner Parsed children.
	 * @return array<string, mixed>
	 */
	private static function core_block( string $name, array $node, array $inner, string $post_type ): array {
		$attrs         = array();
		$html          = '';
		$inner_content = array();

		if ( isset( $node['html'] ) && is_string( $node['html'] ) && '' !== $node['html'] ) {
			$html = self::block_html( $name, $node['html'], $post_type );
		}

		// Custom classes on the root tag (for example is-style-label-style) go into
		// the block comment too, so the editor does not flag the block as invalid.
		if ( '' !== $html && in_array( $name, array( 'core/paragraph', 'core/heading' ), true ) ) {
			$class_name = self::custom_root_classes( $html, 'core/heading' === $name ? array( 'wp-block-heading' ) : array() );

			if ( '' !== $class_name ) {
				$attrs['className'] = $class_name;
			}
		}

		$text = '';

		if ( isset( $node['text'] ) ) {
			if ( ! is_scalar( $node['text'] ) ) {
				throw new Content_Exception( 'Block text must be text.' );
			}

			$text = (string) $node['text'];
		}

		switch ( $name ) {
			case 'core/paragraph':
				if ( '' === $html ) {
					$html = '<p>' . esc_html( $text ) . '</p>';
				}
				break;

			case 'core/heading':
				$level           = isset( $node['level'] ) ? (int) $node['level'] : 2;
				$level           = min( 6, max( 2, $level ) );
				$attrs['level']  = $level;
				if ( '' === $html ) {
					$html = sprintf( '<h%d class="wp-block-heading">%s</h%d>', $level, esc_html( $text ), $level );
				}
				break;

			case 'core/list':
				$ordered          = ! empty( $node['ordered'] );
				$tag              = $ordered ? 'ol' : 'ul';
				$attrs['ordered'] = $ordered;
				$inner_content    = array( '<' . $tag . ' class="wp-block-list">' . "\n" );
				foreach ( $inner as $unused ) {
					unset( $unused );
					$inner_content[] = null;
					$inner_content[] = "\n";
				}
				$inner_content[] = '</' . $tag . '>';
				$html            = '';
				break;

			case 'core/list-item':
				if ( '' === $html ) {
					$html = '<li>' . esc_html( $text ) . '</li>';
				}
				break;

			case 'core/quote':
				$citation = '';

				if ( isset( $node['citation'] ) ) {
					if ( ! is_scalar( $node['citation'] ) ) {
						throw new Content_Exception( 'Quote citation must be text.' );
					}

					$citation = esc_html( (string) $node['citation'] );
				}
				if ( '' === $html ) {
					$html = '<blockquote class="wp-block-quote"><p>' . esc_html( $text ) . '</p>';
					if ( '' !== $citation ) {
						$html .= '<cite>' . $citation . '</cite>';
					}
					$html .= '</blockquote>';
				}
				break;

			case 'core/image':
				$attachment_id = isset( $node['id'] ) ? absint( $node['id'] ) : 0;
				self::assert_usable_media( $attachment_id, 'image' );
				$attrs['id']       = $attachment_id;
				$attrs['sizeSlug'] = 'large';
				$image             = wp_get_attachment_image( $attachment_id, 'large', false, array( 'class' => 'wp-image-' . $attachment_id ) );
				$html              = '<figure class="wp-block-image size-large">' . $image . '</figure>';
				break;

			case 'core/separator':
				$html = '<hr class="wp-block-separator has-alpha-channel-opacity"/>';
				break;

			case 'core/buttons':
				$inner_content = array( '<div class="wp-block-buttons">' . "\n" );
				foreach ( $inner as $unused ) {
					unset( $unused );
					$inner_content[] = null;
					$inner_content[] = "\n";
				}
				$inner_content[] = '</div>';
				break;

			case 'core/button':
				$url = isset( $node['url'] ) && is_scalar( $node['url'] ) ? esc_url( (string) $node['url'] ) : '';
				if ( '' === $html ) {
					$html = '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $url . '">' . esc_html( $text ) . '</a></div>';
				}
				break;

			case 'core/html':
				if ( '' === $html && '' !== $text ) {
					$html = self::block_html( $name, $text, $post_type );
				}
				break;

			default:
				throw new Content_Exception( sprintf( 'Core block "%s" is not supported.', $name ) );
		}

		if ( '' !== $html && array() === $inner_content ) {
			$inner_content = array( $html );
		}

		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $inner,
			'innerHTML'    => $html,
			'innerContent' => $inner_content,
		);
	}

	/**
	 * @param array<string, mixed> $block Parsed block.
	 * @return array<string, mixed>
	 */
	private static function from_parsed_block( array $block, string $post_type ): array {
		$name = (string) $block['blockName'];
		$item = array(
			'name' => $name,
		);

		if ( str_starts_with( $name, 'core/' ) ) {
			$item['html'] = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';

			if ( isset( $block['attrs']['level'] ) ) {
				$item['level'] = (int) $block['attrs']['level'];
			}

			if ( isset( $block['attrs']['id'] ) ) {
				$item['id'] = (int) $block['attrs']['id'];
			}

			// Send {"name":"core/html","ref":"…"} back in update-post to keep this block unchanged.
			if ( 'core/html' === $name ) {
				$item['ref'] = self::block_ref( $block );
			}
		} else {
			$data   = array();
			$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

			if ( isset( $attrs['data'] ) && is_array( $attrs['data'] ) ) {
				$data = $attrs['data'];
			}

			$item['fields'] = self::unflatten_fields( Catalog::block_field_schema( $name ), $data );
		}

		$children = array();

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $child ) {
				if ( is_array( $child ) && ! empty( $child['blockName'] ) ) {
					$children[] = self::from_parsed_block( $child, $post_type );
				}
			}
		}

		if ( array() !== $children ) {
			$item['inner_blocks'] = $children;
		}

		return $item;
	}

	/**
	 * @param array<int, array<string, mixed>> $schema Field schema.
	 * @param array<string, mixed>             $values Submitted values.
	 * @return array<string, mixed>
	 */
	private static function flatten_fields( array $schema, array $values ): array {
		$data    = array();
		$by_name = array();

		foreach ( $schema as $field ) {
			$by_name[ $field['name'] ] = $field;
		}

		foreach ( $values as $name => $value ) {
			$name = (string) $name;

			if ( ! isset( $by_name[ $name ] ) ) {
				throw new Content_Exception( sprintf( 'Unknown field "%s".', $name ) );
			}

			self::write_field( $data, $by_name[ $name ], $value, '' );
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data   ACF block data, passed by reference.
	 * @param array<string, mixed> $field  Schema field.
	 * @param mixed                $value  Submitted value.
	 */
	private static function write_field( array &$data, array $field, mixed $value, string $prefix ): void {
		$name = $prefix . $field['name'];
		$type = (string) $field['type'];
		$key  = (string) $field['key'];

		if ( 'repeater' === $type ) {
			$rows = is_array( $value ) ? array_values( $value ) : array();

			if ( count( $rows ) > self::MAX_REPEATER_ROWS ) {
				throw new Content_Exception( sprintf( 'Repeater "%s" has too many rows.', $field['name'] ) );
			}

			$data[ $name ] = count( $rows );
			$data[ '_' . $name ] = $key;

			foreach ( $rows as $index => $row ) {
				if ( ! is_array( $row ) ) {
					throw new Content_Exception( sprintf( 'Repeater "%s" rows must be objects.', $field['name'] ) );
				}

				foreach ( $field['sub_fields'] ?? array() as $sub ) {
					if ( ! is_array( $sub ) || ! array_key_exists( $sub['name'], $row ) ) {
						continue;
					}

					self::write_field( $data, $sub, $row[ $sub['name'] ], $name . '_' . $index . '_' );
				}
			}

			return;
		}

		if ( 'group' === $type ) {
			$data[ '_' . $name ] = $key;
			$row                 = is_array( $value ) ? $value : array();

			foreach ( $field['sub_fields'] ?? array() as $sub ) {
				if ( ! is_array( $sub ) || ! array_key_exists( $sub['name'], $row ) ) {
					continue;
				}

				self::write_field( $data, $sub, $row[ $sub['name'] ], $name . '_' );
			}

			return;
		}

		if ( 'flexible_content' === $type ) {
			$rows = is_array( $value ) ? array_values( $value ) : array();

			if ( count( $rows ) > self::MAX_REPEATER_ROWS ) {
				throw new Content_Exception( sprintf( 'Flexible content "%s" has too many rows.', $field['name'] ) );
			}

			$data[ $name ]       = count( $rows );
			$data[ '_' . $name ] = $key;

			foreach ( $rows as $index => $row ) {
				if ( ! is_array( $row ) || ! isset( $row['acf_fc_layout'] ) || ! is_scalar( $row['acf_fc_layout'] ) ) {
					throw new Content_Exception( sprintf( 'Flexible content "%s" needs acf_fc_layout on each row.', $field['name'] ) );
				}

				$layout_name = sanitize_key( (string) $row['acf_fc_layout'] );
				$matched     = null;

				foreach ( $field['layouts'] ?? array() as $layout ) {
					if ( is_array( $layout ) && ( $layout['name'] ?? '' ) === $layout_name && '' !== $layout_name ) {
						$matched = $layout;
						break;
					}
				}

				if ( ! is_array( $matched ) ) {
					throw new Content_Exception( sprintf( 'Layout "%s" is not part of "%s".', $layout_name, $field['name'] ) );
				}

				$data[ $name . '_' . $index . '_acf_fc_layout' ] = $layout_name;
				$subs = $matched['sub_fields'] ?? array();

				foreach ( $subs as $sub ) {
					if ( ! is_array( $sub ) || ! array_key_exists( $sub['name'], $row ) ) {
						continue;
					}

					self::write_field( $data, $sub, $row[ $sub['name'] ], $name . '_' . $index . '_' );
				}
			}

			return;
		}

		$data[ $name ]       = self::store_value( $field, $value );
		$data[ '_' . $name ] = $key;
	}

	/**
	 * @param array<int, array<string, mixed>> $schema Field schema.
	 * @param array<string, mixed>             $data   Raw ACF block data.
	 * @return array<string, mixed>
	 */
	private static function unflatten_fields( array $schema, array $data ): array {
		$values = array();

		foreach ( $schema as $field ) {
			if ( ! self::field_present( $data, $field, '' ) ) {
				continue;
			}

			$values[ $field['name'] ] = self::read_field( $data, $field, '' );
		}

		return $values;
	}

	/**
	 * @param array<string, mixed> $data   Raw data.
	 * @param array<string, mixed> $field  Schema field.
	 */
	private static function field_present( array $data, array $field, string $prefix ): bool {
		$name = $prefix . $field['name'];

		return array_key_exists( $name, $data ) || array_key_exists( '_' . $name, $data );
	}

	/**
	 * @param array<string, mixed> $data  Raw data.
	 * @param array<string, mixed> $field Schema field.
	 */
	private static function read_field( array $data, array $field, string $prefix ): mixed {
		$name = $prefix . $field['name'];
		$type = (string) $field['type'];

		if ( 'repeater' === $type ) {
			$count = isset( $data[ $name ] ) ? (int) $data[ $name ] : 0;
			$rows  = array();

			for ( $index = 0; $index < $count; $index++ ) {
				$row = array();

				foreach ( $field['sub_fields'] ?? array() as $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}

					$row[ $sub['name'] ] = self::read_field( $data, $sub, $name . '_' . $index . '_' );
				}

				$rows[] = $row;
			}

			return $rows;
		}

		if ( 'group' === $type ) {
			$row = array();

			foreach ( $field['sub_fields'] ?? array() as $sub ) {
				if ( ! is_array( $sub ) || ! self::field_present( $data, $sub, $name . '_' ) ) {
					continue;
				}

				$row[ $sub['name'] ] = self::read_field( $data, $sub, $name . '_' );
			}

			return $row;
		}

		return $data[ $name ] ?? null;
	}

	/**
	 * @param array<string, mixed> $field Schema field.
	 */
	private static function store_value( array $field, mixed $value ): mixed {
		$type = (string) $field['type'];

		if ( null === $value || '' === $value ) {
			return '';
		}

		if ( is_object( $value ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" does not accept an object.', $field['name'] ) );
		}

		switch ( $type ) {
			case 'textarea':
			case 'wysiwyg':
			case 'email':
			case 'url':
			case 'oembed':
				if ( ! is_scalar( $value ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" must be text.', $field['name'] ) );
				}

				$string = (string) $value;

				if ( 'webinar_form_embed' === (string) $field['name'] ) {
					return self::hubspot_form_embed( $string );
				}

				if ( 'wysiwyg' === $type ) {
					return self::sanitized_html( $string );
				}

				if ( 'email' === $type ) {
					return sanitize_email( $string );
				}

				if ( 'url' === $type || 'oembed' === $type ) {
					return esc_url_raw( $string );
				}

				return sanitize_textarea_field( $string );

			case 'number':
			case 'range':
				if ( ! is_numeric( $value ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" must be a number.', $field['name'] ) );
				}
				return 0 + $value;

			case 'true_false':
				return $value ? 1 : 0;

			case 'image':
				return self::attachment_id( $value, (string) $field['name'], 'image' );

			case 'file':
				return self::attachment_id( $value, (string) $field['name'], 'file' );

			case 'gallery':
				return self::id_list( $value, (string) $field['name'], 'image' );

			case 'relationship':
				return self::id_list( $value, (string) $field['name'], 'post' );

			case 'link':
				if ( ! is_array( $value ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" must be a link object.', $field['name'] ) );
				}
				$target = isset( $value['target'] ) && is_scalar( $value['target'] ) ? sanitize_text_field( (string) $value['target'] ) : '';

				if ( ! in_array( $target, array( '', '_blank', '_self' ), true ) ) {
					$target = '';
				}

				$url   = isset( $value['url'] ) && is_scalar( $value['url'] ) ? (string) $value['url'] : '';
				$title = isset( $value['title'] ) && is_scalar( $value['title'] ) ? (string) $value['title'] : '';

				return array(
					'url'    => esc_url_raw( $url ),
					'title'  => sanitize_text_field( $title ),
					'target' => $target,
				);

			case 'repeater':
			case 'group':
				return self::store_rows( $field, $value );

			case 'post_object':
				return self::post_object_id( $field, $value );

			case 'checkbox':
			case 'select':
				if ( is_array( $value ) ) {
					$clean = array();

					foreach ( $value as $item ) {
						if ( ! is_scalar( $item ) ) {
							throw new Content_Exception( sprintf( 'Field "%s" must be text.', $field['name'] ) );
						}

						$clean[] = sanitize_text_field( (string) $item );
					}

					return $clean;
				}

				if ( ! is_scalar( $value ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" must be text.', $field['name'] ) );
				}

				return sanitize_text_field( (string) $value );

			default:
				if ( is_array( $value ) || ! is_scalar( $value ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" (%s) does not accept a list.', $field['name'], $type ) );
				}
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Post-level repeater or group. ACF accepts rows keyed by sub field key.
	 *
	 * @param array<string, mixed> $field Schema field.
	 * @return array<int|string, mixed>
	 */
	private static function store_rows( array $field, mixed $value ): array {
		$is_group = 'group' === (string) $field['type'];

		if ( ! is_array( $value ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" needs %s.', $field['name'], $is_group ? 'an object' : 'a list of rows' ) );
		}

		$rows = $is_group ? array( $value ) : array_values( $value );

		if ( count( $rows ) > self::MAX_REPEATER_ROWS ) {
			throw new Content_Exception( sprintf( 'Repeater "%s" has too many rows.', $field['name'] ) );
		}

		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new Content_Exception( sprintf( 'Rows of "%s" must be objects.', $field['name'] ) );
			}

			$clean = array();

			foreach ( $field['sub_fields'] ?? array() as $sub ) {
				if ( ! is_array( $sub ) || ! array_key_exists( $sub['name'], $row ) ) {
					continue;
				}

				$clean[ (string) $sub['key'] ] = self::store_value( $sub, $row[ $sub['name'] ] );
			}

			$out[] = $clean;
		}

		return $is_group ? ( $out[0] ?? array() ) : $out;
	}

	/**
	 * A post object field, such as a Modal picker. The post must be readable and
	 * match the post types the field allows.
	 *
	 * @param array<string, mixed> $field Schema field.
	 */
	private static function post_object_id( array $field, mixed $value ): int {
		if ( is_array( $value ) && isset( $value['id'] ) ) {
			$value = $value['id'];
		}

		if ( ! is_scalar( $value ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" needs a post ID.', $field['name'] ) );
		}

		$id    = absint( $value );
		$types = self::allowed_post_types( $field );

		if ( $id <= 0 || ! get_post( $id ) || ! current_user_can( 'read_post', $id ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" needs a post you can read.', $field['name'] ) );
		}

		if ( array() !== $types && ! in_array( get_post_type( $id ), $types, true ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" only accepts: %s.', $field['name'], implode( ', ', $types ) ) );
		}

		return $id;
	}

	/**
	 * @param array<string, mixed> $field Schema field.
	 * @return array<int, string>
	 */
	private static function allowed_post_types( array $field ): array {
		if ( isset( $field['post_type'] ) && is_array( $field['post_type'] ) ) {
			return array_values( array_filter( array_map( 'strval', $field['post_type'] ) ) );
		}

		if ( function_exists( 'acf_get_field' ) && ! empty( $field['key'] ) ) {
			$acf = acf_get_field( (string) $field['key'] );

			if ( is_array( $acf ) && ! empty( $acf['post_type'] ) ) {
				return array_values( array_filter( array_map( 'strval', (array) $acf['post_type'] ) ) );
			}
		}

		return array();
	}

	/**
	 * Confirm an attachment can be embedded. SVG and HTML are rejected.
	 */
	public static function assert_usable_media( int $id, string $kind ): void {
		self::attachment_id( $id, 'media', $kind );
	}

	private static function attachment_id( mixed $value, string $name, string $kind ): int {
		if ( is_array( $value ) && isset( $value['id'] ) ) {
			$value = $value['id'];
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" needs an attachment ID.', $name ) );
		}

		$id = absint( $value );

		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'read_post', $id ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" needs an attachment ID.', $name ) );
		}

		$path = (string) get_attached_file( $id );
		$mime = (string) get_post_mime_type( $id );
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		// An SVG already in the media library may be referenced as an image.
		// Uploading SVG stays blocked; the file itself must also look inert.
		if ( 'image/svg+xml' === $mime && 'svg' === $ext && in_array( $kind, array( 'image', 'file' ), true ) ) {
			if ( ! self::svg_is_inert( $path ) ) {
				throw new Content_Exception( sprintf( 'Field "%s": that SVG contains scripts or external references.', $name ) );
			}

			return $id;
		}

		if ( ! self::mime_allowed( $mime, $kind ) || self::extension_blocked( $ext ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" does not allow that file type.', $name ) );
		}

		return $id;
	}

	/**
	 * Reject SVG files that could run code if opened directly: scripts, event
	 * handlers, javascript: URLs, foreignObject, and external references.
	 */
	private static function svg_is_inert( string $path ): bool {
		if ( '' === $path || ! is_readable( $path ) || filesize( $path ) > 1048576 ) {
			return false;
		}

		$svg = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local attachment.

		if ( '' === $svg || ! preg_match( '/<svg[\s>]/i', $svg ) ) {
			return false;
		}

		$patterns = array(
			'/<script\b/i',
			'/<foreignObject\b/i',
			'/<!ENTITY/i',
			'/\son[a-z]+\s*=/i',
			'/javascript\s*:/i',
			'/(?:xlink:)?href\s*=\s*["\']\s*(?!#|data:image\/)[^"\']+/i',
			'/@import\b/i',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $svg ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * HubSpot form snippet for the webinar registration field.
	 *
	 * The usual textarea sanitizer removes script tags, which deletes the embed.
	 * Only js.hsforms.net and an hbspt.forms.create call are kept.
	 */
	private static function hubspot_form_embed( string $html ): string {
		$html = trim( preg_replace( '/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html ) ?? '' );

		if ( '' === $html || ! preg_match( '/hbspt\.forms\.create/i', $html ) ) {
			throw new Content_Exception( 'The form embed must be a HubSpot form snippet.' );
		}

		if ( preg_match( '/<script\b[^>]*\bsrc\s*=\s*([\'"])(.*?)\1/i', $html, $src ) && ! preg_match( '#^https?:\/\/js\.hsforms\.net\/#i', $src[2] ) ) {
			throw new Content_Exception( 'The form embed can only load the HubSpot script.' );
		}

		return $html;
	}

	/**
	 * Post HTML allowlist, including for administrators. MCP input must not keep scripts.
	 */
	private static function sanitized_html( string $html ): string {
		return wp_kses( $html, wp_kses_allowed_html( 'post' ) );
	}

	/**
	 * HTML for a core block. Custom HTML keeps its own <style> and <script> only
	 * when the post type allows raw HTML, the user has unfiltered_html, and the
	 * markup is isolated. Everything else goes through the post allowlist.
	 */
	private static function block_html( string $name, string $html, string $post_type ): string {
		if ( 'core/html' === $name && Access::allows_raw_html( $post_type ) && current_user_can( 'unfiltered_html' ) ) {
			self::assert_isolated_html( $html );
			return $html;
		}

		return self::sanitized_html( $html );
	}

	/**
	 * Raw Custom HTML must not reach the rest of the page:
	 * - one data-slot="…" root, and every CSS selector starts with it;
	 * - no global CSS (@import, @font-face, :root, html, body);
	 * - scripts are inline IIFEs, with no src;
	 * - no inline event handlers, javascript: URLs, iframes, or document-level tags.
	 */
	private static function assert_isolated_html( string $html ): void {
		if ( ! preg_match( '/\bdata-slot\s*=\s*"([a-z0-9][a-z0-9_-]*)"/i', $html, $slot ) ) {
			throw new Content_Exception( 'Custom HTML needs a root element with data-slot="name".' );
		}

		$scope = '[data-slot="' . $slot[1] . '"]';

		// Look at markup without script and style bodies, which hold JS and CSS text.
		$markup = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html );

		if ( preg_match( '/<(iframe|object|embed|link|meta|base|form)\b/i', $markup, $tag ) ) {
			throw new Content_Exception( sprintf( 'Custom HTML cannot contain <%s>.', strtolower( $tag[1] ) ) );
		}

		if ( preg_match( '/\son[a-z]+\s*=/i', $markup ) || preg_match( '/javascript\s*:/i', $markup ) ) {
			throw new Content_Exception( 'Custom HTML cannot use inline event handlers or javascript: URLs. Put the code in the scoped script.' );
		}

		preg_match_all( '#<style\b[^>]*>(.*?)</style\s*>#is', $html, $styles );

		foreach ( $styles[1] as $css ) {
			self::assert_scoped_css( (string) $css, $scope );
		}

		preg_match_all( '#<script\b([^>]*)>(.*?)</script\s*>#is', $html, $scripts, PREG_SET_ORDER );

		foreach ( $scripts as $script ) {
			if ( preg_match( '/\bsrc\s*=/i', $script[1] ) ) {
				throw new Content_Exception( 'Custom HTML cannot load external scripts.' );
			}

			if ( preg_match( '/\btype\s*=\s*["\']?module/i', $script[1] ) ) {
				throw new Content_Exception( 'Custom HTML scripts cannot be modules.' );
			}

			$code = trim( (string) $script[2] );

			if ( '' !== $code && ! preg_match( '/^(?:"use strict";\s*)?[!;]?\s*\(\s*(?:function\b|\(\s*\)\s*=>|async\b)/', $code ) ) {
				throw new Content_Exception( 'Custom HTML scripts must be wrapped in an IIFE, for example (function(){ … })();' );
			}
		}
	}

	/**
	 * Every selector must start with the block scope. Keyframe steps are allowed.
	 */
	private static function assert_scoped_css( string $css, string $scope ): void {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		if ( preg_match( '/@(import|font-face|namespace|charset|page|property|layer)\b/i', $css, $rule ) ) {
			throw new Content_Exception( sprintf( 'Custom HTML CSS cannot use @%s.', strtolower( $rule[1] ) ) );
		}

		// Text right before each "{" is a selector list or an at-rule prelude.
		// Nested CSS must repeat the scope too; that keeps the check simple.
		preg_match_all( '/([^{};]+)\{/', $css, $preludes );
		$in_keyframes = false;

		foreach ( $preludes[1] as $prelude ) {
			$prelude = trim( $prelude );

			if ( '' === $prelude ) {
				continue;
			}

			if ( preg_match( '/^@(-[a-z]+-)?keyframes\b/i', $prelude ) ) {
				$in_keyframes = true;
				continue;
			}

			if ( preg_match( '/^@(media|supports|container)\b/i', $prelude ) ) {
				$in_keyframes = false;
				continue;
			}

			foreach ( explode( ',', $prelude ) as $selector ) {
				$selector = trim( $selector );

				if ( '' === $selector ) {
					continue;
				}

				if ( $in_keyframes && preg_match( '/^(from|to|\d+(\.\d+)?%)$/i', $selector ) ) {
					continue;
				}

				if ( ! str_starts_with( $selector, $scope ) ) {
					throw new Content_Exception( sprintf( 'CSS selector "%s" must start with %s.', $selector, $scope ) );
				}
			}
		}
	}

	/**
	 * Classes on the root tag other than the block's own default class.
	 *
	 * @param array<int, string> $defaults Classes the block adds itself.
	 */
	private static function custom_root_classes( string $html, array $defaults ): string {
		if ( ! preg_match( '/^\s*<[a-z0-9]+\b[^>]*\bclass\s*=\s*"([^"]*)"/i', $html, $match ) ) {
			return '';
		}

		$classes = array_filter(
			preg_split( '/\s+/', trim( $match[1] ) ) ?: array(),
			static function ( string $class ) use ( $defaults ): bool {
				return '' !== $class && ! in_array( $class, $defaults, true );
			}
		);

		return implode( ' ', array_map( 'sanitize_html_class', $classes ) );
	}

	private static function mime_allowed( string $mime, string $kind ): bool {
		if ( '' === $mime || str_contains( $mime, 'svg' ) || in_array( $mime, array( 'text/html', 'application/xhtml+xml', 'application/xml', 'text/xml' ), true ) ) {
			return false;
		}

		if ( 'image' === $kind ) {
			return str_starts_with( $mime, 'image/' );
		}

		return str_starts_with( $mime, 'image/' ) || str_starts_with( $mime, 'video/' ) || 'application/pdf' === $mime;
	}

	private static function extension_blocked( string $ext ): bool {
		return in_array( $ext, array( 'svg', 'svgz', 'html', 'htm', 'xhtml', 'php', 'phtml', 'phar', 'js', 'xml' ), true );
	}

	/**
	 * @return array<int, int>
	 */
	private static function id_list( mixed $value, string $name, string $kind ): array {
		if ( ! is_array( $value ) ) {
			throw new Content_Exception( sprintf( 'Field "%s" must be a list of IDs.', $name ) );
		}

		if ( count( $value ) > self::MAX_REPEATER_ROWS ) {
			throw new Content_Exception( sprintf( 'Field "%s" has too many items.', $name ) );
		}

		$ids = array();

		foreach ( $value as $item ) {
			if ( 'post' === $kind ) {
				$id = absint( is_array( $item ) ? ( $item['id'] ?? 0 ) : $item );

				if ( $id <= 0 || ! get_post( $id ) || ! current_user_can( 'read_post', $id ) ) {
					throw new Content_Exception( sprintf( 'Field "%s" contains a post you cannot read.', $name ) );
				}

				$ids[] = $id;
				continue;
			}

			$ids[] = self::attachment_id( $item, $name, 'image' );
		}

		return $ids;
	}

	/**
	 * Resolve a term ID. A string is a name. An object may set name, slug, and parent.
	 *
	 * Parent is a name, slug, or numeric ID. On a hierarchical taxonomy the parent
	 * is created when missing, and an existing term is moved under it.
	 *
	 * @param mixed        $term Term ID, name, or {name, slug, parent}.
	 * @param \WP_Taxonomy $tax  Taxonomy object.
	 */
	private static function resolve_term( string $taxonomy, mixed $term, bool $create_missing, \WP_Taxonomy $tax ): int {
		$parent_id = 0;

		if ( is_array( $term ) ) {
			if ( array_key_exists( 'parent', $term ) && null !== $term['parent'] && '' !== $term['parent'] ) {
				if ( ! $tax->hierarchical ) {
					throw new Content_Exception( sprintf( 'Taxonomy "%s" cannot have parent terms.', $taxonomy ) );
				}

				$parent_id = self::resolve_term( $taxonomy, $term['parent'], $create_missing, $tax );
			}

			if ( isset( $term['id'] ) && ( is_int( $term['id'] ) || ( is_string( $term['id'] ) && ctype_digit( $term['id'] ) ) ) ) {
				return self::term_with_parent( $taxonomy, (int) $term['id'], $parent_id, $tax );
			}

			$name = '';
			$slug = '';

			if ( isset( $term['name'] ) && is_scalar( $term['name'] ) ) {
				$name = sanitize_text_field( (string) $term['name'] );
				$slug = sanitize_title( $name );
			}

			if ( isset( $term['slug'] ) && is_scalar( $term['slug'] ) && '' !== (string) $term['slug'] ) {
				$slug = sanitize_title( (string) $term['slug'] );

				if ( '' === $name ) {
					$name = $slug;
				}
			}

			if ( '' === $slug ) {
				throw new Content_Exception( sprintf( 'Empty term in %s.', $taxonomy ) );
			}
		} elseif ( is_int( $term ) || ( is_string( $term ) && ctype_digit( $term ) ) ) {
			return self::term_with_parent( $taxonomy, (int) $term, 0, $tax );
		} else {
			$name = sanitize_text_field( (string) $term );
			$slug = sanitize_title( $name );

			if ( '' === $slug ) {
				throw new Content_Exception( sprintf( 'Empty term in %s.', $taxonomy ) );
			}
		}

		$found = get_term_by( 'slug', $slug, $taxonomy );

		if ( $found instanceof \WP_Term ) {
			return self::maybe_set_parent( $found, $taxonomy, $parent_id, $tax );
		}

		if ( ! $create_missing ) {
			throw new Content_Exception( sprintf( 'Term "%s" does not exist in %s. Creating terms is turned off.', $slug, $taxonomy ) );
		}

		if ( ! current_user_can( $tax->cap->edit_terms ) ) {
			throw new Content_Exception( sprintf( 'You cannot create %s terms.', $taxonomy ) );
		}

		$args = array( 'slug' => $slug );

		if ( $parent_id > 0 ) {
			$args['parent'] = $parent_id;
		}

		$created = wp_insert_term( $name, $taxonomy, $args );

		if ( is_wp_error( $created ) ) {
			throw new Content_Exception( $created->get_error_message() );
		}

		return (int) $created['term_id'];
	}

	/**
	 * Load a term by ID and apply a parent when one was requested.
	 */
	private static function term_with_parent( string $taxonomy, int $term_id, int $parent_id, \WP_Taxonomy $tax ): int {
		$found = get_term( $term_id, $taxonomy );

		if ( ! $found instanceof \WP_Term ) {
			throw new Content_Exception( sprintf( 'Term %d was not found in %s.', $term_id, $taxonomy ) );
		}

		return self::maybe_set_parent( $found, $taxonomy, $parent_id, $tax );
	}

	/**
	 * Move an existing term under a parent. A zero parent leaves the term where it is.
	 */
	private static function maybe_set_parent( \WP_Term $term, string $taxonomy, int $parent_id, \WP_Taxonomy $tax ): int {
		if ( $parent_id <= 0 || (int) $term->parent === $parent_id ) {
			return (int) $term->term_id;
		}

		if ( $parent_id === (int) $term->term_id ) {
			throw new Content_Exception( sprintf( 'Term "%s" cannot be its own parent.', $term->name ) );
		}

		if ( ! current_user_can( $tax->cap->edit_terms ) ) {
			throw new Content_Exception( sprintf( 'You cannot edit %s terms.', $taxonomy ) );
		}

		$updated = wp_update_term(
			(int) $term->term_id,
			$taxonomy,
			array(
				'parent' => $parent_id,
			)
		);

		if ( is_wp_error( $updated ) ) {
			throw new Content_Exception( $updated->get_error_message() );
		}

		return (int) $term->term_id;
	}
}
