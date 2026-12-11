<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Path_Normalizer {

	/**
	 * یکسان‌سازی حروف عربی/فارسی (ي/ك/ة)، حذف اعراب و کوچک‌سازی حروف لاتین.
	 */
	public static function normalize_persian_and_latin( string $text ): string {
		$text = str_replace( [ "\u{064A}", "\u{0643}", "\u{0629}" ], [ 'ی', 'ک', 'ه' ], $text );
		$text = (string) preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $text );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * برش ایمن UTF-8 با fallback بدون ext-mbstring (جلوگیری از برش وسط کاراکتر چندبایتی فارسی).
	 */
	public static function utf8_substr( string $str, int $max ): string {
		if ( $max <= 0 ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $str, 0, $max, 'UTF-8' );
		}
		if ( preg_match( '/^.{0,' . $max . '}/us', $str, $m ) ) {
			return (string) $m[0];
		}
		return substr( $str, 0, $max );
	}

	/**
	 * نرمال‌سازی یکتا برای مسیر URL (پشتیبانی از اسلاگ‌های فارسی کدشده و حذف اسلش پایانی).
	 */
	public static function normalize_path( string $url ): string {
		$path = (string) wp_parse_url( trim( $url ), PHP_URL_PATH );
		$path = rawurldecode( $path );
		$path = self::normalize_persian_and_latin( untrailingslashit( trim( $path ) ) );
		if ( '' === $path || '/' === $path ) {
			return '/';
		}
		return '/' . ltrim( $path, '/' );
	}

	/**
	 * نرمال‌سازی کامل host + path برای مقایسه دو URL (کنونیکال، سایت‌مپ، GSC).
	 */
	public static function normalize_url( string $url ): string {
		$parsed = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parsed ) ) {
			return self::normalize_persian_and_latin( untrailingslashit( trim( $url ) ) );
		}
		$host = strtolower( (string) ( $parsed['host'] ?? '' ) );
		$path = self::normalize_path( $url );
		return $host . $path;
	}

	/**
	 * بررسی اینکه URL یا مسیر نسبی متعلق به همین سایت است (مسدودسازی لینک خارجی).
	 */
	public static function is_same_site_internal_url( string $raw_url ): bool {
		$trimmed = trim( $raw_url );
		if ( '' === $trimmed ) {
			return false;
		}
		if ( 0 === strpos( $trimmed, '/' ) && 0 !== strpos( $trimmed, '//' ) ) {
			return true;
		}
		$parsed = wp_parse_url( $trimmed );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return '' !== $site_host && strtolower( (string) $parsed['host'] ) === $site_host;
	}

	/**
	 * تخمین عرض پیکسلی واقعی متن در SERP گوگل با وزن‌دهی جداگانه حروف فارسی/عربی و لاتین.
	 */
	public static function estimate_serp_pixel_width( string $text, int $font_size = 18 ): int {
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return 0;
		}
		$chars = preg_split( '//u', $trimmed, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return 0;
		}

		$narrow_latin   = "ilIjtfr.,:;!|'`\"()[]";
		$wide_latin     = 'WMmw@%&';
		$narrow_persian = 'اآأإرزژدذول';
		$wide_persian   = 'سشصضطظمقگچپ';

		$px = 0.0;
		foreach ( $chars as $ch ) {
			if ( "\u{200C}" === $ch || "\u{200D}" === $ch ) {
				continue;
			}
			if ( ' ' === $ch ) {
				$px += $font_size * 0.28;
				continue;
			}
			if ( false !== strpos( $narrow_latin, $ch ) ) {
				$px += $font_size * 0.32;
			} elseif ( false !== strpos( $wide_latin, $ch ) ) {
				$px += $font_size * 0.78;
			} elseif ( false !== strpos( $narrow_persian, $ch ) ) {
				$px += $font_size * 0.38;
			} elseif ( false !== strpos( $wide_persian, $ch ) ) {
				$px += $font_size * 0.62;
			} elseif ( 1 === preg_match( '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $ch ) ) {
				$px += $font_size * 0.50;
			} elseif ( 1 === preg_match( '/[A-Z]/', $ch ) ) {
				$px += $font_size * 0.62;
			} else {
				$px += $font_size * 0.50;
			}
		}

		return (int) round( $px );
	}
}
