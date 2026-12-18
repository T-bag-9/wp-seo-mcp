<?php
declare(strict_types=1);

/**
 * Local Offline Asymmetric License Key Issuer for WP SEO MCP.
 * NEVER shipped in release ZIPs (bin/ is excluded by bin/build-zip.php).
 * Private keys default to ../.wp-seo-mcp-keys/ (outside this git repository).
 *
 * Uses Ed25519 (WSM1) when PHP libsodium is enabled, or OpenSSL ECDSA P-256 (WSM2) automatically.
 *
 * Usage:
 *   php bin/issue-license.php init [--algo=auto|ed25519|ecdsa] [--key-dir=PATH] [--force]
 *   php bin/issue-license.php issue --domain=example.com [--domain=site2.com] [--plan=solo|pro|agency] [--days=365|0] [--customer="Client"]
 *   php bin/issue-license.php verify --key=WSM1...
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "CLI only.\n" );
	exit( 1 );
}

function wsm_b64url_encode( string $data ): string {
	return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
}

function wsm_b64url_decode( string $data ) {
	$clean = strtr( trim( $data ), '-_', '+/' );
	$pad   = strlen( $clean ) % 4;
	if ( $pad > 0 ) {
		$clean .= str_repeat( '=', 4 - $pad );
	}
	return base64_decode( $clean, true );
}

function wsm_normalize_domain( string $d ): string {
	$d = strtolower( trim( $d ) );
	$d = preg_replace( '#^https?://#', '', $d );
	$d = explode( '/', (string) $d )[0];
	$d = explode( ':', $d )[0];
	if ( 0 === strpos( $d, 'www.' ) && strlen( $d ) > 4 ) {
		$d = substr( $d, 4 );
	}
	return $d;
}

$cmd  = $argv[1] ?? '';
$opts = [
	'key-dir'  => dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR . '.wp-seo-mcp-keys',
	'algo'     => 'auto',
	'domains'  => [],
	'plan'     => 'solo',
	'days'     => 365,
	'customer' => '',
	'key'      => '',
	'force'    => false,
];

for ( $i = 2; $i < $argc; $i++ ) {
	$arg = (string) $argv[ $i ];
	if ( '--force' === $arg ) {
		$opts['force'] = true;
	} elseif ( 0 === strpos( $arg, '--key-dir=' ) ) {
		$opts['key-dir'] = trim( substr( $arg, 10 ) );
	} elseif ( 0 === strpos( $arg, '--algo=' ) ) {
		$opts['algo'] = strtolower( trim( substr( $arg, 7 ) ) );
	} elseif ( 0 === strpos( $arg, '--domain=' ) ) {
		$raw = substr( $arg, 9 );
		foreach ( explode( ',', $raw ) as $part ) {
			$norm = wsm_normalize_domain( $part );
			if ( '' !== $norm ) {
				$opts['domains'][] = $norm;
			}
		}
	} elseif ( 0 === strpos( $arg, '--plan=' ) ) {
		$opts['plan'] = strtolower( trim( substr( $arg, 7 ) ) );
	} elseif ( 0 === strpos( $arg, '--days=' ) ) {
		$opts['days'] = (int) substr( $arg, 7 );
	} elseif ( 0 === strpos( $arg, '--customer=' ) ) {
		$opts['customer'] = trim( substr( $arg, 11 ) );
	} elseif ( 0 === strpos( $arg, '--key=' ) ) {
		$opts['key'] = trim( substr( $arg, 6 ) );
	}
}

$key_dir  = rtrim( $opts['key-dir'], "\\/" );
$meta_f   = $key_dir . DIRECTORY_SEPARATOR . 'key-meta.json';
$sk_file  = $key_dir . DIRECTORY_SEPARATOR . 'license.secret.key';
$pk_file  = $key_dir . DIRECTORY_SEPARATOR . 'license.public.key';

if ( 'init' === $cmd ) {
	if ( ! is_dir( $key_dir ) && ! mkdir( $key_dir, 0700, true ) ) {
		fwrite( STDERR, "Failed to create key directory: {$key_dir}\n" );
		exit( 1 );
	}
	if ( file_exists( $sk_file ) && ! $opts['force'] ) {
		fwrite( STDERR, "Keypair already exists in {$key_dir}. Pass --force to overwrite.\n" );
		exit( 1 );
	}

	$algo = $opts['algo'];
	if ( 'auto' === $algo ) {
		$algo = function_exists( 'sodium_crypto_sign_keypair' ) ? 'ed25519' : 'ecdsa';
	}

	if ( 'ed25519' === $algo ) {
		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			fwrite( STDERR, "Error: libsodium is not enabled. Use --algo=ecdsa instead.\n" );
			exit( 1 );
		}
		$kp     = sodium_crypto_sign_keypair();
		$sk_out = wsm_b64url_encode( sodium_crypto_sign_secretkey( $kp ) );
		$pk_out = wsm_b64url_encode( sodium_crypto_sign_publickey( $kp ) );
		$prefix = 'WSM1';
	} else {
		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			fwrite( STDERR, "Error: OpenSSL extension is required.\n" );
			exit( 1 );
		}
		$res = openssl_pkey_new(
			[
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			]
		);
		if ( false === $res ) {
			fwrite( STDERR, "Error: Failed to generate ECDSA keypair via OpenSSL.\n" );
			exit( 1 );
		}
		openssl_pkey_export( $res, $sk_pem );
		$details = openssl_pkey_get_details( $res );
		$sk_out  = trim( (string) $sk_pem );
		$pk_out  = trim( (string) ( $details['key'] ?? '' ) );
		$prefix  = 'WSM2';
	}

	file_put_contents( $sk_file, $sk_out . "\n" );
	file_put_contents( $pk_file, $pk_out . "\n" );
	file_put_contents( $meta_f, json_encode( [ 'algo' => $algo, 'prefix' => $prefix ], JSON_PRETTY_PRINT ) . "\n" );
	@chmod( $sk_file, 0600 );

	$single_line_pk = 'ed25519' === $algo
		? $pk_out
		: preg_replace( '/-----(?:BEGIN|END) PUBLIC KEY-----|\s+/', '', $pk_out );

	echo "Keypair generated outside repo ({$algo} / {$prefix}):\n";
	echo "  Secret key (KEEP PRIVATE!): {$sk_file}\n";
	echo "  Public key:                 {$pk_file}\n\n";
	echo "Paste this Public Key into License_Manager::DEFAULT_PUBLIC_KEY (or wp-config.php):\n";
	echo "  define( 'WP_SEO_MCP_LICENSE_PUBLIC_KEY', '{$single_line_pk}' );\n";
	exit( 0 );
}

if ( 'issue' === $cmd ) {
	if ( ! is_readable( $sk_file ) || ! is_readable( $pk_file ) || ! is_readable( $meta_f ) ) {
		fwrite( STDERR, "Keypair not found in {$key_dir}. Run `php bin/issue-license.php init` first.\n" );
		exit( 1 );
	}
	if ( empty( $opts['domains'] ) ) {
		fwrite( STDERR, "Error: At least one --domain=example.com (or --domain=* for agency unlimited) is required.\n" );
		exit( 1 );
	}

	$meta   = json_decode( (string) file_get_contents( $meta_f ), true );
	$algo   = (string) ( $meta['algo'] ?? 'ecdsa' );
	$prefix = (string) ( $meta['prefix'] ?? ( 'ed25519' === $algo ? 'WSM1' : 'WSM2' ) );
	$sk_raw = trim( (string) file_get_contents( $sk_file ) );
	$pk_raw = trim( (string) file_get_contents( $pk_file ) );

	$now     = time();
	$days    = max( 0, (int) $opts['days'] );
	$expires = $days > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $now + ( $days * 86400 ) ) : '';
	$lic_id  = 'lic_' . gmdate( 'Ymd', $now ) . '_' . bin2hex( random_bytes( 4 ) );
	$plan    = in_array( $opts['plan'], [ 'solo', 'pro', 'agency' ], true ) ? $opts['plan'] : 'solo';

	$payload = [
		'v'          => 1,
		'id'         => $lic_id,
		'plan'       => $plan,
		'domains'    => array_values( array_unique( $opts['domains'] ) ),
		'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		'expires_at' => $expires,
		'customer'   => $opts['customer'],
	];

	$payload_json = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$payload_b64  = wsm_b64url_encode( $payload_json );

	if ( 'ed25519' === $algo ) {
		$sk_bin  = wsm_b64url_decode( $sk_raw );
		$pk_bin  = wsm_b64url_decode( $pk_raw );
		$sig_bin = sodium_crypto_sign_detached( $payload_b64, (string) $sk_bin );
		if ( ! sodium_crypto_sign_verify_detached( $sig_bin, $payload_b64, (string) $pk_bin ) ) {
			fwrite( STDERR, "Self-verification failed!\n" );
			exit( 1 );
		}
	} else {
		$sig_bin = '';
		if ( ! openssl_sign( $payload_b64, $sig_bin, $sk_raw, OPENSSL_ALGO_SHA256 ) ) {
			fwrite( STDERR, "OpenSSL signing failed!\n" );
			exit( 1 );
		}
		if ( 1 !== openssl_verify( $payload_b64, $sig_bin, $pk_raw, OPENSSL_ALGO_SHA256 ) ) {
			fwrite( STDERR, "Self-verification failed!\n" );
			exit( 1 );
		}
	}

	$token = $prefix . '.' . $payload_b64 . '.' . wsm_b64url_encode( $sig_bin );

	echo "License Issued & Verified ({$algo} / {$prefix}):\n";
	echo "  ID:       {$lic_id}\n";
	echo "  Plan:     {$plan}\n";
	echo "  Domains:  " . implode( ', ', $payload['domains'] ) . "\n";
	echo "  Expires:  " . ( '' !== $expires ? $expires : 'Lifetime' ) . "\n";
	if ( '' !== $opts['customer'] ) {
		echo "  Customer: {$opts['customer']}\n";
	}
	echo "\nLicense Key (send this to buyer):\n{$token}\n";
	exit( 0 );
}

if ( 'verify' === $cmd ) {
	if ( ! is_readable( $pk_file ) || ! is_readable( $meta_f ) ) {
		fwrite( STDERR, "Public key not found in {$key_dir}.\n" );
		exit( 1 );
	}
	if ( '' === $opts['key'] ) {
		fwrite( STDERR, "Error: --key=WSM... is required.\n" );
		exit( 1 );
	}
	$pk_raw = trim( (string) file_get_contents( $pk_file ) );
	$parts  = explode( '.', $opts['key'] );
	if ( 3 !== count( $parts ) || ! in_array( $parts[0], [ 'WSM1', 'WSM2' ], true ) ) {
		fwrite( STDERR, "INVALID: Malformed license key.\n" );
		exit( 1 );
	}
	$sig_bin = wsm_b64url_decode( $parts[2] );
	if ( 'WSM1' === $parts[0] ) {
		$pk_bin = wsm_b64url_decode( $pk_raw );
		$ok     = is_string( $sig_bin ) && is_string( $pk_bin ) && sodium_crypto_sign_verify_detached( $sig_bin, $parts[1], $pk_bin );
	} else {
		$ok = is_string( $sig_bin ) && 1 === openssl_verify( $parts[1], $sig_bin, $pk_raw, OPENSSL_ALGO_SHA256 );
	}
	if ( ! $ok ) {
		fwrite( STDERR, "INVALID: Signature verification failed.\n" );
		exit( 1 );
	}
	$payload = json_decode( (string) wsm_b64url_decode( $parts[1] ), true );
	echo "VALID Signature ({$parts[0]})!\n";
	echo json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	exit( 0 );
}

echo "WP SEO MCP Offline Signed License Issuer (Ed25519 / OpenSSL ECDSA)\n\n";
echo "Commands:\n";
echo "  php bin/issue-license.php init [--algo=auto|ed25519|ecdsa] [--key-dir=PATH] [--force]\n";
echo "  php bin/issue-license.php issue --domain=example.com [--plan=solo|pro|agency] [--days=365|0] [--customer=\"Name\"]\n";
echo "  php bin/issue-license.php verify --key=WSM...\n";
exit( 1 );
