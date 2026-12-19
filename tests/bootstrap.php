<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) ) {
	define( 'WP_SEO_MCP_TEST_MODE', true );
}
if ( ! defined( 'WP_SEO_MCP_LICENSE_ENFORCE' ) ) {
	define( 'WP_SEO_MCP_LICENSE_ENFORCE', false );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

// Globals simulating WordPress runtime state.
$GLOBALS['wp_test_options']         = [];
$GLOBALS['wp_test_transients']      = [];
$GLOBALS['wp_test_posts']           = [];
$GLOBALS['wp_test_post_meta']       = [];
$GLOBALS['wp_test_terms']           = [];
$GLOBALS['wp_test_term_meta']       = [];
$GLOBALS['wp_test_users']           = [];
$GLOBALS['wp_test_current_user_id'] = 0;
$GLOBALS['wp_test_is_ssl']          = false;
$GLOBALS['wp_test_env_type']        = 'production';
$GLOBALS['wp_test_home_url']        = 'https://example.com';
$GLOBALS['wp_test_timezone']        = 'UTC';
$GLOBALS['wp_test_locale']          = 'en_US';
$GLOBALS['wp_test_salt']            = 'wp-seo-mcp-test-salt-default';
$GLOBALS['wp_test_http_queue']      = [];
$GLOBALS['wp_test_http_calls']      = [];
$GLOBALS['wp_test_revisions']       = [];
$GLOBALS['wp_test_actions']         = [];
$GLOBALS['wp_test_filters']         = [];
$GLOBALS['wp_test_nav_menus']       = [];
$GLOBALS['wp_test_nav_menu_items']  = [];
$GLOBALS['wp_test_stats']           = [
	'passed'   => 0,
	'failed'   => 0,
	'failures' => [],
];

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		public $data;

		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'post';
		public string $post_status = 'publish';
		public string $post_title = '';
		public string $post_name = '';
		public string $post_content = '';
		public string $post_excerpt = '';
		public string $post_password = '';
		public string $post_modified = '2026-01-01 00:00:00';
		public string $post_modified_gmt = '2026-01-01 00:00:00';
		public int $post_author = 1;
		public int $post_parent = 0;
		public string $post_mime_type = '';

		public function __construct( array $props = [] ) {
			foreach ( $props as $k => $v ) {
				if ( property_exists( $this, $k ) ) {
					$this->{$k} = $v;
				}
			}
		}
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
	class WP_Term {
		public int $term_id = 0;
		public string $name = '';
		public string $slug = '';
		public string $taxonomy = 'category';
		public string $description = '';
		public int $count = 0;

		public function __construct( array $props = [] ) {
			foreach ( $props as $k => $v ) {
				if ( property_exists( $this, $k ) ) {
					$this->{$k} = $v;
				}
			}
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		public array $posts = [];
		public int $found_posts = 0;
		public int $max_num_pages = 1;

		public function __construct( array $args = [] ) {
			$types    = isset( $args['post_type'] ) ? (array) $args['post_type'] : [ 'post' ];
			$raw_st   = $args['post_status'] ?? 'publish';
			$statuses = is_array( $raw_st ) ? array_map( 'strval', $raw_st ) : [ (string) $raw_st ];
			$per_p    = (int) ( $args['posts_per_page'] ?? 10 );
			$paged    = max( 1, (int) ( $args['paged'] ?? 1 ) );
			$matched  = [];

			foreach ( $GLOBALS['wp_test_posts'] as $post ) {
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				if ( ! in_array( $post->post_type, $types, true ) ) {
					continue;
				}
				if ( ! in_array( 'any', $statuses, true ) && ! in_array( $post->post_status, $statuses, true ) ) {
					continue;
				}
				if ( array_key_exists( 'has_password', $args ) && false === $args['has_password'] && '' !== $post->post_password ) {
					continue;
				}
				if ( array_key_exists( 'post_parent', $args ) && (int) $post->post_parent !== (int) $args['post_parent'] ) {
					continue;
				}
				if ( ! empty( $args['meta_key'] ) ) {
					$mv = get_post_meta( $post->ID, (string) $args['meta_key'], true );
					if ( isset( $args['meta_value'] ) && (string) $mv !== (string) $args['meta_value'] ) {
						continue;
					}
				}
				$matched[] = $post;
			}

			if ( ! empty( $args['orderby'] ) && 'ID' === strtoupper( (string) $args['orderby'] ) ) {
				$desc = 'DESC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
				usort( $matched, static fn( WP_Post $a, WP_Post $b ): int => $desc ? ( $b->ID <=> $a->ID ) : ( $a->ID <=> $b->ID ) );
			}

			$this->found_posts   = count( $matched );
			$this->max_num_pages = $per_p > 0 ? max( 1, (int) ceil( $this->found_posts / $per_p ) ) : 1;
			$offset              = ( $paged - 1 ) * max( 1, $per_p );
			$this->posts         = $per_p > 0 ? array_slice( $matched, $offset, $per_p ) : $matched;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		public const CREATABLE = 'POST';
		public const READABLE  = 'GET';
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private array $headers = [];
		private string $body = '';
		private string $method = 'POST';
		private string $route = '';
		private array $query_params = [];
		private array $body_params = [];

		public function __construct( array $headers = [], string $body = '', string $method = 'POST', string $route = '', array $query_params = [], array $body_params = [] ) {
			foreach ( $headers as $k => $v ) {
				$this->headers[ strtolower( (string) $k ) ] = (string) $v;
			}
			$this->body         = $body;
			$this->method       = strtoupper( $method );
			$this->route        = $route;
			$this->query_params = $query_params;
			$this->body_params  = $body_params;
		}

		public function get_header( string $name ): ?string {
			$key = strtolower( $name );
			return $this->headers[ $key ] ?? null;
		}

		public function get_body(): string {
			return $this->body;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function get_query_params(): array {
			return $this->query_params;
		}

		public function get_body_params(): array {
			return $this->body_params;
		}

		public function get_param( string $key ) {
			if ( array_key_exists( $key, $this->body_params ) ) {
				return $this->body_params[ $key ];
			}
			if ( array_key_exists( $key, $this->query_params ) ) {
				return $this->query_params[ $key ];
			}
			if ( '' !== $this->body ) {
				$decoded = json_decode( $this->body, true );
				if ( is_array( $decoded ) && array_key_exists( $key, $decoded ) ) {
					return $decoded[ $key ];
				}
			}
			return null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public int $status;
		public array $headers;

		public function __construct( $data = null, int $status = 200, array $headers = [] ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}

		public function header( string $key, string $value ): void {
			$this->headers[ $key ] = $value;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function get_headers(): array {
			return $this->headers;
		}

		public function get_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'Mock_WPDB' ) ) {
	class Mock_WPDB {
		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $posts = 'wp_posts';
		public string $postmeta = 'wp_postmeta';
		public string $termmeta = 'wp_termmeta';
		public int $insert_id = 0;
		public array $tables = [
			'wp_seo_mcp_logs'                 => [],
			'wp_rank_math_redirections'       => [],
			'wp_rank_math_redirections_cache' => [],
			'wp_rank_math_404_logs'           => [],
			'wp_redirection_items'            => [],
			'wp_redirection_404'              => [],
			'wp_aioseo_posts'                 => [],
			'wp_aioseo_terms'                 => [],
			'wp_seo_mcp_index'                => [],
			'wp_seo_mcp_jobs'                 => [],
			'wp_seo_mcp_gsc_metrics'          => [],
			'wp_seo_mcp_bot_hits'             => [],
			'wp_seo_mcp_snapshots'            => [],
		];
		private array $auto_inc = [
			'wp_seo_mcp_logs'           => 0,
			'wp_rank_math_redirections' => 0,
			'wp_redirection_items'      => 0,
			'wp_aioseo_posts'           => 0,
			'wp_aioseo_terms'           => 0,
			'wp_seo_mcp_jobs'           => 0,
			'wp_seo_mcp_gsc_metrics'    => 0,
			'wp_seo_mcp_bot_hits'       => 0,
			'wp_seo_mcp_snapshots'      => 0,
		];
		public array $last_ddl = [];
		public array $queries_log = [];

		public function reset(): void {
			$this->insert_id   = 0;
			$this->queries_log = [];
			$this->tables    = [
				'wp_seo_mcp_logs'                 => [],
				'wp_rank_math_redirections'       => [],
				'wp_rank_math_redirections_cache' => [],
				'wp_rank_math_404_logs'           => [],
				'wp_redirection_items'            => [],
				'wp_redirection_404'              => [],
				'wp_aioseo_posts'                 => [],
				'wp_aioseo_terms'                 => [],
				'wp_seo_mcp_index'                => [],
				'wp_seo_mcp_jobs'                 => [],
				'wp_seo_mcp_gsc_metrics'          => [],
				'wp_seo_mcp_bot_hits'             => [],
				'wp_seo_mcp_snapshots'            => [],
			];
			$this->auto_inc  = [
				'wp_seo_mcp_logs'           => 0,
				'wp_rank_math_redirections' => 0,
				'wp_redirection_items'      => 0,
				'wp_aioseo_posts'           => 0,
				'wp_aioseo_terms'           => 0,
				'wp_seo_mcp_jobs'           => 0,
				'wp_seo_mcp_gsc_metrics'    => 0,
				'wp_seo_mcp_bot_hits'       => 0,
				'wp_seo_mcp_snapshots'      => 0,
			];
			$this->last_ddl  = [];
		}

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$idx = 0;
			return (string) preg_replace_callback(
				'/(%[dsf])/',
				static function ( array $m ) use ( &$idx, $args ): string {
					$val = $args[ $idx++ ] ?? '';
					if ( '%d' === $m[1] ) {
						return (string) (int) $val;
					}
					if ( '%f' === $m[1] ) {
						return (string) (float) $val;
					}
					return "'" . str_replace( [ "\\", "'" ], [ "\\\\", "\\'" ], (string) $val ) . "'";
				},
				$query
			);
		}

		public function insert( string $table, array $data, $format = null ) {
			if ( ! isset( $this->tables[ $table ] ) ) {
				$this->tables[ $table ] = [];
			}
			$next_id = ( $this->auto_inc[ $table ] ?? count( $this->tables[ $table ] ) ) + 1;
			$this->auto_inc[ $table ] = $next_id;
			if ( ! isset( $data['id'] ) ) {
				$data['id'] = $next_id;
			}
			$this->tables[ $table ][ $next_id ] = $data;
			$this->insert_id                    = $next_id;
			return 1;
		}

		public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
			if ( empty( $this->tables[ $table ] ) ) {
				return 0;
			}
			$updated = 0;
			foreach ( $this->tables[ $table ] as &$row ) {
				$match = true;
				foreach ( $where as $wk => $wv ) {
					if ( (string) ( $row[ $wk ] ?? '' ) !== (string) $wv ) {
						$match = false;
						break;
					}
				}
				if ( $match ) {
					foreach ( $data as $dk => $dv ) {
						$row[ $dk ] = $dv;
					}
					$updated++;
				}
			}
			unset( $row );
			return $updated;
		}

		public function delete( string $table, array $where, $where_format = null ) {
			if ( empty( $this->tables[ $table ] ) ) {
				return 0;
			}
			$deleted = 0;
			foreach ( $this->tables[ $table ] as $k => $row ) {
				$match = true;
				foreach ( $where as $wk => $wv ) {
					if ( (string) ( $row[ $wk ] ?? '' ) !== (string) $wv ) {
						$match = false;
						break;
					}
				}
				if ( $match ) {
					unset( $this->tables[ $table ][ $k ] );
					$deleted++;
				}
			}
			return $deleted;
		}

		public function get_var( string $query ) {
			$this->queries_log[] = $query;
			if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $query, $m ) ) {
				$t = str_replace( '\\_', '_', stripslashes( $m[1] ) );
				return isset( $this->tables[ $t ] ) ? $t : null;
			}
			if ( preg_match( "/SELECT id FROM\s+([a-zA-Z0-9_]+)\s+WHERE\s+status\s*=\s*'([^']+)'\s+AND\s*\(match_url\s*=\s*'([^']+)'\s+OR\s+url\s*=\s*'([^']+)'\s+OR\s+url\s*=\s*'([^']+)'\s+OR\s+url\s*=\s*'([^']+)'\)/i", $query, $m ) ) {
				$table   = $m[1];
				$st      = stripslashes( $m[2] );
				$targets = [ stripslashes( $m[3] ), stripslashes( $m[4] ), stripslashes( $m[5] ), stripslashes( $m[6] ) ];
				foreach ( ( $this->tables[ $table ] ?? [] ) as $row ) {
					if ( ! is_array( $row ) || (string) ( $row['status'] ?? '' ) !== $st ) {
						continue;
					}
					if ( in_array( (string) ( $row['match_url'] ?? '' ), $targets, true ) || in_array( (string) ( $row['url'] ?? '' ), $targets, true ) ) {
						return $row['id'] ?? 1;
					}
				}
				return null;
			}
			if ( preg_match( "/FROM\s+wp_seo_mcp_gsc_metrics\s+WHERE\s+metric_date\s*=\s*'([^']+)'\s+AND\s+dimension_type\s*=\s*'([^']+)'(?:\s+AND\s+search_scope\s*=\s*'([^']+)')?\s+AND\s+url_hash\s*=\s*'([^']*)'\s+AND\s+query_hash\s*=\s*'([^']*)'/i", $query, $m ) ) {
				$req_scope = '' !== $m[3] ? stripslashes( $m[3] ) : 'web';
				foreach ( ( $this->tables['wp_seo_mcp_gsc_metrics'] ?? [] ) as $row ) {
					$row_scope = (string) ( $row['search_scope'] ?? 'web' );
					if (
						is_array( $row )
						&& (string) ( $row['metric_date'] ?? '' ) === stripslashes( $m[1] )
						&& (string) ( $row['dimension_type'] ?? '' ) === stripslashes( $m[2] )
						&& $row_scope === $req_scope
						&& (string) ( $row['url_hash'] ?? '' ) === stripslashes( $m[4] )
						&& (string) ( $row['query_hash'] ?? '' ) === stripslashes( $m[5] )
					) {
						return $row;
					}
				}
				return null;
			}
			if ( preg_match( "/SELECT\\s+pm\\.post_id\\s+FROM\\s+wp_postmeta\\s+pm\\s+INNER\\s+JOIN\\s+wp_posts\\s+p.*?pm\\.meta_key\\s*=\\s*'_sku'\\s+AND\\s+pm\\.meta_value\\s*=\\s*'([^']*)'\\s+AND\\s+pm\\.post_id\\s*!=\\s*(\\d+)/is", $query, $m ) ) {
				$sku_val = stripslashes( $m[1] );
				$excl_id = (int) $m[2];
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					$pid = (int) $pid;
					if ( $pid === $excl_id || ! is_array( $meta ) ) {
						continue;
					}
					if ( (string) ( $meta['_sku'] ?? '' ) !== $sku_val ) {
						continue;
					}
					$p = $GLOBALS['wp_test_posts'][ $pid ] ?? null;
					if ( $p instanceof WP_Post && 'trash' !== $p->post_status ) {
						return $pid;
					}
				}
				return null;
			}
			if ( preg_match( "/SELECT\s+option_value\s+FROM\s+wp_options\s+WHERE\s+option_name\s*=\s*'([^']+)'(?:\s+FOR\s+UPDATE)?/i", $query, $m ) ) {
				$opt_name = stripslashes( $m[1] );
				return array_key_exists( $opt_name, $GLOBALS['wp_test_options'] )
					? (string) $GLOBALS['wp_test_options'][ $opt_name ]
					: null;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_options WHERE option_name LIKE '([^']+)' AND CAST\(option_value AS UNSIGNED\) > 0 AND CAST\(option_value AS UNSIGNED\) < (\d+)/i", $query, $m ) ) {
				$now = (int) $m[2];
				$cnt = 0;
				foreach ( ( $GLOBALS['wp_test_options'] ?? [] ) as $k => $v ) {
					if ( 0 === strpos( (string) $k, '_transient_timeout_' ) && is_numeric( $v ) && (int) $v > 0 && (int) $v < $now ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_posts WHERE post_type = 'revision'/i", $query ) ) {
				$cnt = 0;
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $p ) {
					if ( $p instanceof WP_Post && 'revision' === $p->post_type ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_posts WHERE post_status = 'trash'/i", $query ) ) {
				$cnt = 0;
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $p ) {
					if ( $p instanceof WP_Post && 'trash' === $p->post_status ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_postmeta pm LEFT JOIN wp_posts p ON p\.ID = pm\.post_id WHERE p\.ID IS NULL/i", $query ) ) {
				$cnt = 0;
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					if ( ! isset( $GLOBALS['wp_test_posts'][ (int) $pid ] ) && is_array( $meta ) ) {
						$cnt += count( $meta );
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_actionscheduler_actions WHERE status = 'in-progress' AND last_attempt_gmt < '([^']+)'/i", $query, $m ) ) {
				$cutoff = stripslashes( $m[1] );
				$cnt    = 0;
				foreach ( ( $this->tables['wp_actionscheduler_actions'] ?? [] ) as $row ) {
					if ( is_array( $row ) && 'in-progress' === ( $row['status'] ?? '' ) && (string) ( $row['last_attempt_gmt'] ?? '' ) < $cutoff ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_posts WHERE post_type = 'product_variation' AND post_status = 'publish' AND post_parent = (\d+)/i", $query, $m ) ) {
				$parent_id = (int) $m[1];
				if ( isset( $GLOBALS['wp_test_variation_counts'][ $parent_id ] ) ) {
					return (int) $GLOBALS['wp_test_variation_counts'][ $parent_id ];
				}
				$cnt = 0;
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $p ) {
					if ( $p instanceof WP_Post && 'product_variation' === $p->post_type && 'publish' === $p->post_status && (int) $p->post_parent === $parent_id ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_woocommerce_sessions WHERE session_expiry < (\d+)/i", $query, $m ) ) {
				$now = (int) $m[1];
				$cnt = 0;
				foreach ( ( $this->tables['wp_woocommerce_sessions'] ?? [] ) as $row ) {
					if ( is_array( $row ) && (int) ( $row['session_expiry'] ?? 0 ) < $now ) {
						$cnt++;
					}
				}
				return $cnt;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) FROM wp_actionscheduler_logs/i", $query ) ) {
				return count( $this->tables['wp_actionscheduler_logs'] ?? [] );
			}
			return null;
		}

		public function get_row( string $query, string $output = 'OBJECT' ) {
			if ( preg_match( "/SELECT COUNT\(\*\) AS total_rows, COALESCE\(SUM\(LENGTH\(meta_value\)\), 0\) AS total_bytes FROM wp_postmeta WHERE meta_key = '([^']+)'/i", $query, $m ) ) {
				$mk    = stripslashes( $m[1] );
				$rows  = 0;
				$bytes = 0;
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $meta ) {
					if ( is_array( $meta ) && array_key_exists( $mk, $meta ) ) {
						$raw = is_string( $meta[ $mk ] ) ? $meta[ $mk ] : (string) wp_json_encode( $meta[ $mk ] );
						$rows++;
						$bytes += strlen( $raw );
					}
				}
				$res = [ 'total_rows' => $rows, 'total_bytes' => $bytes ];
				return 'ARRAY_A' === $output ? $res : (object) $res;
			}
			if ( preg_match( '/SELECT COUNT\(\*\) AS total_rows.*?FROM\s+([a-zA-Z0-9_]+)/is', $query, $m ) ) {
				$table     = $m[1];
				$rows      = $this->tables[ $table ] ?? [];
				$pages     = [];
				$queries   = [];
				$earliest  = '';
				$latest    = '';
				$last_sync = '';
				$total     = 0;
				foreach ( $rows as $r ) {
					if ( ! is_array( $r ) ) {
						continue;
					}
					$total++;
					$uh = (string) ( $r['url_hash'] ?? '' );
					$qh = (string) ( $r['query_hash'] ?? '' );
					if ( '' !== $uh ) {
						$pages[ $uh ] = true;
					}
					if ( '' !== $qh ) {
						$queries[ $qh ] = true;
					}
					$md = (string) ( $r['metric_date'] ?? '' );
					if ( '' !== $md ) {
						if ( '' === $earliest || $md < $earliest ) {
							$earliest = $md;
						}
						if ( '' === $latest || $md > $latest ) {
							$latest = $md;
						}
					}
					$sa = (string) ( $r['synced_at'] ?? '' );
					if ( '' !== $sa && $sa > $last_sync ) {
						$last_sync = $sa;
					}
				}
				return [
					'total_rows'       => $total,
					'distinct_pages'   => count( $pages ),
					'distinct_queries' => count( $queries ),
					'earliest_date'    => $earliest,
					'latest_date'      => $latest,
					'last_synced_at'   => $last_sync,
				];
			}
			if ( preg_match( '/FROM\s+([a-zA-Z0-9_]+)\s+WHERE\s+(id|post_id|term_id)\s*=\s*(\d+)/i', $query, $m ) ) {
				$table = $m[1];
				$col   = strtolower( $m[2] );
				$val   = (int) $m[3];
				if ( 'id' === $col ) {
					return $this->tables[ $table ][ $val ] ?? null;
				}
				foreach ( ( $this->tables[ $table ] ?? [] ) as $row ) {
					if ( is_array( $row ) && (int) ( $row[ $col ] ?? 0 ) === $val ) {
						return $row;
					}
				}
				return null;
			}
			if ( preg_match( "/FROM\s+([a-zA-Z0-9_]+)\s+WHERE\s+idempotency_key\s*=\s*'([^']+)'(?:\s+AND\s+status\s+NOT\s+IN\s*\(([^)]+)\)|\s+AND\s+status\s*!=\s*'([^']+)')?/i", $query, $m ) ) {
				$table   = $m[1];
				$ikey    = stripslashes( $m[2] );
				$rows    = array_reverse( $this->tables[ $table ] ?? [] );
				$excl    = [];
				if ( ! empty( $m[3] ) ) {
					preg_match_all( "/'([^']+)'/", $m[3], $em );
					$excl = $em[1] ?? [];
				} elseif ( ! empty( $m[4] ) ) {
					$excl = [ stripslashes( $m[4] ) ];
				}
				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) || (string) ( $row['idempotency_key'] ?? '' ) !== $ikey ) {
						continue;
					}
					if ( ! empty( $excl ) && in_array( (string) ( $row['status'] ?? '' ), $excl, true ) ) {
						continue;
					}
					return $row;
				}
				return null;
			}
			if ( preg_match( "/FROM\s+([a-zA-Z0-9_]+)\s+WHERE\s+batch_id\s*=\s*'([^']+)'/i", $query, $m ) ) {
				$table = $m[1];
				$bid   = stripslashes( $m[2] );
				foreach ( ( $this->tables[ $table ] ?? [] ) as $row ) {
					if ( is_array( $row ) && (string) ( $row['batch_id'] ?? '' ) === $bid ) {
						return $row;
					}
				}
				return null;
			}
			if ( preg_match( "/FROM\s+wp_seo_mcp_gsc_metrics\s+WHERE\s+metric_date\s*=\s*'([^']+)'\s+AND\s+dimension_type\s*=\s*'([^']+)'(?:\s+AND\s+search_scope\s*=\s*'([^']+)')?\s+AND\s+url_hash\s*=\s*'([^']*)'\s+AND\s+query_hash\s*=\s*'([^']*)'/i", $query, $m ) ) {
				$req_scope = '' !== $m[3] ? stripslashes( $m[3] ) : 'web';
				foreach ( ( $this->tables['wp_seo_mcp_gsc_metrics'] ?? [] ) as $row ) {
					$row_scope = (string) ( $row['search_scope'] ?? 'web' );
					if (
						is_array( $row )
						&& (string) ( $row['metric_date'] ?? '' ) === stripslashes( $m[1] )
						&& (string) ( $row['dimension_type'] ?? '' ) === stripslashes( $m[2] )
						&& $row_scope === $req_scope
						&& (string) ( $row['url_hash'] ?? '' ) === stripslashes( $m[4] )
						&& (string) ( $row['query_hash'] ?? '' ) === stripslashes( $m[5] )
					) {
						return $row;
					}
				}
				return null;
			}
			if ( preg_match( "/SELECT COUNT\(\*\) AS total_count, COALESCE\(SUM\(LENGTH\(option_value\)\), 0\) AS total_bytes FROM wp_options WHERE autoload IN/i", $query ) ) {
				$non_autoload = $GLOBALS['wp_test_non_autoload_options'] ?? [];
				$count        = 0;
				$bytes        = 0;
				foreach ( ( $GLOBALS['wp_test_options'] ?? [] ) as $k => $v ) {
					if ( isset( $non_autoload[ (string) $k ] ) ) {
						continue;
					}
					$raw    = is_string( $v ) ? $v : (string) wp_json_encode( $v );
					$count++;
					$bytes += strlen( $raw );
				}
				$row = [
					'total_count' => $count,
					'total_bytes' => $bytes,
				];
				return 'ARRAY_A' === $output ? $row : (object) $row;
			}
			return null;
		}

		public function get_col( string $query ): array {
			if ( preg_match( "/SELECT option_name FROM wp_options WHERE option_name LIKE '([^']+)' AND CAST\(option_value AS UNSIGNED\) > 0 AND CAST\(option_value AS UNSIGNED\) < (\d+) LIMIT (\d+)/i", $query, $m ) ) {
				$now   = (int) $m[2];
				$limit = max( 1, (int) $m[3] );
				$res   = [];
				foreach ( ( $GLOBALS['wp_test_options'] ?? [] ) as $k => $v ) {
					if ( count( $res ) >= $limit ) {
						break;
					}
					if ( 0 === strpos( (string) $k, '_transient_timeout_' ) && is_numeric( $v ) && (int) $v > 0 && (int) $v < $now ) {
						$res[] = (string) $k;
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT ID FROM wp_posts WHERE post_type = 'revision' LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[1] );
				$res   = [];
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $pid => $p ) {
					if ( count( $res ) >= $limit ) {
						break;
					}
					if ( $p instanceof WP_Post && 'revision' === $p->post_type ) {
						$res[] = (int) $pid;
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT pm\.meta_id FROM wp_postmeta pm LEFT JOIN wp_posts p ON p\.ID = pm\.post_id WHERE p\.ID IS NULL LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[1] );
				$res   = [];
				$idx   = 1;
				$map   = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					if ( ! isset( $GLOBALS['wp_test_posts'][ (int) $pid ] ) && is_array( $meta ) ) {
						foreach ( array_keys( $meta ) as $mk ) {
							if ( count( $res ) >= $limit ) {
								break 2;
							}
							$mid         = 900000 + $idx++;
							$res[]       = $mid;
							$map[ $mid ] = [ (int) $pid, (string) $mk ];
						}
					}
				}
				$GLOBALS['wp_test_orphan_meta_map'] = $map;
				return $res;
			}
			if ( preg_match( "/SELECT meta_key FROM wp_postmeta WHERE post_id = (\d+) AND meta_key LIKE '([^']+)'/i", $query, $m ) ) {
				$pid    = (int) $m[1];
				$prefix = rtrim( str_replace( '\\_', '_', stripslashes( $m[2] ) ), '%' );
				$res    = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'][ $pid ] ?? [] ) as $k => $v ) {
					if ( 0 === strpos( (string) $k, $prefix ) ) {
						$res[] = (string) $k;
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT option_value FROM wp_options WHERE option_name LIKE '([^']+)' LIMIT (\d+)/i", $query, $m ) ) {
				$prefix = rtrim( str_replace( '\\_', '_', stripslashes( $m[1] ) ), '%' );
				$limit  = max( 1, (int) $m[2] );
				$res    = [];
				foreach ( ( $GLOBALS['wp_test_options'] ?? [] ) as $k => $v ) {
					if ( 0 === strpos( (string) $k, $prefix ) ) {
						$res[] = $v;
						if ( count( $res ) >= $limit ) {
							break;
						}
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT meta_value FROM wp_postmeta WHERE meta_key IN \(([^)]+)\) LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[2] );
				$keys  = [];
				if ( preg_match_all( "/'([^']*)'/", $m[1], $km ) ) {
					foreach ( $km[1] as $rk ) {
						$keys[ stripslashes( $rk ) ] = true;
					}
				}
				$res = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					if ( ! is_array( $meta ) ) {
						continue;
					}
					foreach ( $meta as $mk => $mv ) {
						if ( isset( $keys[ (string) $mk ] ) ) {
							$res[] = is_scalar( $mv ) ? (string) $mv : (string) wp_json_encode( $mv );
							if ( count( $res ) >= $limit ) {
								return $res;
							}
						}
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT meta_value FROM wp_termmeta WHERE meta_key IN \(([^)]+)\) LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[2] );
				$keys  = [];
				if ( preg_match_all( "/'([^']*)'/", $m[1], $km ) ) {
					foreach ( $km[1] as $rk ) {
						$keys[ stripslashes( $rk ) ] = true;
					}
				}
				$res = [];
				foreach ( ( $GLOBALS['wp_test_term_meta'] ?? [] ) as $tid => $meta ) {
					if ( ! is_array( $meta ) ) {
						continue;
					}
					foreach ( $meta as $mk => $mv ) {
						if ( isset( $keys[ (string) $mk ] ) ) {
							$res[] = is_scalar( $mv ) ? (string) $mv : (string) wp_json_encode( $mv );
							if ( count( $res ) >= $limit ) {
								return $res;
							}
						}
					}
				}
				return $res;
			}
			if ( preg_match( "/SELECT pm\.meta_value FROM wp_postmeta pm INNER JOIN wp_posts p ON p\.ID = pm\.post_id WHERE pm\.meta_key = '_elementor_data'.*LIMIT (\d+)(?:\s+OFFSET\s+(\d+))?/i", $query, $m ) ) {
				$limit  = max( 1, (int) $m[1] );
				$offset = isset( $m[2] ) ? max( 0, (int) $m[2] ) : 0;
				$res    = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					$post = $GLOBALS['wp_test_posts'][ (int) $pid ] ?? null;
					if ( ! $post instanceof WP_Post || 'revision' === $post->post_type || in_array( $post->post_status, [ 'trash', 'auto-draft', 'inherit' ], true ) ) {
						continue;
					}
					if ( isset( $meta['_elementor_data'] ) && is_string( $meta['_elementor_data'] ) && '' !== $meta['_elementor_data'] ) {
						$res[] = $meta['_elementor_data'];
					}
				}
				return array_slice( $res, $offset, $limit );
			}
			if ( preg_match( "/SELECT post_content FROM wp_posts WHERE post_type NOT IN .* LIMIT (\d+)(?:\s+OFFSET\s+(\d+))?/i", $query, $m ) ) {
				$limit    = max( 1, (int) $m[1] );
				$offset   = isset( $m[2] ) ? max( 0, (int) $m[2] ) : 0;
				$excluded = [ 'revision', 'attachment', 'nav_menu_item', 'oembed_cache', 'customize_changeset', 'wp_navigation' ];
				$res      = [];
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $post ) {
					if ( ! $post instanceof WP_Post ) {
						continue;
					}
					if ( in_array( $post->post_type, $excluded, true ) || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
						continue;
					}
					if ( '' !== (string) $post->post_content ) {
						$res[] = (string) $post->post_content;
					}
				}
				return array_slice( $res, $offset, $limit );
			}
			if ( preg_match( "/SELECT product_id FROM wp_wc_product_meta_lookup WHERE product_id IN \(([^)]+)\)/i", $query, $m ) ) {
				$wanted = array_flip( array_map( 'intval', explode( ',', $m[1] ) ) );
				$res    = [];
				foreach ( ( $this->tables['wp_wc_product_meta_lookup'] ?? [] ) as $r ) {
					$pid = (int) ( $r['product_id'] ?? 0 );
					if ( $pid > 0 && isset( $wanted[ $pid ] ) ) {
						$res[] = $pid;
					}
				}
				return $res;
			}
			return [];
		}

		public function get_results( string $query, string $output = 'OBJECT' ): array {
			if ( false !== stripos( $query, '_wc_order_attribution_source_type' ) ) {
				$is_hpos = false !== stripos( $query, 'wp_wc_orders' );
				$lookup  = $this->tables['wp_wc_order_product_lookup'] ?? [];
				$cutoff  = '';
				if ( preg_match( "/l\.date_created\s*>=\s*'([^']+)'/i", $query, $dm ) ) {
					$cutoff = stripslashes( $dm[1] );
				}
				$filter_pid = 0;
				if ( preg_match( '/l\.product_id\s*=\s*(\d+)/i', $query, $pm ) ) {
					$filter_pid = (int) $pm[1];
				}
				$valid_orders = [];
				if ( $is_hpos ) {
					$orders_tbl = $this->tables['wp_wc_orders'] ?? [];
					$meta_tbl   = $this->tables['wp_wc_orders_meta'] ?? [];
					$meta_by_o  = [];
					foreach ( $meta_tbl as $mr ) {
						$oid = (int) ( $mr['order_id'] ?? 0 );
						if ( $oid > 0 ) {
							$meta_by_o[ $oid ][ (string) ( $mr['meta_key'] ?? '' ) ] = (string) ( $mr['meta_value'] ?? '' );
						}
					}
					foreach ( $orders_tbl as $orow ) {
						$oid = (int) ( $orow['id'] ?? 0 );
						$st  = (string) ( $orow['status'] ?? '' );
						if ( $oid > 0 && in_array( $st, [ 'wc-completed', 'wc-processing' ], true ) && 'organic' === ( $meta_by_o[ $oid ]['_wc_order_attribution_source_type'] ?? '' ) ) {
							$valid_orders[ $oid ] = (string) ( $meta_by_o[ $oid ]['_wc_order_attribution_utm_source'] ?? 'unknown' );
						}
					}
				} else {
					foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $oid => $op ) {
						if ( $op instanceof WP_Post && 'shop_order' === $op->post_type && in_array( $op->post_status, [ 'wc-completed', 'wc-processing' ], true ) ) {
							$om = $GLOBALS['wp_test_post_meta'][ (int) $oid ] ?? [];
							if ( 'organic' === ( $om['_wc_order_attribution_source_type'] ?? '' ) ) {
								$valid_orders[ (int) $oid ] = (string) ( $om['_wc_order_attribution_utm_source'] ?? 'unknown' );
							}
						}
					}
				}
				$out = [];
				foreach ( $lookup as $lr ) {
					$oid = (int) ( $lr['order_id'] ?? 0 );
					$pid = (int) ( $lr['product_id'] ?? 0 );
					$dt  = (string) ( $lr['date_created'] ?? '' );
					if ( ! isset( $valid_orders[ $oid ] ) ) {
						continue;
					}
					if ( $filter_pid > 0 && $pid !== $filter_pid ) {
						continue;
					}
					if ( '' !== $cutoff && '' !== $dt && $dt < $cutoff ) {
						continue;
					}
					$out[] = [
						'order_id'            => $oid,
						'product_id'          => $pid,
						'product_net_revenue' => (float) ( $lr['product_net_revenue'] ?? 0.0 ),
						'product_qty'         => (int) ( $lr['product_qty'] ?? 0 ),
						'utm_source'          => $valid_orders[ $oid ],
					];
				}
				return 'ARRAY_A' === $output ? $out : array_map( static fn( array $r ) => (object) $r, $out );
			}
			if ( preg_match( "/SELECT post_id, LENGTH\(meta_value\) AS size_bytes FROM wp_postmeta WHERE meta_key = '([^']+)' ORDER BY size_bytes DESC LIMIT (\d+)/i", $query, $m ) ) {
				$mk    = stripslashes( $m[1] );
				$limit = max( 1, (int) $m[2] );
				$rows  = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					if ( is_array( $meta ) && array_key_exists( $mk, $meta ) ) {
						$raw    = is_string( $meta[ $mk ] ) ? $meta[ $mk ] : (string) wp_json_encode( $meta[ $mk ] );
						$rows[] = [ 'post_id' => (int) $pid, 'size_bytes' => strlen( $raw ) ];
					}
				}
				usort( $rows, static fn( array $a, array $b ): int => $b['size_bytes'] <=> $a['size_bytes'] );
				$rows = array_slice( $rows, 0, $limit );
				return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $r ) => (object) $r, $rows );
			}
			if ( preg_match( "/SELECT option_name, LENGTH\(option_value\) AS size_bytes, autoload FROM wp_options WHERE autoload IN .*? LIMIT (\d+)/i", $query, $m ) ) {
				$limit        = max( 1, (int) $m[1] );
				$non_autoload = $GLOBALS['wp_test_non_autoload_options'] ?? [];
				$rows         = [];
				foreach ( ( $GLOBALS['wp_test_options'] ?? [] ) as $k => $v ) {
					if ( isset( $non_autoload[ (string) $k ] ) ) {
						continue;
					}
					$raw    = is_string( $v ) ? $v : (string) wp_json_encode( $v );
					$rows[] = [
						'option_name' => (string) $k,
						'size_bytes'  => strlen( $raw ),
						'autoload'    => 'yes',
					];
				}
				usort( $rows, static fn( array $a, array $b ): int => $b['size_bytes'] <=> $a['size_bytes'] );
				$rows = array_slice( $rows, 0, $limit );
				return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $r ) => (object) $r, $rows );
			}
			if ( false !== stripos( $query, 'information_schema.TABLES' ) ) {
				$rows = $this->tables['__information_schema_tables'] ?? [];
				return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $r ) => (object) $r, $rows );
			}
			if ( preg_match( "/SELECT status, COUNT\(\*\) AS cnt FROM wp_actionscheduler_actions GROUP BY status/i", $query ) ) {
				$counts = [];
				foreach ( ( $this->tables['wp_actionscheduler_actions'] ?? [] ) as $r ) {
					if ( is_array( $r ) ) {
						$st = (string) ( $r['status'] ?? '' );
						$counts[ $st ] = ( $counts[ $st ] ?? 0 ) + 1;
					}
				}
				$rows = [];
				foreach ( $counts as $st => $cnt ) {
					$rows[] = [ 'status' => $st, 'cnt' => $cnt ];
				}
				return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $r ) => (object) $r, $rows );
			}
			if ( preg_match( "/FROM\s+wp_wc_order_product_lookup\s+l\s+INNER\s+JOIN\s+(wp_wc_orders|wp_posts)\s+(o|p)/i", $query, $m ) ) {
				$join_table = $m[1];
				$lookup     = $this->tables['wp_wc_order_product_lookup'] ?? [];
				$orders_tbl = $this->tables[ $join_table ] ?? [];
				$orders_map = [];
				foreach ( $orders_tbl as $orow ) {
					if ( ! is_array( $orow ) ) {
						continue;
					}
					$oid = (int) ( $orow['id'] ?? $orow['ID'] ?? 0 );
					if ( $oid > 0 ) {
						$orders_map[ $oid ] = $orow;
					}
				}
				$cutoff_dt = '';
				if ( preg_match( "/l\.date_created\s*>=\s*'([^']+)'/i", $query, $dm ) ) {
					$cutoff_dt = stripslashes( $dm[1] );
				}
				$filter_pid = 0;
				if ( preg_match( '/l\.product_id\s*=\s*(\d+)/i', $query, $pm ) ) {
					$filter_pid = (int) $pm[1];
				}
				$limit = 100;
				if ( preg_match( '/LIMIT\s+(\d+)/i', $query, $lm ) ) {
					$limit = (int) $lm[1];
				}
				$valid_statuses = [ 'wc-completed', 'wc-processing' ];
				$grouped        = [];
				foreach ( $lookup as $lrow ) {
					if ( ! is_array( $lrow ) ) {
						continue;
					}
					$oid = (int) ( $lrow['order_id'] ?? 0 );
					$pid = (int) ( $lrow['product_id'] ?? 0 );
					if ( $oid <= 0 || $pid <= 0 || ! isset( $orders_map[ $oid ] ) ) {
						continue;
					}
					if ( $filter_pid > 0 && $pid !== $filter_pid ) {
						continue;
					}
					$orow = $orders_map[ $oid ];
					if ( 'wp_wc_orders' === $join_table ) {
						$st = (string) ( $orow['status'] ?? '' );
					} else {
						if ( 'shop_order' !== (string) ( $orow['post_type'] ?? '' ) ) {
							continue;
						}
						$st = (string) ( $orow['post_status'] ?? '' );
					}
					if ( ! in_array( $st, $valid_statuses, true ) ) {
						continue;
					}
					$dt = (string) ( $lrow['date_created'] ?? '' );
					if ( '' !== $cutoff_dt && '' !== $dt && $dt < $cutoff_dt ) {
						continue;
					}
					if ( ! isset( $grouped[ $pid ] ) ) {
						$grouped[ $pid ] = [
							'product_id'  => $pid,
							'net_revenue' => 0.0,
							'units_sold'  => 0,
							'_orders'     => [],
						];
					}
					$grouped[ $pid ]['net_revenue']    += (float) ( $lrow['product_net_revenue'] ?? 0.0 );
					$grouped[ $pid ]['units_sold']     += (int) ( $lrow['product_qty'] ?? 0 );
					$grouped[ $pid ]['_orders'][ $oid ] = true;
				}
				$out = [];
				foreach ( $grouped as $g ) {
					$out[] = [
						'product_id'   => $g['product_id'],
						'net_revenue'  => $g['net_revenue'],
						'units_sold'   => $g['units_sold'],
						'orders_count' => count( $g['_orders'] ),
					];
				}
				usort( $out, static fn( array $a, array $b ): int => $b['net_revenue'] <=> $a['net_revenue'] );
				return array_slice( $out, 0, $limit );
			}
			if ( preg_match( "/SHOW INDEX FROM\s+wp_seo_mcp_gsc_metrics\s+WHERE\s+Key_name\s*=\s*'metric_unique'/i", $query ) ) {
				$cols = isset( $GLOBALS['wp_test_gsc_index_cols'] ) && is_array( $GLOBALS['wp_test_gsc_index_cols'] )
					? $GLOBALS['wp_test_gsc_index_cols']
					: [];
				$out  = [];
				foreach ( $cols as $c ) {
					$out[] = [ 'Key_name' => 'metric_unique', 'Column_name' => (string) $c ];
				}
				return $out;
			}
			if ( preg_match( '/^SELECT\s+(.+?)\s+FROM\s+wp_seo_mcp_index\s+WHERE\s+post_id\s*>\s*(\d+)\s+ORDER BY\s+post_id\s+ASC\s+LIMIT\s+(\d+)/i', trim( $query ), $m ) ) {
				$cols_raw = trim( $m[1] );
				$after_id = (int) $m[2];
				$limit    = max( 1, (int) $m[3] );
				$want_all = '*' === $cols_raw;
				$cols     = $want_all ? [] : array_map( 'trim', explode( ',', $cols_raw ) );
				$rows     = [];
				foreach ( ( $this->tables['wp_seo_mcp_index'] ?? [] ) as $r ) {
					if ( ! is_array( $r ) || (int) ( $r['post_id'] ?? 0 ) <= $after_id ) {
						continue;
					}
					if ( $want_all ) {
						$rows[] = $r;
					} else {
						$proj = [];
						foreach ( $cols as $c ) {
							if ( array_key_exists( $c, $r ) ) {
								$proj[ $c ] = $r[ $c ];
							}
						}
						$rows[] = $proj;
					}
				}
				usort( $rows, static fn( array $a, array $b ): int => (int) ( $a['post_id'] ?? 0 ) <=> (int) ( $b['post_id'] ?? 0 ) );
				$rows = array_slice( $rows, 0, $limit );
				return 'ARRAY_A' === $output ? $rows : array_map( static fn( array $r ) => (object) $r, $rows );
			}
			if ( preg_match( "/SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = (\d+) AND meta_key LIKE '([^']+)'/i", $query, $m ) ) {
				$pid    = (int) $m[1];
				$prefix = rtrim( str_replace( '\\_', '_', stripslashes( $m[2] ) ), '%' );
				$res    = [];
				foreach ( ( $GLOBALS['wp_test_post_meta'][ $pid ] ?? [] ) as $k => $v ) {
					if ( 0 === strpos( (string) $k, $prefix ) ) {
						$res[] = [ 'meta_key' => (string) $k, 'meta_value' => $v ];
					}
				}
				return $res;
			}

			if ( preg_match( '/FROM\s+wp_redirection_404\b/i', $query ) ) {
				$grouped = [];
				foreach ( ( $this->tables['wp_redirection_404'] ?? [] ) as $row ) {
					$u = (string) ( $row['url'] ?? '' );
					if ( ! isset( $grouped[ $u ] ) ) {
						$grouped[ $u ] = [
							'url'            => $u,
							'times_accessed' => 0,
							'accessed'       => (string) ( $row['created'] ?? '' ),
						];
					}
					$grouped[ $u ]['times_accessed']++;
				}
				return array_values( $grouped );
			}

			if ( preg_match( '/SELECT\s+editor_type,\s*COUNT\(\*\)\s+AS\s+cnt.*?FROM\s+([a-zA-Z0-9_]+).*?GROUP BY\s+editor_type/is', $query, $m ) ) {
				$table   = $m[1];
				$grouped = [];
				foreach ( ( $this->tables[ $table ] ?? [] ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$ed = (string) ( $row['editor_type'] ?? 'classic' );
					if ( ! isset( $grouped[ $ed ] ) ) {
						$grouped[ $ed ] = [
							'editor_type'     => $ed,
							'cnt'             => 0,
							'last_indexed_at' => '',
						];
					}
					$grouped[ $ed ]['cnt']++;
					$at = (string) ( $row['indexed_at'] ?? '' );
					if ( $at > $grouped[ $ed ]['last_indexed_at'] ) {
						$grouped[ $ed ]['last_indexed_at'] = $at;
					}
				}
				return array_values( $grouped );
			}

			if ( preg_match( '/FROM\s+([a-zA-Z0-9_]+)(.*)/is', $query, $m ) ) {
				$table = $m[1];
				$rest  = $m[2];
				$rows  = array_values( $this->tables[ $table ] ?? [] );

				if ( preg_match( "/post_id\s*=\s*(\d+)/i", $rest, $pm ) ) {
					$pid  = (int) $pm[1];
					$rows = array_values( array_filter( $rows, static fn( $r ) => (int) ( $r['post_id'] ?? 0 ) === $pid ) );
				}
				if ( preg_match( "/batch_id\s*=\s*'([^']+)'/i", $rest, $bm ) ) {
					$bid  = stripslashes( $bm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['batch_id'] ?? '' ) === $bid ) );
				}
				if ( preg_match( "/status\s*=\s*'([^']+)'/i", $rest, $sm ) ) {
					$st   = stripslashes( $sm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['status'] ?? '' ) === $st ) );
				}
				if ( preg_match( "/dimension_type\s*=\s*'([^']+)'/i", $rest, $dm ) ) {
					$dt   = stripslashes( $dm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['dimension_type'] ?? '' ) === $dt ) );
				}
				if ( preg_match( "/search_scope\s*=\s*'([^']+)'/i", $rest, $ssm ) ) {
					$ss   = stripslashes( $ssm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['search_scope'] ?? 'web' ) === $ss ) );
				}
				if ( preg_match( "/metric_date\s*>=\s*'([^']+)'/i", $rest, $sdm ) ) {
					$sd   = stripslashes( $sdm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['metric_date'] ?? '' ) >= $sd ) );
				}
				if ( preg_match( "/metric_date\s*<=\s*'([^']+)'/i", $rest, $edm ) ) {
					$ed   = stripslashes( $edm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['metric_date'] ?? '' ) <= $ed ) );
				}
				if ( preg_match( "/hit_date\s*>=\s*'([^']+)'/i", $rest, $hdm ) ) {
					$hd   = stripslashes( $hdm[1] );
					$rows = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['hit_date'] ?? '' ) >= $hd ) );
				}
				if ( preg_match( "/snapshot_type\s*=\s*'([^']+)'/i", $rest, $stm ) ) {
					$st_val = stripslashes( $stm[1] );
					$rows   = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['snapshot_type'] ?? '' ) === $st_val ) );
				}
				if ( preg_match( "/target_key\s*=\s*'([^']+)'/i", $rest, $tkm ) ) {
					$tk_val = stripslashes( $tkm[1] );
					$rows   = array_values( array_filter( $rows, static fn( $r ) => (string) ( $r['target_key'] ?? '' ) === $tk_val ) );
				}
				if ( preg_match( "/sources\s+LIKE\s+'([^']+)'/i", $rest, $lkm ) ) {
					$needle = str_replace( [ '\_', '\%', '\\\\' ], [ '_', '%', '\\' ], trim( stripslashes( $lkm[1] ), '%' ) );
					if ( '' !== $needle ) {
						$rows = array_values( array_filter( $rows, static fn( $r ) => false !== stripos( (string) ( $r['sources'] ?? '' ), $needle ) ) );
					}
				}
				if ( 'wp_seo_mcp_bot_hits' === $table && preg_match( '/GROUP BY\s+bot_family,\s*hit_type/i', $rest ) ) {
					$grouped = [];
					foreach ( $rows as $r ) {
						$fam = (string) ( $r['bot_family'] ?? '' );
						$typ = (string) ( $r['hit_type'] ?? 'crawler' );
						$gk  = $fam . "\0" . $typ;
						if ( ! isset( $grouped[ $gk ] ) ) {
							$grouped[ $gk ] = [
								'bot_family' => $fam,
								'hit_type'   => $typ,
								'total_hits' => 0,
							];
						}
						$grouped[ $gk ]['total_hits'] += (int) ( $r['hits'] ?? 0 );
					}
					$rows = array_values( $grouped );
					usort( $rows, static fn( array $a, array $b ): int => (int) $b['total_hits'] <=> (int) $a['total_hits'] );
				}
				if ( 'wp_seo_mcp_bot_hits' === $table && preg_match( '/GROUP BY\s+post_id/i', $rest ) ) {
					if ( preg_match( '/post_id\s*>\s*0/i', $rest ) ) {
						$rows = array_values( array_filter( $rows, static fn( $r ) => (int) ( $r['post_id'] ?? 0 ) > 0 ) );
					}
					$grouped = [];
					foreach ( $rows as $r ) {
						$pid = (int) ( $r['post_id'] ?? 0 );
						if ( ! isset( $grouped[ $pid ] ) ) {
							$grouped[ $pid ] = [
								'post_id'       => $pid,
								'total_hits'    => 0,
								'referral_hits' => 0,
								'crawler_hits'  => 0,
							];
						}
						$h   = (int) ( $r['hits'] ?? 0 );
						$typ = (string) ( $r['hit_type'] ?? 'crawler' );
						$grouped[ $pid ]['total_hits'] += $h;
						if ( 'referral' === $typ ) {
							$grouped[ $pid ]['referral_hits'] += $h;
						} else {
							$grouped[ $pid ]['crawler_hits'] += $h;
						}
					}
					$rows = array_values( $grouped );
					usort( $rows, static fn( array $a, array $b ): int => (int) $b['total_hits'] <=> (int) $a['total_hits'] );
				}
				if ( 'wp_seo_mcp_gsc_metrics' === $table && preg_match( '/GROUP BY\s+([a-zA-Z0-9_,\s]+?)(?:\s+ORDER|\s+LIMIT|$)/is', $rest, $gm ) ) {
					$gb_cols = array_map( 'trim', explode( ',', strtolower( $gm[1] ) ) );
					$grouped = [];
					foreach ( $rows as $r ) {
						$key_parts = [];
						foreach ( $gb_cols as $col ) {
							$key_parts[] = (string) ( $r[ $col ] ?? '' );
						}
						$gk = implode( "\0", $key_parts );
						if ( ! isset( $grouped[ $gk ] ) ) {
							$grouped[ $gk ] = [
								'metric_date'       => in_array( 'metric_date', $gb_cols, true ) ? (string) ( $r['metric_date'] ?? '' ) : '',
								'page_url'          => in_array( 'page_url', $gb_cols, true ) ? (string) ( $r['page_url'] ?? '' ) : '',
								'post_id'           => in_array( 'page_url', $gb_cols, true ) ? (int) ( $r['post_id'] ?? 0 ) : 0,
								'query_text'        => in_array( 'query_text', $gb_cols, true ) ? (string) ( $r['query_text'] ?? '' ) : '',
								'total_clicks'      => 0,
								'total_impressions' => 0,
								'pos_weight_sum'    => 0.0,
								'pos_weight_base'   => 0,
							];
						}
						$imp = (int) ( $r['impressions'] ?? 0 );
						$clk = (int) ( $r['clicks'] ?? 0 );
						$pos = (float) ( $r['position'] ?? 0.0 );
						$w   = $imp > 0 ? $imp : 1;
						$grouped[ $gk ]['total_clicks']      += $clk;
						$grouped[ $gk ]['total_impressions'] += $imp;
						$grouped[ $gk ]['pos_weight_sum']    += ( $pos * $w );
						$grouped[ $gk ]['pos_weight_base']   += $w;
						$pid                                  = (int) ( $r['post_id'] ?? 0 );
						if ( in_array( 'page_url', $gb_cols, true ) && $pid > $grouped[ $gk ]['post_id'] ) {
							$grouped[ $gk ]['post_id'] = $pid;
						}
					}
					$rows = array_values( $grouped );
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$imp_cmp = (int) $b['total_impressions'] <=> (int) $a['total_impressions'];
							return 0 !== $imp_cmp ? $imp_cmp : ( (int) $b['total_clicks'] <=> (int) $a['total_clicks'] );
						}
					);
				}
				if ( preg_match( '/ORDER BY metric_date ASC/i', $rest ) ) {
					usort( $rows, static fn( $a, $b ) => strcmp( (string) ( $a['metric_date'] ?? '' ), (string) ( $b['metric_date'] ?? '' ) ) );
				}
				if ( preg_match( '/ORDER BY metric_date DESC/i', $rest ) ) {
					usort( $rows, static fn( $a, $b ) => strcmp( (string) ( $b['metric_date'] ?? '' ), (string) ( $a['metric_date'] ?? '' ) ) );
				}
				if ( preg_match( '/ORDER BY hit_date DESC/i', $rest ) ) {
					usort( $rows, static fn( $a, $b ) => strcmp( (string) ( $b['hit_date'] ?? '' ), (string) ( $a['hit_date'] ?? '' ) ) );
				}
				if ( preg_match( '/ORDER BY captured_at DESC(?:,\s*id DESC)?/i', $rest ) ) {
					usort(
						$rows,
						static function ( $a, $b ): int {
							$c = strcmp( (string) ( $b['captured_at'] ?? '' ), (string) ( $a['captured_at'] ?? '' ) );
							return 0 !== $c ? $c : ( (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 ) );
						}
					);
				}
				if ( preg_match( '/ORDER BY id DESC/i', $rest ) ) {
					usort( $rows, static fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
				}
				$offset = 0;
				if ( preg_match( '/OFFSET\s+(\d+)/i', $rest, $om ) ) {
					$offset = (int) $om[1];
				}
				if ( preg_match( '/LIMIT\s+(\d+)/i', $rest, $lm ) ) {
					$rows = array_slice( $rows, $offset, (int) $lm[1] );
				}
				return $rows;
			}
			return [];
		}

		public function query( string $query ) {
			$this->queries_log[] = $query;
			if ( preg_match( "/DELETE FROM wp_options WHERE option_name IN \(([^)]+)\)/i", $query, $m ) ) {
				$del = 0;
				if ( preg_match_all( "/'([^']*)'/", $m[1], $nm ) ) {
					foreach ( $nm[1] as $raw_name ) {
						$opt_name = stripslashes( $raw_name );
						if ( array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ?? [] ) ) {
							unset( $GLOBALS['wp_test_options'][ $opt_name ] );
							$del++;
						}
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_postmeta WHERE meta_id IN \(([^)]+)\)/i", $query, $m ) ) {
				$ids = array_map( 'intval', explode( ',', $m[1] ) );
				$map = $GLOBALS['wp_test_orphan_meta_map'] ?? [];
				$del = 0;
				foreach ( $ids as $mid ) {
					if ( isset( $map[ $mid ] ) ) {
						[ $pid, $mk ] = $map[ $mid ];
						if ( isset( $GLOBALS['wp_test_post_meta'][ $pid ][ $mk ] ) ) {
							unset( $GLOBALS['wp_test_post_meta'][ $pid ][ $mk ] );
							$del++;
						}
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_posts WHERE ID IN \(([^)]+)\)/i", $query, $m ) ) {
				$ids = array_map( 'intval', explode( ',', $m[1] ) );
				$del = 0;
				foreach ( $ids as $pid ) {
					if ( isset( $GLOBALS['wp_test_posts'][ $pid ] ) ) {
						unset( $GLOBALS['wp_test_posts'][ $pid ] );
						$del++;
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_postmeta WHERE post_id IN \(([^)]+)\)/i", $query, $m ) ) {
				$ids = array_map( 'intval', explode( ',', $m[1] ) );
				$del = 0;
				foreach ( $ids as $pid ) {
					if ( isset( $GLOBALS['wp_test_post_meta'][ $pid ] ) ) {
						unset( $GLOBALS['wp_test_post_meta'][ $pid ] );
						$del++;
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_options WHERE option_name LIKE '([^']+)' AND CAST\(option_value AS UNSIGNED\) > 0 AND CAST\(option_value AS UNSIGNED\) < (\d+) LIMIT (\d+)/i", $query, $m ) ) {
				$now   = (int) $m[2];
				$limit = max( 1, (int) $m[3] );
				$del   = 0;
				foreach ( array_keys( $GLOBALS['wp_test_options'] ?? [] ) as $k ) {
					if ( $del >= $limit ) {
						break;
					}
					$v = $GLOBALS['wp_test_options'][ $k ];
					if ( 0 === strpos( (string) $k, '_transient_timeout_' ) && is_numeric( $v ) && (int) $v > 0 && (int) $v < $now ) {
						unset( $GLOBALS['wp_test_options'][ $k ] );
						$del++;
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_woocommerce_sessions WHERE session_expiry < (\d+) LIMIT (\d+)/i", $query, $m ) ) {
				$now   = (int) $m[1];
				$limit = max( 1, (int) $m[2] );
				$del   = 0;
				foreach ( ( $this->tables['wp_woocommerce_sessions'] ?? [] ) as $idx => $row ) {
					if ( $del >= $limit ) {
						break;
					}
					if ( is_array( $row ) && (int) ( $row['session_expiry'] ?? 0 ) < $now ) {
						unset( $this->tables['wp_woocommerce_sessions'][ $idx ] );
						$del++;
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE FROM wp_posts WHERE post_type = 'revision' LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[1] );
				$del   = 0;
				foreach ( ( $GLOBALS['wp_test_posts'] ?? [] ) as $pid => $p ) {
					if ( $del >= $limit ) {
						break;
					}
					if ( $p instanceof WP_Post && 'revision' === $p->post_type ) {
						unset( $GLOBALS['wp_test_posts'][ $pid ] );
						$del++;
					}
				}
				return $del;
			}
			if ( preg_match( "/DELETE pm FROM wp_postmeta pm LEFT JOIN wp_posts p ON p\.ID = pm\.post_id WHERE p\.ID IS NULL LIMIT (\d+)/i", $query, $m ) ) {
				$limit = max( 1, (int) $m[1] );
				$del   = 0;
				foreach ( ( $GLOBALS['wp_test_post_meta'] ?? [] ) as $pid => $meta ) {
					if ( ! isset( $GLOBALS['wp_test_posts'][ (int) $pid ] ) && is_array( $meta ) ) {
						foreach ( array_keys( $meta ) as $mk ) {
							if ( $del >= $limit ) {
								break 2;
							}
							unset( $GLOBALS['wp_test_post_meta'][ $pid ][ $mk ] );
							$del++;
						}
					}
				}
				return $del;
			}
			if ( preg_match( "/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+status\s*=\s*'([^']+)',\s*locked_at\s*=\s*'([^']+)'\s+WHERE\s+id\s*=\s*(\d+)\s+AND\s*\(\s*status\s*=\s*'([^']+)'\s+OR\s*\(\s*status\s*=\s*'([^']+)'\s+AND\s+locked_at\s+IS\s+NOT\s+NULL\s+AND\s+locked_at\s*<=\s*'([^']+)'\s*\)\s*\)/is", $query, $m ) ) {
				$table        = $m[1];
				$lock_status  = stripslashes( $m[2] );
				$now_utc      = stripslashes( $m[3] );
				$id           = (int) $m[4];
				$base_status  = stripslashes( $m[5] );
				$exp_lock_st  = stripslashes( $m[6] );
				$stale_cutoff = stripslashes( $m[7] );
				if ( ! isset( $this->tables[ $table ][ $id ] ) || ! is_array( $this->tables[ $table ][ $id ] ) ) {
					return 0;
				}
				$row        = &$this->tables[ $table ][ $id ];
				$cur_status = (string) ( $row['status'] ?? '' );
				$cur_locked = isset( $row['locked_at'] ) ? trim( (string) $row['locked_at'] ) : '';
				$can_lock   = ( $cur_status === $base_status )
					|| ( $cur_status === $exp_lock_st && '' !== $cur_locked && $cur_locked <= $stale_cutoff );
				if ( $can_lock ) {
					$row['status']    = $lock_status;
					$row['locked_at'] = $now_utc;
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+status\s*=\s*'([^']+)',\s*locked_at\s*=\s*NULL\s+WHERE\s+id\s*=\s*(\d+)\s+AND\s+status\s*=\s*'([^']+)'/i", $query, $m ) ) {
				$table  = $m[1];
				$new_st = stripslashes( $m[2] );
				$id     = (int) $m[3];
				$exp_st = stripslashes( $m[4] );
				if ( isset( $this->tables[ $table ][ $id ] ) && (string) ( $this->tables[ $table ][ $id ]['status'] ?? '' ) === $exp_st ) {
					$this->tables[ $table ][ $id ]['status']    = $new_st;
					$this->tables[ $table ][ $id ]['locked_at'] = null;
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+status\s*=\s*'([^']+)'\s+WHERE\s+id\s*=\s*(\d+)\s+AND\s+status\s*=\s*'([^']+)'/i", $query, $m ) ) {
				$table   = $m[1];
				$new_st  = stripslashes( $m[2] );
				$id      = (int) $m[3];
				$exp_st  = stripslashes( $m[4] );
				if ( isset( $this->tables[ $table ][ $id ] ) && (string) ( $this->tables[ $table ][ $id ]['status'] ?? '' ) === $exp_st ) {
					$this->tables[ $table ][ $id ]['status'] = $new_st;
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+status\s*=\s*'([^']+)',\s*updated_at\s*=\s*'([^']+)'\s+WHERE\s+batch_id\s*=\s*'([^']+)'\s+AND\s+status\s+IN\s*\(([^)]+)\)/i", $query, $m ) ) {
				$table   = $m[1];
				$new_st  = stripslashes( $m[2] );
				$upd_at  = stripslashes( $m[3] );
				$bid     = stripslashes( $m[4] );
				preg_match_all( "/'([^']+)'/", $m[5], $sm );
				$allowed = $sm[1] ?? [];
				$updated = 0;
				foreach ( $this->tables[ $table ] as &$row ) {
					if ( is_array( $row ) && (string) ( $row['batch_id'] ?? '' ) === $bid && in_array( (string) ( $row['status'] ?? '' ), $allowed, true ) ) {
						$row['status']     = $new_st;
						$row['updated_at'] = $upd_at;
						$updated++;
					}
				}
				unset( $row );
				return $updated;
			}
			if ( preg_match( "/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+status\s*=\s*'([^']+)',\s*updated_at\s*=\s*'([^']+)'\s+WHERE\s+batch_id\s*=\s*'([^']+)'\s+AND\s+status\s*=\s*'([^']+)'\s+AND\s+updated_at\s*=\s*'([^']+)'/i", $query, $m ) ) {
				$table   = $m[1];
				$new_st  = stripslashes( $m[2] );
				$upd_at  = stripslashes( $m[3] );
				$bid     = stripslashes( $m[4] );
				$old_st  = stripslashes( $m[5] );
				$old_upd = stripslashes( $m[6] );
				$updated = 0;
				foreach ( $this->tables[ $table ] as &$row ) {
					if ( is_array( $row ) && (string) ( $row['batch_id'] ?? '' ) === $bid && (string) ( $row['status'] ?? '' ) === $old_st && (string) ( $row['updated_at'] ?? '' ) === $old_upd ) {
						$row['status']     = $new_st;
						$row['updated_at'] = $upd_at;
						$updated++;
					}
				}
				unset( $row );
				return $updated;
			}
			if ( preg_match( "/DELETE FROM\s+([a-zA-Z0-9_]+)\s+WHERE\s+status IN \('applied', 'rejected', 'reverted'\)\s+AND\s+created_at\s*<\s*'([^']+)'/i", $query, $m ) ) {
				$table   = $m[1];
				$cutoff  = stripslashes( $m[2] );
				$deleted = 0;
				foreach ( ( $this->tables[ $table ] ?? [] ) as $k => $row ) {
					$st = (string) ( $row['status'] ?? '' );
					if ( in_array( $st, [ 'applied', 'rejected', 'reverted' ], true ) && (string) ( $row['created_at'] ?? '' ) < $cutoff ) {
						unset( $this->tables[ $table ][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/DELETE FROM\s+wp_seo_mcp_gsc_metrics\s+WHERE\s+metric_date\s*<\s*'([^']+)'/i", $query, $m ) ) {
				$cutoff  = stripslashes( $m[1] );
				$deleted = 0;
				foreach ( ( $this->tables['wp_seo_mcp_gsc_metrics'] ?? [] ) as $k => $row ) {
					if ( (string) ( $row['metric_date'] ?? '' ) < $cutoff ) {
						unset( $this->tables['wp_seo_mcp_gsc_metrics'][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/INSERT INTO\s+wp_seo_mcp_bot_hits\s*\([^)]+\)\s*VALUES\s*\('([^']+)',\s*(\d+),\s*'([^']+)',\s*'([^']+)',\s*1\)\s*ON DUPLICATE KEY UPDATE\s+hits\s*=\s*hits\s*\+\s*1/i", $query, $m ) ) {
				$hit_date   = stripslashes( $m[1] );
				$post_id    = (int) $m[2];
				$bot_family = stripslashes( $m[3] );
				$hit_type   = stripslashes( $m[4] );
				$this->queries_log[] = $query;
				foreach ( $this->tables['wp_seo_mcp_bot_hits'] as &$row ) {
					if (
						(string) ( $row['hit_date'] ?? '' ) === $hit_date
						&& (int) ( $row['post_id'] ?? 0 ) === $post_id
						&& (string) ( $row['bot_family'] ?? '' ) === $bot_family
						&& (string) ( $row['hit_type'] ?? '' ) === $hit_type
					) {
						$row['hits'] = (int) ( $row['hits'] ?? 0 ) + 1;
						unset( $row );
						return 1;
					}
				}
				unset( $row );
				$this->auto_inc['wp_seo_mcp_bot_hits']++;
				$id = $this->auto_inc['wp_seo_mcp_bot_hits'];
				$this->tables['wp_seo_mcp_bot_hits'][ $id ] = [
					'id'         => $id,
					'hit_date'   => $hit_date,
					'post_id'    => $post_id,
					'bot_family' => $bot_family,
					'hit_type'   => $hit_type,
					'hits'       => 1,
				];
				return 1;
			}
			if ( preg_match( "/DELETE FROM\s+wp_seo_mcp_jobs\s+WHERE\s+status IN \('completed', 'cancelled'\)\s+AND\s+updated_at\s*<\s*'([^']+)'/i", $query, $m ) ) {
				$cutoff  = stripslashes( $m[1] );
				$deleted = 0;
				foreach ( ( $this->tables['wp_seo_mcp_jobs'] ?? [] ) as $k => $row ) {
					$st = (string) ( $row['status'] ?? '' );
					if ( in_array( $st, [ 'completed', 'cancelled' ], true ) && (string) ( $row['updated_at'] ?? '' ) < $cutoff ) {
						unset( $this->tables['wp_seo_mcp_jobs'][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/DELETE FROM\s+wp_seo_mcp_bot_hits\s+WHERE\s+hit_date\s*<\s*'([^']+)'/i", $query, $m ) ) {
				$cutoff  = stripslashes( $m[1] );
				$deleted = 0;
				foreach ( ( $this->tables['wp_seo_mcp_bot_hits'] ?? [] ) as $k => $row ) {
					if ( (string) ( $row['hit_date'] ?? '' ) < $cutoff ) {
						unset( $this->tables['wp_seo_mcp_bot_hits'][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/DELETE FROM\s+wp_seo_mcp_snapshots\s+WHERE\s+captured_at\s*<\s*'([^']+)'/i", $query, $m ) ) {
				$cutoff  = stripslashes( $m[1] );
				$deleted = 0;
				foreach ( ( $this->tables['wp_seo_mcp_snapshots'] ?? [] ) as $k => $row ) {
					if ( (string) ( $row['captured_at'] ?? '' ) < $cutoff ) {
						unset( $this->tables['wp_seo_mcp_snapshots'][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/INSERT IGNORE INTO\s+wp_options\s*\(option_name,\s*option_value,\s*autoload\)\s*VALUES\s*\('([^']+)',\s*'([^']*)',\s*'[^']*'\)/i", $query, $m ) ) {
				$opt_name = stripslashes( $m[1] );
				$opt_val  = stripslashes( $m[2] );
				if ( array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ) ) {
					return 0;
				}
				$GLOBALS['wp_test_options'][ $opt_name ] = $opt_val;
				return 1;
			}
			if ( preg_match( "/UPDATE\s+wp_options\s+SET\s+option_value\s*=\s*CAST\(option_value AS UNSIGNED\)\s*\+\s*1\s+WHERE\s+option_name\s*=\s*'([^']+)'\s+AND\s+CAST\(option_value AS UNSIGNED\)\s*<\s*(\d+)/i", $query, $m ) ) {
				$opt_name = stripslashes( $m[1] );
				$max_val  = (int) $m[2];
				if ( ! array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ) ) {
					return 0;
				}
				$cur = (int) $GLOBALS['wp_test_options'][ $opt_name ];
				if ( $cur < $max_val ) {
					$GLOBALS['wp_test_options'][ $opt_name ] = (string) ( $cur + 1 );
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/UPDATE\s+wp_options\s+SET\s+option_value\s*=\s*'([^']*)'\s+WHERE\s+option_name\s*=\s*'([^']+)'\s+AND\s+CAST\(SUBSTRING_INDEX\(option_value,\s*':',\s*1\)\s+AS\s+UNSIGNED\)\s*<=\s*(\d+)/i", $query, $m ) ) {
				$new_val  = stripslashes( $m[1] );
				$opt_name = stripslashes( $m[2] );
				$cutoff   = (int) $m[3];
				if ( ! array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ) ) {
					return 0;
				}
				$cur_raw = (string) $GLOBALS['wp_test_options'][ $opt_name ];
				$cur_exp = (int) explode( ':', $cur_raw, 2 )[0];
				if ( $cur_exp <= $cutoff ) {
					$GLOBALS['wp_test_options'][ $opt_name ] = $new_val;
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/DELETE FROM\s+wp_options\s+WHERE\s+option_name\s*=\s*'([^']+)'\s+AND\s+option_value\s*=\s*'([^']*)'/i", $query, $m ) ) {
				$opt_name = stripslashes( $m[1] );
				$opt_val  = stripslashes( $m[2] );
				if ( array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ) && (string) $GLOBALS['wp_test_options'][ $opt_name ] === $opt_val ) {
					unset( $GLOBALS['wp_test_options'][ $opt_name ] );
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/DELETE FROM\s+wp_options\s+WHERE\s+option_name\s*=\s*'([^']+)'/i", $query, $m ) ) {
				$opt_name = stripslashes( $m[1] );
				if ( array_key_exists( $opt_name, $GLOBALS['wp_test_options'] ) ) {
					unset( $GLOBALS['wp_test_options'][ $opt_name ] );
					return 1;
				}
				return 0;
			}
			if ( preg_match( "/DELETE FROM\s+wp_options\s+WHERE\s+option_name\s+LIKE\s*'([^']+)'\s+AND\s+option_name\s+NOT\s+LIKE\s*'([^']+)'/i", $query, $m ) ) {
				$like_prefix = rtrim( str_replace( '\_', '_', stripslashes( $m[1] ) ), '%' );
				$keep_prefix = rtrim( str_replace( '\_', '_', stripslashes( $m[2] ) ), '%' );
				$deleted     = 0;
				foreach ( array_keys( $GLOBALS['wp_test_options'] ) as $k ) {
					if ( str_starts_with( (string) $k, $like_prefix ) && ! str_starts_with( (string) $k, $keep_prefix ) ) {
						unset( $GLOBALS['wp_test_options'][ $k ] );
						$deleted++;
					}
				}
				return $deleted;
			}
			if ( preg_match( "/ALTER TABLE\s+([a-zA-Z0-9_]+)\s+DROP INDEX\s+([a-zA-Z0-9_]+)/i", $query ) ) {
				$this->queries_log[] = $query;
				return 1;
			}
			return 0;
		}
	}
}

$GLOBALS['wpdb'] = new Mock_WPDB();

// Core WP helper polyfills.
function plugin_dir_path( string $file ): string {
	return rtrim( dirname( $file ), '/\\' ) . '/';
}
function add_action( string $hook, $cb, int $prio = 10, int $args = 1 ): void {
	$GLOBALS['wp_test_actions'][ $hook ][] = [ $cb, $prio, $args ];
}
function remove_action( string $hook, $cb, int $prio = 10 ): bool {
	if ( empty( $GLOBALS['wp_test_actions'][ $hook ] ) ) {
		return false;
	}
	$removed = false;
	foreach ( $GLOBALS['wp_test_actions'][ $hook ] as $idx => $entry ) {
		if ( $entry[0] === $cb && (int) $entry[1] === $prio ) {
			unset( $GLOBALS['wp_test_actions'][ $hook ][ $idx ] );
			$removed = true;
		}
	}
	$GLOBALS['wp_test_actions'][ $hook ] = array_values( $GLOBALS['wp_test_actions'][ $hook ] );
	return $removed;
}
function has_action( string $hook, $cb = false ) {
	if ( empty( $GLOBALS['wp_test_actions'][ $hook ] ) ) {
		return false;
	}
	if ( false === $cb ) {
		return true;
	}
	foreach ( $GLOBALS['wp_test_actions'][ $hook ] as $entry ) {
		if ( $entry[0] === $cb ) {
			return $entry[1];
		}
	}
	return false;
}
function add_filter( string $hook, $cb, int $prio = 10, int $args = 1 ): void {
	$GLOBALS['wp_test_filters'][ $hook ][] = [ $cb, $prio, $args ];
}
function did_action( string $hook ): int {
	return (int) ( $GLOBALS['wp_test_did_actions'][ $hook ] ?? 0 );
}
function flush_rewrite_rules( bool $hard = true ): void {
	$GLOBALS['wp_test_flush_rewrites_count'] = (int) ( $GLOBALS['wp_test_flush_rewrites_count'] ?? 0 ) + 1;
}
function do_action( string $hook, ...$args ): void {
	$GLOBALS['wp_test_did_actions'][ $hook ] = (int) ( $GLOBALS['wp_test_did_actions'][ $hook ] ?? 0 ) + 1;
	if ( empty( $GLOBALS['wp_test_actions'][ $hook ] ) ) {
		return;
	}
	$entries = $GLOBALS['wp_test_actions'][ $hook ];
	usort(
		$entries,
		static function ( array $a, array $b ): int {
			return ( (int) $a[1] ) <=> ( (int) $b[1] );
		}
	);
	foreach ( $entries as $entry ) {
		$cb            = $entry[0];
		$accepted_args = max( 0, (int) ( $entry[2] ?? 1 ) );
		if ( is_callable( $cb ) ) {
			call_user_func_array( $cb, array_slice( $args, 0, $accepted_args ) );
		}
	}
}
function apply_filters( string $hook, $val, ...$args ) {
	if ( empty( $GLOBALS['wp_test_filters'][ $hook ] ) ) {
		return $val;
	}
	$entries = $GLOBALS['wp_test_filters'][ $hook ];
	usort(
		$entries,
		static function ( array $a, array $b ): int {
			return ( (int) $a[1] ) <=> ( (int) $b[1] );
		}
	);
	foreach ( $entries as $entry ) {
		$cb            = $entry[0];
		$accepted_args = max( 1, (int) ( $entry[2] ?? 1 ) );
		if ( is_callable( $cb ) ) {
			$call_args = array_merge( [ $val ], $args );
			$val       = call_user_func_array( $cb, array_slice( $call_args, 0, $accepted_args ) );
		}
	}
	return $val;
}
function register_activation_hook( string $file, $cb ): void {}
function register_deactivation_hook( string $file, $cb ): void {}
function is_multisite(): bool {
	return ! empty( $GLOBALS['wp_test_is_multisite'] );
}
function plugin_basename( string $file ): string {
	return 'wp-seo-mcp/' . basename( $file );
}
function deactivate_plugins( $plugins, bool $silent = false, ?bool $network_wide = null ): void {
	$GLOBALS['wp_test_deactivated_plugins'][] = [
		'plugins'      => $plugins,
		'silent'       => $silent,
		'network_wide' => $network_wide,
	];
}
function is_plugin_active_for_network( string $plugin ): bool {
	return ! empty( $GLOBALS['wp_test_network_active_plugins'][ $plugin ] );
}
function get_site_option( string $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['wp_test_site_options'] ?? [] ) ? $GLOBALS['wp_test_site_options'][ $option ] : $default;
}
function get_sites( array $args = [] ): array {
	return array_values( (array) ( $GLOBALS['wp_test_multisite_ids'] ?? [ 1 ] ) );
}
function switch_to_blog( int $blog_id ): bool {
	$GLOBALS['wp_test_blog_stack'][]   = $GLOBALS['wp_test_current_blog_id'] ?? 1;
	$GLOBALS['wp_test_current_blog_id'] = $blog_id;
	$GLOBALS['wp_test_switched_blogs'][] = $blog_id;
	return true;
}
function restore_current_blog(): bool {
	$prev = array_pop( $GLOBALS['wp_test_blog_stack'] );
	$GLOBALS['wp_test_current_blog_id'] = is_int( $prev ) ? $prev : 1;
	return true;
}
function wp_clear_scheduled_hook( string $hook, array $args = [] ): int {
	$GLOBALS['wp_test_cleared_cron_hooks'][] = [
		'blog_id' => $GLOBALS['wp_test_current_blog_id'] ?? 1,
		'hook'    => $hook,
	];
	return 1;
}
function register_rest_route( string $ns, string $route, array $args ): void {}
function dbDelta( $sql ): array {
	$GLOBALS['wpdb']->last_ddl[] = (string) $sql;
	return [];
}
function get_option( string $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['wp_test_options'] ) ? $GLOBALS['wp_test_options'][ $key ] : $default;
}
function add_option( string $key, $value, string $deprecated = '', $autoload = 'yes' ): bool {
	if ( array_key_exists( $key, $GLOBALS['wp_test_options'] ) ) {
		return false;
	}
	$GLOBALS['wp_test_options'][ $key ] = $value;
	return true;
}
function update_option( string $key, $value, $autoload = null ): bool {
	$GLOBALS['wp_test_options'][ $key ] = $value;
	return true;
}
function delete_option( string $key ): bool {
	unset( $GLOBALS['wp_test_options'][ $key ] );
	return true;
}
function get_transient( string $key ) {
	return $GLOBALS['wp_test_transients'][ $key ] ?? false;
}
function set_transient( string $key, $val, int $exp = 0 ): bool {
	$GLOBALS['wp_test_transients'][ $key ] = $val;
	return true;
}
function delete_transient( string $key ): bool {
	unset( $GLOBALS['wp_test_transients'][ $key ] );
	return true;
}
function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( (array) $defaults, (array) $args );
}
function absint( $n ): int {
	return abs( (int) $n );
}
function wp_slash( $val ) {
	return is_string( $val ) ? addslashes( $val ) : $val;
}
function wp_unslash( $val ) {
	return is_string( $val ) ? stripslashes( $val ) : $val;
}
function wp_json_encode( $data, int $flags = 0, int $depth = 512 ) {
	return json_encode( $data, $flags, $depth );
}
function sanitize_key( string $key ): string {
	$key = strtolower( $key );
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', $key );
}
function sanitize_text_field( string $str ): string {
	return trim( (string) preg_replace( '/[\r\n\t]+/', ' ', strip_tags( $str ) ) );
}
function sanitize_textarea_field( string $str ): string {
	return trim( strip_tags( $str ) );
}
function wp_kses( string $content, $allowed_html ): string {
	$tags = is_array( $allowed_html ) ? array_keys( $allowed_html ) : [];
	if ( empty( $tags ) ) {
		return strip_tags( $content );
	}
	$allow_str = '<' . implode( '><', $tags ) . '>';
	$clean     = strip_tags( $content, $allow_str );
	$clean     = (string) preg_replace( '/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean );
	return $clean;
}
function wp_kses_post( string $str ): string {
	$clean = strip_tags(
		$str,
		'<a><strong><b><em><i><u><s><p><br><ul><ol><li><span><h1><h2><h3><h4><h5><h6><div><code><pre><button><table><thead><tbody><tr><td><th><blockquote>'
	);
	$clean = str_replace( [ '<br/>', '<br />' ], '<br />', $clean );
	return $clean;
}
function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
	$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', $text );
	return trim( strip_tags( $text ) );
}
function strip_shortcodes( string $content ): string {
	return (string) preg_replace( '/\[[^\]]+\]/', '', $content );
}
function esc_url_raw( string $url ): string {
	$url = trim( $url );
	if ( '' === $url ) {
		return '';
	}
	$url_no_ctrl = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $url );
	if ( 0 === stripos( $url_no_ctrl, 'javascript:' ) || 0 === stripos( $url_no_ctrl, 'data:' ) || 0 === stripos( $url_no_ctrl, 'vbscript:' ) ) {
		return '';
	}
	return str_replace( [ ' ', '"', "'", '<', '>' ], [ '%20', '', '', '', '' ], $url_no_ctrl );
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_textarea( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( string $url ): string {
	return htmlspecialchars( esc_url_raw( $url ), ENT_QUOTES, 'UTF-8' );
}
function post_type_exists( string $post_type ): bool {
	if ( in_array( $post_type, [ 'post', 'page', 'attachment' ], true ) ) {
		return true;
	}
	if ( ! empty( $GLOBALS['wp_test_post_types'] ) && in_array( $post_type, (array) $GLOBALS['wp_test_post_types'], true ) ) {
		return true;
	}
	foreach ( $GLOBALS['wp_test_posts'] as $p ) {
		if ( $p instanceof WP_Post && $p->post_type === $post_type ) {
			return true;
		}
	}
	return false;
}
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}
function untrailingslashit( string $val ): string {
	return rtrim( $val, '/\\' );
}
function trailingslashit( string $val ): string {
	return untrailingslashit( $val ) . '/';
}
function maybe_unserialize( $data ) {
	if ( is_string( $data ) && preg_match( '/^[aOs]:\d+:/', $data ) ) {
		$res = @unserialize( $data );
		if ( false !== $res || 'b:0;' === $data ) {
			return $res;
		}
	}
	return $data;
}
function maybe_serialize( $data ) {
	return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data;
}
function is_ssl(): bool {
	return ! empty( $GLOBALS['wp_test_is_ssl'] );
}
function wp_get_environment_type(): string {
	return (string) $GLOBALS['wp_test_env_type'];
}
function home_url( string $path = '/' ): string {
	$base = rtrim( (string) $GLOBALS['wp_test_home_url'], '/' );
	return '/' === $path ? $base . '/' : $base . '/' . ltrim( $path, '/' );
}
function rest_url( string $path = '' ): string {
	return home_url( '/wp-json/' . ltrim( $path, '/' ) );
}
function is_admin(): bool {
	return false;
}
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( (string) $GLOBALS['wp_test_timezone'] );
}
function get_locale(): string {
	return (string) ( $GLOBALS['wp_test_locale'] ?? 'en_US' );
}
function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $tz = null ) {
	$ts = $timestamp ?? time();
	$dt = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz ?? wp_timezone() );
	return $dt->format( $format );
}
function current_time( string $type, bool $gmt = false ) {
	$ts = time();
	if ( 'timestamp' === $type || 'U' === $type ) {
		return $ts;
	}
	$dt = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $gmt ? new DateTimeZone( 'UTC' ) : wp_timezone() );
	return $dt->format( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
}
function get_userdata( int $user_id ) {
	return $GLOBALS['wp_test_users'][ $user_id ] ?? false;
}
function wp_set_current_user( int $user_id ): void {
	$GLOBALS['wp_test_current_user_id'] = $user_id;
}
function get_current_user_id(): int {
	return (int) $GLOBALS['wp_test_current_user_id'];
}
function current_user_can( string $cap, ...$args ): bool {
	$uid = get_current_user_id();
	if ( $uid <= 0 || ! isset( $GLOBALS['wp_test_users'][ $uid ] ) ) {
		return false;
	}
	$caps = (array) ( $GLOBALS['wp_test_users'][ $uid ]->caps ?? [] );
	return ! empty( $caps[ $cap ] );
}
function get_post( int $post_id ): ?WP_Post {
	return $GLOBALS['wp_test_posts'][ $post_id ] ?? null;
}
function get_post_field( string $field, int $post_id ) {
	$p = get_post( $post_id );
	return ( $p && property_exists( $p, $field ) ) ? $p->{$field} : '';
}
function get_the_title( $post ): string {
	$p = is_object( $post ) ? $post : get_post( (int) $post );
	return $p ? $p->post_title : '';
}
function get_permalink( $post ): string {
	$p = is_object( $post ) ? $post : get_post( (int) $post );
	if ( ! $p ) {
		return '';
	}
	$slug = '' !== $p->post_name ? $p->post_name : 'post-' . $p->ID;
	return home_url( '/' . trim( $slug, '/' ) . '/' );
}
function url_to_postid( string $url ): int {
	foreach ( $GLOBALS['wp_test_posts'] as $p ) {
		if ( untrailingslashit( get_permalink( $p ) ) === untrailingslashit( $url ) ) {
			return $p->ID;
		}
	}
	return 0;
}
function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
	$val = $GLOBALS['wp_test_post_meta'][ $post_id ][ $key ] ?? '';
	return $single ? $val : ( '' === $val ? [] : [ $val ] );
}
function update_post_meta( int $post_id, string $key, $value ) {
	$stored = is_string( $value ) ? stripslashes( $value ) : $value;
	$GLOBALS['wp_test_post_meta'][ $post_id ][ $key ] = $stored;
	return true;
}
function delete_post_meta( int $post_id, string $key ): bool {
	unset( $GLOBALS['wp_test_post_meta'][ $post_id ][ $key ] );
	return true;
}
function clean_post_cache( int $post_id ): void {}
function wp_save_post_revision( int $post_id ): int {
	$GLOBALS['wp_test_revisions'][] = $post_id;
	return count( $GLOBALS['wp_test_revisions'] );
}
function wp_attachment_is_image( int $id ): bool {
	$p = get_post( $id );
	return $p instanceof WP_Post && 'attachment' === $p->post_type;
}
function wp_get_attachment_url( int $id ): string {
	return home_url( '/wp-content/uploads/img-' . $id . '.webp' );
}
function wp_get_attachment_metadata( int $id ) {
	return $GLOBALS['wp_test_post_meta'][ $id ]['_wp_attachment_metadata'] ?? [];
}
function get_attached_file( int $id ): string {
	if ( isset( $GLOBALS['wp_test_attached_files'][ $id ] ) ) {
		return (string) $GLOBALS['wp_test_attached_files'][ $id ];
	}
	return '/tmp/img-' . $id . '.webp';
}
function wp_basename( string $path ): string {
	return basename( $path );
}
function get_term( int $term_id, string $taxonomy = '' ) {
	$t = $GLOBALS['wp_test_terms'][ $term_id ] ?? null;
	if ( ! $t || ( '' !== $taxonomy && $t->taxonomy !== $taxonomy ) ) {
		return null;
	}
	return $t;
}
function get_terms( array $args = [] ): array {
	$tax   = (string) ( $args['taxonomy'] ?? 'category' );
	$terms = array_values( array_filter( $GLOBALS['wp_test_terms'], static fn( $t ) => $t->taxonomy === $tax ) );
	if ( ! empty( $args['number'] ) ) {
		$terms = array_slice( $terms, 0, max( 1, (int) $args['number'] ) );
	}
	return $terms;
}
function get_term_link( $term ) {
	return home_url( '/' . $term->taxonomy . '/' . $term->slug . '/' );
}
function get_term_meta( int $term_id, string $key = '', bool $single = false ) {
	$val = $GLOBALS['wp_test_term_meta'][ $term_id ][ $key ] ?? '';
	return $single ? $val : ( '' === $val ? [] : [ $val ] );
}
function update_term_meta( int $term_id, string $key, $value ) {
	$GLOBALS['wp_test_term_meta'][ $term_id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value;
	return true;
}
function delete_term_meta( int $term_id, string $key ): bool {
	unset( $GLOBALS['wp_test_term_meta'][ $term_id ][ $key ] );
	return true;
}
function wp_update_term( int $term_id, string $taxonomy, array $args ) {
	if ( ! isset( $GLOBALS['wp_test_terms'][ $term_id ] ) ) {
		return new WP_Error( 'invalid_term', 'Term not found.' );
	}
	if ( isset( $args['description'] ) ) {
		$GLOBALS['wp_test_terms'][ $term_id ]->description = (string) $args['description'];
	}
	return [ 'term_id' => $term_id ];
}
function clean_term_cache( int $term_id, string $taxonomy = '' ): void {}
function get_taxonomies( array $args = [], string $output = 'names' ): array {
	return [ 'category' => 'category', 'post_tag' => 'post_tag' ];
}
function is_singular(): bool {
	return ! empty( $GLOBALS['wp_test_queried_post_id'] );
}
function get_queried_object_id(): int {
	return (int) ( $GLOBALS['wp_test_queried_post_id'] ?? 0 );
}
function is_category(): bool {
	return ! empty( $GLOBALS['wp_test_queried_term'] ) && 'category' === $GLOBALS['wp_test_queried_term']->taxonomy;
}
function is_tag(): bool {
	return ! empty( $GLOBALS['wp_test_queried_term'] ) && 'post_tag' === $GLOBALS['wp_test_queried_term']->taxonomy;
}
function is_tax(): bool {
	return ! empty( $GLOBALS['wp_test_queried_term'] );
}
function get_queried_object() {
	return $GLOBALS['wp_test_queried_term'] ?? null;
}
function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		$salt = $GLOBALS['wp_test_salt'] ?? 'wp-seo-mcp-test-salt-default';
		if ( is_array( $salt ) ) {
			return (string) ( $salt[ $scheme ] ?? reset( $salt ) ?: 'wp-seo-mcp-test-salt-default' );
		}
		return (string) $salt . '|' . $scheme;
	}
}
function wp_safe_remote_get( string $url, array $args = [] ) {
	$GLOBALS['wp_test_http_calls'][] = [
		'method'              => 'GET_SAFE',
		'url'                 => $url,
		'args'                => $args,
		'http_api_curl_hooks' => count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] ),
	];
	return ! empty( $GLOBALS['wp_test_http_queue'] )
		? array_shift( $GLOBALS['wp_test_http_queue'] )
		: new WP_Error( 'no_mock', 'No HTTP mock queued.' );
}
function wp_remote_get( string $url, array $args = [] ) {
	$GLOBALS['wp_test_http_calls'][] = [
		'method'             => 'GET',
		'url'                => $url,
		'args'               => $args,
		'http_api_curl_hooks' => count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] ),
	];
	return ! empty( $GLOBALS['wp_test_http_queue'] )
		? array_shift( $GLOBALS['wp_test_http_queue'] )
		: new WP_Error( 'no_mock', 'No HTTP mock queued.' );
}
function wp_remote_post( string $url, array $args = [] ) {
	$GLOBALS['wp_test_http_calls'][] = [
		'method'              => 'POST',
		'url'                 => $url,
		'args'                => $args,
		'http_api_curl_hooks' => count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] ),
	];
	return ! empty( $GLOBALS['wp_test_http_queue'] )
		? array_shift( $GLOBALS['wp_test_http_queue'] )
		: new WP_Error( 'no_mock', 'No HTTP mock queued.' );
}
if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( string $url, array $args = [] ) {
		$GLOBALS['wp_test_http_calls'][] = [
			'method'              => 'POST_SAFE',
			'url'                 => $url,
			'args'                => $args,
			'http_api_curl_hooks' => count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] ),
		];
		return ! empty( $GLOBALS['wp_test_http_queue'] )
			? array_shift( $GLOBALS['wp_test_http_queue'] )
			: new WP_Error( 'no_mock', 'No HTTP mock queued.' );
	}
}
function wp_remote_retrieve_response_code( $res ): int {
	return is_array( $res ) ? (int) ( $res['response']['code'] ?? 200 ) : 0;
}
function wp_remote_retrieve_headers( $res ): array {
	return is_array( $res ) ? (array) ( $res['headers'] ?? [] ) : [];
}
function wp_remote_retrieve_body( $res ): string {
	return is_array( $res ) ? (string) ( $res['body'] ?? '' ) : '';
}

