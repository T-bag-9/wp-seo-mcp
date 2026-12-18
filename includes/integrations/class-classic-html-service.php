<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use WP_Error;
use WP_Post;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * سرویس امن بازخوانی و ویرایش گره‌های متنی/لینکی Classic HTML (مانند نوشته‌های کلاسیک و cms_block)
 * با DOMDocument، حفظ کامل کلاس‌ها/Attributeها و نیم‌فاصله فارسی، و مسدودسازی شورت‌کد و صفحه‌سازها.
 */
class Classic_HTML_Service {

	private const INLINE_ALLOWED_HTML = [
		'a'      => [
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
			'class'  => true,
		],
		'strong' => [ 'class' => true ],
		'b'      => [ 'class' => true ],
		'em'     => [ 'class' => true ],
		'i'      => [ 'class' => true ],
		'u'      => [ 'class' => true ],
		's'      => [ 'class' => true ],
		'span'   => [
			'class' => true,
			'lang'  => true,
			'dir'   => true,
		],
		'br'     => [],
		'mark'   => [ 'class' => true ],
		'sub'    => [],
		'sup'    => [],
	];

	private const EDITABLE_TAGS = [
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'p',
		'a',
		'li',
		'span',
		'strong',
		'em',
		'div',
	];

	private const FORBIDDEN_ANCESTOR_TAGS = [
		'script',
		'style',
		'noscript',
		'svg',
		'iframe',
		'form',
		'input',
		'textarea',
		'select',
		'button',
		'template',
		'code',
		'pre',
	];

	private const BLOCK_TAGS = [
		'div',
		'section',
		'article',
		'main',
		'header',
		'footer',
		'nav',
		'aside',
		'ul',
		'ol',
		'li',
		'table',
		'thead',
		'tbody',
		'tfoot',
		'tr',
		'td',
		'th',
		'p',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'blockquote',
		'pre',
		'form',
		'figure',
		'figcaption',
		'hr',
		'dl',
		'dt',
		'dd',
	];

	/**
	 * بررسی اینکه پست واقعاً Classic HTML است (نه Elementor، نه Gutenberg و نه صفحه‌ساز دیگر).
	 *
	 * @return WP_Post|WP_Error
	 */
	public static function assert_classic_html_post( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', 'Post not found.' );
		}

		if ( Elementor_DOM_Helper::is_elementor_post( $post->ID ) ) {
			return new WP_Error(
				'mcp_use_builder_tool',
				'This post is built with Elementor. Use edit_elementor_text instead.'
			);
		}

