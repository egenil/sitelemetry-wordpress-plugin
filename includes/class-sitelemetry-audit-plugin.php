<?php
/**
 * Plugin bootstrap.
 *
 * @package Sitelemetry_Audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the runner, cron, admin pages, dashboard widget and verification file together.
 */
class Sitelemetry_Audit_Plugin {

	/**
	 * Network activation and deactivation empty the in-memory object cache after
	 * this many sites (see on_each_site()).
	 */
	const SITES_PER_CACHE_FLUSH = 50;

	/**
	 * Singleton.
	 *
	 * @var Sitelemetry_Audit_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Runner.
	 *
	 * @var Sitelemetry_Audit_Runner
	 */
	public $runner;

	/**
	 * Cron.
	 *
	 * @var Sitelemetry_Audit_Cron
	 */
	public $cron;

	/**
	 * Admin.
	 *
	 * @var Sitelemetry_Audit_Admin
	 */
	public $admin;

	/**
	 * Dashboard widget.
	 *
	 * @var Sitelemetry_Audit_Dashboard
	 */
	public $dashboard;

	/**
	 * Verification file.
	 *
	 * @var Sitelemetry_Audit_Verification
	 */
	public $verification;

	/**
	 * Returns the instance, creating it on first use.
	 *
	 * @return Sitelemetry_Audit_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function __construct() {
		$this->runner       = new Sitelemetry_Audit_Runner();
		$this->cron         = new Sitelemetry_Audit_Cron( $this->runner );
		$this->admin        = new Sitelemetry_Audit_Admin( $this->runner );
		$this->dashboard    = new Sitelemetry_Audit_Dashboard( $this->admin );
		$this->verification = new Sitelemetry_Audit_Verification();

		$this->cron->register();
		$this->verification->register();
		if ( is_admin() ) {
			$this->admin->register();
			$this->dashboard->register();
		}
	}

	/**
	 * Activation: schedule the weekly audit when it was enabled before, and the
	 * renewal of a verification the plugin knows about, including one that
	 * expired while the plugin was inactive. Network Activate does this on every
	 * site of the network.
	 *
	 * @param bool $network_wide Whether the plugin is activated for the whole network (passed by WordPress).
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		self::on_each_site( $network_wide, array( __CLASS__, 'activate_site' ), false );
	}

	/**
	 * Deactivation: remove the cron events and forget a running job. Settings and
	 * results stay until uninstall; activate() schedules the renewal again.
	 * Network Deactivate does this on every site of the network where the plugin
	 * does not stay active: WordPress removes only the network-wide activation,
	 * so a site that also activated the plugin itself keeps running it, and keeps
	 * its events and its running job.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network (passed by WordPress).
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		self::on_each_site( $network_wide, array( __CLASS__, 'deactivate_site' ), true );
	}

	/**
	 * Activation work of the current site.
	 *
	 * @return void
	 */
	public static function activate_site() {
		Sitelemetry_Audit_Cron::sync_weekly_schedule();
		Sitelemetry_Audit_Verification::schedule_known_renewal();
	}

	/**
	 * Deactivation work of the current site.
	 *
	 * @return void
	 */
	public static function deactivate_site() {
		Sitelemetry_Audit_Cron::clear_all();
		Sitelemetry_Audit_Runner::clear_job();
		delete_transient( Sitelemetry_Audit_Settings::LOCK_TRANSIENT );
	}

	/**
	 * Runs the per-site work of an activation or deactivation: for a network-wide
	 * (de)activation on every site of the current network, otherwise on the
	 * current site. Only the current network: a network activation belongs to one
	 * network (active_sitewide_plugins), so the sites of the other networks of a
	 * multi-network install keep their own state (uninstall.php, which removes the
	 * plugin for all of them, walks every network).
	 *
	 * Every site keeps its own settings, results, job and cron events, and
	 * nothing of one site is cached in memory, so each site's work reads that
	 * site's own options inside switch_to_blog(). With $skip_active_sites a site
	 * whose own active_plugins list has the plugin is left as it is: a network
	 * deactivation keeps that list, so the plugin keeps running there. A
	 * deactivation on one site always does the work: WordPress removes the
	 * plugin from that site's list only after the deactivation hook.
	 *
	 * Other code can remove both activations of the current site at once:
	 * deactivate_plugins( $plugin ) with $network_wide left at null, on a plugin
	 * that is active network-wide and on the current site, passes true to the
	 * deactivation hook and saves the current site's list without the plugin
	 * only after the hook, so the loop leaves that site as it is. The work is
	 * then done on that site when its list loses the plugin later in the
	 * request (see when_own_activation_removed()); Network Deactivate never
	 * changes that list.
	 *
	 * Each switch_to_blog() loads that site's autoloaded options into the
	 * in-memory object cache, which keeps them for the rest of the request, so on
	 * a large network the cache is emptied after every SITES_PER_CACHE_FLUSH
	 * sites, back on the site the loop started from.
	 *
	 * @param bool     $network_wide      Whether the whole network is concerned.
	 * @param callable $callback          Per-site work.
	 * @param bool     $skip_active_sites Whether to leave the sites where the plugin is active by their own activation.
	 * @return void
	 */
	private static function on_each_site( $network_wide, $callback, $skip_active_sites ) {
		if ( ! $network_wide || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			call_user_func( $callback );
			return;
		}
		$plugin   = plugin_basename( SITELEMETRY_AUDIT_FILE );
		$start    = get_current_blog_id();
		$site_ids = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 0,
				'network_id' => get_current_network_id(),
			)
		);

		$done = 0;
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			if ( ! $skip_active_sites || ! in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) ) {
				call_user_func( $callback );
			} elseif ( (int) $site_id === $start ) {
				self::when_own_activation_removed( $plugin, $start, $callback );
			}
			restore_current_blog();
			++$done;
			if ( 0 === $done % self::SITES_PER_CACHE_FLUSH ) {
				self::flush_runtime_cache();
			}
		}
	}

	/**
	 * Runs the per-site work on site $site_id once, when an update of that site's
	 * own active_plugins list removes the plugin later in this request (the list
	 * update that follows the deactivation hook in deactivate_plugins()).
	 *
	 * @param string   $plugin   Plugin basename.
	 * @param int      $site_id  Site ID.
	 * @param callable $callback Per-site work.
	 * @return void
	 */
	private static function when_own_activation_removed( $plugin, $site_id, $callback ) {
		$listener = static function ( $old_value, $value ) use ( $plugin, $site_id, $callback, &$listener ) {
			if ( get_current_blog_id() !== $site_id || ! in_array( $plugin, (array) $old_value, true ) || in_array( $plugin, (array) $value, true ) ) {
				return;
			}
			remove_action( 'update_option_active_plugins', $listener );
			call_user_func( $callback );
		};
		add_action( 'update_option_active_plugins', $listener, 10, 2 );
	}

	/**
	 * Empties the in-memory part of the object cache when the cache supports it
	 * (WordPress 6.1 and later; a persistent object cache keeps what it stored).
	 *
	 * @return void
	 */
	private static function flush_runtime_cache() {
		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