function wp_seo_mcp_test_oauth_get_auth_req_id( string $html ): string {
	if ( preg_match( '/name="auth_req_id"\s+value="([^"]+)"/', $html, $m ) ) {
		return html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
	}
	return '';
}

function wp_seo_mcp_test_reset(): void {
	$GLOBALS['wp_test_options']         = [ 'blog_public' => '1' ];
	$GLOBALS['wp_test_transients']      = [];
	$GLOBALS['wp_test_posts']           = [];
	$GLOBALS['wp_test_post_types']      = [];
	$GLOBALS['wp_test_taxonomies']      = [];
	$GLOBALS['wp_test_post_meta']       = [];
	$GLOBALS['wp_test_terms']           = [];
	$GLOBALS['wp_test_term_meta']       = [];
	$GLOBALS['wp_test_object_terms']    = [];
	$GLOBALS['wp_test_users']           = [];
	$GLOBALS['wp_test_current_user_id'] = 0;
	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_env_type']        = 'production';
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_timezone']        = 'UTC';
$GLOBALS['wp_test_locale']          = 'en_US';
	$GLOBALS['wp_test_salt']            = 'wp-seo-mcp-test-salt-default';
	$GLOBALS['wp_test_http_queue']      = [];
	$GLOBALS['wp_test_http_calls']      = [];
	$GLOBALS['wp_test_revisions']       = [];
	$GLOBALS['wp_test_queried_post_id'] = 0;
	$GLOBALS['wp_test_queried_term']    = null;
	$GLOBALS['wp_test_actions']              = [];
	$GLOBALS['wp_test_did_actions']          = [];
	$GLOBALS['wp_test_flush_rewrites_count'] = 0;
	$GLOBALS['wp_test_gsc_index_cols']       = [];
	$GLOBALS['wp_test_filters']              = [];
	$GLOBALS['wp_test_php_version']          = null;
	$GLOBALS['wp_test_is_multisite']         = false;
	$GLOBALS['wp_test_network_active_plugins'] = [];
	$GLOBALS['wp_test_site_options']         = [];
	$GLOBALS['wp_test_deactivated_plugins']  = [];
	$GLOBALS['wp_test_multisite_ids']        = [ 1 ];
	$GLOBALS['wp_test_current_blog_id']      = 1;
	$GLOBALS['wp_test_blog_stack']           = [];
	$GLOBALS['wp_test_switched_blogs']       = [];
	$GLOBALS['wp_test_cleared_cron_hooks']   = [];
	$_SERVER['HTTP_X_FORWARDED_PROTO']      = '';
	$_SERVER['HTTP_X_FORWARDED_FOR']        = '';
	$_SERVER['REMOTE_ADDR']                 = '127.0.0.1';
	$_SERVER['HTTP_CF_VISITOR']             = '';
	$_SERVER['HTTP_AUTHORIZATION']          = '';
	$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = '';
	$GLOBALS['wpdb']->reset();
}

