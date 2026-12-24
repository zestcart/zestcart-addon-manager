<?php
/**
 * ZestCart → Plugins and ZestCart → Themes: our catalog, the store's licence, and
 * signature-checked installs and updates. Moved out of ZestCart itself so ZestCart can be listed
 * on WordPress.org, whose plugins may not install code from other servers.
 *
 * @package ZC_Addon_Manager
 */

declare( strict_types = 1 );

namespace ZC_Addon_Manager;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the zestcart.io API (docs/catalog-api.md), served by the Software licensing add-on. Nothing is installed or updated
 * unless the downloaded zip has the size and SHA-256 the catalog promised and an
 * Ed25519 signature that verifies with the public key below. WordPress's own update
 * screens and auto-updates go through the same check (upgrader_pre_download).
 */
final class Market {

	public const API        = 'https://zestcart.io/wp-json/zestcart-licensing/v1';
	public const PUBLIC_KEY = 'BK0ox8CxYcXJRQ4KihTU+61NCDfx+JGSPszRTTE+y4g='; // zestcart.io package-signing public key.
	public const CACHE      = 'zestcart_market_catalog';
	public const LICENCE    = 'zestcart_market_licence'; // Before 1.1: one key. Moved into LICENCES.
	public const LICENCES   = 'zestcart_market_licences';
	public const CONNECTION = 'zestcart_market_connection';
	public const HOOK       = 'zestcart_market_check';
	private const PACKAGE   = 'zestcart-market://catalog/'; // + slug.zip: a path keeps tools that parse package URLs happy.

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'site_transient_update_plugins', array( self::class, 'plugin_updates' ) );
		add_filter( 'site_transient_update_themes', array( self::class, 'theme_updates' ) );
		add_filter( 'upgrader_pre_download', array( self::class, 'pre_download' ), 10, 3 );
		add_action( self::HOOK, array( self::class, 'daily' ) );
		add_action( 'admin_init', array( self::class, 'returned' ) );
		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
				}
			}
		);
	}

	/**
	 * Stops the schedule (plugin deactivated).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * API base (a test site points ZESTCART_CATALOG_URL at a local zestcart.io).
	 */
	public static function api(): string {
		return rtrim( defined( 'ZESTCART_CATALOG_URL' ) ? (string) ZESTCART_CATALOG_URL : self::API, '/' );
	}

	/**
	 * Raw public key for signatures.
	 */
	private static function public_key(): string {
		return (string) base64_decode( defined( 'ZESTCART_CATALOG_KEY' ) ? (string) ZESTCART_CATALOG_KEY : self::PUBLIC_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the signing public key.
	}

	/**
	 * The store's address, as licences see it.
	 */
	public static function site(): string {
		return home_url( '/' );
	}

	/**
	 * Calls the API. Returns [status, body] or WP_Error when it can't be reached.
	 *
	 * @param string               $method GET or POST.
	 * @param string               $path   Path under the API.
	 * @param array<string, mixed> $body   JSON body (POST).
	 * @return array{0: int, 1: array<string, mixed>}|WP_Error
	 */
	private static function call( string $method, string $path, array $body = array() ) {
		$args = array(
			'method'     => $method,
			'timeout'    => 15,
			'user-agent' => 'ZestCart/' . ZESTCART_VERSION . '; ' . home_url( '/' ),
			'headers'    => array( 'Accept' => 'application/json' ),
		);
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body );
		}
		$res = wp_remote_request( self::api() . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'zestcart_market_offline', __( 'Couldn’t reach zestcart.io. Check the site’s internet connection and try again.', 'zestcart-addon-manager' ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return array( (int) wp_remote_retrieve_response_code( $res ), is_array( $data ) ? $data : array() );
	}

	// ---- Catalog ----

	/**
	 * Every item for this ZestCart (cached 12 hours).
	 *
	 * @param bool $refresh Ask zestcart.io now.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function catalog( bool $refresh = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = self::call( 'GET', '/catalog?zestcart=' . rawurlencode( ZESTCART_VERSION ) );
		if ( is_wp_error( $res ) ) {
			return is_array( $cached ) ? $cached : $res;
		}
		if ( 200 !== $res[0] || ! isset( $res[1]['items'] ) || ! is_array( $res[1]['items'] ) ) {
			return is_array( $cached ) ? $cached : new WP_Error( 'zestcart_market_error', (string) ( $res[1]['message'] ?? __( 'The catalog isn’t available right now.', 'zestcart-addon-manager' ) ) );
		}
		$items = array_values(
			array_filter(
				$res[1]['items'],
				static fn( $i ) => is_array( $i ) && preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', (string) ( $i['slug'] ?? '' ) ) && in_array( $i['type'] ?? '', array( 'plugin', 'theme' ), true )
			)
		);
		set_site_transient( self::CACHE, $items, 12 * HOUR_IN_SECONDS );
		return $items;
	}

	/**
	 * One catalog item.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public static function item( string $slug ): ?array {
		$items = self::catalog();
		if ( is_wp_error( $items ) ) {
			return null;
		}
		foreach ( $items as $i ) {
			if ( $i['slug'] === $slug ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * The installed plugin file for a slug ("slug/main.php"), or null.
	 *
	 * @param string $slug Slug.
	 */
	public static function plugin_file( string $slug ): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found = get_plugins( '/' . $slug );
		return $found ? $slug . '/' . (string) array_key_first( $found ) : null;
	}

	/**
	 * Catalog items with what this site has: installed version, active, update, can it run.
	 *
	 * @param string $type plugin or theme.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function listing( string $type ) {
		$items = self::catalog();
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$licences = self::licences();
		$out      = array();
		foreach ( $items as $i ) {
			if ( $i['type'] !== $type ) {
				continue;
			}
			$installed = null;
			$active    = false;
			if ( 'plugin' === $type ) {
				$file = self::plugin_file( $i['slug'] );
				if ( $file ) {
					$installed = (string) ( get_plugins( '/' . $i['slug'] )[ basename( $file ) ]['Version'] ?? '' );
					$active    = is_plugin_active( $file );
				}
			} else {
				$theme = wp_get_theme( $i['slug'] );
				if ( $theme->exists() ) {
					$installed = (string) $theme->get( 'Version' );
					$active    = get_stylesheet() === $i['slug'];
				}
			}
			$requires = (array) ( $i['requires'] ?? array() );
			$problem  = '';
			if ( ! empty( $requires['php'] ) && version_compare( PHP_VERSION, (string) $requires['php'], '<' ) ) {
				/* translators: %s: version. */
				$problem = sprintf( __( 'Needs PHP %s or newer.', 'zestcart-addon-manager' ), $requires['php'] );
			} elseif ( ! empty( $requires['wp'] ) && version_compare( (string) get_bloginfo( 'version' ), (string) $requires['wp'], '<' ) ) {
				/* translators: %s: version. */
				$problem = sprintf( __( 'Needs WordPress %s or newer.', 'zestcart-addon-manager' ), $requires['wp'] );
			}
			$out[] = array_merge(
				$i,
				array(
					'installed' => $installed,
					'active'    => $active,
					'update'    => null !== $installed && '' !== $installed && version_compare( (string) $i['version'], $installed, '>' ),
					'problem'   => $problem,
					'locked'    => ! self::unlocked( $i, $licences ),
				)
			);
		}
		return $out;
	}

	/**
	 * Whether this site may install an item: free items with a public package, or a valid
	 * key that unlocks it (any key unlocks the free ones; "all" keys unlock everything).
	 *
	 * @param array<string, mixed>             $item     Catalog item.
	 * @param array<int, array<string, mixed>> $licences Stored licences.
	 */
	public static function unlocked( array $item, array $licences ): bool {
		if ( 'free' === $item['tier'] && '' !== (string) ( $item['package']['url'] ?? '' ) ) {
			return true;
		}
		return null !== self::key_for( $item, $licences );
	}

	/**
	 * The key to use for an item: a working one that unlocks it, the one made for it first.
	 *
	 * @param array<string, mixed>                  $item     Catalog item.
	 * @param array<int, array<string, mixed>>|null $licences Stored licences (null: read them).
	 */
	public static function key_for( array $item, ?array $licences = null ): ?string {
		$best = null;
		foreach ( $licences ?? self::licences() as $l ) {
			if ( ! $l['valid'] ) {
				continue;
			}
			$score = in_array( $item['slug'], $l['items'], true ) ? 3 : ( 'all' === $l['access'] ? 2 : ( 'free' === $item['tier'] ? 1 : 0 ) );
			if ( $score > 0 && ( null === $best || $score > $best[0] ) ) {
				$best = array( $score, $l['key'] );
			}
		}
		return $best[1] ?? null;
	}

	// ---- Licences (several: one per add-on bought, or one Pro for everything) ----

	/**
	 * A key's id for the screen (the key itself is only ever shown masked).
	 *
	 * @param string $key Key.
	 */
	public static function key_id( string $key ): string {
		return substr( hash( 'sha256', $key ), 0, 12 );
	}

	/**
	 * Every stored licence. A site that kept one key before (zestcart_market_licence) has it moved over.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function licences(): array {
		$all = get_option( self::LICENCES, null );
		if ( null === $all ) {
			$old = get_option( self::LICENCE, array() );
			$all = is_array( $old ) && ! empty( $old['key'] ) ? array( $old ) : array();
			update_option( self::LICENCES, $all, false );
			delete_option( self::LICENCE );
		}
		$out = array();
		foreach ( is_array( $all ) ? $all : array() as $l ) {
			if ( is_array( $l ) && ! empty( $l['key'] ) ) {
				$out[] = self::shape( $l );
			}
		}
		return $out;
	}

	/**
	 * One licence, normalised.
	 *
	 * @param array<string, mixed> $l Stored row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $l ): array {
		return array(
			'id'         => self::key_id( (string) $l['key'] ),
			'key'        => (string) $l['key'],
			'name'       => (string) ( $l['name'] ?? '' ),
			'valid'      => ! empty( $l['valid'] ),
			'status'     => (string) ( $l['status'] ?? '' ),
			'plan'       => (string) ( $l['plan'] ?? '' ),
			'expires_at' => $l['expires_at'] ?? null,
			'sites'      => $l['sites'] ?? null,
			'access'     => (string) ( $l['access'] ?? 'all' ),
			'items'      => array_values( array_filter( (array) ( $l['items'] ?? array() ), 'is_string' ) ),
			'message'    => (string) ( $l['message'] ?? '' ),
			'checked_at' => $l['checked_at'] ?? null,
		);
	}

	/**
	 * Adds or replaces a licence answer.
	 *
	 * @param string               $key  Key.
	 * @param array<string, mixed> $body API answer.
	 */
	private static function store( string $key, array $body ): void {
		$row = array(
			'key'        => $key,
			'name'       => (string) ( $body['name'] ?? '' ),
			'valid'      => ! empty( $body['valid'] ),
			'status'     => (string) ( $body['status'] ?? '' ),
			'plan'       => (string) ( $body['plan'] ?? '' ),
			'expires_at' => $body['expires_at'] ?? null,
			'sites'      => $body['sites'] ?? null,
			// What the key unlocks: "all" items, or the free ones plus `items` (slugs).
			'access'     => in_array( $body['access'] ?? '', array( 'all', 'free' ), true ) ? $body['access'] : 'all',
			'items'      => array_values( array_filter( (array) ( $body['items'] ?? array() ), 'is_string' ) ),
			'message'    => (string) ( $body['message'] ?? '' ),
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		$all = array();
		$put = false;
		foreach ( self::licences() as $l ) {
			if ( $l['key'] === $key ) {
				$l   = array_merge( $l, '' === $row['name'] ? array_diff_key( $row, array( 'name' => 1 ) ) : $row );
				$put = true;
			}
			$all[] = $l;
		}
		if ( ! $put ) {
			$all[] = $row;
		}
		update_option( self::LICENCES, array_map( static fn( $l ) => array_diff_key( $l, array( 'id' => 1 ) ), $all ), false );
	}

	/**
	 * Activates a key on this site and keeps it with the others.
	 *
	 * @param string $key  Licence key.
	 * @param string $name What it's for, when known (from the account).
	 * @return array<string, mixed>|WP_Error The stored licence.
	 */
	public static function activate( string $key, string $name = '' ) {
		$key = trim( $key );
		if ( preg_match( '/^zc(-[a-z0-9]{4}){4}$/i', $key ) ) {
			$key = strtoupper( $key );
		}
		if ( ! preg_match( '/^ZC(-[A-Z0-9]{4}){4}$/', $key ) ) {
			return new WP_Error( 'zestcart_market_key', __( 'A licence key looks like ZC-XXXX-XXXX-XXXX-XXXX. Find yours in your zestcart.io account, under Licences.', 'zestcart-addon-manager' ), array( 'status' => 422 ) );
		}
		$res = self::call(
			'POST',
			'/licence/activate',
			array(
				'key'  => $key,
				'site' => self::site(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res[0] ) {
			return new WP_Error( 'zestcart_market_' . (string) ( $res[1]['error'] ?? 'refused' ), (string) ( $res[1]['message'] ?? __( 'zestcart.io didn’t accept this key.', 'zestcart-addon-manager' ) ), array( 'status' => 422 ) );
		}
		self::store( $key, array( 'name' => $name ) + $res[1] );
		foreach ( self::licences() as $l ) {
			if ( $l['key'] === $key ) {
				return $l;
			}
		}
		return new WP_Error( 'zestcart_market_key', __( 'The key couldn’t be saved.', 'zestcart-addon-manager' ) );
	}

	/**
	 * Re-checks every stored key (daily, and from the screen).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function check(): array {
		foreach ( self::licences() as $l ) {
			$res = self::call(
				'POST',
				'/licence/check',
				array(
					'key'  => $l['key'],
					'site' => self::site(),
				)
			);
			if ( is_wp_error( $res ) ) {
				continue; // Offline: keep what we knew.
			}
			self::store(
				$l['key'],
				200 === $res[0] ? $res[1] : array(
					'valid'   => false,
					'status'  => (string) ( $res[1]['status'] ?? $res[1]['error'] ?? 'inactive' ),
					'message' => (string) ( $res[1]['message'] ?? '' ),
					'access'  => $l['access'],
					'items'   => $l['items'],
				)
			);
		}
		return self::licences();
	}

	/**
	 * Frees this site's slot for one key and forgets it.
	 *
	 * @param string $id Key id (key_id()).
	 */
	public static function deactivate( string $id ): bool {
		$keep  = array();
		$found = false;
		foreach ( self::licences() as $l ) {
			if ( $l['id'] === $id ) {
				$found = true;
				self::call(
					'POST',
					'/licence/deactivate',
					array(
						'key'  => $l['key'],
						'site' => self::site(),
					)
				);
				continue;
			}
			$keep[] = array_diff_key( $l, array( 'id' => 1 ) );
		}
		update_option( self::LICENCES, $keep, false );
		return $found;
	}

	// ---- Connect your account ----

	/**
	 * The address of zestcart.io itself (the API's site).
	 */
	public static function store_url(): string {
		return (string) preg_replace( '#/wp-json/.*$#', '', self::api() );
	}

	/**
	 * The account this site is connected to, or null.
	 *
	 * @return array{token: string, email: string}|null
	 */
	public static function connection(): ?array {
		$c = get_option( self::CONNECTION );
		return is_array( $c ) && ! empty( $c['token'] ) ? array(
			'token' => (string) $c['token'],
			'email' => (string) ( $c['email'] ?? '' ),
		) : null;
	}

	/**
	 * Where to send the browser to approve this site at zestcart.io.
	 *
	 * @param string $back Admin page to come back to.
	 */
	public static function connect_url( string $back ): string {
		$state = wp_generate_password( 32, false );
		set_transient( 'zestcart_market_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		return add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'zcl_connect' => '1',
					'site'        => self::site(),
					'return'      => $back,
					'state'       => $state,
					'name'        => get_bloginfo( 'name' ),
				)
			),
			self::store_url() . '/'
		);
	}

	/**
	 * Back from zestcart.io on the Plugins or Themes page: swap the code for a token, then add the
	 * account's keys. Runs before the page draws.
	 */
	public static function returned(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state is checked against the one this user was given.
		$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
		if ( ! isset( $_GET['zcl_state'] ) || ! in_array( $page, array( 'zestcart-plugins', 'zestcart-themes' ), true ) || ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		$in = wp_unslash( $_GET );
		// phpcs:enable
		$slot  = 'zestcart_market_state_' . get_current_user_id();
		$state = get_transient( $slot );
		delete_transient( $slot );
		$back = admin_url( 'admin.php?page=' . $page );
		if ( ! is_string( $state ) || ! hash_equals( $state, (string) $in['zcl_state'] ) ) {
			$note = array( 'error', __( 'That connection didn’t start on this site. Click Connect again.', 'zestcart-addon-manager' ) );
		} elseif ( ! empty( $in['zcl_error'] ) || empty( $in['zcl_code'] ) ) {
			$note = array( 'error', __( 'The connection was cancelled.', 'zestcart-addon-manager' ) );
		} else {
			$done = self::connect( (string) $in['zcl_code'] );
			$note = is_wp_error( $done ) ? array( 'error', $done->get_error_message() ) : array( 'success', self::sync_message( $done ) );
		}
		set_transient( 'zestcart_market_note_' . get_current_user_id(), $note, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Swaps an approval code for this site's token and adds the account's keys.
	 *
	 * @param string $code Code from zestcart.io.
	 * @return array{added: array<int, string>, full: array<int, string>}|WP_Error
	 */
	public static function connect( string $code ) {
		$res = self::call(
			'POST',
			'/connect/token',
			array(
				'code' => $code,
				'site' => self::site(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res[0] || empty( $res[1]['token'] ) ) {
			return new WP_Error( 'zestcart_market_connect', (string) ( $res[1]['message'] ?? __( 'zestcart.io didn’t confirm the connection. Click Connect again.', 'zestcart-addon-manager' ) ) );
		}
		update_option(
			self::CONNECTION,
			array(
				'token' => (string) $res[1]['token'],
				'email' => sanitize_email( (string) ( $res[1]['email'] ?? '' ) ),
			),
			false
		);
		return self::sync();
	}

	/**
	 * Adds the connected account's working keys that this site can use: ones already on it, or
	 * with a free site slot. Keys whose slots are all taken elsewhere are reported, not added.
	 *
	 * @return array{added: array<int, string>, full: array<int, string>}|WP_Error
	 */
	public static function sync() {
		$c = self::connection();
		if ( ! $c ) {
			return new WP_Error( 'zestcart_market_connect', __( 'Connect your zestcart.io account first.', 'zestcart-addon-manager' ), array( 'status' => 409 ) );
		}
		$res = self::call(
			'POST',
			'/account/licences',
			array(
				'token' => $c['token'],
				'site'  => self::site(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 401 === $res[0] ) {
			delete_option( self::CONNECTION );
			return new WP_Error( 'zestcart_market_connect', __( 'This site isn’t connected to your zestcart.io account any more. Connect it again.', 'zestcart-addon-manager' ), array( 'status' => 409 ) );
		}
		if ( 200 !== $res[0] ) {
			return new WP_Error( 'zestcart_market_connect', (string) ( $res[1]['message'] ?? __( 'zestcart.io didn’t answer. Try again in a minute.', 'zestcart-addon-manager' ) ), array( 'status' => 502 ) );
		}
		if ( empty( $res[1]['licences'] ) && ! empty( $res[1]['message'] ) ) {
			return new WP_Error( 'zestcart_market_connect', (string) $res[1]['message'], array( 'status' => 409 ) ); // E.g. the email isn't confirmed yet.
		}
		$have = array_column( self::licences(), 'key' );
		$out  = array(
			'added' => array(),
			'full'  => array(),
		);
		foreach ( (array) ( $res[1]['licences'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) || empty( $l['key'] ) || empty( $l['valid'] ) || in_array( $l['key'], $have, true ) ) {
				continue;
			}
			$name = (string) ( $l['name'] ?? '' );
			$max  = (int) ( $l['sites']['max'] ?? 0 );
			if ( empty( $l['here'] ) && $max > 0 && (int) ( $l['sites']['used'] ?? 0 ) >= $max ) {
				$out['full'][] = $name;
				continue;
			}
			$done = self::activate( (string) $l['key'], $name );
			if ( is_wp_error( $done ) ) {
				$out['full'][] = $name;
			} else {
				$out['added'][] = $name;
			}
		}
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		return $out;
	}

	/**
	 * What a sync did, for people.
	 *
	 * @param array{added: array<int, string>, full: array<int, string>} $done Result.
	 */
	public static function sync_message( array $done ): string {
		$msg = $done['added']
			/* translators: %s: names of the licences. */
			? sprintf( __( 'Connected. Added your licences: %s.', 'zestcart-addon-manager' ), implode( ', ', $done['added'] ) )
			: __( 'Connected. Your licences on this site are up to date.', 'zestcart-addon-manager' );
		if ( $done['full'] ) {
			/* translators: %s: names of the licences. */
			$msg .= ' ' . sprintf( __( 'Already used on all their sites: %s. Free a site in your zestcart.io account, then click Check for new.', 'zestcart-addon-manager' ), implode( ', ', $done['full'] ) );
		}
		return $msg;
	}

	/**
	 * Disconnects the account (keys already added stay).
	 */
	public static function disconnect(): void {
		$c = self::connection();
		if ( $c ) {
			self::call(
				'POST',
				'/connect/revoke',
				array(
					'token' => $c['token'],
					'site'  => self::site(),
				)
			);
		}
		delete_option( self::CONNECTION );
	}

	/**
	 * Daily: refresh the catalog, pick up keys bought since, re-check every key.
	 */
	public static function daily(): void {
		self::catalog( true );
		if ( self::connection() ) {
			self::sync();
		}
		self::check();
	}

	// ---- Downloads ----

	/**
	 * Where to get an item's package now: the catalog for free items, /download for paid.
	 *
	 * @param array<string, mixed> $item Catalog item.
	 * @return array{url: string, sha256: string, size: int, signature: string, version: string}|WP_Error
	 */
	private static function package( array $item ) {
		if ( 'free' === $item['tier'] && '' !== (string) ( $item['package']['url'] ?? '' ) ) {
			$p = (array) ( $item['package'] ?? array() );
			return array(
				'url'       => (string) ( $p['url'] ?? '' ),
				'sha256'    => (string) ( $p['sha256'] ?? '' ),
				'size'      => (int) ( $p['size'] ?? 0 ),
				'signature' => (string) ( $p['signature'] ?? '' ),
				'version'   => (string) $item['version'],
			);
		}
		$key = self::key_for( $item );
		if ( null === $key ) {
			$working = array_filter( self::licences(), static fn( $l ) => $l['valid'] );
			if ( $working && 'paid' === $item['tier'] ) {
				return new WP_Error( 'zestcart_market_not_covered', __( 'Your licences don’t include this one. Buy it on zestcart.io, or upgrade to Pro, then click Check for new.', 'zestcart-addon-manager' ), array( 'status' => 402 ) );
			}
			return new WP_Error(
				'zestcart_market_licence',
				'free' === $item['tier']
					? __( 'Add-ons and themes install with a zestcart.io licence key. A free account gives you one: connect your account or add the key at the top of this screen.', 'zestcart-addon-manager' )
					: __( 'Paid plugins and themes need a zestcart.io licence. Connect your account or add your key at the top of this screen.', 'zestcart-addon-manager' ),
				array( 'status' => 402 )
			);
		}
		$res = self::call(
			'POST',
			'/download',
			array(
				'slug' => $item['slug'],
				'key'  => $key,
				'site' => self::site(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res[0] ) {
			return new WP_Error( 'zestcart_market_download', (string) ( $res[1]['message'] ?? __( 'zestcart.io refused the download.', 'zestcart-addon-manager' ) ), array( 'status' => 402 ) );
		}
		return array(
			'url'       => (string) ( $res[1]['url'] ?? '' ),
			'sha256'    => (string) ( $res[1]['sha256'] ?? '' ),
			'size'      => (int) ( $res[1]['size'] ?? 0 ),
			'signature' => (string) ( $res[1]['signature'] ?? '' ),
			'version'   => (string) ( $res[1]['version'] ?? $item['version'] ),
		);
	}

	/**
	 * Downloads a package and proves it's ours: size, SHA-256 and signature.
	 * Returns the local file (the caller installs it and deletes it).
	 *
	 * @param array<string, mixed> $item Catalog item.
	 * @return string|WP_Error
	 */
	public static function fetch_verified( array $item ) {
		$p = self::package( $item );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! preg_match( '#^https?://#', $p['url'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $p['sha256'] ) ) {
			return new WP_Error( 'zestcart_market_package', __( 'The catalog entry for this package is incomplete.', 'zestcart-addon-manager' ) );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $p['url'], 120 );
		if ( is_wp_error( $file ) ) {
			/* translators: %s: error. */
			return new WP_Error( 'zestcart_market_download', sprintf( __( 'The download failed: %s', 'zestcart-addon-manager' ), $file->get_error_message() ) );
		}
		$ok = self::verify( $file, (string) $item['type'], (string) $item['slug'], $p['version'], $p['sha256'], $p['size'], $p['signature'] );
		if ( is_wp_error( $ok ) ) {
			wp_delete_file( $file );
			return $ok;
		}
		return $file;
	}

	/**
	 * The checks every package passes before it's installed.
	 *
	 * @param string $file      Local zip.
	 * @param string $type      plugin or theme.
	 * @param string $slug      Slug.
	 * @param string $version   Version.
	 * @param string $sha256    Expected hash.
	 * @param int    $size      Expected size (0 = unknown).
	 * @param string $signature Base64 Ed25519 signature.
	 * @return true|WP_Error
	 */
	public static function verify( string $file, string $type, string $slug, string $version, string $sha256, int $size, string $signature ) {
		if ( $size > 0 && filesize( $file ) !== $size ) {
			return new WP_Error( 'zestcart_market_verify', __( 'The download is incomplete or changed. Nothing was installed.', 'zestcart-addon-manager' ) );
		}
		if ( ! hash_equals( $sha256, (string) hash_file( 'sha256', $file ) ) ) {
			return new WP_Error( 'zestcart_market_verify', __( 'The download doesn’t match the catalog. Nothing was installed.', 'zestcart-addon-manager' ) );
		}
		$sig = base64_decode( $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a package signature.
		$key = self::public_key();
		if ( false === $sig || strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES || strlen( $key ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
			|| ! sodium_crypto_sign_verify_detached( $sig, "zestcart-package:v1:{$type}:{$slug}:{$version}:{$sha256}", $key ) ) {
			return new WP_Error( 'zestcart_market_verify', __( 'This package isn’t signed by zestcart.io. Nothing was installed.', 'zestcart-addon-manager' ) );
		}
		return true;
	}

	// ---- Install, update, activate, remove ----

	/**
	 * Installs (or updates, with $overwrite) an item from a verified package.
	 *
	 * @param string $slug      Slug.
	 * @param bool   $overwrite Replace the installed copy (update).
	 * @return true|WP_Error
	 */
	public static function install( string $slug, bool $overwrite = false ) {
		if ( ! wp_is_file_mod_allowed( 'zestcart_market' ) ) {
			return new WP_Error( 'zestcart_market_locked', __( 'This site doesn’t allow installing plugins or themes (DISALLOW_FILE_MODS).', 'zestcart-addon-manager' ), array( 'status' => 403 ) );
		}
		$item = self::item( $slug );
		if ( ! $item ) {
			return new WP_Error( 'zestcart_not_found', __( 'That plugin or theme isn’t in the catalog.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
		}
		$file = self::fetch_verified( $item );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = 'theme' === $item['type'] ? new \Theme_Upgrader( $skin ) : new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $file, array( 'overwrite_package' => $overwrite ) );
		wp_delete_file( $file );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			$errors = $skin->get_errors();
			return new WP_Error( 'zestcart_market_install', $errors->has_errors() ? $errors->get_error_message() : __( 'WordPress couldn’t install it (is it already installed?).', 'zestcart-addon-manager' ), array( 'status' => 409 ) );
		}
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		return true;
	}

	/**
	 * Activates an installed item (themes: switches to it).
	 *
	 * @param string $slug Slug.
	 * @return true|WP_Error
	 */
	public static function activate_item( string $slug ) {
		$item = self::item( $slug );
		if ( $item && 'theme' === $item['type'] ) {
			if ( ! wp_get_theme( $slug )->exists() ) {
				return new WP_Error( 'zestcart_not_found', __( 'Install it first.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
			}
			switch_theme( $slug );
			return true;
		}
		$file = self::plugin_file( $slug );
		if ( ! $file ) {
			return new WP_Error( 'zestcart_not_found', __( 'Install it first.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
		}
		$done = activate_plugin( $file );
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Deactivates a plugin.
	 *
	 * @param string $slug Slug.
	 * @return true|WP_Error
	 */
	public static function deactivate_item( string $slug ) {
		$file = self::plugin_file( $slug );
		if ( ! $file ) {
			return new WP_Error( 'zestcart_not_found', __( 'It isn’t installed.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
		}
		deactivate_plugins( $file );
		return true;
	}

	/**
	 * Removes an inactive item.
	 *
	 * @param string $slug Slug.
	 * @return true|WP_Error
	 */
	public static function delete_item( string $slug ) {
		if ( ! wp_is_file_mod_allowed( 'zestcart_market' ) ) {
			return new WP_Error( 'zestcart_market_locked', __( 'This site doesn’t allow removing plugins or themes.', 'zestcart-addon-manager' ), array( 'status' => 403 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$item = self::item( $slug );
		if ( $item && 'theme' === $item['type'] ) {
			if ( get_stylesheet() === $slug || get_template() === $slug ) {
				return new WP_Error( 'zestcart_market_active', __( 'Switch to another theme before removing this one.', 'zestcart-addon-manager' ), array( 'status' => 409 ) );
			}
			$done = delete_theme( $slug );
			return is_wp_error( $done ) ? $done : true;
		}
		$file = self::plugin_file( $slug );
		if ( ! $file ) {
			return new WP_Error( 'zestcart_not_found', __( 'It isn’t installed.', 'zestcart-addon-manager' ), array( 'status' => 404 ) );
		}
		if ( is_plugin_active( $file ) ) {
			return new WP_Error( 'zestcart_market_active', __( 'Deactivate it before removing it.', 'zestcart-addon-manager' ), array( 'status' => 409 ) );
		}
		$done = delete_plugins( array( $file ) );
		return is_wp_error( $done ) ? $done : true;
	}

	// ---- WordPress updates (Dashboard → Updates, auto-updates) ----

	/**
	 * Adds our plugin updates to WordPress's list.
	 *
	 * @param mixed $transient update_plugins.
	 * @return mixed
	 */
	public static function plugin_updates( $transient ) {
		return self::updates( $transient, 'plugin' );
	}

	/**
	 * Adds our theme updates to WordPress's list.
	 *
	 * @param mixed $transient update_themes.
	 * @return mixed
	 */
	public static function theme_updates( $transient ) {
		return self::updates( $transient, 'theme' );
	}

	/**
	 * Shared by both: items with a newer version, with a package URL only we can fetch.
	 *
	 * @param mixed  $transient Transient.
	 * @param string $type      plugin or theme.
	 * @return mixed
	 */
	private static function updates( $transient, string $type ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$items = get_site_transient( self::CACHE ); // Never call out from here.
		if ( ! is_array( $items ) ) {
			return $transient;
		}
		foreach ( $items as $i ) {
			if ( $i['type'] !== $type ) {
				continue;
			}
			if ( 'plugin' === $type ) {
				$file = self::plugin_file( $i['slug'] );
				if ( ! $file ) {
					continue;
				}
				$have = (string) ( get_plugins( '/' . $i['slug'] )[ basename( $file ) ]['Version'] ?? '' );
				if ( '' !== $have && version_compare( (string) $i['version'], $have, '>' ) ) {
					$transient->response[ $file ] = (object) array(
						'slug'        => $i['slug'],
						'plugin'      => $file,
						'new_version' => $i['version'],
						'package'     => self::PACKAGE . $i['slug'] . '.zip',
						'url'         => admin_url( 'admin.php?page=zestcart-plugins' ),
					);
				}
			} else {
				$theme = wp_get_theme( $i['slug'] );
				if ( $theme->exists() && version_compare( (string) $i['version'], (string) $theme->get( 'Version' ), '>' ) ) {
					$transient->response[ $i['slug'] ] = array(
						'theme'       => $i['slug'],
						'new_version' => $i['version'],
						'package'     => self::PACKAGE . $i['slug'] . '.zip',
						'url'         => admin_url( 'admin.php?page=zestcart-themes' ),
					);
				}
			}
		}
		return $transient;
	}

	/**
	 * WordPress is about to download one of our packages: do it ourselves, with the checks.
	 *
	 * @param mixed $reply    false to let WordPress download.
	 * @param mixed $package  Package URL.
	 * @param mixed $upgrader Upgrader.
	 * @return mixed Local file, WP_Error, or $reply untouched.
	 */
	public static function pre_download( $reply, $package, $upgrader ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_string( $package ) || 0 !== strpos( $package, self::PACKAGE ) ) {
			return $reply;
		}
		$item = self::item( basename( substr( $package, strlen( self::PACKAGE ) ), '.zip' ) );
		return $item ? self::fetch_verified( $item ) : new WP_Error( 'zestcart_not_found', __( 'That plugin or theme isn’t in the catalog any more.', 'zestcart-addon-manager' ) );
	}
}
