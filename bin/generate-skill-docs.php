#!/usr/bin/env php
<?php
/**
 * WP SEO MCP - Modular Skill Context Generator
 *
 * Scans the plugin codebase using PHP's native tokenizer (token_get_all)
 * and generates compact, modular Markdown reference files for AI Skills.
 *
 * Usage:
 *   php bin/generate-skill-docs.php
 *   php bin/generate-skill-docs.php --root=. --out=.skill-docs --include-private
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

// PHP 7.4 / 8.0 compatibility guards for PHP 8.1+ tokens.
if ( ! defined( 'T_ENUM' ) ) {
	define( 'T_ENUM', -1001 );
}
if ( ! defined( 'T_READONLY' ) ) {
	define( 'T_READONLY', -1002 );
}
if ( ! defined( 'T_ATTRIBUTE' ) ) {
	define( 'T_ATTRIBUTE', -1003 );
}

// =========================================================================
// 1. CONFIGURATION (Tailored to WP SEO MCP real directory structure)
// =========================================================================

$cli_opts = getopt( '', array( 'root::', 'out::', 'include-private' ) );

$config = array(
	'plugin_name'     => 'WP SEO MCP',
	'root_dir'        => realpath( $cli_opts['root'] ?? dirname( __DIR__ ) ),
	'output_dir'      => $cli_opts['out'] ?? ( dirname( __DIR__ ) . DIRECTORY_SEPARATOR . '.skill-docs' ),
	'include_private' => isset( $cli_opts['include-private'] ),

	// Directories skipped during both tree generation and PHP scanning.
	'ignore_dirs'     => array(
		'.git',
		'.github',
		'.vscode',
		'.idea',
		'.skill-docs',
		'vendor',
		'node_modules',
		'tests',
		'bin',
		'dist',
		'build',
		'languages',
		'assets',
	),

	// Files included with FULL source in core-contracts.md.
	'full_source_patterns' => array(
		'/^includes\/.*\/interface-[^\/]+\.php$/i',
		'/^includes\/mutations\/class-mutation-bus\.php$/i',
		'/^includes\/security\/class-audit-logger\.php$/i',
		'/^includes\/mcp\/class-tool-registry\.php$/i',
	),

	// Route remaining PHP files into focused modular skeleton buckets (first match wins).
	'bucket_rules'    => array(
		'core-contracts.md'     => array(
			'/^(wp-seo-mcp|uninstall)\.php$/i',
		),
		'protocol-security.md'  => array(
			'/^includes\/(mcp|security)\//i',
		),
		'adapters-mutations.md' => array(
			'/^includes\/(adapters|mutations)\//i',
		),
		'engines-helpers.md'    => array(
			'/^includes\/(integrations|helpers)\//i',
		),
		'tools-map.md'          => array(
			'/^includes\/tools\//i',
		),
		'admin-map.md'          => array(
			'/^(admin|includes\/admin)\//i',
		),
	),

	// Max characters per single full-source file before falling back to skeleton.
	'max_full_file_bytes' => 28000,
);

if ( ! $config['root_dir'] || ! is_dir( $config['root_dir'] ) ) {
	fwrite( STDERR, "Error: Invalid --root directory.\n" );
	exit( 1 );
}

if ( ! is_dir( $config['output_dir'] ) && ! mkdir( $config['output_dir'], 0755, true ) ) {
	fwrite( STDERR, "Error: Could not create output directory: {$config['output_dir']}\n" );
	exit( 1 );
}

// Remove legacy merged bucket file if present from an earlier run.
$legacy_file = $config['output_dir'] . DIRECTORY_SEPARATOR . 'modules-map.md';
if ( is_file( $legacy_file ) ) {
	unlink( $legacy_file );
}

// =========================================================================
// 2. FILE DISCOVERY & DIRECTORY TREE
// =========================================================================

function norm_path( string $path ): string {
	return str_replace( '\\', '/', $path );
}

/**
 * Recursively collect files and build an ASCII directory tree.
 *
 * @return array{tree: string, php_files: array<int, array{abs: string, rel: string, bytes: int}>}
 */