function test_assert_true( bool $cond, string $label ): void {
	if ( $cond ) {
		$GLOBALS['wp_test_stats']['passed']++;
	} else {
		$GLOBALS['wp_test_stats']['failed']++;
		$GLOBALS['wp_test_stats']['failures'][] = $label;
		fwrite( STDERR, "  [FAIL] {$label}\n" );
	}
}

function test_assert_same( $expected, $actual, string $label ): void {
	if ( $expected === $actual ) {
		$GLOBALS['wp_test_stats']['passed']++;
	} else {
		$GLOBALS['wp_test_stats']['failed']++;
		$msg = sprintf( '%s (expected %s, got %s)', $label, var_export( $expected, true ), var_export( $actual, true ) );
		$GLOBALS['wp_test_stats']['failures'][] = $msg;
		fwrite( STDERR, "  [FAIL] {$msg}\n" );
	}
}

function test_assert_error_code( string $expected_code, $result, string $label ): void {
	if ( is_wp_error( $result ) && $result->get_error_code() === $expected_code ) {
		$GLOBALS['wp_test_stats']['passed']++;
	} else {
		$GLOBALS['wp_test_stats']['failed']++;
		$got = is_wp_error( $result ) ? $result->get_error_code() : gettype( $result );
		$msg = sprintf( '%s (expected WP_Error:%s, got %s)', $label, $expected_code, (string) $got );
		$GLOBALS['wp_test_stats']['failures'][] = $msg;
		fwrite( STDERR, "  [FAIL] {$msg}\n" );
	}
}