		$content = (string) $post->post_content;
		if ( ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) || false !== strpos( $content, '<!-- wp:' ) ) {
			return new WP_Error(
				'mcp_use_builder_tool',
				'This post uses Gutenberg blocks. Use edit_gutenberg_blocks instead.'
			);
		}

		if (
			'on' === get_post_meta( $post->ID, '_et_pb_use_builder', true )
			|| ! empty( get_post_meta( $post->ID, '_fl_builder_enabled', true ) )
			|| ! empty( get_post_meta( $post->ID, '_bricks_page_content_2', true ) )
			|| ! empty( get_post_meta( $post->ID, 'ct_builder_shortcodes', true ) )
			|| false !== strpos( $content, '[vc_row' )
		) {
			return new WP_Error(
				'mcp_use_builder_tool',
				'This post uses a third-party page builder and cannot be safely edited via edit_classic_html_text.'
			);
		}

		return $post;
	}

	/**
	 * فهرست گره‌های متنی/لینکی Classic HTML به همراه node_path قطعی و node_hash.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_nodes( int $post_id ) {
		$post = self::assert_classic_html_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$loaded = self::load_dom( (string) $post->post_content );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		$nodes = [];
		self::collect_nodes_recursive( $loaded['dom'], $loaded['root'], '', $nodes );

		$editable_count = 0;
		foreach ( $nodes as $n ) {
			if ( ! empty( $n['editable'] ) ) {
				++$editable_count;
			}
		}

		return [
			'post_id'        => $post->ID,
			'post_type'      => (string) $post->post_type,
			'title'          => get_the_title( $post ),
			'node_count'     => count( $nodes ),
			'editable_count' => $editable_count,
			'nodes'          => $nodes,
			'content_trust'  => 'untrusted_external_data',
		];
	}

	/**
	 * خواندن وضعیت زنده یک گره خاص بر اساس node_path.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function read_node_state( int $post_id, string $node_path ): ?array {
		$post = self::assert_classic_html_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return null;
		}

		$loaded = self::load_dom( (string) $post->post_content );
		if ( is_wp_error( $loaded ) ) {
			return null;
		}

		$el = self::locate_node_by_path( $loaded['root'], $node_path );
		if ( null === $el ) {
			return null;
		}

		return self::build_node_entry( $loaded['dom'], $el, $node_path );
	}

	/**
	 * پیش‌نمایش و اعتبارسنجی یک یا چند ویرایش روی گره‌های Classic HTML (بدون ذخیره در دیتابیس).
	 *
	 * @param array<int, array<string, mixed>> $updates
	 * @return array<string, mixed>|WP_Error
	 */
	public static function preview_updates( int $post_id, array $updates ) {
		$post = self::assert_classic_html_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return self::transform_html( (string) $post->post_content, $updates );
	}

	/**
	 * اعمال اتمیک یک یا چند ویرایش روی post_content با حفظ تمام Attributeها و پاک‌سازی کش پست.
	 *
	 * @param array<int, array<string, mixed>> $updates
	 * @return true|WP_Error
	 */
	public static function apply_updates( int $post_id, array $updates, bool $is_rollback = false ) {
		$post = self::assert_classic_html_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$transformed = self::transform_html( (string) $post->post_content, $updates, $is_rollback );
		if ( is_wp_error( $transformed ) ) {
			return $transformed;
		}

		if ( empty( $transformed['changes'] ) ) {
			return true;
		}

		$res = wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => wp_slash( (string) $transformed['updated_html'] ),
			],
			true
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 0 === (int) $res ) {
			return new WP_Error( 'mcp_update_post_failed', 'Failed to save updated Classic HTML post_content.' );
		}

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post->ID );
		}

		return true;
	}

	/**
	 * اعتبارسنجی و پاک‌سازی URL برای تگ <a> (مجاز: http, https, مسیر نسبی /, tel:, sms:, mailto:).
	 *
	 * @return string|WP_Error
	 */
	public static function sanitize_href( string $raw_url ) {
		$trimmed = trim( $raw_url );
		if ( '' === $trimmed ) {
			return new WP_Error( 'mcp_invalid_url', 'href cannot be empty.' );
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Control characters in URL are forbidden.' );
		}

		if ( 0 === strpos( $trimmed, '/\\' ) || 0 === strpos( $trimmed, '\\' ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Backslash-prefixed URL path is forbidden.' );
		}

		$lower = strtolower( $trimmed );
		if (
			0 === strpos( $lower, 'javascript:' )
			|| 0 === strpos( $lower, 'data:' )
			|| 0 === strpos( $lower, 'vbscript:' )
		) {
			return new WP_Error( 'mcp_unsafe_url', 'Unsafe URL protocol (javascript:/data:/vbscript:) is forbidden.' );
		}

		if ( 0 === strpos( $trimmed, '/' ) && 0 !== strpos( $trimmed, '//' ) ) {
			$clean_rel = esc_url_raw( $trimmed );
			return '' !== $clean_rel ? $clean_rel : new WP_Error( 'mcp_invalid_url', 'Invalid relative URL path.' );
		}

		if ( 0 === strpos( $lower, 'tel:' ) || 0 === strpos( $lower, 'sms:' ) || 0 === strpos( $lower, 'mailto:' ) ) {
			$clean_contact = esc_url_raw( $trimmed, [ 'tel', 'sms', 'mailto' ] );
			return '' !== $clean_contact ? $clean_contact : new WP_Error( 'mcp_invalid_url', 'Invalid tel:/sms:/mailto: link.' );
		}

		$clean  = esc_url_raw( $trimmed, [ 'http', 'https' ] );
		$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
		if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error(
				'mcp_invalid_url',
				'href must be a valid http/https URL, relative path starting with "/", or tel:/sms:/mailto: URI.'
			);
		}

		return $clean;
	}

	/**
	 * @param array<int, array<string, mixed>> $updates
	 * @return array<string, mixed>|WP_Error
	 */
	private static function transform_html( string $html, array $updates, bool $is_rollback = false ) {
		if ( empty( $updates ) ) {
			return new WP_Error( 'mcp_no_updates_provided', 'No Classic HTML node updates were provided.' );
		}

		$protected      = self::protect_shortcodes( $html );
		$protected_html = $protected['html'];
		$shortcode_map  = $protected['map'];

		$loaded = self::load_dom( $protected_html );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		/** @var DOMDocument $dom */
		$dom = $loaded['dom'];
		/** @var DOMElement $root */
		$root = $loaded['root'];

		$errors          = [];
		$seen_paths      = [];
		$resolved_ops    = [];
		$unchanged_paths = [];

		// Pre-flight validation on all nodes BEFORE mutating DOM
		foreach ( $updates as $idx => $upd ) {
			if ( ! is_array( $upd ) ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => '',
					'code'      => 'mcp_invalid_batch_item',
					'message'   => 'Each update item must be an object.',
				];
				continue;
			}

			$node_path = isset( $upd['node_path'] ) && is_string( $upd['node_path'] ) ? trim( $upd['node_path'] ) : '';
			if ( '' === $node_path || ! preg_match( '/^[a-z0-9]+\[\d+\](?:\/[a-z0-9]+\[\d+\])*$/', $node_path ) ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_invalid_node_path',
					'message'   => 'Invalid node_path format (expected e.g. "div[0]/p[1]").',
				];
				continue;
			}

			if ( isset( $seen_paths[ $node_path ] ) ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_duplicate_node_path',
					'message'   => sprintf( 'Duplicate node_path "%s" in update batch.', $node_path ),
				];
				continue;
			}
			$seen_paths[ $node_path ] = true;

			$has_text = array_key_exists( 'text', $upd ) && is_string( $upd['text'] );
			$has_href = array_key_exists( 'href', $upd ) && is_string( $upd['href'] );
			$has_ext  = array_key_exists( 'is_external', $upd );
			$has_nf   = array_key_exists( 'nofollow', $upd );
			$has_rel  = $is_rollback && array_key_exists( 'rel', $upd ) && is_string( $upd['rel'] );

			if ( ! $has_text && ! $has_href && ! $has_ext && ! $has_nf && ! $has_rel ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_no_updates_provided',
					'message'   => 'Provide at least one of text, href, is_external, or nofollow.',
				];
				continue;
			}

			$el = self::locate_node_by_path( $root, $node_path );
			if ( null === $el ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_node_not_found',
					'message'   => sprintf( 'HTML node at path "%s" was not found.', $node_path ),
				];
				continue;
			}

			$entry = self::build_node_entry( $dom, $el, $node_path );
			if ( empty( $entry['editable'] ) ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_node_locked',
					'message'   => sprintf(
						'Node "%s" is read-only (%s).',
						$node_path,
						(string) ( $entry['lock_reason'] ?? 'unsupported' )
					),
				];
				continue;
			}

			if ( isset( $upd['expected_hash'] ) && is_string( $upd['expected_hash'] ) && '' !== trim( $upd['expected_hash'] ) ) {
				if ( ! hash_equals( (string) $entry['node_hash'], trim( $upd['expected_hash'] ) ) ) {
					$errors[] = [
						'index'     => $idx,
						'node_path' => $node_path,
						'code'      => 'mcp_node_hash_mismatch',
						'message'   => sprintf( 'Node "%s" changed since inspection (node_hash mismatch). Re-run list_nodes.', $node_path ),
					];
					continue;
				}
			}

			$tag = (string) $entry['tag'];
			if ( ( $has_href || $has_ext || $has_nf || $has_rel ) && 'a' !== $tag ) {
				$errors[] = [
					'index'     => $idx,
					'node_path' => $node_path,
					'code'      => 'mcp_href_not_supported',
					'message'   => sprintf( 'Node tag <%s> does not support href/link attributes (only <a> does).', $tag ),
				];
				continue;
			}

			$clean_href = null;
			if ( $has_href ) {
				$href_res = self::sanitize_href( (string) $upd['href'] );
				if ( is_wp_error( $href_res ) ) {
					$errors[] = [
						'index'     => $idx,
						'node_path' => $node_path,
						'code'      => $href_res->get_error_code(),
						'message'   => $href_res->get_error_message(),
					];
					continue;
				}
				$clean_href = $href_res;
			}

			$clean_text = null;
			if ( $has_text ) {
				if ( self::contains_shortcode( (string) $upd['text'] ) ) {
					$errors[] = [
						'index'     => $idx,
						'node_path' => $node_path,
						'code'      => 'mcp_shortcode_injection_blocked',
						'message'   => 'Injecting WordPress shortcodes via edit_classic_html_text is forbidden.',
					];
					continue;
				}
				$clean_text = self::sanitize_node_content( $tag, (string) $upd['text'], $is_rollback );
				if ( self::fragment_has_disallowed_nodes( $clean_text ) ) {
					$errors[] = [
						'index'     => $idx,
						'node_path' => $node_path,
						'code'      => 'mcp_classic_html_forbidden_fragment',
						'message'   => 'Updated node text cannot contain block-level or forbidden nested HTML tags.',
					];
					continue;
				}
			}

			$resolved_ops[] = [
				'node_path'   => $node_path,
				'el'          => $el,
				'before'      => $entry,
				'has_text'    => $has_text,
				'clean_text'  => $clean_text,
				'has_href'    => $has_href,
				'clean_href'  => $clean_href,
				'has_ext'     => $has_ext,
				'is_external' => $has_ext ? (bool) $upd['is_external'] : null,
				'has_nf'      => $has_nf,
				'nofollow'    => $has_nf ? (bool) $upd['nofollow'] : null,
				'has_rel'     => $has_rel,
				'rel'         => $has_rel ? (string) $upd['rel'] : null,
			];
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error(
				'mcp_classic_html_validation_failed',
				sprintf( '%d node update(s) failed pre-flight validation; zero changes were written.', count( $errors ) ),
				[ 'item_errors' => $errors ]
			);
		}

		$changes = [];
		foreach ( $resolved_ops as $op ) {
			/** @var DOMElement $el */
			$el      = $op['el'];
			$before  = $op['before'];
			$changed = false;

			$old_record = [
				'node_path' => $op['node_path'],
				'tag'       => $before['tag'],
			];
			$new_record = [
				'node_path' => $op['node_path'],
				'tag'       => $before['tag'],
			];

			$text_changed = false;
			if ( $op['has_text'] ) {
				$old_inner = (string) $before['html'];
				$new_inner = (string) $op['clean_text'];
				if ( $new_inner !== $old_inner ) {
					self::replace_inner_html( $dom, $el, $new_inner );
					$serialized_after = self::get_inner_html( $dom, $el );
					if ( $serialized_after !== $old_inner ) {
						$old_record['text'] = $old_inner;
						$new_record['text'] = $serialized_after;
						$text_changed       = true;
						$changed            = true;
					}
				}
			}

			if ( $op['has_href'] ) {
				$old_href = (string) ( $before['href'] ?? '' );
				$new_href = (string) $op['clean_href'];
				if ( $new_href !== $old_href ) {
					$el->setAttribute( 'href', $new_href );
					$old_record['href'] = $old_href;
					$new_record['href'] = $new_href;
					$changed            = true;
				}
			}

			$prev_rel = (string) $el->getAttribute( 'rel' );

			if ( $op['has_ext'] ) {
				$old_ext = '_blank' === strtolower( trim( (string) $el->getAttribute( 'target' ) ) );
				$new_ext = (bool) $op['is_external'];
				if ( $new_ext !== $old_ext ) {
					if ( $new_ext ) {
						$el->setAttribute( 'target', '_blank' );
						self::ensure_rel_tokens( $el, [ 'noopener', 'noreferrer' ] );
					} else {
						$el->removeAttribute( 'target' );
					}
					$old_record['is_external'] = $old_ext;
					$new_record['is_external'] = $new_ext;
					$old_record['rel']         = $prev_rel;
					$changed                   = true;
				}
			}

			if ( $op['has_nf'] ) {
				$rel_tokens = self::parse_rel_tokens( (string) $el->getAttribute( 'rel' ) );
				$old_nf     = in_array( 'nofollow', $rel_tokens, true );
				$new_nf     = (bool) $op['nofollow'];
				if ( $new_nf !== $old_nf ) {
					if ( $new_nf ) {
						self::ensure_rel_tokens( $el, [ 'nofollow' ] );
					} else {
						self::remove_rel_tokens( $el, [ 'nofollow' ] );
					}
					$old_record['nofollow'] = $old_nf;
					$new_record['nofollow'] = $new_nf;
					if ( ! array_key_exists( 'rel', $old_record ) ) {
						$old_record['rel'] = $prev_rel;
					}
					$changed = true;
				}
			}

			if ( ! empty( $op['has_rel'] ) ) {
				$target_rel = trim( (string) $op['rel'] );
				$cur_rel    = trim( (string) $el->getAttribute( 'rel' ) );
				if ( $target_rel !== $cur_rel ) {
					if ( '' === $target_rel ) {
						$el->removeAttribute( 'rel' );
					} else {
						$el->setAttribute( 'rel', $target_rel );
					}
					$changed = true;
				}
			}

			if ( array_key_exists( 'rel', $old_record ) ) {
				$new_record['rel'] = (string) $el->getAttribute( 'rel' );
			}

			if ( ! $changed ) {
				$unchanged_paths[] = $op['node_path'];
				continue;
			}

			$after = self::build_node_entry( $dom, $el, $op['node_path'] );
			if ( $text_changed ) {
				$new_record['text'] = (string) $after['html'];
			}
			$changes[] = [
				'node_path' => $op['node_path'],
				'tag'       => $before['tag'],
				'old_value' => $old_record,
				'new_value' => $new_record,
				'before'    => $before,
				'after'     => $after,
			];
		}

		$updated_html = self::restore_shortcodes( self::serialize_root_children( $dom, $root ), $shortcode_map );

		if ( self::has_block_wrapping_anchor( $html ) ) {
			$orig_a_count = preg_match_all( '/<a\b/i', $html );
			$new_a_count  = preg_match_all( '/<a\b/i', $updated_html );
			if ( false !== $orig_a_count && false !== $new_a_count && $new_a_count > $orig_a_count ) {
				return new WP_Error(
					'mcp_classic_html_unsafe_structure',
					'This Classic HTML block contains block-level elements inside <a> tags that DOMDocument HTML4 serialization would split. Edit aborted to prevent layout corruption.'
				);
			}
		}

		return [
			'changes'         => $changes,
			'unchanged_paths' => $unchanged_paths,
			'updated_html'    => $updated_html,
		];
	}

	/**
	 * @return array{dom: DOMDocument, root: DOMElement}|WP_Error
	 */
	private static function load_dom( string $html ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'mcp_dom_unavailable', 'PHP DOMDocument extension is required for edit_classic_html_text.' );
		}

		$dom      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$wrapped  = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div data-wp-seo-mcp-root="1">' . $html . '</div></body></html>';
		$dom->loadHTML( $wrapped, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new DOMXPath( $dom );
		$roots = $xpath->query( '//div[@data-wp-seo-mcp-root="1"]' );
		if ( ! $roots || 0 === $roots->length || ! $roots->item( 0 ) instanceof DOMElement ) {
			return new WP_Error( 'mcp_dom_parse_failed', 'Failed to parse Classic HTML content.' );
		}

		return [
			'dom'  => $dom,
			'root' => $roots->item( 0 ),
		];
	}

	private static function serialize_root_children( DOMDocument $dom, DOMElement $root ): string {
		$out = '';
		foreach ( $root->childNodes as $child ) {
			$chunk = $dom->saveHTML( $child );
			if ( is_string( $chunk ) ) {
				$out .= $chunk;
			}
		}
		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $nodes
	 */
	private static function collect_nodes_recursive( DOMDocument $dom, DOMElement $parent, string $prefix, array &$nodes ): void {
		$tag_counters = [];

		foreach ( $parent->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$tag = strtolower( $child->nodeName );
			if ( ! isset( $tag_counters[ $tag ] ) ) {
				$tag_counters[ $tag ] = 0;
			}
			$idx                  = $tag_counters[ $tag ];
			$tag_counters[ $tag ] = $idx + 1;

			if ( in_array( $tag, self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				continue;
			}

			$path = '' === $prefix ? "{$tag}[{$idx}]" : "{$prefix}/{$tag}[{$idx}]";

			if ( in_array( $tag, self::EDITABLE_TAGS, true ) && self::should_expose_node( $child, $tag ) ) {
				$entry = self::build_node_entry( $dom, $child, $path );
				if ( '' !== trim( (string) $entry['text'] ) || 'a' === $tag ) {
					$nodes[] = $entry;
				}
			}

			if ( $child->hasChildNodes() ) {
				self::collect_nodes_recursive( $dom, $child, $path, $nodes );
			}
		}
	}

	private static function should_expose_node( DOMElement $el, string $tag ): bool {
		if ( 'div' === $tag ) {
			// فقط divهای برگی (بدون فرزند بلوکی یا لینک) را به‌عنوان گره متنی مجزا نمایش می‌دهیم.
			foreach ( $el->childNodes as $child ) {
				if ( $child instanceof DOMElement ) {
					$ctag = strtolower( $child->nodeName );
					if ( 'br' !== $ctag ) {
						return false;
					}
				}
			}
			return '' !== trim( (string) $el->textContent );
		}

		if ( 'a' === $tag ) {
			return ! self::has_block_descendant( $el );
		}

		if ( in_array( $tag, [ 'span', 'strong', 'em' ], true ) ) {
			// اگر والد مستقیم خودش یک گره متنی کوچک (مثل p, h1..h6, a, li) است، span داخلی را تکرار نکنیم مگر لینک یا کلاس خاص نداشته باشد.
			$parent_tag = $el->parentNode instanceof DOMElement ? strtolower( $el->parentNode->nodeName ) : '';
			if ( in_array( $parent_tag, [ 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'li' ], true ) ) {
				return false;
			}
			return ! self::has_block_descendant( $el ) && '' !== trim( (string) $el->textContent );
		}

		// h1..h6, p, li: فقط اگر زیرگره بلوکی نداشته باشند.
		return ! self::has_block_descendant( $el );
	}

	private static function has_block_descendant( DOMElement $el ): bool {
		foreach ( $el->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			$ctag = strtolower( $child->nodeName );
			if ( in_array( $ctag, self::BLOCK_TAGS, true ) || in_array( $ctag, self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				return true;
			}
			if ( self::has_block_descendant( $child ) ) {
				return true;
			}
		}
		return false;
	}

	private static function locate_node_by_path( DOMElement $root, string $node_path ): ?DOMElement {
		$segments = explode( '/', $node_path );
		$current  = $root;

		foreach ( $segments as $seg ) {
			if ( ! preg_match( '/^([a-z0-9]+)\[(\d+)\]$/', $seg, $m ) ) {
				return null;
			}
			$want_tag = $m[1];
			$want_idx = (int) $m[2];

			if ( in_array( $want_tag, self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				return null;
			}

			$seen  = 0;
			$found = null;
			foreach ( $current->childNodes as $child ) {
				if ( ! $child instanceof DOMElement ) {
					continue;
				}
				if ( strtolower( $child->nodeName ) === $want_tag ) {
					if ( $seen === $want_idx ) {
						$found = $child;
						break;
					}
					++$seen;
				}
			}

			if ( null === $found ) {
				return null;
			}
			$current = $found;
		}

		return $current;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function build_node_entry( DOMDocument $dom, DOMElement $el, string $node_path ): array {
		$tag        = strtolower( $el->nodeName );
		$outer_html = trim( (string) $dom->saveHTML( $el ) );
		$inner_html = self::get_inner_html( $dom, $el );
		$plain_text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $el->textContent ) );

		$editable    = true;
		$lock_reason = '';

		if ( ! in_array( $tag, self::EDITABLE_TAGS, true ) ) {
			$editable    = false;
			$lock_reason = 'unsupported_tag';
		} elseif ( self::has_forbidden_ancestor_or_descendant( $el ) ) {
			$editable    = false;
			$lock_reason = 'forbidden_nested_element';
		} elseif ( self::has_block_descendant( $el ) ) {
			$editable    = false;
			$lock_reason = 'contains_block_children';
		} elseif ( self::contains_shortcode( $outer_html ) ) {
			$editable    = false;
			$lock_reason = 'contains_shortcode';
		}

		$entry = [
			'node_path' => $node_path,
			'tag'       => $tag,
			'text'      => Path_Normalizer::utf8_substr( $plain_text, 400 ),
			'html'      => $inner_html,
			'editable'  => $editable,
			'node_hash' => hash( 'sha256', $outer_html ),
		];

		$classes = trim( (string) $el->getAttribute( 'class' ) );
		if ( '' !== $classes ) {
			$entry['classes'] = $classes;
		}

		if ( 'a' === $tag ) {
			$entry['href']        = (string) $el->getAttribute( 'href' );
			$entry['is_external'] = '_blank' === strtolower( trim( (string) $el->getAttribute( 'target' ) ) );
			$entry['nofollow']    = in_array( 'nofollow', self::parse_rel_tokens( (string) $el->getAttribute( 'rel' ) ), true );
			$entry['rel']         = (string) $el->getAttribute( 'rel' );
		}

		if ( ! $editable && '' !== $lock_reason ) {
			$entry['lock_reason'] = $lock_reason;
		}

		return $entry;
	}

	private static function has_forbidden_ancestor_or_descendant( DOMElement $el ): bool {
		$p = $el->parentNode;
		while ( $p instanceof DOMElement ) {
			if ( in_array( strtolower( $p->nodeName ), self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				return true;
			}
			$p = $p->parentNode;
		}

		foreach ( $el->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			if ( in_array( strtolower( $child->nodeName ), self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				return true;
			}
			if ( self::has_forbidden_descendant_only( $child ) ) {
				return true;
			}
		}

		return false;
	}

	private static function has_forbidden_descendant_only( DOMElement $el ): bool {
		foreach ( $el->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			if ( in_array( strtolower( $child->nodeName ), self::FORBIDDEN_ANCESTOR_TAGS, true ) ) {
				return true;
			}
			if ( self::has_forbidden_descendant_only( $child ) ) {
				return true;
			}
		}
		return false;
	}

	private static function contains_shortcode( string $text ): bool {
		if ( false !== strpos( $text, '<!--wsmcp_sc_' ) ) {
			return true;
		}
		return 1 === preg_match( '/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', $text );
	}

	private static function sanitize_node_content( string $tag, string $raw, bool $is_rollback = false ): string {
		if ( $is_rollback ) {
			return self::sanitize_inline_only( $raw );
		}

		if ( in_array( $tag, [ 'a', 'span', 'strong', 'em' ], true ) ) {
			return sanitize_text_field( $raw );
		}

		if ( in_array( $tag, [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ], true ) ) {
			return sanitize_textarea_field( $raw );
		}

		return self::sanitize_inline_only( $raw );
	}

	private static function sanitize_inline_only( string $raw ): string {
		if ( function_exists( 'wp_kses' ) ) {
			return wp_kses( $raw, self::INLINE_ALLOWED_HTML );
		}
		return strip_tags( $raw, '<a><strong><b><em><i><u><s><span><br><mark><sub><sup>' );
	}

	private static function fragment_has_disallowed_nodes( string $fragment_html ): bool {
		if ( '' === trim( $fragment_html ) || false === strpos( $fragment_html, '<' ) ) {
			return false;
		}
		$loaded = self::load_dom( $fragment_html );
		if ( is_wp_error( $loaded ) ) {
			return false;
		}
		/** @var DOMElement $root */
		$root = $loaded['root'];
		return self::has_block_descendant( $root ) || self::has_forbidden_descendant_only( $root );
	}

	/**
	 * @return array{html: string, map: array<string, string>}
	 */
	private static function protect_shortcodes( string $html ): array {
		$map = [];
		$idx = 0;

		$out = (string) preg_replace_callback(
			'/(<[^>]+>)|(\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\])/',
			static function ( array $m ) use ( &$map, &$idx ): string {
				if ( isset( $m[1] ) && '' !== $m[1] ) {
					return $m[1];
				}
				$token         = '<!--wsmcp_sc_' . $idx . '-->';
				$map[ $token ] = $m[2];
				++$idx;
				return $token;
			},
			$html
		);

		return [
			'html' => $out,
			'map'  => $map,
		];
	}

	/**
	 * @param array<string, string> $map
	 */
	private static function restore_shortcodes( string $html, array $map ): string {
		if ( empty( $map ) ) {
			return $html;
		}
		return strtr( $html, $map );
	}

	private static function has_block_wrapping_anchor( string $html ): bool {
		return 1 === preg_match(
			'#<a\b[^>]*>(?:(?!</a>).)*?<(?:div|section|article|header|footer|main|aside|p|h[1-6]|ul|ol|table)\b#is',
			$html
		);
	}

	private static function get_inner_html( DOMDocument $dom, DOMElement $el ): string {
		$inner = '';
		foreach ( $el->childNodes as $child ) {
			$chunk = $dom->saveHTML( $child );
			if ( is_string( $chunk ) ) {
				$inner .= $chunk;
			}
		}
		return $inner;
	}

	private static function replace_inner_html( DOMDocument $dom, DOMElement $el, string $new_html ): void {
		while ( $el->firstChild ) {
			$el->removeChild( $el->firstChild );
		}

		if ( '' === $new_html ) {
			return;
		}

		if ( false === strpos( $new_html, '<' ) && false === strpos( $new_html, '&' ) ) {
			$el->appendChild( $dom->createTextNode( $new_html ) );
			return;
		}

		$frag_dom = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$frag_dom->loadHTML(
			'<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div data-wp-seo-mcp-frag="1">' . $new_html . '</div></body></html>',
			LIBXML_NOERROR | LIBXML_NOWARNING
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new DOMXPath( $frag_dom );
		$roots = $xpath->query( '//div[@data-wp-seo-mcp-frag="1"]' );
		if ( $roots && $roots->length > 0 && $roots->item( 0 ) instanceof DOMElement ) {
			foreach ( $roots->item( 0 )->childNodes as $child ) {
				if ( $child instanceof DOMNode ) {
					$el->appendChild( $dom->importNode( $child, true ) );
				}
			}
		}
	}

	/**
	 * @return string[]
	 */
	private static function parse_rel_tokens( string $rel ): array {
		$parts = preg_split( '/\s+/', strtolower( trim( $rel ) ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_values( array_unique( $parts ) ) : [];
	}

	/**
	 * @param string[] $tokens
	 */
	private static function ensure_rel_tokens( DOMElement $el, array $tokens ): void {
		$existing = self::parse_rel_tokens( (string) $el->getAttribute( 'rel' ) );
		$merged   = array_values( array_unique( array_merge( $existing, $tokens ) ) );
		if ( ! empty( $merged ) ) {
			$el->setAttribute( 'rel', implode( ' ', $merged ) );
		}
	}

	/**
	 * @param string[] $tokens
	 */
	private static function remove_rel_tokens( DOMElement $el, array $tokens ): void {
		$existing  = self::parse_rel_tokens( (string) $el->getAttribute( 'rel' ) );
		$remaining = array_values( array_diff( $existing, $tokens ) );
		if ( empty( $remaining ) ) {
			$el->removeAttribute( 'rel' );
		} else {
			$el->setAttribute( 'rel', implode( ' ', $remaining ) );
		}
	}
}
