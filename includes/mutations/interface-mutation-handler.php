<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Mutation_Handler_Interface {

	/**
	 * آیا این هندلر مسئول مدیریت این field_key است؟
	 */
	public function supports( string $field_key ): bool;

	/**
	 * مجوز وردپرس لازم برای اعمال یا بازگردانی این تغییر.
	 *
	 * @return array{cap: string, object_id: int|null}
	 */
	public function required_capability( int $post_id, string $field_key ): array;

	/**
	 * محاسبه هش وضعیت زنده فعلی برای چک همگانی mcp_stale_snapshot.
	 */
	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string;

	/**
	 * اعمال تغییر و بازگرداندن مقدار قدیمی زنده ($latest_old) جهت ذخیره در لاگ.
	 *
	 * @return string|WP_Error
	 */
	public function apply( int $post_id, string $field_key, string $old_value, string $new_value );

	/**
	 * بازگردانی تغییر همراه با چک اجباری تعارض (mcp_rollback_conflict) در حالت $force === false.
	 *
	 * @return bool|WP_Error
	 */
	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false );
}