function wp_update_post( array $postarr, bool $wp_error = false ) {
	$id = (int) ( $postarr['ID'] ?? 0 );
	if ( $id <= 0 || ! isset( $GLOBALS['wp_test_posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Post not found.' ) : 0;
	}
	$post = $GLOBALS['wp_test_posts'][ $id ];
	if ( array_key_exists( 'post_content', $postarr ) ) {
		$post->post_content = stripslashes( (string) $postarr['post_content'] );
	}
	if ( array_key_exists( 'post_excerpt', $postarr ) ) {
		$post->post_excerpt = stripslashes( (string) $postarr['post_excerpt'] );
	}
	if ( array_key_exists( 'post_title', $postarr ) ) {
		$post->post_title = (string) $postarr['post_title'];
	}
	if ( array_key_exists( 'post_status', $postarr ) ) {
		$post->post_status = (string) $postarr['post_status'];
	}
	return $id;
}

function parse_blocks( string $content ): array {
	if ( '' === $content ) {
		return [];
	}
	$pattern = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(?:\s+(\{.*?\}))?\s+(\/)?-->/s';
	if ( ! preg_match_all( $pattern, $content, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
		if ( '' !== trim( $content ) ) {
			return [
				[
					'blockName'    => null,
					'attrs'        => [],
					'innerBlocks'  => [],
					'innerHTML'    => $content,
					'innerContent' => [ $content ],
				],
			];
		}
		return [];
	}

	$root_blocks = [];
	$stack       = [];
	$cursor      = 0;

	$append_text = static function ( string $chunk ) use ( &$stack, &$root_blocks ): void {
		if ( '' === $chunk ) {
			return;
		}
		$depth = count( $stack );
		if ( $depth > 0 ) {
			$stack[ $depth - 1 ]['innerHTML']     .= $chunk;
			$stack[ $depth - 1 ]['innerContent'][] = $chunk;
		} elseif ( '' !== trim( $chunk ) ) {
			$root_blocks[] = [
				'blockName'    => null,
				'attrs'        => [],
				'innerBlocks'  => [],
				'innerHTML'    => $chunk,
				'innerContent' => [ $chunk ],
			];
		}
	};

	$append_block = static function ( array $block ) use ( &$stack, &$root_blocks ): void {
		$depth = count( $stack );
		if ( $depth > 0 ) {
			$stack[ $depth - 1 ]['innerBlocks'][]  = $block;
			$stack[ $depth - 1 ]['innerContent'][] = null;
		} else {
			$root_blocks[] = $block;
		}
	};

	foreach ( $matches as $m ) {
		$full_match = $m[0][0];
		$offset     = $m[0][1];

		if ( $offset > $cursor ) {
			$append_text( substr( $content, $cursor, $offset - $cursor ) );
		}
		$cursor = $offset + strlen( $full_match );

		$is_closing     = '' !== ( $m[1][0] ?? '' );
		$raw_name       = (string) $m[2][0];
		$block_name     = false !== strpos( $raw_name, '/' ) ? $raw_name : 'core/' . $raw_name;
		$attrs_raw      = (string) ( $m[3][0] ?? '' );
		$is_self_closer = '' !== ( $m[4][0] ?? '' );

		if ( $is_closing ) {
			if ( ! empty( $stack ) ) {
				$completed = array_pop( $stack );
				$append_block( $completed );
			}
			continue;
		}

		$attrs = [];
		if ( '' !== $attrs_raw ) {
			$decoded = json_decode( $attrs_raw, true );
			if ( is_array( $decoded ) ) {
				$attrs = $decoded;
			}
		}

		$block = [
			'blockName'    => $block_name,
			'attrs'        => $attrs,
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		];

		if ( $is_self_closer ) {
			$append_block( $block );
		} else {
			$stack[] = $block;
		}
	}

	if ( $cursor < strlen( $content ) ) {
		$append_text( substr( $content, $cursor ) );
	}

	while ( ! empty( $stack ) ) {
		$completed = array_pop( $stack );
		$append_block( $completed );
	}

	return $root_blocks;
}

function serialize_blocks( array $blocks ): string {
	$out = [];
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name = $block['blockName'] ?? null;
		if ( null === $name ) {
			$out[] = (string) ( $block['innerHTML'] ?? '' );
			continue;
		}
		$short_name = 0 === strpos( (string) $name, 'core/' ) ? substr( (string) $name, 5 ) : (string) $name;
		$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
		$attrs_json = ! empty( $attrs ) ? ' ' . (string) wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';

		$inner_blocks  = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? array_values( $block['innerBlocks'] ) : [];
		$inner_content = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : [];

		if ( empty( $inner_content ) && empty( $inner_blocks ) && '' === (string) ( $block['innerHTML'] ?? '' ) ) {
			$out[] = "<!-- wp:{$short_name}{$attrs_json} /-->";
			continue;
		}

		$inner = '';
		if ( ! empty( $inner_content ) ) {
			$bi = 0;
			foreach ( $inner_content as $chunk ) {
				if ( null === $chunk ) {
					if ( isset( $inner_blocks[ $bi ] ) ) {
						$inner .= serialize_blocks( [ $inner_blocks[ $bi ] ] );
						$bi++;
					}
				} else {
					$inner .= (string) $chunk;
				}
			}
		} else {
			$inner = (string) ( $block['innerHTML'] ?? '' );
		}

		$out[] = "<!-- wp:{$short_name}{$attrs_json} -->{$inner}<!-- /wp:{$short_name} -->";
	}
	return implode( "\n\n", $out );
}

function wp_get_object_terms( $object_ids, $taxonomies, array $args = [] ): array {
	$ids = [];
	foreach ( (array) $object_ids as $oid ) {
		$pid = (int) $oid;
		foreach ( (array) $taxonomies as $tax ) {
			foreach ( ( $GLOBALS['wp_test_object_terms'][ $pid ][ $tax ] ?? [] ) as $tid ) {
				$ids[] = (int) $tid;
			}
		}
	}
	$ids = array_values( array_unique( $ids ) );
	if ( 'slugs' === ( $args['fields'] ?? '' ) ) {
		$slugs = [];
		foreach ( $ids as $tid ) {
			$term = $GLOBALS['wp_test_terms'][ $tid ] ?? null;
			if ( $term instanceof WP_Term && '' !== $term->slug ) {
				$slugs[] = $term->slug;
			}
		}
		return $slugs;
	}
	return $ids;
}

function sanitize_title( string $title ): string {
	$title = trim( strtolower( strip_tags( $title ) ) );
	$title = preg_replace( '/[^a-z0-9_\-]+/', '-', $title ) ?? '';
	return trim( $title, '-' );
}

function taxonomy_exists( string $taxonomy ): bool {
	$defaults = [ 'category', 'post_tag' ];
	$extra    = is_array( $GLOBALS['wp_test_taxonomies'] ?? null ) ? $GLOBALS['wp_test_taxonomies'] : [];
	return in_array( $taxonomy, array_merge( $defaults, $extra ), true );
}

function get_term_by( string $field, $value, string $taxonomy = '' ) {
	foreach ( ( $GLOBALS['wp_test_terms'] ?? [] ) as $t ) {
		if ( ! $t instanceof WP_Term ) {
			continue;
		}
		if ( '' !== $taxonomy && $t->taxonomy !== $taxonomy ) {
			continue;
		}
		if ( 'slug' === $field && $t->slug === (string) $value ) {
			return $t;
		}
		if ( 'id' === $field && $t->term_id === (int) $value ) {
			return $t;
		}
		if ( 'name' === $field && $t->name === (string) $value ) {
			return $t;
		}
	}
	return false;
}

function wp_set_object_terms( int $object_id, $terms, string $taxonomy, bool $append = false ) {
	$ids = [];
	foreach ( (array) $terms as $item ) {
		if ( is_int( $item ) || ctype_digit( (string) $item ) ) {
			$tid = (int) $item;
			if ( $tid > 0 ) {
				$ids[] = $tid;
			}
		} elseif ( is_string( $item ) && '' !== $item ) {
			$found = get_term_by( 'slug', $item, $taxonomy );
			if ( $found instanceof WP_Term ) {
				$ids[] = $found->term_id;
			}
		}
	}
	if ( $append ) {
		$existing = $GLOBALS['wp_test_object_terms'][ $object_id ][ $taxonomy ] ?? [];
		$ids      = array_values( array_unique( array_merge( $existing, $ids ) ) );
	}
	$GLOBALS['wp_test_object_terms'][ $object_id ][ $taxonomy ] = array_values( array_unique( $ids ) );
	return $GLOBALS['wp_test_object_terms'][ $object_id ][ $taxonomy ];
}

function wp_is_post_autosave( int $post_id ): bool {
	return false;
}
function wp_is_post_revision( int $post_id ): bool {
	return false;
}

// Autoloader for unit tests when Lazy Bootstrap defers requiring heavy classes.
spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 !== strpos( $class, 'WP_SEO_MCP\\' ) ) {
			return;
		}
		$rel   = substr( $class, strlen( 'WP_SEO_MCP\\' ) );
		$parts = explode( '\\', $rel );
		if ( 2 !== count( $parts ) ) {
			return;
		}
		$ns_dir   = strtolower( $parts[0] );
		$cls_name = $parts[1];
		$base     = dirname( __DIR__ );

		if ( 'admin' === $ns_dir ) {
			$kebab = str_replace( '_', '-', strtolower( $cls_name ) );
			foreach ( [ $base . '/admin/class-' . $kebab . '.php', $base . '/includes/admin/class-' . $kebab . '.php' ] as $file ) {
				if ( is_readable( $file ) ) {
					require_once $file;
					return;
				}
			}
			return;
		}

		if ( 'Tool_Internal_Links' === $cls_name ) {
			$file = $base . '/includes/tools/class-tool-links.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
			return;
		}

		$kebab = str_replace( '_', '-', strtolower( $cls_name ) );
		if ( '_interface' === substr( $kebab, -10 ) || '-interface' === substr( $kebab, -10 ) ) {
			$kebab = substr( $kebab, 0, -10 );
			$file  = $base . '/includes/' . $ns_dir . '/interface-' . $kebab . '.php';
		} else {
			$file = $base . '/includes/' . $ns_dir . '/class-' . $kebab . '.php';
		}

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

if ( ! function_exists( 'wp_get_nav_menus' ) ) {
	function wp_get_nav_menus( array $args = [] ): array {
		return is_array( $GLOBALS['wp_test_nav_menus'] ?? null ) ? $GLOBALS['wp_test_nav_menus'] : [];
	}
}

if ( ! function_exists( 'wp_get_nav_menu_items' ) ) {
	function wp_get_nav_menu_items( $menu, array $args = [] ) {
		$mid = is_object( $menu ) ? (int) ( $menu->term_id ?? 0 ) : (int) $menu;
		return is_array( $GLOBALS['wp_test_nav_menu_items'][ $mid ] ?? null ) ? $GLOBALS['wp_test_nav_menu_items'][ $mid ] : [];
	}
}

// Load plugin entry once for all tests.
require_once dirname( __DIR__ ) . '/wp-seo-mcp.php';
