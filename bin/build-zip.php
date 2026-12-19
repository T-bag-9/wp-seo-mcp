<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

$plugin_dir  = dirname( __DIR__ );
$parent_dir  = dirname( $plugin_dir );
$root_prefix = 'wp-seo-mcp';

$version   = '4.1.0';
$main_file = $plugin_dir . DIRECTORY_SEPARATOR . 'wp-seo-mcp.php';
if ( is_readable( $main_file ) ) {
	$main_src = (string) file_get_contents( $main_file );
	if ( preg_match( "/define\(\s*'WP_SEO_MCP_VERSION'\s*,\s*'([^']+)'\s*\)/", $main_src, $m ) ) {
		$version = $m[1];
	} elseif ( preg_match( '/^\s*\*\s*Version:\s*([^\s]+)/mi', $main_src, $m ) ) {
		$version = $m[1];
	}
}

$custom_name = isset( $argv[1] ) && is_string( $argv[1] ) ? trim( $argv[1] ) : '';
if ( '' !== $custom_name ) {
	$is_abs     = (bool) preg_match( '/^(?:[a-zA-Z]:[\\\\\\/]|[\\\\\\/])/', $custom_name );
	$output_zip = $is_abs ? $custom_name : ( $parent_dir . DIRECTORY_SEPARATOR . $custom_name );
} else {
	$output_zip = $parent_dir . DIRECTORY_SEPARATOR . 'wp-seo-mcp-v' . $version . '.zip';
}

if ( file_exists( $output_zip ) ) {
	unlink( $output_zip );
}

$excluded_top_dirs = [ 'tests', 'bin', 'docs', '.skill-docs', '.git', '.github', 'node_modules', 'vendor' ];
$excluded_files    = [ '.gitignore', '.gitattributes', '.DS_Store', 'Thumbs.db', 'repomix-output.xml' ];

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_dir, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::LEAVES_ONLY
);

$entries = [];
foreach ( $iterator as $file ) {
	if ( ! $file instanceof SplFileInfo || ! $file->isFile() ) {
		continue;
	}

	$full_path = $file->getPathname();
	$rel_path  = substr( $full_path, strlen( $plugin_dir ) + 1 );
	$rel_unix  = str_replace( '\\', '/', $rel_path );
	$segments  = explode( '/', $rel_unix );

	if ( in_array( $segments[0], $excluded_top_dirs, true ) ) {
		continue;
	}

	if ( in_array( basename( $rel_unix ), $excluded_files, true )
		|| 0 === strpos( basename( $rel_unix ), '.git' )
		|| in_array( strtolower( pathinfo( $rel_unix, PATHINFO_EXTENSION ) ), [ 'zip', 'log' ], true )
	) {
		continue;
	}

	$entries[] = [
		'full'    => $full_path,
		'archive' => $root_prefix . '/' . $rel_unix,
	];
}

usort(
	$entries,
	static fn( array $a, array $b ): int => strcmp( $a['archive'], $b['archive'] )
);

if ( class_exists( 'ZipArchive' ) ) {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $output_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		fwrite( STDERR, "Failed to create zip archive: {$output_zip}\n" );
		exit( 1 );
	}
	foreach ( $entries as $e ) {
		$zip->addFile( $e['full'], $e['archive'] );
	}
	$zip->close();
} else {
	// Pure-PHP ZIP builder fallback (Linux '/' paths, deflate when zlib available).
	$has_deflate = function_exists( 'gzdeflate' );
	$fh          = fopen( $output_zip, 'wb' );
	if ( false === $fh ) {
		fwrite( STDERR, "Failed to open output zip: {$output_zip}\n" );
		exit( 1 );
	}

	$central_dir = '';
	$offset      = 0;

	foreach ( $entries as $e ) {
		$raw = file_get_contents( $e['full'] );
		if ( false === $raw ) {
			fclose( $fh );
			fwrite( STDERR, "Failed to read file: {$e['full']}\n" );
			exit( 1 );
		}

		$name      = $e['archive'];
		$name_len  = strlen( $name );
		$uncomp    = strlen( $raw );
		$crc       = crc32( $raw );
		$compressed = $has_deflate ? gzdeflate( $raw, 6 ) : false;

		if ( false !== $compressed && strlen( $compressed ) < $uncomp ) {
			$method = 8; // Deflate
			$payload = $compressed;
		} else {
			$method  = 0; // Store
			$payload = $raw;
		}

		$comp_len = strlen( $payload );
		$mtime    = filemtime( $e['full'] ) ?: time();
		$dt       = getdate( $mtime );
		$dos_time = ( ( $dt['hours'] << 11 ) | ( $dt['minutes'] << 5 ) | ( (int) ( $dt['seconds'] / 2 ) ) ) & 0xFFFF;
		$dos_date = ( ( max( 1980, $dt['year'] ) - 1980 ) << 9 | ( $dt['mon'] << 5 ) | $dt['mday'] ) & 0xFFFF;

		// Local file header (UTF-8 flag bit 11 = 0x0800).
		$local_hdr = pack(
			'VvvvvvVVVvv',
			0x04034b50,
			20,
			0x0800,
			$method,
			$dos_time,
			$dos_date,
			$crc,
			$comp_len,
			$uncomp,
			$name_len,
			0
		) . $name;

		fwrite( $fh, $local_hdr . $payload );

		// Central directory header (Unix external attributes 0644 << 16).
		$central_dir .= pack(
			'VvvvvvvVVVvvvvvVV',
			0x02014b50,
			0x031E,
			20,
			0x0800,
			$method,
			$dos_time,
			$dos_date,
			$crc,
			$comp_len,
			$uncomp,
			$name_len,
			0,
			0,
			0,
			0,
			( 0100644 << 16 ),
			$offset
		) . $name;

		$offset += strlen( $local_hdr ) + $comp_len;
	}

	$cd_size  = strlen( $central_dir );
	$count    = count( $entries );
	$eocd     = pack(
		'VvvvvVVv',
		0x06054b50,
		0,
		0,
		$count,
		$count,
		$cd_size,
		$offset,
		0
	);

	fwrite( $fh, $central_dir . $eocd );
	fclose( $fh );
}

$size_bytes = filesize( $output_zip ) ?: 0;
printf(
	"Built %s (%d files, %s bytes)\n",
	$output_zip,
	count( $entries ),
	number_format( $size_bytes )
);
