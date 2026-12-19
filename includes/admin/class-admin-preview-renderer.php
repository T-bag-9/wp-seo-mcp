<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Admin;

use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Preview_Renderer {

	/**
	 * خروجی CSS سبک و ایزوله برای پیش‌نمایش SERP و Diff (فقط در صفحات پنل افزونه).
	 */
	public static function get_inline_styles(): string {
		return <<<'CSS'
.wp-seo-mcp-serp-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;max-width:640px;font-family:Arial,Tahoma,sans-serif;box-shadow:0 1px 2px rgba(0,0,0,.04);margin:6px 0}
.wp-seo-mcp-serp-url{color:#202124;font-size:12px;line-height:1.4;margin-bottom:4px;word-break:break-all;direction:ltr;text-align:left}
.wp-seo-mcp-serp-title{color:#1a0dab;font-size:18px;line-height:1.3;font-weight:400;margin:0 0 4px}
.wp-seo-mcp-serp-desc{color:#4d5156;font-size:13px;line-height:1.5;margin:0}
.wp-seo-mcp-serp-meters{display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;padding-top:6px;border-top:1px solid #f0f0f1;font-size:11px;color:#50575e}
.wp-seo-mcp-meter-ok{color:#007017;font-weight:600}
.wp-seo-mcp-meter-warn{color:#996800;font-weight:600}
.wp-seo-mcp-meter-over{color:#b32d2e;font-weight:600}
.wp-seo-mcp-diff-box{border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;padding:8px 10px;font-family:Consolas,Monaco,monospace;font-size:12px;line-height:1.55;max-height:240px;overflow:auto;margin:6px 0}
.wp-seo-mcp-diff-row{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.wp-seo-mcp-diff-col{background:#fff;border:1px solid #e2e4e7;border-radius:4px;padding:6px 8px;white-space:pre-wrap;word-break:break-word}
.wp-seo-mcp-diff-label{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:11px;font-weight:600;margin-bottom:4px;color:#50575e}
.wp-seo-mcp-diff-del{background:#fce8e6;color:#a50e0e;text-decoration:line-through;padding:0 2px;border-radius:2px}
.wp-seo-mcp-diff-ins{background:#e6f4ea;color:#137333;padding:0 2px;border-radius:2px;font-weight:600}
.wp-seo-mcp-batch-table{width:100%;border-collapse:collapse;font-size:12px;background:#fff;margin-top:4px}
.wp-seo-mcp-batch-table th,.wp-seo-mcp-batch-table td{border:1px solid #dcdcde;padding:6px 8px;vertical-align:top;text-align:start;word-break:break-word}
.wp-seo-mcp-batch-table th{background:#f0f0f1;font-weight:600;color:#1d2327}
.wp-seo-mcp-batch-badge{display:inline-block;background:#f0f6fc;color:#2271b1;border:1px solid #c3c4c7;border-radius:3px;padding:0 4px;font-size:11px;font-family:Consolas,Monaco,monospace}
CSS;
	}

	/**
	 * رندر کارت پیش‌نمایش SERP گوگل با شمارنده کاراکتر عنوان و توضیحات.
	 *
	 * @param string      $title       عنوان سئو.
	 * @param string      $description توضیحات متا.
	 * @param string      $url         نشانی صفحه.
	 * @param string|null $dir         جهت متن ('rtl'|'ltr'|null برای تشخیص خودکار).
	 */
	public static function render_serp_preview(
		string $title,
		string $description,
		string $url = '',
		?string $dir = null
	): string {
		$title_clean = trim( $title );
		$desc_clean  = trim( $description );
		$url_clean   = trim( $url );

		if ( null === $dir || ( 'rtl' !== $dir && 'ltr' !== $dir ) ) {
			$dir = self::detect_direction( $title_clean . ' ' . $desc_clean );
		}

		$title_len = self::utf8_len( $title_clean );
		$desc_len  = self::utf8_len( $desc_clean );
		$title_px  = class_exists( Path_Normalizer::class ) ? Path_Normalizer::estimate_serp_pixel_width( $title_clean, 18 ) : ( $title_len * 9 );
		$desc_px   = class_exists( Path_Normalizer::class ) ? Path_Normalizer::estimate_serp_pixel_width( $desc_clean, 13 ) : ( $desc_len * 6 );

		$title_display = '' !== $title_clean
			? self::utf8_truncate( $title_clean, 65 )
			: '(بدون عنوان سئو)';
		$desc_display  = '' !== $desc_clean
			? self::utf8_truncate( $desc_clean, 165 )
			: '(بدون توضیحات متا)';
		$url_display   = '' !== $url_clean ? $url_clean : 'https://example.com/';

		$title_class = ( $title_px > 580 ) ? 'wp-seo-mcp-meter-over' : self::meter_class( $title_len, 30, 60 );
		$desc_class  = ( $desc_px > 920 ) ? 'wp-seo-mcp-meter-over' : self::meter_class( $desc_len, 70, 160 );

		$html  = '<div class="wp-seo-mcp-serp-card" dir="' . esc_attr( $dir ) . '">';
		$html .= '<div class="wp-seo-mcp-serp-url">' . esc_html( $url_display ) . '</div>';
		$html .= '<div class="wp-seo-mcp-serp-title">' . esc_html( $title_display ) . '</div>';
		$html .= '<p class="wp-seo-mcp-serp-desc">' . esc_html( $desc_display ) . '</p>';
		$html .= '<div class="wp-seo-mcp-serp-meters">';
		$html .= '<span class="' . esc_attr( $title_class ) . '">Title: ' . (int) $title_len . '/60 (~' . (int) $title_px . '/580px)</span>';
		$html .= '<span class="' . esc_attr( $desc_class ) . '">Description: ' . (int) $desc_len . '/160 (~' . (int) $desc_px . '/920px)</span>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Render clean, XSS-safe structured HTML diff tables for v5.1-v5.5 field keys.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function maybe_render_structured_diff( $before, $after, string $field_key ): ?string {
		if ( '' === $field_key ) {
			return null;
		}

		$before_arr = is_array( $before ) ? $before : ( is_string( $before ) ? json_decode( $before, true ) : null );
		$after_arr  = is_array( $after ) ? $after : ( is_string( $after ) ? json_decode( $after, true ) : null );

		// 1. Performance tweaks / kill-switch diff table (only changed keys).
		if ( in_array( $field_key, [ 'perf:tweak', 'perf:kill_switch' ], true ) && is_array( $after_arr ) ) {
			$before_arr = is_array( $before_arr ) ? $before_arr : [];
			$keys       = array_unique( array_merge( array_keys( $before_arr ), array_keys( $after_arr ) ) );
			$rows_html  = '';
			foreach ( $keys as $k ) {
				$bv = $before_arr[ $k ] ?? null;
				$av = $after_arr[ $k ] ?? null;
				if ( $bv === $av ) {
					continue;
				}
				$fmt = static function ( $val ): string {
					if ( is_bool( $val ) ) {
						return $val ? 'ON' : 'OFF';
					}
					if ( is_array( $val ) ) {
						return (string) wp_json_encode( $val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					}
					return null === $val ? '—' : (string) $val;
				};
				$rows_html .= '<tr>'
					. '<td><code>' . esc_html( (string) $k ) . '</code></td>'
					. '<td><span class="wp-seo-mcp-diff-del">' . esc_html( $fmt( $bv ) ) . '</span></td>'
					. '<td><span class="wp-seo-mcp-diff-ins">' . esc_html( $fmt( $av ) ) . '</span></td>'
					. '</tr>';
			}
			if ( '' === $rows_html ) {
				return '<div class="wp-seo-mcp-diff-box"><div class="wp-seo-mcp-diff-label">No performance setting changed</div></div>';
			}
			return '<table class="widefat striped wp-seo-mcp-batch-table">'
				. '<thead><tr><th>Setting</th><th>Before</th><th>After</th></tr></thead>'
				. '<tbody>' . $rows_html . '</tbody></table>';
		}

		// 2. Media resize summary card.
		if ( 'media:resize' === $field_key && is_array( $after_arr ) ) {
			$before_arr = is_array( $before_arr ) ? $before_arr : [];
			$old_dim    = ( (int) ( $before_arr['width'] ?? 0 ) ) . ' × ' . ( (int) ( $before_arr['height'] ?? 0 ) );
			$new_dim    = ( (int) ( $after_arr['width'] ?? 0 ) ) . ' × ' . ( (int) ( $after_arr['height'] ?? 0 ) );
			$old_kb     = round( ( (int) ( $before_arr['filesize'] ?? 0 ) ) / 1024, 1 ) . ' KB';
			$new_kb     = round( ( (int) ( $after_arr['filesize'] ?? 0 ) ) / 1024, 1 ) . ' KB';
			$has_backup = ! empty( $after_arr['backup_path'] ) ? 'Available (.mcp-orig)' : 'None';

			return '<table class="widefat striped wp-seo-mcp-batch-table">'
				. '<thead><tr><th>Metric</th><th>Before</th><th>After</th></tr></thead>'
				. '<tbody>'
				. '<tr><td>Dimensions</td><td>' . esc_html( $old_dim ) . '</td><td>' . esc_html( $new_dim ) . '</td></tr>'
				. '<tr><td>File Size</td><td>' . esc_html( $old_kb ) . '</td><td>' . esc_html( $new_kb ) . '</td></tr>'
				. '<tr><td>Rollback Backup</td><td colspan="2">' . esc_html( $has_backup ) . '</td></tr>'
				. '</tbody></table>';
		}

		// 3. Internal link rewrite table (repairs[]).
		if ( 'internal_link:rewrite' === $field_key && is_array( $after_arr ) ) {
			$repairs = isset( $after_arr['repairs'] ) && is_array( $after_arr['repairs'] ) ? $after_arr['repairs'] : [];
			if ( ! empty( $repairs ) ) {
				$rows_html = '';
				foreach ( $repairs as $rep ) {
					if ( ! is_array( $rep ) ) {
						continue;
					}
					$surface = (string) ( $rep['surface'] ?? $rep['source'] ?? 'post_content' );
					$widget  = (string) ( $rep['widget_id'] ?? '—' );
					$old_url = (string) ( $rep['old_href'] ?? $rep['old_url'] ?? $rep['from'] ?? '' );
					$new_url = (string) ( $rep['new_href'] ?? $rep['new_url'] ?? $rep['to'] ?? '' );
					$rows_html .= '<tr>'
						. '<td>' . esc_html( $surface ) . '</td>'
						. '<td><code>' . esc_html( '' !== $widget ? $widget : '—' ) . '</code></td>'
						. '<td><span class="wp-seo-mcp-diff-del">' . esc_html( $old_url ) . '</span></td>'
						. '<td><span class="wp-seo-mcp-diff-ins">' . esc_html( $new_url ) . '</span></td>'
						. '</tr>';
				}
				if ( '' !== $rows_html ) {
					return '<table class="widefat striped wp-seo-mcp-batch-table">'
						. '<thead><tr><th>Surface</th><th>Widget ID</th><th>Old URL</th><th>New URL</th></tr></thead>'
						. '<tbody>' . $rows_html . '</tbody></table>';
				}
			}
		}

		return null;
	}

	/**
	 * رندر پیش‌نمایش Diff قبل و بعد (امن در برابر XSS؛ پشتیبانی از رشته و آرایه/JSON).
	 *
	 * @param mixed  $before    مقدار قبلی.
	 * @param mixed  $after     مقدار جدید.
	 * @param string $field_key کلید فیلد اختیاری برای رندر ساختاریافته (مثل perf:tweak, media:resize, internal_link:rewrite).
	 */
	public static function render_diff( $before, $after, string $field_key = '' ): string {
		$structured = self::maybe_render_structured_diff( $before, $after, $field_key );
		if ( null !== $structured ) {
			return $structured;
		}

		$batch_table = self::maybe_render_widget_batch_diff( $before, $after );
		if ( null !== $batch_table ) {
			return $batch_table;
		}

		$before_str = self::stringify_value( $before );
		$after_str  = self::stringify_value( $after );

		if ( $before_str === $after_str ) {
			return '<div class="wp-seo-mcp-diff-box">'
				. '<div class="wp-seo-mcp-diff-label">No textual change</div>'
				. '<div class="wp-seo-mcp-diff-col">' . esc_html( self::utf8_truncate( $after_str, 500 ) ) . '</div>'
				. '</div>';
		}

		// برای رشته‌های تک‌خطی کوتاه (مثل Title/Description)، Diff کلمه‌به‌کلمه دقیق‌تر است.
		if ( false === strpos( $before_str, "\n" ) && false === strpos( $after_str, "\n" )
			&& self::utf8_len( $before_str ) <= 400 && self::utf8_len( $after_str ) <= 400
		) {
			return self::render_inline_word_diff( $before_str, $after_str );
		}

		// برای مقادیر چندخطی (JSON اسکیما، ریدایرکت، کنترل‌ها): نمایش ستونی امن و خوانا.
		$before_trim = self::utf8_truncate( $before_str, 1200 );
		$after_trim  = self::utf8_truncate( $after_str, 1200 );

		$html  = '<div class="wp-seo-mcp-diff-box"><div class="wp-seo-mcp-diff-row">';
		$html .= '<div class="wp-seo-mcp-diff-col"><div class="wp-seo-mcp-diff-label">Before</div>'
			. '<span class="wp-seo-mcp-diff-del">' . esc_html( '' !== $before_trim ? $before_trim : '(empty)' ) . '</span></div>';
		$html .= '<div class="wp-seo-mcp-diff-col"><div class="wp-seo-mcp-diff-label">After</div>'
			. '<span class="wp-seo-mcp-diff-ins">' . esc_html( '' !== $after_trim ? $after_trim : '(empty)' ) . '</span></div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * رندر جدول Diff چندردیفه برای تغییرات گروهی ویجت‌های المنتور (elementor:widget_batch).
	 *
	 * @param mixed $before آرایه یا JSON قبلی با کلید items.
	 * @param mixed $after  آرایه یا JSON جدید با کلید items.
	 */
	public static function render_widget_batch_diff( $before, $after ): string {
		$before_items = self::extract_batch_items( $before );
		$after_items  = self::extract_batch_items( $after );

		if ( empty( $after_items ) && empty( $before_items ) ) {
			return self::render_diff( self::stringify_value( $before ), self::stringify_value( $after ) );
		}

		$before_map = [];
		foreach ( $before_items as $b_item ) {
			$key                = (string) ( $b_item['widget_id'] ?? '' ) . ':' . (string) ( $b_item['field'] ?? '' );
			$before_map[ $key ] = $b_item;
		}

		$rows_source = ! empty( $after_items ) ? $after_items : $before_items;
		$dir         = self::detect_direction( self::stringify_value( $after_items ) );

		$html  = '<div class="wp-seo-mcp-diff-box" dir="' . esc_attr( $dir ) . '">';
		$html .= '<div class="wp-seo-mcp-diff-label">Elementor Widget Batch (' . count( $rows_source ) . ' item' . ( 1 === count( $rows_source ) ? '' : 's' ) . ')</div>';
		$html .= '<table class="wp-seo-mcp-batch-table"><thead><tr>';
		$html .= '<th>Widget ID</th><th>Field</th><th>Before</th><th>After</th>';
		$html .= '</tr></thead><tbody>';

		foreach ( $rows_source as $a_item ) {
			$wid   = (string) ( $a_item['widget_id'] ?? '' );
			$wtype = (string) ( $a_item['widget_type'] ?? '' );
			$field = (string) ( $a_item['field'] ?? '' );
			$key   = $wid . ':' . $field;
			$b     = $before_map[ $key ] ?? [];

			$before_parts = [];
			$after_parts  = [];

			if ( array_key_exists( 'text', $a_item ) || array_key_exists( 'text', $b ) ) {
				$b_text         = self::utf8_truncate( (string) ( $b['text'] ?? '' ), 300 );
				$a_text         = self::utf8_truncate( (string) ( $a_item['text'] ?? '' ), 300 );
				$before_parts[] = '<span class="wp-seo-mcp-diff-del">' . esc_html( '' !== $b_text ? $b_text : '(empty)' ) . '</span>';
				$after_parts[]  = '<span class="wp-seo-mcp-diff-ins">' . esc_html( '' !== $a_text ? $a_text : '(empty)' ) . '</span>';
			}

			if ( array_key_exists( 'tag', $a_item ) || array_key_exists( 'tag', $b ) ) {
				$b_tag          = (string) ( $b['tag'] ?? '' );
				$a_tag          = (string) ( $a_item['tag'] ?? '' );
				$before_parts[] = '<div><span class="wp-seo-mcp-batch-badge">&lt;' . esc_html( $b_tag ) . '&gt;</span></div>';
				$after_parts[]  = '<div><span class="wp-seo-mcp-batch-badge">&lt;' . esc_html( $a_tag ) . '&gt;</span></div>';
			}

			$html .= '<tr>';
			$html .= '<td dir="ltr"><code>' . esc_html( $wid ) . '</code>'
				. ( '' !== $wtype ? '<br><small>' . esc_html( $wtype ) . '</small>' : '' ) . '</td>';
			$html .= '<td dir="ltr"><code>' . esc_html( $field ) . '</code></td>';
			$html .= '<td>' . implode( '', $before_parts ) . '</td>';
			$html .= '<td>' . implode( '', $after_parts ) . '</td>';
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';
		return $html;
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function maybe_render_widget_batch_diff( $before, $after ): ?string {
		$after_items = self::extract_batch_items( $after );
		if ( ! empty( $after_items ) ) {
			return self::render_widget_batch_diff( $before, $after );
		}
		$ch_items = self::extract_classic_html_batch_items( $after );
		if ( ! empty( $ch_items ) ) {
			return self::render_classic_html_batch_diff( $before, $after );
		}
		return null;
	}

	/**
	 * رندر جدول Diff چندردیفه برای تغییرات گروهی Classic HTML (classic_html:batch).
	 *
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function render_classic_html_batch_diff( $before, $after ): string {
		$before_items = self::extract_classic_html_batch_items( $before );
		$after_items  = self::extract_classic_html_batch_items( $after );

		if ( empty( $after_items ) && empty( $before_items ) ) {
			return self::render_diff( self::stringify_value( $before ), self::stringify_value( $after ) );
		}

		$before_map = [];
		foreach ( $before_items as $b_item ) {
			$before_map[ (string) ( $b_item['node_path'] ?? '' ) ] = $b_item;
		}

		$rows_source = ! empty( $after_items ) ? $after_items : $before_items;
		$dir         = self::detect_direction( self::stringify_value( $after_items ) );

		$html  = '<div class="wp-seo-mcp-diff-box" dir="' . esc_attr( $dir ) . '">';
		$html .= '<div class="wp-seo-mcp-diff-label">Classic HTML Batch (' . count( $rows_source ) . ' node' . ( 1 === count( $rows_source ) ? '' : 's' ) . ')</div>';
		$html .= '<table class="wp-seo-mcp-batch-table"><thead><tr>';
		$html .= '<th>Node Path</th><th>Tag</th><th>Before</th><th>After</th>';
		$html .= '</tr></thead><tbody>';

		foreach ( $rows_source as $a_item ) {
			$path = (string) ( $a_item['node_path'] ?? '' );
			$tag  = (string) ( $a_item['tag'] ?? '' );
			$b    = $before_map[ $path ] ?? [];

			$before_parts = [];
			$after_parts  = [];

			if ( array_key_exists( 'text', $a_item ) || array_key_exists( 'text', $b ) ) {
				$b_text         = self::utf8_truncate( (string) ( $b['text'] ?? '' ), 300 );
				$a_text         = self::utf8_truncate( (string) ( $a_item['text'] ?? '' ), 300 );
				$before_parts[] = '<span class="wp-seo-mcp-diff-del">' . esc_html( '' !== $b_text ? $b_text : '(empty)' ) . '</span>';
				$after_parts[]  = '<span class="wp-seo-mcp-diff-ins">' . esc_html( '' !== $a_text ? $a_text : '(empty)' ) . '</span>';
			}

			if ( array_key_exists( 'href', $a_item ) || array_key_exists( 'href', $b ) ) {
				$before_parts[] = '<div><code>href: ' . esc_html( (string) ( $b['href'] ?? '' ) ) . '</code></div>';
				$after_parts[]  = '<div><code>href: ' . esc_html( (string) ( $a_item['href'] ?? '' ) ) . '</code></div>';
			}

			if ( array_key_exists( 'is_external', $a_item ) || array_key_exists( 'is_external', $b ) ) {
				$b_ext          = ! empty( $b['is_external'] ) ? 'true' : 'false';
				$a_ext          = ! empty( $a_item['is_external'] ) ? 'true' : 'false';
				$before_parts[] = '<div><span class="wp-seo-mcp-batch-badge">external=' . esc_html( $b_ext ) . '</span></div>';
				$after_parts[]  = '<div><span class="wp-seo-mcp-batch-badge">external=' . esc_html( $a_ext ) . '</span></div>';
			}

			if ( array_key_exists( 'nofollow', $a_item ) || array_key_exists( 'nofollow', $b ) ) {
				$b_nf           = ! empty( $b['nofollow'] ) ? 'true' : 'false';
				$a_nf           = ! empty( $a_item['nofollow'] ) ? 'true' : 'false';
				$before_parts[] = '<div><span class="wp-seo-mcp-batch-badge">nofollow=' . esc_html( $b_nf ) . '</span></div>';
				$after_parts[]  = '<div><span class="wp-seo-mcp-batch-badge">nofollow=' . esc_html( $a_nf ) . '</span></div>';
			}

			$html .= '<tr>';
			$html .= '<td dir="ltr"><code>' . esc_html( $path ) . '</code></td>';
			$html .= '<td dir="ltr"><span class="wp-seo-mcp-batch-badge">&lt;' . esc_html( $tag ) . '&gt;</span></td>';
			$html .= '<td>' . implode( '', $before_parts ) . '</td>';
			$html .= '<td>' . implode( '', $after_parts ) . '</td>';
			$html .= '</tr>';
		}

		$html .= '</tbody></table></div>';
		return $html;
	}

	/**
	 * @param mixed $value
	 * @return array<int, array<string, mixed>>
	 */
	private static function extract_classic_html_batch_items( $value ): array {
		$decoded = null;
		if ( is_array( $value ) ) {
			$decoded = $value;
		} elseif ( is_string( $value ) && '' !== trim( $value ) && '{' === substr( ltrim( $value ), 0, 1 ) ) {
			$tmp = json_decode( $value, true );
			if ( is_array( $tmp ) ) {
				$decoded = $tmp;
			}
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
			return [];
		}

		$items = [];
		foreach ( $decoded['items'] as $row ) {
			if ( is_array( $row ) && ! empty( $row['node_path'] ) && is_string( $row['node_path'] ) ) {
				$items[] = $row;
			}
		}

		return $items;
	}

	/**
	 * @param mixed $value
	 * @return array<int, array<string, mixed>>
	 */
	private static function extract_batch_items( $value ): array {
		$decoded = null;
		if ( is_array( $value ) ) {
			$decoded = $value;
		} elseif ( is_string( $value ) && '' !== trim( $value ) && '{' === substr( ltrim( $value ), 0, 1 ) ) {
			$tmp = json_decode( $value, true );
			if ( is_array( $tmp ) ) {
				$decoded = $tmp;
			}
		}

		if ( ! is_array( $decoded ) || ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
			return [];
		}

		$items = [];
		foreach ( $decoded['items'] as $row ) {
			if ( is_array( $row ) && ! empty( $row['widget_id'] ) && is_string( $row['widget_id'] ) ) {
				$items[] = $row;
			}
		}

		return $items;
	}

	/**
	 * Diff کلمه‌به‌کلمه خطی (LCS سبک با سقف ایمن برای جلوگیری از مصرف حافظه).
	 */
	private static function render_inline_word_diff( string $before, string $after ): string {
		$a = '' === trim( $before ) ? [] : preg_split( '/(\s+)/u', $before, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$b = '' === trim( $after ) ? [] : preg_split( '/(\s+)/u', $after, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );

		if ( ! is_array( $a ) || ! is_array( $b ) || count( $a ) > 120 || count( $b ) > 120 ) {
			return '<div class="wp-seo-mcp-diff-box">'
				. '<span class="wp-seo-mcp-diff-del">' . esc_html( $before ) . '</span> '
				. '<span class="wp-seo-mcp-diff-ins">' . esc_html( $after ) . '</span>'
				. '</div>';
		}

		$m  = count( $a );
		$n  = count( $b );
		$dp = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );

		for ( $i = $m - 1; $i >= 0; --$i ) {
			for ( $j = $n - 1; $j >= 0; --$j ) {
				if ( $a[ $i ] === $b[ $j ] ) {
					$dp[ $i ][ $j ] = $dp[ $i + 1 ][ $j + 1 ] + 1;
				} else {
					$dp[ $i ][ $j ] = max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
				}
			}
		}

		$parts = [];
		$i     = 0;
		$j     = 0;
		while ( $i < $m && $j < $n ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$parts[] = esc_html( $a[ $i ] );
				++$i;
				++$j;
			} elseif ( $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) {
				$parts[] = '<span class="wp-seo-mcp-diff-del">' . esc_html( $a[ $i ] ) . '</span>';
				++$i;
			} else {
				$parts[] = '<span class="wp-seo-mcp-diff-ins">' . esc_html( $b[ $j ] ) . '</span>';
				++$j;
			}
		}
		while ( $i < $m ) {
			$parts[] = '<span class="wp-seo-mcp-diff-del">' . esc_html( $a[ $i ] ) . '</span>';
			++$i;
		}
		while ( $j < $n ) {
			$parts[] = '<span class="wp-seo-mcp-diff-ins">' . esc_html( $b[ $j ] ) . '</span>';
			++$j;
		}

		$dir = self::detect_direction( $before . ' ' . $after );
		return '<div class="wp-seo-mcp-diff-box" dir="' . esc_attr( $dir ) . '">' . implode( '', $parts ) . '</div>';
	}

	/**
	 * @param mixed $value
	 */
	private static function stringify_value( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT )
			: json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		return is_string( $encoded ) ? $encoded : '';
	}

	private static function detect_direction( string $text ): string {
		if ( preg_match( '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text ) ) {
			return 'rtl';
		}
		if ( function_exists( 'is_rtl' ) && is_rtl() ) {
			return 'rtl';
		}
		return 'ltr';
	}

	private static function meter_class( int $len, int $min_ok, int $max_ok ): string {
		if ( 0 === $len || $len > $max_ok ) {
			return 'wp-seo-mcp-meter-over';
		}
		if ( $len < $min_ok ) {
			return 'wp-seo-mcp-meter-warn';
		}
		return 'wp-seo-mcp-meter-ok';
	}

	private static function utf8_len( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}
		return count( preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
	}

	private static function utf8_truncate( string $text, int $max ): string {
		if ( self::utf8_len( $text ) <= $max ) {
			return $text;
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max, 'UTF-8' ) . '…';
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		return implode( '', array_slice( $chars, 0, $max ) ) . '…';
	}
}
