<?php
declare(strict_types=1);

namespace WP_SEO_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Finding_Formatter {

	private const ALLOWED_SEVERITIES = [ 'critical', 'high', 'medium', 'low' ];

	/**
	 * ساخت خروجی استاندارد برای یافته‌های سئو.
	 *
	 * @param string $finding_id         شناسه یکتای یافته (مثل idx-1155-noindex).
	 * @param string $issue              کد خطا به صورت snake_case.
	 * @param string $severity           شدت: critical | high | medium | low.
	 * @param float  $confidence         میزان اطمینان بین 0.0 تا 1.0.
	 * @param array  $affected_urls      لیست URLهای درگیر.
	 * @param array  $evidence           شواهد فنی کوتاه.
	 * @param array  $recommended_action اقدام پیشنهادی ['tool' => ..., 'summary' => ..., 'params' => ...].
	 * @param bool   $requires_approval  نیازمند تایید انسانی است یا خیر.
	 * @return array
	 */
	public static function make(
		string $finding_id,
		string $issue,
		string $severity = 'medium',
		float $confidence = 0.8,
		array $affected_urls = [],
		array $evidence = [],
		array $recommended_action = [],
		bool $requires_approval = true
	): array {
		$severity   = in_array( $severity, self::ALLOWED_SEVERITIES, true ) ? $severity : 'medium';
		$confidence = max( 0.0, min( 1.0, round( $confidence, 2 ) ) );

		return [
			'finding_id'         => $finding_id,
			'issue'              => sanitize_key( $issue ),
			'severity'           => $severity,
			'confidence'         => $confidence,
			'affected_urls'      => array_values( array_filter( array_map( 'strval', $affected_urls ) ) ),
			'evidence'           => $evidence,
			'recommended_action' => $recommended_action,
			'requires_approval'  => $requires_approval,
		];
	}
}
