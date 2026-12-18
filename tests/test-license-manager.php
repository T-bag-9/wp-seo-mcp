<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\License_Manager;

// CLI-only polyfill for bare PHP environments lacking both libsodium and openssl (mirrors test-gsc-store.php).
if ( ! function_exists( 'sodium_crypto_sign_keypair' ) && ! function_exists( 'openssl_pkey_new' ) ) {
	if ( ! defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) ) {
		define( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES', 32 );
	}
	if ( ! defined( 'SODIUM_CRYPTO_SIGN_BYTES' ) ) {
		define( 'SODIUM_CRYPTO_SIGN_BYTES', 64 );
	}
	if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
		function sodium_crypto_sign_keypair(): string {
			$seed = random_bytes( 32 );
			$pk   = hash( 'sha256', 'wsm-test-pk:' . $seed, true );
			return $seed . $pk . $pk;
		}
		function sodium_crypto_sign_secretkey( string $kp ): string {
			return substr( $kp, 0, 64 );
		}
		function sodium_crypto_sign_publickey( string $kp ): string {
			return substr( $kp, 64, 32 );
		}
		function sodium_crypto_sign_detached( string $msg, string $sk ): string {
			$pk = substr( $sk, 32, 32 );
			return hash_hmac( 'sha512', $msg, $pk, true );
		}
		function sodium_crypto_sign_verify_detached( string $sig, string $msg, string $pk ): bool {
			return hash_equals( hash_hmac( 'sha512', $msg, $pk, true ), $sig );
		}
	}
}

/**
 * Helper to generate an ephemeral asymmetric keypair (Ed25519 if libsodium available, else OpenSSL ECDSA P-256).
 *
 * @return array{algo: string, prefix: string, sk: string, pk: string}
 */
function wp_seo_mcp_test_gen_license_keypair(): array {
	if ( function_exists( 'sodium_crypto_sign_keypair' ) ) {
		$kp = sodium_crypto_sign_keypair();
		return [
			'algo'   => 'ed25519',
			'prefix' => License_Manager::TOKEN_PREFIX_ED25519,
			'sk'     => sodium_crypto_sign_secretkey( $kp ),
			'pk'     => License_Manager::base64url_encode( sodium_crypto_sign_publickey( $kp ) ),
		];
	}

	$res = openssl_pkey_new(
		[
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name'       => 'prime256v1',
		]
	);
	openssl_pkey_export( $res, $sk_pem );
	$details = openssl_pkey_get_details( $res );
	$pk_pem  = trim( (string) ( $details['key'] ?? '' ) );
	return [
		'algo'   => 'ecdsa',
		'prefix' => License_Manager::TOKEN_PREFIX_OPENSSL,
		'sk'     => (string) $sk_pem,
		'pk'     => preg_replace( '/-----(?:BEGIN|END) PUBLIC KEY-----|\s+/', '', $pk_pem ),
	];
}

/**
 * Helper to sign an offline license token in tests.
 *
 * @param array<string, mixed> $payload
 * @param array{algo: string, prefix: string, sk: string, pk: string} $kp
 */
