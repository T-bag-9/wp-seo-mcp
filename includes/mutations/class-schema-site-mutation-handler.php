<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Integrations\AI_Crawler_Governance;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Integrations\Schema_Runtime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schema_Site_Mutation_Handler implements Mutation_Handler_Interface {

	public function supports( string $field_key ): bool {
		return in_array( $field_key, [ 'schema:override', 'site:llms_txt', 'site:crawler_policy' ], true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		if ( in_array( $field_key, [ 'site:llms_txt', 'site:crawler_policy' ], true ) ) {
			return [
				'cap'       => 'manage_options',
				'object_id' => null,
			];
		}

		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		if ( 'site:llms_txt' === $field_key ) {
			return hash( 'sha256', 'llms_txt:' . (string) get_option( Llms_Runtime::OPTION_KEY, '' ) );
		}

		if ( 'site:crawler_policy' === $field_key ) {
			$live = AI_Crawler_Governance::get_policy();
			$this->ksort_recursive( $live );
			return hash( 'sha256', 'crawler_policy:' . (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		$live = Schema_Runtime::get_overrides( $post_id );
		$this->ksort_recursive( $live );
		return hash( 'sha256', 'schema:' . (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		if ( 'site:llms_txt' === $field_key ) {
			$latest_old = (string) get_option( Llms_Runtime::OPTION_KEY, '' );
			$new_val    = trim( $new_value );
			if ( '' === $new_val ) {
				delete_option( Llms_Runtime::OPTION_KEY );
			} elseif ( trim( $latest_old ) !== $new_val ) {
				update_option( Llms_Runtime::OPTION_KEY, $new_val, false );
			}
			return $latest_old;
		}

		if ( 'site:crawler_policy' === $field_key ) {
			$new_policy = json_decode( $new_value, true );
			if ( ! is_array( $new_policy ) ) {
				return new WP_Error( 'mcp_invalid_crawler_policy_payload', 'Invalid staged AI crawler policy payload.' );
			}

			$live_old   = AI_Crawler_Governance::get_policy();
			$logged_old = json_decode( $old_value, true );
			if ( is_array( $logged_old ) && ! $this->normalized_arrays_equal( $live_old, $logged_old ) ) {
				return new WP_Error(
					'mcp_stale_snapshot',
					'AI crawler policy changed after this item was staged. Re-run manage_ai_crawlers to generate a fresh proposal.'
				);
			}

			$latest_old = (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! AI_Crawler_Governance::save_policy( $new_policy ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to save AI crawler governance policy.' );
			}

			return $latest_old;
		}

		// schema:override
		$new_overrides = json_decode( $new_value, true );
		if ( ! is_array( $new_overrides ) ) {
			return new WP_Error( 'mcp_invalid_schema_payload', 'Invalid staged schema override payload.' );
		}

		$live_old   = Schema_Runtime::get_overrides( $post_id );
		$logged_old = json_decode( $old_value, true );
		if ( is_array( $logged_old ) && ! $this->normalized_arrays_equal( $live_old, $logged_old ) ) {
			return new WP_Error(
				'mcp_stale_snapshot',
				'Schema overrides changed after this item was staged. Re-run the tool to generate a fresh proposal.'
			);
		}

		$latest_old = (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( ! Schema_Runtime::save_overrides( $post_id, $new_overrides ) ) {
			return new WP_Error( 'mcp_apply_failed', 'Failed to save schema overrides.' );
		}

		return $latest_old;
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'site:llms_txt' === $field_key ) {
			$live_llms = trim( (string) get_option( Llms_Runtime::OPTION_KEY, '' ) );
			if ( ! $force && $live_llms !== trim( $new_value ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live llms.txt differs from logged applied state. Pass force=true or review before reverting.'
				);
			}

			$old_llms = trim( $old_value );
			if ( '' === $old_llms ) {
				delete_option( Llms_Runtime::OPTION_KEY );
				return true;
			}
			if ( $live_llms === $old_llms ) {
				return true;
			}
			return false !== update_option( Llms_Runtime::OPTION_KEY, $old_llms, false );
		}

		if ( 'site:crawler_policy' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			if ( ! $force && is_array( $logged_new ) ) {
				$live = AI_Crawler_Governance::get_policy();
				if ( ! $this->normalized_arrays_equal( $live, $logged_new ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live AI crawler policy differs from logged applied state. Pass force=true or review before reverting.'
					);
				}
			}

			$old_policy = json_decode( $old_value, true );
			if ( ! is_array( $old_policy ) ) {
				$old_policy = AI_Crawler_Governance::empty_policy();
			}
			return AI_Crawler_Governance::save_policy( $old_policy );
		}

		// schema:override
		$logged_new = json_decode( $new_value, true );
		if ( ! $force && is_array( $logged_new ) ) {
			$live = Schema_Runtime::get_overrides( $post_id );
			if ( ! $this->normalized_arrays_equal( $live, $logged_new ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
				);
			}
		}

		$old_overrides = json_decode( $old_value, true );
		return is_array( $old_overrides ) && Schema_Runtime::save_overrides( $post_id, $old_overrides );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن برای site:llms_txt و schema:override.
	 *
	 * @return array{verified: bool, status: string, field_key: string}
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		if ( 'site:llms_txt' === $field_key ) {
			$live = trim( (string) get_option( Llms_Runtime::OPTION_KEY, '' ) );
			$ok   = $live === trim( $expected_new_value );
			return [
				'verified'  => $ok,
				'status'    => $ok ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'site:crawler_policy' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			if ( ! is_array( $expected ) ) {
				return [ 'verified' => false, 'status' => 'unverifiable', 'field_key' => $field_key ];
			}
			$live = AI_Crawler_Governance::get_policy();
			$ok   = $this->normalized_arrays_equal( $live, $expected );
			return [
				'verified'  => $ok,
				'status'    => $ok ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		$expected = json_decode( $expected_new_value, true );
		if ( ! is_array( $expected ) ) {
			return [ 'verified' => false, 'status' => 'unverifiable', 'field_key' => $field_key ];
		}
		$live = Schema_Runtime::get_overrides( $post_id );
		$ok   = $this->normalized_arrays_equal( $live, $expected );
		return [
			'verified'  => $ok,
			'status'    => $ok ? 'verified' : 'mismatch',
			'field_key' => $field_key,
		];
	}

	private function normalized_arrays_equal( array $a, array $b ): bool {
		$this->ksort_recursive( $a );
		$this->ksort_recursive( $b );
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	private function ksort_recursive( array &$arr ): void {
		foreach ( $arr as &$v ) {
			if ( is_array( $v ) ) {
				$this->ksort_recursive( $v );
			}
		}
		unset( $v );
		ksort( $arr );
	}
}
