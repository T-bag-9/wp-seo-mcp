<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BYOK_Provider_Manager {

	/** @var array<string, SEO_Data_Provider_Interface> */
	private array $providers = [];

	public function register_provider( SEO_Data_Provider_Interface $provider ): void {
		$this->providers[ $provider->get_provider_id() ] = $provider;
	}

	public function get_provider( string $provider_id ): ?SEO_Data_Provider_Interface {
		return $this->providers[ sanitize_key( $provider_id ) ] ?? null;
	}

	public function get_active_provider( ?string $preferred_id = null ): ?SEO_Data_Provider_Interface {
		if ( null !== $preferred_id && '' !== $preferred_id ) {
			$p = $this->get_provider( $preferred_id );
			if ( null !== $p && $this->is_provider_active( $p ) ) {
				return $p;
			}
		}

		foreach ( $this->providers as $p ) {
			if ( $this->is_provider_active( $p ) ) {
				return $p;
			}
		}

		return null;
	}

	public function get_provider_for_capability( string $capability, ?string $preferred_id = null ): ?SEO_Data_Provider_Interface {
		$cap = sanitize_key( $capability );
		if ( '' === $cap ) {
			return $this->get_active_provider( $preferred_id );
		}

		if ( null !== $preferred_id && '' !== $preferred_id ) {
			$p = $this->get_provider( $preferred_id );
			if ( null !== $p && $this->is_provider_active( $p ) && $this->provider_supports( $p, $cap ) ) {
				return $p;
			}
		}

		foreach ( $this->providers as $p ) {
			if ( $this->is_provider_active( $p ) && $this->provider_supports( $p, $cap ) ) {
				return $p;
			}
		}

		return null;
	}

	public function has_active_provider(): bool {
		return null !== $this->get_active_provider();
	}

	/**
	 * Non-sensitive status summary for all registered BYOK providers.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_all_statuses(): array {
		$statuses = [];
		foreach ( $this->providers as $id => $p ) {
			$caps = method_exists( $p, 'get_capabilities' ) ? (array) $p->get_capabilities() : [];
			if ( method_exists( $p, 'get_status' ) ) {
				$st                 = $p->get_status();
				$st['capabilities'] = $st['capabilities'] ?? $caps;
				$statuses[ $id ]    = $st;
			} else {
				$statuses[ $id ] = [
					'provider_id'  => $p->get_provider_id(),
					'display_name' => $p->get_display_name(),
					'configured'   => $p->is_configured(),
					'enabled'      => $p->is_configured(),
					'capabilities' => $caps,
				];
			}
		}
		return $statuses;
	}

	private function provider_supports( SEO_Data_Provider_Interface $provider, string $capability ): bool {
		if ( ! method_exists( $provider, 'get_capabilities' ) ) {
			return false;
		}
		return in_array( $capability, (array) $provider->get_capabilities(), true );
	}

	private function is_provider_active( SEO_Data_Provider_Interface $provider ): bool {
		if ( ! $provider->is_configured() ) {
			return false;
		}
		if ( method_exists( $provider, 'is_enabled' ) ) {
			return (bool) $provider->is_enabled();
		}
		return true;
	}
}