function wp_seo_mcp_test_sign_license( array $payload, array $kp ): string {
	$json        = (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$payload_b64 = License_Manager::base64url_encode( $json );
	if ( 'ed25519' === $kp['algo'] ) {
		$sig_bin = sodium_crypto_sign_detached( $payload_b64, $kp['sk'] );
	} else {
		$sig_bin = '';
		openssl_sign( $payload_b64, $sig_bin, $kp['sk'], OPENSSL_ALGO_SHA256 );
	}
	return $kp['prefix'] . '.' . $payload_b64 . '.' . License_Manager::base64url_encode( $sig_bin );
}

function run_license_manager_tests(): void {
	wp_seo_mcp_test_reset();

	$orig_home = $GLOBALS['wp_test_home_url'] ?? 'https://example.com';

	$kp = wp_seo_mcp_test_gen_license_keypair();
	add_filter( 'wp_seo_mcp_license_public_key', static fn(): string => $kp['pk'] );

	// 0. Production Ed25519 public key is embedded and valid 32-byte key
	$embedded_pk = License_Manager::base64url_decode( License_Manager::DEFAULT_PUBLIC_KEY );
	test_assert_true( is_string( $embedded_pk ) && 32 === strlen( $embedded_pk ), 'LM.0: embedded DEFAULT_PUBLIC_KEY is a valid 32-byte Ed25519 public key' );

	// 1. Local/Dev environment exemption (zero HTTP, no key needed)
	$GLOBALS['wp_test_home_url'] = 'http://localhost:8080';
	test_assert_true( License_Manager::is_local_environment(), 'LM.1: localhost detected as local_dev' );
	test_assert_true( License_Manager::is_active(), 'LM.2: localhost is active without license key' );
	test_assert_same( 'local_dev', License_Manager::get_effective_status(), 'LM.3: effective status is local_dev on localhost' );

	$GLOBALS['wp_test_home_url'] = 'https://client-site.local';
	test_assert_true( License_Manager::is_local_environment(), 'LM.4: *.local detected as local_dev' );

	$GLOBALS['wp_test_home_url'] = 'https://staging.example.test';
	test_assert_true( License_Manager::is_local_environment(), 'LM.5: *.test detected as local_dev' );

	// Switch to production domain
	$GLOBALS['wp_test_home_url'] = 'https://www.example.com';
	test_assert_true( ! License_Manager::is_local_environment(), 'LM.6: example.com is not local_dev' );
	test_assert_true( ! License_Manager::is_active(), 'LM.7: inactive on production domain without key' );
	test_assert_same( 'example.com', License_Manager::get_current_host(), 'LM.8: www. stripped cleanly from current host' );

	// 2. Reject malformed & forged/tampered tokens
	$malformed = License_Manager::activate( 'NOT-A-VALID-KEY' );
	test_assert_true( is_wp_error( $malformed ) && 'mcp_license_malformed' === $malformed->get_error_code(), 'LM.9: rejects malformed token' );

	$valid_token = wp_seo_mcp_test_sign_license(
		[
			'v'          => 1,
			'id'         => 'lic_test_001',
			'plan'       => 'pro',
			'domains'    => [ 'example.com', '*.agencyclient.io' ],
			'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 86400 * 365 ),
			'customer'   => 'Test Agency',
		],
		$kp
	);

	// Tamper with payload after signing
	$parts          = explode( '.', $valid_token );
	$tampered_b64   = License_Manager::base64url_encode( '{"v":1,"id":"hacked","plan":"agency","domains":["*"],"expires_at":""}' );
	$tampered_token = $parts[0] . '.' . $tampered_b64 . '.' . $parts[2];
	$tamper_err     = License_Manager::activate( $tampered_token );
	test_assert_true( is_wp_error( $tamper_err ) && 'mcp_license_invalid_signature' === $tamper_err->get_error_code(), 'LM.10: rejects tampered payload signature' );

	// Signed with a different (rogue) private key
	$rogue_kp    = wp_seo_mcp_test_gen_license_keypair();
	$rogue_token = wp_seo_mcp_test_sign_license(
		[
			'v'          => 1,
			'id'         => 'lic_rogue',
			'plan'       => 'agency',
			'domains'    => [ '*' ],
			'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'expires_at' => '',
		],
		$rogue_kp
	);
	$rogue_err = License_Manager::activate( $rogue_token );
	test_assert_true( is_wp_error( $rogue_err ) && 'mcp_license_invalid_signature' === $rogue_err->get_error_code(), 'LM.11: rejects key signed by wrong private key' );

	// 3. Valid activation + Secret_Vault encryption + local re-verification
	$act_res = License_Manager::activate( $valid_token );
	test_assert_true( ! is_wp_error( $act_res ) && 'active' === ( $act_res['status'] ?? '' ), 'LM.12: activate succeeds with valid signed token' );
	test_assert_same( 'pro', $act_res['plan'] ?? '', 'LM.13: plan parsed from signed payload' );
	test_assert_true( License_Manager::is_active(), 'LM.14: is_active() returns true after activation' );

	$stored_json = (string) wp_json_encode( get_option( License_Manager::OPTION_KEY ) );
	test_assert_true( false === strpos( $stored_json, $valid_token ), 'LM.15: raw signed token never stored in plaintext' );

	$val_res = License_Manager::validate( true );
	test_assert_true( ! is_wp_error( $val_res ) && 'active' === ( $val_res['status'] ?? '' ), 'LM.16: offline validate() succeeds' );

	// 4. Wildcard subdomain & domain mismatch detection
	$GLOBALS['wp_test_home_url'] = 'https://shop.agencyclient.io';
	test_assert_true( License_Manager::is_active(), 'LM.17: wildcard *.agencyclient.io authorizes subdomain' );

	$GLOBALS['wp_test_home_url'] = 'https://unauthorized-site.org';
	test_assert_true( ! License_Manager::is_active(), 'LM.18: unauthorized domain returns is_active() === false' );
	test_assert_same( 'domain_mismatch', License_Manager::get_effective_status(), 'LM.19: effective status reports domain_mismatch' );

	$GLOBALS['wp_test_home_url'] = 'https://example.com';

	// 5. Expired token rejection + Lifetime token acceptance
	$expired_token = wp_seo_mcp_test_sign_license(
		[
			'v'          => 1,
			'id'         => 'lic_exp',
			'plan'       => 'solo',
			'domains'    => [ 'example.com' ],
			'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', time() - 86400 * 400 ),
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 ),
		],
		$kp
	);
	$exp_err = License_Manager::activate( $expired_token );
	test_assert_true( is_wp_error( $exp_err ) && 'mcp_license_expired' === $exp_err->get_error_code(), 'LM.20: rejects expired signed token' );

	$lifetime_token = wp_seo_mcp_test_sign_license(
		[
			'v'          => 1,
			'id'         => 'lic_life',
			'plan'       => 'agency',
			'domains'    => [ '*' ],
			'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'expires_at' => '',
		],
		$kp
	);
	$life_res = License_Manager::activate( $lifetime_token );
	test_assert_true( ! is_wp_error( $life_res ) && License_Manager::is_active(), 'LM.21: lifetime wildcard (*) agency key activates cleanly' );

	// 6. DB tampering protection (flipping status='active' without valid encrypted signature)
	License_Manager::deactivate();
	test_assert_same( false, get_option( License_Manager::OPTION_KEY ), 'LM.22: deactivate clears local option' );
	update_option( License_Manager::OPTION_KEY, [ 'status' => 'active', 'plan' => 'agency' ], false );
	test_assert_true( ! License_Manager::is_active(), 'LM.23: forged DB option without valid encrypted signature cannot activate' );
	License_Manager::deactivate();

	// 7. Ethical Soft-Gating in Tool_Registry::execute()
	add_filter( 'wp_seo_mcp_license_enforce', static fn(): bool => true );
	$registry = new Tool_Registry();
	$registry->register(
		'lm_test_read',
		'Read tool',
		[ 'type' => 'object', 'properties' => [] ],
		static fn( array $a ): array => [ 'ok' => true ],
		[ 'readOnlyHint' => true ]
	);
	$registry->register(
		'lm_test_write',
		'Write tool',
		[ 'type' => 'object', 'properties' => [] ],
		static fn( array $a ): array => [ 'written' => true ],
		[ 'readOnlyHint' => false, 'destructiveHint' => true ]
	);

	$read_res  = $registry->execute( 'lm_test_read', [] );
	$write_err = $registry->execute( 'lm_test_write', [] );
	test_assert_same( true, $read_res['ok'] ?? false, 'LM.24: readOnlyHint tool succeeds even when unlicensed' );
	test_assert_true( is_wp_error( $write_err ) && 'mcp_license_required' === $write_err->get_error_code(), 'LM.25: write tool returns mcp_license_required when unlicensed' );
	test_assert_same( 402, (int) ( $write_err->get_error_data()['status'] ?? 0 ), 'LM.26: mcp_license_required carries HTTP 402 status' );

	// Activate valid key -> write tool succeeds
	License_Manager::activate( $valid_token );
	$write_ok = $registry->execute( 'lm_test_write', [] );
	test_assert_same( true, $write_ok['written'] ?? false, 'LM.27: write tool succeeds once signed license is activated' );

	$GLOBALS['wp_test_home_url'] = $orig_home;
}
