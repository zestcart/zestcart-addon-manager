<?php
/**
 * Admin REST for the Plugins and Themes screens, on ZestCart's own namespace (zestcart/v1/market).
 *
 * @package ZC_Addon_Manager
 */

declare( strict_types = 1 );

namespace ZC_Addon_Manager;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * GET    /market/{plugins|themes}          catalog with this site's state + licence
 * POST   /market/refresh                   fetch the catalog now
 * PUT    /market/licence { key }           add a key (activates it on this site)
 * DELETE /market/licence/{id}              remove one (frees the site slot)
 * POST   /market/connect { back }          where to approve this site at zestcart.io
 * POST   /market/sync                      add keys bought since from the connected account
 * DELETE /market/connection                disconnect the account (keys stay)
 * POST   /market/{slug}/{install|update|activate|deactivate|delete}
 */
final class Rest {

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$ns  = SettingsController::NAMESPACE;
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY ) && ( current_user_can( 'install_plugins' ) || current_user_can( 'install_themes' ) );
		register_rest_route(
			$ns,
			'/market/(?P<type>plugins|themes)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'listing' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => function () {
					$items = Market::catalog( true );
					if ( Market::connection() ) {
						Market::sync(); // Keys bought since.
					}
					Market::check();
					return is_wp_error( $items ) ? $this->err( $items, 502 ) : new WP_REST_Response( array( 'count' => count( $items ) ) );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/licence',
			array(
				'methods'             => 'PUT',
				'callback'            => function ( WP_REST_Request $r ) {
					$l = Market::activate( (string) $r['key'] );
					return is_wp_error( $l ) ? $this->err( $l, 422 ) : new WP_REST_Response( $this->state() + array( 'added' => $this->mask( $l ) ) );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/licence/(?P<id>[a-f0-9]{12})',
			array(
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $r ) {
					return Market::deactivate( (string) $r['id'] )
						? new WP_REST_Response( $this->state() )
						: new WP_Error( 'zestcart_not_found', __( 'That key isn’t on this site.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/connect',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) {
					$page = 'themes' === $r['screen'] ? 'zestcart-themes' : 'zestcart-plugins';
					return new WP_REST_Response( array( 'url' => Market::connect_url( admin_url( 'admin.php?page=' . $page ) ) ) );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/sync',
			array(
				'methods'             => 'POST',
				'callback'            => function () {
					$done = Market::sync();
					return is_wp_error( $done ) ? $this->err( $done, 409 ) : new WP_REST_Response( $this->state() + array( 'message' => Market::sync_message( $done ) ) );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/connection',
			array(
				'methods'             => 'DELETE',
				'callback'            => function () {
					Market::disconnect();
					return new WP_REST_Response( $this->state() );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/market/(?P<slug>[a-z0-9-]+)/(?P<action>install|update|activate|deactivate|delete)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'act' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Catalog for one screen.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function listing( WP_REST_Request $r ) {
		$items = Market::listing( 'themes' === $r['type'] ? 'theme' : 'plugin' );
		if ( is_wp_error( $items ) ) {
			return $this->err( $items, 502 );
		}
		$slot = 'zestcart_market_note_' . get_current_user_id();
		$note = get_transient( $slot );
		delete_transient( $slot );
		return new WP_REST_Response(
			$this->state() + array(
				'items'      => $items,
				'note'       => is_array( $note ) ? array(
					'tone'    => (string) $note[0],
					'message' => (string) $note[1],
				) : null,
				'can_modify' => wp_is_file_mod_allowed( 'zestcart_market' ),
				'hire_url'   => 'https://zestcart.io/support/',
				'account'    => 'https://zestcart.io/my-account/?section=licences',
			)
		);
	}

	/**
	 * Install, update, activate, deactivate or delete, each with WordPress's own capability.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function act( WP_REST_Request $r ) {
		$slug   = (string) $r['slug'];
		$item   = Market::item( $slug );
		$theme  = $item && 'theme' === $item['type'];
		$action = (string) $r['action'];
		$cap    = array(
			'install'    => $theme ? 'install_themes' : 'install_plugins',
			'update'     => $theme ? 'update_themes' : 'update_plugins',
			'activate'   => $theme ? 'switch_themes' : 'activate_plugins',
			'deactivate' => 'activate_plugins',
			'delete'     => $theme ? 'delete_themes' : 'delete_plugins',
		)[ $action ];
		if ( ! current_user_can( $cap ) ) {
			return new WP_Error( 'zestcart_forbidden', __( 'Your account can’t do that.', 'zestcart-addon-manager' ), array( 'status' => 403 ) );
		}
		switch ( $action ) {
			case 'install':
				$done = Market::install( $slug );
				break;
			case 'update':
				$done = Market::install( $slug, true );
				break;
			case 'activate':
				$done = Market::activate_item( $slug );
				break;
			case 'deactivate':
				$done = Market::deactivate_item( $slug );
				break;
			default:
				$done = Market::delete_item( $slug );
		}
		if ( is_wp_error( $done ) ) {
			return $this->err( $done, 422 );
		}
		foreach ( (array) Market::listing( $theme ? 'theme' : 'plugin' ) as $row ) {
			if ( is_array( $row ) && $row['slug'] === $slug ) {
				return new WP_REST_Response( $row );
			}
		}
		return new WP_REST_Response( array( 'slug' => $slug ) );
	}

	/**
	 * Licences (keys masked) and the account connection, for the browser.
	 *
	 * @return array{licences: array<int, array<string, mixed>>, connection: array{email: string}|null}
	 */
	private function state(): array {
		$c = Market::connection();
		return array(
			'licences'   => array_map( array( $this, 'mask' ), Market::licences() ),
			'connection' => $c ? array( 'email' => $c['email'] ) : null,
		);
	}

	/**
	 * One licence with its key masked.
	 *
	 * @param array<string, mixed> $l Licence.
	 * @return array<string, mixed>
	 */
	private function mask( array $l ): array {
		$l['key'] = substr( $l['key'], 0, 8 ) . '••••-••••-' . substr( $l['key'], -4 );
		return $l;
	}

	/**
	 * WP_Error with a status.
	 *
	 * @param WP_Error $e      Error.
	 * @param int      $status Default status.
	 */
	private function err( WP_Error $e, int $status ): WP_Error {
		$data = $e->get_error_data();
		return new WP_Error( $e->get_error_code(), $e->get_error_message(), array( 'status' => is_array( $data ) && isset( $data['status'] ) ? $data['status'] : $status ) );
	}
}