function scan_project( string $root, array $ignore_dirs ): array {
	$php_files  = array();
	$tree_lines = array( basename( $root ) . '/' );

	$walk = function ( string $dir, string $prefix ) use ( &$walk, $root, $ignore_dirs, &$php_files, &$tree_lines ): void {
		$entries = scandir( $dir );
		if ( false === $entries ) {
			return;
		}

		$filtered = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$abs    = $dir . DIRECTORY_SEPARATOR . $entry;
			$is_dir = is_dir( $abs );
			if ( $is_dir && in_array( $entry, $ignore_dirs, true ) ) {
				continue;
			}
			if ( $is_dir || preg_match( '/\.(php|json|sql|js|css|md)$/i', $entry ) ) {
				$filtered[] = array(
					'name'   => $entry,
					'abs'    => $abs,
					'is_dir' => $is_dir,
				);
			}
		}

		usort(
			$filtered,
			static function ( array $a, array $b ): int {
				if ( $a['is_dir'] !== $b['is_dir'] ) {
					return $a['is_dir'] ? -1 : 1;
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		$total = count( $filtered );
		foreach ( $filtered as $idx => $item ) {
			$is_last   = ( $idx === $total - 1 );
			$connector = $is_last ? '\\-- ' : '+-- ';
			$suffix    = $item['is_dir'] ? '/' : '';

			$tree_lines[] = $prefix . $connector . $item['name'] . $suffix;

			if ( $item['is_dir'] ) {
				$next_prefix = $prefix . ( $is_last ? '    ' : '|   ' );
				$walk( $item['abs'], $next_prefix );
			} elseif ( preg_match( '/\.php$/i', $item['name'] ) ) {
				$rel         = ltrim( norm_path( substr( $item['abs'], strlen( $root ) ) ), '/' );
				$php_files[] = array(
					'abs'   => $item['abs'],
					'rel'   => $rel,
					'bytes' => (int) filesize( $item['abs'] ),
				);
			}
		}
	};

	$walk( $root, '' );

	return array(
		'tree'      => implode( "\n", $tree_lines ),
		'php_files' => $php_files,
	);
}

// =========================================================================
// 3. PHP TOKENIZER SKELETON EXTRACTOR
// =========================================================================

function skip_balanced_braces( array $tokens, int $i, int $count ): int {
	$depth = 0;
	for ( ; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			$depth++;
		} elseif ( '}' === $t ) {
			$depth--;
			if ( $depth <= 0 ) {
				return $i;
			}
		}
	}
	return $count - 1;
}

function skip_balanced_brackets( array $tokens, int $i, int $count ): int {
	$depth = 0;
	for ( ; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( '[' === $t || ( is_array( $t ) && T_ATTRIBUTE === $t[0] ) ) {
			$depth++;
		} elseif ( ']' === $t ) {
			$depth--;
			if ( $depth <= 0 ) {
				return $i;
			}
		}
	}
	return $count - 1;
}

function prev_significant_token( array $tokens, int $i ) {
	for ( $j = $i - 1; $j >= 0; $j-- ) {
		$t = $tokens[ $j ];
		if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $t;
	}
	return null;
}

function next_significant_token( array $tokens, int $i, int $count ) {
	for ( $j = $i + 1; $j < $count; $j++ ) {
		$t = $tokens[ $j ];
		if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $t;
	}
	return null;
}

function clean_inline( string $raw ): string {
	$clean = preg_replace( '/\s+/', ' ', trim( $raw ) );
	$clean = str_replace( array( ' (', '( ', ' )', ' ,', ' ;', ' :' ), array( '(', '(', ')', ',', ';', ':' ), $clean );
	return $clean;
}

function summarize_docblock( ?string $doc ): ?string {
	if ( null === $doc ) {
		return null;
	}
	$lines = preg_split( '/\r?\n/', $doc );
	foreach ( $lines as $line ) {
		$line = trim( $line );
		$line = preg_replace( '/^\/?\*+\/?\s*/', '', $line );
		if ( '' === $line || 0 === strpos( $line, '@' ) ) {
			continue;
		}
		if ( strlen( $line ) > 140 ) {
			$line = substr( $line, 0, 137 ) . '...';
		}
		return $line;
	}
	return null;
}

function extract_php_skeleton( string $code, bool $include_private = false ): string {
	$tokens = token_get_all( $code );
	$count  = count( $tokens );
	$out    = array();

	$brace_depth = 0;
	$in_type     = false;
	$type_depth  = 0;
	$modifiers   = array();
	$pending_doc = null;

	$modifier_tokens = array(
		T_PUBLIC,
		T_PROTECTED,
		T_PRIVATE,
		T_STATIC,
		T_ABSTRACT,
		T_FINAL,
		T_READONLY,
	);

	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];

		if ( is_array( $t ) ) {
			$id   = $t[0];
			$text = $t[1];

			if ( T_WHITESPACE === $id || T_COMMENT === $id ) {
				continue;
			}

			if ( T_DOC_COMMENT === $id ) {
				$pending_doc = $text;
				continue;
			}

			if ( T_ATTRIBUTE === $id ) {
				$i = skip_balanced_brackets( $tokens, $i, $count );
				continue;
			}

			// 1. Namespace declaration
			if ( T_NAMESPACE === $id && ! $in_type ) {
				$buf = '';
				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( ';' === $nt || '{' === $nt ) {
						if ( '{' === $nt ) {
							$brace_depth++;
						}
						break;
					}
					$buf .= is_array( $nt ) ? $nt[1] : $nt;
				}
				$ns = clean_inline( $buf );
				if ( '' !== $ns ) {
					$out[] = "namespace {$ns};";
				}
				$pending_doc = null;
				$modifiers   = array();
				continue;
			}

			// 2. Collect visibility / class modifiers
			if ( in_array( $id, $modifier_tokens, true ) ) {
				$modifiers[] = strtolower( $text );
				continue;
			}

			// 3. Class / Interface / Trait / Enum declaration
			if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
				$prev = prev_significant_token( $tokens, $i );
				if ( is_array( $prev ) && in_array( $prev[0], array( T_DOUBLE_COLON, T_NEW ), true ) ) {
					$modifiers = array();
					continue;
				}

				$header  = $modifiers ? implode( ' ', $modifiers ) . ' ' : '';
				$header .= $text;

				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( '{' === $nt ) {
						$brace_depth++;
						$in_type    = true;
						$type_depth = $brace_depth;
						break;
					}
					if ( is_array( $nt ) && in_array( $nt[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					$header .= is_array( $nt ) ? $nt[1] : $nt;
				}

				$doc_summary = summarize_docblock( $pending_doc );
				if ( $doc_summary ) {
					$out[] = "/** {$doc_summary} */";
				}
				$out[]       = clean_inline( $header ) . ' {';
				$modifiers   = array();
				$pending_doc = null;
				continue;
			}

			// 4. Trait 'use' inside a class body
			if ( T_USE === $id && $in_type && $brace_depth === $type_depth ) {
				$buf = 'use';
				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( ';' === $nt ) {
						break;
					}
					if ( '{' === $nt ) {
						$i = skip_balanced_braces( $tokens, $i, $count );
						break;
					}
					$buf .= is_array( $nt ) ? $nt[1] : $nt;
				}
				$out[]       = '    ' . clean_inline( $buf ) . ';';
				$modifiers   = array();
				$pending_doc = null;
				continue;
			}

			// 5. Class constants (non-private)
			if ( T_CONST === $id && $in_type && $brace_depth === $type_depth ) {
				$is_private = in_array( 'private', $modifiers, true );
				$buf        = ( $modifiers ? implode( ' ', $modifiers ) . ' ' : '' ) . 'const';
				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( ';' === $nt ) {
						break;
					}
					if ( is_array( $nt ) && in_array( $nt[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					$buf .= is_array( $nt ) ? $nt[1] : $nt;
				}
				if ( ! $is_private || $include_private ) {
					$line = clean_inline( $buf );
					if ( strlen( $line ) > 160 ) {
						$line = substr( $line, 0, 157 ) . '...';
					}
					$out[] = '    ' . $line . ';';
				}
				$modifiers   = array();
				$pending_doc = null;
				continue;
			}

			// 6. Methods (inside class) and top-level procedural functions
			if ( T_FUNCTION === $id && ( ( $in_type && $brace_depth === $type_depth ) || ( ! $in_type && 0 === $brace_depth ) ) ) {
				$next = next_significant_token( $tokens, $i, $count );
				if ( '(' === $next ) {
					$modifiers = array();
					continue;
				}

				$is_private = in_array( 'private', $modifiers, true );
				$sig        = ( $modifiers ? implode( ' ', $modifiers ) . ' ' : '' ) . 'function';

				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( '{' === $nt ) {
						$i = skip_balanced_braces( $tokens, $i, $count );
						break;
					}
					if ( ';' === $nt ) {
						break;
					}
					if ( is_array( $nt ) && in_array( $nt[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					$sig .= is_array( $nt ) ? $nt[1] : $nt;
				}

				if ( ! $is_private || $include_private ) {
					$indent      = $in_type ? '    ' : '';
					$doc_summary = summarize_docblock( $pending_doc );
					if ( $doc_summary ) {
						$out[] = "{$indent}/** {$doc_summary} */";
					}
					$out[] = $indent . clean_inline( $sig ) . ';';
				}

				$modifiers   = array();
				$pending_doc = null;
				continue;
			}

			// 7. Class properties (skip to save tokens)
			if ( T_VARIABLE === $id && $in_type && $brace_depth === $type_depth ) {
				for ( $i++; $i < $count; $i++ ) {
					$nt = $tokens[ $i ];
					if ( ';' === $nt ) {
						break;
					}
					if ( '{' === $nt ) {
						$i = skip_balanced_braces( $tokens, $i, $count );
						break;
					}
				}
				$modifiers   = array();
				$pending_doc = null;
				continue;
			}

			if ( in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				$brace_depth++;
			}
		} else {
			if ( '{' === $t ) {
				$brace_depth++;
				$modifiers   = array();
				$pending_doc = null;
			} elseif ( '}' === $t ) {
				if ( $in_type && $brace_depth === $type_depth ) {
					$out[]      = '}';
					$in_type    = false;
					$type_depth = 0;
				}
				$brace_depth = max( 0, $brace_depth - 1 );
				$modifiers   = array();
				$pending_doc = null;
			} elseif ( ';' === $t ) {
				$modifiers   = array();
				$pending_doc = null;
			}
		}
	}

	return implode( "\n", $out );
}

// =========================================================================
// 4. ROUTING & MARKDOWN ASSEMBLY
// =========================================================================

function matches_any( string $rel_path, array $patterns ): bool {
	foreach ( $patterns as $pattern ) {
		if ( preg_match( $pattern, $rel_path ) ) {
			return true;
		}
	}
	return false;
}

function resolve_bucket( string $rel_path, array $bucket_rules ): string {
	foreach ( $bucket_rules as $bucket_file => $patterns ) {
		if ( matches_any( $rel_path, $patterns ) ) {
			return $bucket_file;
		}
	}
	return 'misc-map.md';
}

$scan         = scan_project( $config['root_dir'], $config['ignore_dirs'] );
$generated_at = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
$tick         = chr( 96 );
$fence        = str_repeat( $tick, 3 );
$buckets      = array(
	'core-contracts.md'     => array(),
	'protocol-security.md'  => array(),
	'adapters-mutations.md' => array(),
	'engines-helpers.md'    => array(),
	'tools-map.md'          => array(),
	'admin-map.md'          => array(),
	'misc-map.md'           => array(),
);

$total_raw_bytes = 0;
$full_count      = 0;
$skeleton_count  = 0;

foreach ( $scan['php_files'] as $file ) {
	$raw = file_get_contents( $file['abs'] );
	if ( false === $raw ) {
		continue;
	}
	$total_raw_bytes += strlen( $raw );

	$is_full = matches_any( $file['rel'], $config['full_source_patterns'] )
		&& strlen( $raw ) <= $config['max_full_file_bytes'];

	if ( $is_full ) {
		$bucket  = 'core-contracts.md';
		$content = trim( preg_replace( "/\r\n?/", "\n", $raw ) );
		$mode    = 'FULL CONTRACT';
		$full_count++;
	} else {
		$bucket  = resolve_bucket( $file['rel'], $config['bucket_rules'] );
		$content = trim( extract_php_skeleton( $raw, $config['include_private'] ) );
		$mode    = 'SKELETON';
		if ( '' === $content ) {
			continue;
		}
		$skeleton_count++;
	}

	$buckets[ $bucket ][] = sprintf(
		"## %s%s%s [%s]\n\n%sphp\n%s\n%s",
		$tick,
		$file['rel'],
		$tick,
		$mode,
		$fence,
		$content,
		$fence
	);
}

// =========================================================================
// 5. WRITE OUTPUT FILES
// =========================================================================

$total_out_bytes = 0;
$file_summaries  = array();

$tree_md   = "# {$config['plugin_name']} - Directory Tree\n\n"
	. "> Auto-generated on {$generated_at}. Do not edit manually.\n\n"
	. "{$fence}text\n{$scan['tree']}\n{$fence}\n";
$tree_path = $config['output_dir'] . DIRECTORY_SEPARATOR . 'file-tree.md';
file_put_contents( $tree_path, $tree_md );
$total_out_bytes               += strlen( $tree_md );
$file_summaries['file-tree.md'] = strlen( $tree_md );

$bucket_titles = array(
	'core-contracts.md'     => 'Core Contracts, Interfaces & Bootstrap',
	'protocol-security.md'  => 'MCP Protocol, OAuth & Security Layer',
	'adapters-mutations.md' => 'SEO/Redirect Adapters & Mutation Handlers',
	'engines-helpers.md'    => 'Integrations, Engines & Helpers',
	'tools-map.md'          => 'MCP Tools Skeletons (23 Tools)',
	'admin-map.md'          => 'Admin Settings & Preview Renderer',
	'misc-map.md'           => 'Additional Files',
);

foreach ( $buckets as $filename => $sections ) {
	if ( empty( $sections ) ) {
		continue;
	}
	$title = $bucket_titles[ $filename ] ?? $filename;
	$md    = "# {$config['plugin_name']} - {$title}\n\n"
		. "> Auto-generated on {$generated_at} (" . count( $sections ) . " files).\n\n"
		. implode( "\n\n---\n\n", $sections ) . "\n";

	$out_path = $config['output_dir'] . DIRECTORY_SEPARATOR . $filename;
	file_put_contents( $out_path, $md );
	$total_out_bytes            += strlen( $md );
	$file_summaries[ $filename ] = strlen( $md );
}

// =========================================================================
// 6. PRINT CLI REPORT
// =========================================================================

$reduction = $total_raw_bytes > 0
	? round( ( 1 - ( $total_out_bytes / $total_raw_bytes ) ) * 100, 1 )
	: 0.0;

echo "\n{$config['plugin_name']} Skill Context Generated!\n";
echo str_repeat( '-', 52 ) . "\n";
echo "Output dir     : {$config['output_dir']}\n";
echo "PHP scanned    : " . count( $scan['php_files'] ) . " files ({$full_count} full, {$skeleton_count} skeletons)\n";
echo 'Original size  : ' . number_format( $total_raw_bytes / 1024, 1 ) . " KB\n";
echo 'Generated size : ' . number_format( $total_out_bytes / 1024, 1 ) . " KB ({$reduction}% smaller)\n";
echo str_repeat( '-', 52 ) . "\n";

foreach ( $file_summaries as $name => $bytes ) {
	printf( "  %-24s %6.1f KB  (~%d tokens)\n", $name, $bytes / 1024, (int) round( $bytes / 4 ) );
}
echo "\n";