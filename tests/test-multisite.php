<?php
/**
 * Multisite tests: activation and deactivation on every site of a network (sites
 * that keep their own activation, both activations of the current site removed
 * at once, other networks, large networks), uninstall,
 * the settings page restoring a missing weekly event, a subdirectory subsite
 * whose host root another site answers, and the panel message for a token that
 * is not served on a network.
 *
 * @package Sitelemetry_Audit
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/view-stubs.php';
require_once SITELEMETRY_AUDIT_DIR . 'includes/class-sitelemetry-audit-admin.php';
require_once SITELEMETRY_AUDIT_DIR . 'includes/class-sitelemetry-audit-plugin.php';

/**
 * Sitelemetry_Audit_Plugin::activate()/deactivate(), Sitelemetry_Audit_Verification::root_site()
 * and what the panel, the handlers and the calls to action make of it.
 */
class Sitelemetry_Audit_Multisite_Test extends TestCase {

	const TOKEN = 'sitelemetry-Ab3_-9xYz0123456789ABCDEFGHIJKLM';

	/**
	 * The "Verify this site" panel of site 1, where the plugin is network-active.
	 */
	const ROOT_PANEL = 'https://example.org/wp-admin/options-general.php?page=sitelemetry-audit#sitelemetry-audit-verify';

	/**
	 * A multisite network seen by a network administrator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		sitelemetry_test_reset();
		$GLOBALS['sitelemetry_test_multisite'] = true;
		$GLOBALS['sitelemetry_test_caps']      = array( 'manage_options', 'manage_network_options' );
	}

	/**
	 * A subdirectory network: the main site at the root of example.org, site 2 at
	 * example.org/site2/ and site 3 on its own (mapped) domain. Every site gets
	 * $options.
	 *
	 * @param array $options Options of every site.
	 * @return void
	 */
	private function network( array $options = array() ) {
		sitelemetry_test_add_site( 1, 'https://example.org', $options );
		sitelemetry_test_add_site( 2, 'https://example.org/site2', $options );
		sitelemetry_test_add_site( 3, 'https://site3.example.net', $options );
	}

	/**
	 * Settings with the test key and the weekly audit on or off.
	 *
	 * @param bool $weekly Weekly audit.
	 * @return array
	 */
	private static function settings( $weekly ) {
		return array(
			Sitelemetry_Audit_Settings::OPTION => array(
				'api_key'        => Sitelemetry_Test_Mock_Service::API_KEY,
				'weekly_enabled' => $weekly,
			),
		);
	}

	/**
	 * The plugin is active for the whole network.
	 *
	 * @return void
	 */
	private static function network_activate() {
		$GLOBALS['sitelemetry_test_site_options']['active_sitewide_plugins'] = array( 'sitelemetry-audit/sitelemetry-audit.php' => time() );
	}

	/**
	 * Gives the current site everything a deactivation removes: the three cron
	 * events, a running job and the step lock.
	 *
	 * @return void
	 */
	private function busy_site() {
		Sitelemetry_Audit_Cron::sync_weekly_schedule();
		Sitelemetry_Audit_Cron::schedule_poll( 60 );
		Sitelemetry_Audit_Verification::schedule_renewal( time() + 3600 );
		Sitelemetry_Audit_Runner::save_job( Sitelemetry_Audit_Runner::new_job( 'security', home_url( '/' ), 'manual', time() ) );
		set_transient( Sitelemetry_Audit_Settings::LOCK_TRANSIENT, 1, 60 );
		$this->assertCount( 3, $GLOBALS['sitelemetry_test_cron'] );
	}

	/**
	 * busy_site() on each of the sites $ids.
	 *
	 * @param int[] $ids Site IDs.
	 * @return void
	 */
	private function busy_sites( array $ids ) {
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$this->busy_site();
			restore_current_blog();
		}
	}

	/**
	 * Asserts that a deactivation cleaned site $id (or did not) and kept its settings.
	 *
	 * @param int  $id      Site ID.
	 * @param bool $cleaned Whether the site was cleaned.
	 * @return void
	 */
	private function assert_cleaned( $id, $cleaned ) {
		$options = sitelemetry_test_site_store( $id, 'options' );
		$this->assertSame( $cleaned ? 0 : 3, count( sitelemetry_test_site_store( $id, 'cron' ) ), 'cron events of site ' . $id );
		$this->assertSame( ! $cleaned, array_key_exists( Sitelemetry_Audit_Runner::JOB_OPTION, $options ), 'job of site ' . $id );
		$this->assertSame( ! $cleaned, array_key_exists( Sitelemetry_Audit_Settings::LOCK_TRANSIENT, sitelemetry_test_site_store( $id, 'transients' ) ), 'lock of site ' . $id );
		$this->assertArrayHasKey( Sitelemetry_Audit_Settings::OPTION, $options, 'settings stay on site ' . $id );
	}

	/**
	 * Renders a view; any notice fails the test.
	 *
	 * @param string $file View file.
	 * @param array  $view View data.
	 * @return string
	 */
	private function render( $file, array $view ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			function ( $severity, $message, $filename, $line ) {
				throw new ErrorException( $message, 0, $severity, $filename, $line );
			}
		);
		ob_start();
		try {
			require SITELEMETRY_AUDIT_DIR . 'admin/views/' . $file;
		} finally {
			$html = ob_get_clean();
			restore_error_handler();
		}
		return $html;
	}

	/**
	 * The settings tab of the current site as the admin builds it.
	 *
	 * @return string
	 */
	private function settings_page() {
		$settings = Sitelemetry_Audit_Settings::get();
		return $this->render(
			'settings.php',
			array(
				'settings'     => $settings,
				'has_key'      => '' !== $settings['api_key'],
				'masked_key'   => Sitelemetry_Audit_Settings::mask_key( $settings['api_key'] ),
				'kinds'        => array( 'security' => 'Security (included in Free)' ),
				'weekly_next'  => false,
				'job'          => null,
				'run_action'   => admin_url( 'admin-post.php' ),
				'results_url'  => Sitelemetry_Audit_Admin::results_url(),
				'app_url'      => Sitelemetry_Audit_Links::app_url(),
				'sign_in_url'  => Sitelemetry_Audit_Links::sign_in_url(),
				'api_key_url'  => Sitelemetry_Audit_Links::api_key_url(),
				'pricing_url'  => Sitelemetry_Audit_Links::pricing_url(),
				'option_name'  => Sitelemetry_Audit_Settings::OPTION,
				'option_group' => Sitelemetry_Audit_Settings::OPTION_GROUP,
				'verification' => Sitelemetry_Audit_Admin::verification_view( $settings ),
			)
		);
	}

	/**
	 * The results tab of the current site for a model.
	 *
	 * @param array $model Model.
	 * @return string
	 */
	private function results_page( array $model ) {
		$view = array(
			'kind'           => $model['kind'],
			'results'        => array(),
			'model'          => $model,
			'job'            => null,
			'progress'       => Sitelemetry_Audit_Runner::progress( null, time(), 1200 ),
			'plan_box'       => Sitelemetry_Audit_Links::plan_box( $model, null ),
			'settings'       => Sitelemetry_Audit_Settings::get(),
			'has_key'        => true,
			'run_action'     => admin_url( 'admin-post.php' ),
			'poll_url'       => wp_nonce_url( admin_url( 'admin-post.php?action=sitelemetry_audit_poll' ), 'sitelemetry_audit_poll' ),
			'cancel_url'     => wp_nonce_url( admin_url( 'admin-post.php?action=sitelemetry_audit_cancel' ), 'sitelemetry_audit_cancel' ),
			'settings_url'   => Sitelemetry_Audit_Admin::page_url(),
			'results_url'    => Sitelemetry_Audit_Admin::results_url( $model['kind'] ),
			'severities'     => Sitelemetry_Audit_Labels::severity_labels(),
			'reason_lead'    => Sitelemetry_Audit_Labels::reason_lead( $model ),
			'status_heading' => Sitelemetry_Audit_Labels::status_heading( $model ),
		);
		return $this->render( 'results.php', array_merge( $view, Sitelemetry_Audit_Admin::result_sections( $model ) ) );
	}

	/**
	 * The dashboard widget of the current site for a model.
	 *
	 * @param array $model Model.
	 * @return string
	 */
	private function widget( array $model ) {
		return $this->render(
			'dashboard-widget.php',
			array(
				'model'            => $model,
				'job'              => null,
				'has_key'          => true,
				'results_url'      => Sitelemetry_Audit_Admin::results_url( $model['kind'] ),
				'settings_url'     => Sitelemetry_Audit_Admin::page_url(),
				'severities'       => Sitelemetry_Audit_Labels::severity_labels(),
				'status_heading'   => Sitelemetry_Audit_Labels::status_heading( $model ),
				'verification'     => Sitelemetry_Audit_Verification::call_to_action( $model ),
				'verification_url' => Sitelemetry_Audit_Admin::verification_url(),
				'app_url'          => Sitelemetry_Audit_Links::verified_domains_url(),
			)
		);
	}

	/**
	 * A result of the current site that needs verification.
	 *
	 * @param string $reason Reason.
	 * @return array
	 */
	private static function gated_model( $reason ) {
		$model                = Sitelemetry_Audit_Outcome::empty_model( 'security', home_url( '/' ) );
		$model['status']      = 'verification_required';
		$model['reason']      = $reason;
		$model['finished_at'] = 1700000300;
		$model['origin']      = 'scheduled';
		return $model;
	}

	/**
	 * Every request that leaves the site, recorded; the service is not reachable.
	 *
	 * @return array Recorded URLs (by reference through the returned ArrayObject).
	 */
	private static function record_requests() {
		$log                              = new ArrayObject();
		$GLOBALS['sitelemetry_test_http'] = function ( $method, $url ) use ( $log ) {
			$log[] = $method . ' ' . $url;
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		};
		return $log;
	}

	/**
	 * Runs an admin-post handler and returns how it ended.
	 *
	 * @param callable $handler Handler.
	 * @return Sitelemetry_Test_Exit|null
	 */
	private static function run_handler( $handler ) {
		try {
			call_user_func( $handler );
		} catch ( Sitelemetry_Test_Exit $exit ) {
			return $exit;
		}
		return null;
	}

	/**
	 * The plugin is active on site $id by that site's own activation (its
	 * active_plugins list), which WordPress keeps when it deactivates the plugin
	 * for the whole network.
	 *
	 * @param int $id Site ID.
	 * @return void
	 */
	private static function activate_on_site( $id ) {
		switch_to_blog( $id );
		update_option( 'active_plugins', array( 'hello-dolly/hello.php', 'sitelemetry-audit/sitelemetry-audit.php' ) );
		restore_current_blog();
	}

	/**
	 * Network Deactivate removes the cron events, the running job and the step
	 * lock on every site of the network, not only on the main site; settings
	 * stay. A site where the plugin stays active because it was also activated
	 * on that site (the main site included) keeps them, and so does a site of
	 * another network. Deactivating the plugin on one site, and a network-wide
	 * call on a single site, clean the current site only, as before.
	 *
	 * @return void
	 */
	public function test_network_deactivation_cleans_every_site() {
		$this->network( self::settings( true ) );
		sitelemetry_test_add_site( 4, 'https://net2.example.com', self::settings( true ), 2 );
		self::activate_on_site( 3 );
		foreach ( array( 1, 2, 3, 4 ) as $id ) {
			switch_to_blog( $id );
			$this->busy_site();
			restore_current_blog();
		}

		// Deactivated on site 2 alone: WordPress runs the hook while the site's list
		// still has the plugin and removes it afterwards.
		self::activate_on_site( 2 );
		switch_to_blog( 2 );
		Sitelemetry_Audit_Plugin::deactivate( false );
		update_option( 'active_plugins', array( 'hello-dolly/hello.php' ) );
		restore_current_blog();
		$this->assert_cleaned( 2, true );
		$this->assert_cleaned( 1, false );
		$this->assert_cleaned( 3, false );

		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_blog_stack'], 'every switch_to_blog() is restored' );
		$this->assert_cleaned( 1, true );
		$this->assert_cleaned( 2, true );
		$this->assert_cleaned( 3, false ); // Still active there.
		$this->assert_cleaned( 4, false ); // Another network.

		// The main site with its own activation keeps its events as well.
		self::activate_on_site( 1 );
		foreach ( array( 1, 2 ) as $id ) {
			switch_to_blog( $id );
			$this->busy_site();
			restore_current_blog();
		}
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assert_cleaned( 1, false );
		$this->assert_cleaned( 2, true );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_cache_flushes'], 'no cache flush on a small network' );

		// Single site: the flag changes nothing.
		$GLOBALS['sitelemetry_test_multisite'] = false;
		$this->busy_site();
		switch_to_blog( 3 );
		$this->busy_site();
		restore_current_blog();
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assert_cleaned( 1, true );
		$this->assert_cleaned( 3, false );
	}

	/**
	 * Other code can remove both activations of the current site at once with
	 * deactivate_plugins( $plugin ), $network_wide left at null, while the plugin
	 * is active network-wide and on the current site: WordPress passes true to
	 * the deactivation hook while the site's own list still has the plugin and
	 * saves the list without it afterwards. The current site is cleaned when
	 * that list is saved, so it is still cleaned on this path, as with 0.1.3;
	 * the other sites that keep their own activation keep running. Network
	 * Deactivate alone keeps the list, so the site keeps its events, also when
	 * its list changes for another plugin or another site's list loses the
	 * plugin.
	 *
	 * @return void
	 */
	public function test_removing_both_activations_cleans_the_current_site() {
		$this->network( self::settings( true ) );
		self::network_activate();
		self::activate_on_site( 1 );
		self::activate_on_site( 2 );
		$this->busy_sites( array( 1, 2, 3 ) );

		// Network Deactivate (deactivate_plugins( $plugin, false, true )), then
		// another plugin deactivated on the main site and the plugin deactivated
		// on site 2 alone.
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assert_cleaned( 1, false );
		$this->assert_cleaned( 2, false );
		$this->assert_cleaned( 3, true );
		update_option( 'active_plugins', array( 'sitelemetry-audit/sitelemetry-audit.php' ) );
		switch_to_blog( 2 );
		Sitelemetry_Audit_Plugin::deactivate( false );
		update_option( 'active_plugins', array( 'hello-dolly/hello.php' ) );
		restore_current_blog();
		$this->assert_cleaned( 1, false );
		$this->assert_cleaned( 2, true );
		$this->assertCount( 1, $GLOBALS['sitelemetry_test_hooks']['update_option_active_plugins'], 'still waiting for the main site\'s list' );

		// A new request: deactivate_plugins( $plugin ) on the main site.
		$GLOBALS['sitelemetry_test_hooks'] = array();
		self::activate_on_site( 1 );
		self::activate_on_site( 2 );
		$this->busy_sites( array( 1, 2, 3 ) );
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assert_cleaned( 1, false );
		update_option( 'active_plugins', array( 'hello-dolly/hello.php' ) );
		$this->assert_cleaned( 1, true );
		$this->assert_cleaned( 2, false ); // Its own activation stays.
		$this->assert_cleaned( 3, true );
		$this->assertSame( array(), array_values( $GLOBALS['sitelemetry_test_hooks']['update_option_active_plugins'] ), 'nothing stays hooked' );

		// The same on site 2 (code running there, or inside switch_to_blog( 2 )).
		$GLOBALS['sitelemetry_test_hooks'] = array();
		self::activate_on_site( 1 );
		$this->busy_sites( array( 1, 2, 3 ) );
		switch_to_blog( 2 );
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assertSame( 2, get_current_blog_id() );
		$this->assert_cleaned( 2, false );
		update_option( 'active_plugins', array( 'hello-dolly/hello.php' ) );
		restore_current_blog();
		$this->assert_cleaned( 1, false );
		$this->assert_cleaned( 2, true );
		$this->assert_cleaned( 3, true );
	}

	/**
	 * Network Activate schedules the weekly audit on every site of the network
	 * where it is on, and the renewal every site knows is due (a site with its
	 * own domain that a network administrator verified with one click); a
	 * subdirectory subsite never renews by itself, and a site of another network
	 * is not touched. Activation on one site schedules that site only.
	 *
	 * @return void
	 */
	public function test_network_activation_schedules_every_site() {
		$this->network( self::settings( true ) );
		sitelemetry_test_add_site( 4, 'https://net2.example.com', self::settings( true ), 2 );
		update_option( Sitelemetry_Audit_Settings::OPTION, self::settings( false )[ Sitelemetry_Audit_Settings::OPTION ] );
		$expires = time() + 10 * 86400;
		foreach ( array( 2 => 'example.org', 3 => 'site3.example.net' ) as $id => $host ) {
			switch_to_blog( $id );
			update_option(
				Sitelemetry_Audit_Verification::OPTION,
				array(
					'token'      => self::TOKEN,
					'host'       => $host,
					'saved_at'   => time() - 86400,
					'authorized' => true,
					'source'     => 'api',
				)
			);
			update_option(
				Sitelemetry_Audit_Verification::API_OPTION,
				array(
					'host'        => $host,
					'key'         => Sitelemetry_Audit_Verification_Api::from_settings()->fingerprint(),
					'status'      => 'verified',
					'expires_at'  => $expires,
					'verified_at' => $expires - 30 * 86400,
					'checked_at'  => time() - 86400,
				)
			);
			restore_current_blog();
		}

		// Activated on site 3 alone: only site 3.
		switch_to_blog( 3 );
		Sitelemetry_Audit_Plugin::activate( false );
		restore_current_blog();
		$this->assertSame( array(), sitelemetry_test_site_store( 2, 'cron' ) );
		$this->assertCount( 2, sitelemetry_test_site_store( 3, 'cron' ) );

		Sitelemetry_Audit_Plugin::deactivate( true );
		Sitelemetry_Audit_Plugin::activate( true );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_blog_stack'] );
		$this->assertSame( array(), sitelemetry_test_site_store( 1, 'cron' ), 'the weekly audit is off on the main site' );
		$this->assertSame( array( Sitelemetry_Audit_Cron::WEEKLY_HOOK ), array_keys( sitelemetry_test_site_store( 2, 'cron' ) ), 'a subdirectory subsite never renews by itself' );
		$cron = sitelemetry_test_site_store( 3, 'cron' );
		$this->assertArrayHasKey( Sitelemetry_Audit_Cron::WEEKLY_HOOK, $cron );
		$this->assertSame( $expires + Sitelemetry_Audit_Verification::RENEW_AFTER_EXPIRY, $cron[ Sitelemetry_Audit_Verification::RENEW_HOOK ] );
		$this->assertSame( array(), sitelemetry_test_site_store( 4, 'cron' ), 'a site of another network' );

		// The settings page of site 2 shows the next run.
		switch_to_blog( 2 );
		$this->assertNotSame( false, Sitelemetry_Audit_Cron::next_weekly() );
		restore_current_blog();
	}

	/**
	 * On a large network, activation and deactivation empty WordPress's
	 * in-memory object cache after every 50 sites, back on the site they started
	 * from, so the options every switch_to_blog() loads do not pile up for the
	 * rest of the request. Every site is still handled; when the cache cannot
	 * flush its in-memory part (WordPress 6.0, or such a persistent object
	 * cache), nothing is flushed.
	 *
	 * @return void
	 */
	public function test_large_network_flushes_the_runtime_cache() {
		for ( $id = 1; $id <= 120; $id++ ) {
			sitelemetry_test_add_site( $id, 'https://site' . $id . '.example.org', self::settings( true ) );
		}

		Sitelemetry_Audit_Plugin::activate( true );
		$this->assertSame( array( 1, 1 ), $GLOBALS['sitelemetry_test_cache_flushes'], 'after 50 and 100 sites, on the site the loop started from' );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_blog_stack'] );
		for ( $id = 1; $id <= 120; $id++ ) {
			$this->assertSame( array( Sitelemetry_Audit_Cron::WEEKLY_HOOK ), array_keys( sitelemetry_test_site_store( $id, 'cron' ) ), 'site ' . $id );
		}

		$GLOBALS['sitelemetry_test_cache_flushes'] = array();
		$GLOBALS['sitelemetry_test_cache_runtime'] = false;
		Sitelemetry_Audit_Plugin::deactivate( true );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_cache_flushes'], 'not supported: no flush' );
		for ( $id = 1; $id <= 120; $id++ ) {
			$this->assertSame( array(), sitelemetry_test_site_store( $id, 'cron' ), 'site ' . $id );
		}
	}

	/**
	 * Uninstall removes the plugin's data on every site of every network (its
	 * files are gone for all of them), the per-site user options included, and
	 * empties the in-memory cache after every 50 sites as well.
	 *
	 * @return void
	 */
	public function test_uninstall_cleans_every_site_of_every_network() {
		$plugin_options = array(
			Sitelemetry_Audit_Settings::OPTION,
			Sitelemetry_Audit_Results::OPTION,
			Sitelemetry_Audit_Runner::JOB_OPTION,
			Sitelemetry_Audit_Verification::OPTION,
			Sitelemetry_Audit_Verification::API_OPTION,
		);
		for ( $id = 1; $id <= 52; $id++ ) {
			sitelemetry_test_add_site( $id, 'https://site' . $id . '.example.org', self::settings( true ), $id > 50 ? 2 : 1 );
			switch_to_blog( $id );
			$this->busy_site();
			update_option( Sitelemetry_Audit_Results::OPTION, array( 'security' => array() ) );
			update_option( Sitelemetry_Audit_Verification::OPTION, array( 'token' => self::TOKEN ) );
			update_option( Sitelemetry_Audit_Verification::API_OPTION, array( 'host' => 'site' . $id . '.example.org' ) );
			update_option( 'blogname', 'Site ' . $id );
			set_transient( Sitelemetry_Audit_Settings::PLANS_TRANSIENT, array(), 60 );
			set_transient( Sitelemetry_Audit_Verification::PROBE_TRANSIENT, array(), 60 );
			restore_current_blog();
		}
		$this->assertSame( $plugin_options, array_values( array_intersect( $plugin_options, array_keys( sitelemetry_test_site_store( 52, 'options' ) ) ) ) );

		$GLOBALS['wpdb'] = new class() {
			/**
			 * Table prefix of the current site.
			 *
			 * @return string
			 */
			public function get_blog_prefix() {
				return 1 === get_current_blog_id() ? 'wp_' : 'wp_' . get_current_blog_id() . '_';
			}
		};
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'sitelemetry-audit/sitelemetry-audit.php' );
		}
		try {
			include SITELEMETRY_AUDIT_DIR . 'uninstall.php';
		} finally {
			unset( $GLOBALS['wpdb'] );
		}

		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['sitelemetry_test_blog_stack'] );
		$this->assertSame( array( 1 ), $GLOBALS['sitelemetry_test_cache_flushes'], 'after 50 sites' );
		for ( $id = 1; $id <= 52; $id++ ) {
			$options = sitelemetry_test_site_store( $id, 'options' );
			$this->assertSame( array(), array_intersect( $plugin_options, array_keys( $options ) ), 'options of site ' . $id );
			$this->assertSame( 'Site ' . $id, $options['blogname'], 'other options of site ' . $id . ' stay' );
			$this->assertSame( array(), sitelemetry_test_site_store( $id, 'transients' ), 'transients of site ' . $id );
			$this->assertSame( array(), sitelemetry_test_site_store( $id, 'cron' ), 'cron events of site ' . $id );
		}
		$this->assertContains( array( 'user', 'wp_sitelemetry_audit_dismissed_notice', true ), $GLOBALS['sitelemetry_test_deleted_meta'] );
		$this->assertContains( array( 'user', 'wp_52_sitelemetry_audit_dismissed_renewal', true ), $GLOBALS['sitelemetry_test_deleted_meta'] );
		$this->assertCount( 2 * 52, $GLOBALS['sitelemetry_test_deleted_meta'] );
	}

	/**
	 * Inside a switch_to_blog() loop every site reads its own settings, key,
	 * address and verification state: nothing of one site is kept in memory.
	 *
	 * @return void
	 */
	public function test_each_site_reads_its_own_state() {
		$this->network();
		$keys = array(
			1 => 'sl_key_one_1111111',
			2 => 'sl_key_two_2222222',
			3 => 'sl_key_three_33333',
		);
		foreach ( $keys as $id => $key ) {
			switch_to_blog( $id );
			update_option( Sitelemetry_Audit_Settings::OPTION, array( 'api_key' => $key ) );
			update_option( Sitelemetry_Audit_Verification::API_OPTION, array( 'host' => 'host-' . $id ) );
			restore_current_blog();
		}
		$seen = array();
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $id ) {
			switch_to_blog( $id );
			$seen[ $id ] = array(
				Sitelemetry_Audit_Settings::api_key(),
				Sitelemetry_Audit_Settings::get()['target'],
				Sitelemetry_Audit_Verification::api_state()['host'],
				Sitelemetry_Audit_Verification::root_answered_by_other_site(),
			);
			restore_current_blog();
		}
		$this->assertSame(
			array(
				1 => array( $keys[1], 'https://example.org/', 'host-1', false ),
				2 => array( $keys[2], 'https://example.org/site2/', 'host-2', true ),
				3 => array( $keys[3], 'https://site3.example.net/', 'host-3', false ),
			),
			$seen
		);
	}

	/**
	 * Opening the settings page restores a weekly event that is missing while
	 * the weekly audit is on (saving unchanged settings fires no hook), so "Next
	 * run" is shown again; an existing event is kept.
	 *
	 * @return void
	 */
	public function test_settings_page_restores_a_missing_weekly_event() {
		$GLOBALS['sitelemetry_test_multisite'] = false;
		$GLOBALS['sitelemetry_test_caps']      = array( 'manage_options' );
		$admin                                 = new Sitelemetry_Audit_Admin( new Sitelemetry_Audit_Runner() );
		$page                                  = function () use ( $admin ) {
			ob_start();
			try {
				$admin->render_page();
			} finally {
				$html = ob_get_clean();
			}
			return $html;
		};

		update_option( Sitelemetry_Audit_Settings::OPTION, array( 'weekly_enabled' => true ) );
		$this->assertFalse( Sitelemetry_Audit_Cron::next_weekly() );
		$html = $page();
		$next = Sitelemetry_Audit_Cron::next_weekly();
		$this->assertLessThanOrEqual( time() + WEEK_IN_SECONDS, $next );
		$this->assertGreaterThan( time() + WEEK_IN_SECONDS - 5, $next );
		$this->assertStringContainsString( 'Next run: ' . Sitelemetry_Audit_Admin::format_time( $next ), $html );

		wp_clear_scheduled_hook( Sitelemetry_Audit_Cron::WEEKLY_HOOK );
		wp_schedule_event( time() + 3600, 'weekly', Sitelemetry_Audit_Cron::WEEKLY_HOOK );
		$page();
		$this->assertSame( time() + 3600, Sitelemetry_Audit_Cron::next_weekly(), 'an existing event is kept' );

		update_option( Sitelemetry_Audit_Settings::OPTION, array( 'weekly_enabled' => false ) );
		$this->assertStringNotContainsString( 'Next run:', $page() );
		$this->assertFalse( Sitelemetry_Audit_Cron::next_weekly() );
	}

	/**
	 * The root of a host belongs to another site only for a subsite whose home
	 * URL has a path on a network with a site at the root of that host: not for
	 * the main site, a subsite with its own domain, a single-site install in a
	 * subdirectory or a network installed in a subdirectory.
	 *
	 * @return void
	 */
	public function test_root_answered_by_other_site() {
		$this->network();
		$this->assertNull( Sitelemetry_Audit_Verification::root_site(), 'the main site' );
		switch_to_blog( 3 );
		$this->assertNull( Sitelemetry_Audit_Verification::root_site(), 'a subsite with its own domain' );
		restore_current_blog();

		switch_to_blog( 2 );
		$this->assertSame(
			array(
				'id'     => 1,
				'url'    => 'https://example.org/',
				'plugin' => false,
			),
			Sitelemetry_Audit_Verification::root_site()
		);
		$this->assertTrue( Sitelemetry_Audit_Verification::root_answered_by_other_site() );
		$this->assertSame( '', Sitelemetry_Audit_Verification::root_verification_url( Sitelemetry_Audit_Verification::root_site() ), 'not active on the main site' );

		// Active on the main site, or for the whole network.
		$GLOBALS['sitelemetry_test_sites'][1]['options']['active_plugins'] = array( 'sitelemetry-audit/sitelemetry-audit.php' );
		$this->assertTrue( Sitelemetry_Audit_Verification::root_site()['plugin'] );
		$GLOBALS['sitelemetry_test_sites'][1]['options']['active_plugins'] = array();
		self::network_activate();
		$this->assertTrue( Sitelemetry_Audit_Verification::root_site()['plugin'] );
		$this->assertSame( self::ROOT_PANEL, Sitelemetry_Audit_Verification::root_verification_url( Sitelemetry_Audit_Verification::root_site() ) );
		// A site administrator cannot open that panel: the address is named instead.
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options' );
		$this->assertSame( '', Sitelemetry_Audit_Verification::root_verification_url( Sitelemetry_Audit_Verification::root_site() ) );
		restore_current_blog();

		// A network installed in a subdirectory: no site answers the root of the host.
		sitelemetry_test_reset();
		$GLOBALS['sitelemetry_test_multisite'] = true;
		sitelemetry_test_add_site( 1, 'https://example.org/wp' );
		sitelemetry_test_add_site( 2, 'https://example.org/wp/site2' );
		$this->assertNull( Sitelemetry_Audit_Verification::root_site() );
		switch_to_blog( 2 );
		$this->assertNull( Sitelemetry_Audit_Verification::root_site() );
		$this->assertStringContainsString( 'usually does not reach WordPress here', implode( ' ', Sitelemetry_Audit_Verification::warnings() ) );
		restore_current_blog();

		// A single-site install in a subdirectory keeps the generic warning.
		sitelemetry_test_reset();
		$GLOBALS['sitelemetry_test_home'] = 'https://example.org/blog';
		$this->assertFalse( Sitelemetry_Audit_Verification::root_answered_by_other_site() );
		$this->assertStringContainsString( 'usually does not reach WordPress here', implode( ' ', Sitelemetry_Audit_Verification::warnings() ) );
	}

	/**
	 * The panel of a subdirectory subsite explains that the site at the root of
	 * the host answers the file and where to verify instead; it offers no token
	 * form, one-click button, file test or "Open the file", and a token stored
	 * earlier can still be removed.
	 *
	 * @return void
	 */
	public function test_shared_root_panel() {
		$this->network( self::settings( false ) );
		$log = self::record_requests();
		switch_to_blog( 2 );
		// A token saved there before (by a network administrator, for this host).
		update_option(
			Sitelemetry_Audit_Verification::OPTION,
			array(
				'token'      => self::TOKEN,
				'host'       => 'example.org',
				'saved_at'   => 1700000000,
				'authorized' => true,
				'source'     => 'manual',
				'last_test'  => array(
					'ok'     => false,
					'code'   => 'wrong_body',
					'status' => 200,
					'detail' => '',
					'at'     => 1700000000,
				),
			)
		);
		$this->assertSame( self::TOKEN, Sitelemetry_Audit_Verification::served_token(), 'stored for this host' );
		$view = Sitelemetry_Audit_Admin::verification_view( Sitelemetry_Audit_Settings::get() );
		$this->assertSame( array( true, false, 'shared_root', 'https://example.org/', '' ), array( $view['shared_root'], $view['served'], $view['unserved'], $view['root_url'], $view['root_admin_url'] ) );

		$html = $this->settings_page();
		$this->assertStringContainsString( 'Sitelemetry fetches the verification file from the root of <code>example.org</code>, which on this network is answered by another site: <code>https://example.org/</code>. This site cannot publish the file there.', $html );
		$this->assertStringContainsString( 'To verify <code>example.org</code> with the file, a network administrator activates Sitelemetry Audit on that site and verifies it in Settings &gt; Sitelemetry there, using an API key of the same Sitelemetry account as this site.', $html );
		$this->assertStringContainsString( 'You can also verify with a DNS record or Google Search Console, as described under Other ways to verify.', $html );
		$this->assertStringContainsString( '_sitelemetry-challenge.example.org', $html );
		$this->assertStringContainsString( 'run only on sites whose ownership is verified in Sitelemetry.</p>', $html );
		foreach ( array( 'The plugin can publish the verification file for this site', 'usually does not reach WordPress here', 'name="sitelemetry_audit_one_click"', 'value="sitelemetry_audit_verification_one_click"', 'name="sitelemetry_audit_token"', 'name="sitelemetry_audit_save_token"', 'value="sitelemetry_audit_verification_test"', 'Open the file', 'which is not this site&#039;s current host', 'sitelemetry-audit-test-result', 'Another file at that path', '<h3>Renewal</h3>', 'renews it automatically', 'Verify from the site at the root of the host' ) as $absent ) {
			$this->assertStringNotContainsString( $absent, $html );
		}
		// The token stored earlier stays removable.
		$this->assertStringContainsString( 'Stored token: <code>' . self::TOKEN . '</code>', $html );
		$this->assertStringContainsString( 'name="sitelemetry_audit_remove_token"', $html );
		$this->assertStringContainsString( 'value="sitelemetry_audit_verification_save"', $html );

		// Network-active: a link to the panel of the site at the root of the host.
		self::network_activate();
		$html = $this->settings_page();
		$this->assertStringContainsString( 'a network administrator verifies it in Settings &gt; Sitelemetry of that site, using an API key of the same Sitelemetry account as this site.', $html );
		$this->assertStringContainsString( '<a href="' . self::ROOT_PANEL . '">Verify from the site at the root of the host</a>', $html );

		// A site administrator: the same explanation with the address, without the
		// link, the token or the multisite notice that only repeats it.
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options' );
		$html                             = $this->settings_page();
		$this->assertStringContainsString( 'which on this network is answered by another site: <code>https://example.org/</code>', $html );
		$this->assertStringNotContainsString( 'Verify from the site at the root of the host', $html );
		$this->assertStringNotContainsString( 'name="sitelemetry_audit_remove_token"', $html );
		$this->assertStringNotContainsString( 'Ask a network administrator to verify this site', $html );
		restore_current_blog();

		// Only the network administrator's status probe left the site.
		foreach ( $log as $request ) {
			$this->assertStringStartsWith( 'GET https://sitelemetry.com/api/v1/verification/status?target=https%3A%2F%2Fexample.org%2F', $request );
		}
	}

	/**
	 * On such a site Verify this site, Save token and Test the file are refused
	 * before any request, with the same explanation; Remove token still works.
	 * The functions behind them refuse as well.
	 *
	 * @return void
	 */
	public function test_shared_root_handlers_refuse() {
		$this->network( self::settings( false ) );
		$log   = self::record_requests();
		$admin = new Sitelemetry_Audit_Admin( new Sitelemetry_Audit_Runner() );
		switch_to_blog( 2 );
		update_option(
			Sitelemetry_Audit_Verification::OPTION,
			array(
				'token'      => self::TOKEN,
				'host'       => 'example.org',
				'saved_at'   => 1700000000,
				'authorized' => true,
				'source'     => 'manual',
			)
		);

		$_POST['sitelemetry_audit_token'] = 'sitelemetry-' . str_repeat( 'z', 32 );
		foreach ( array( 'handle_verification_one_click', 'handle_verification_save', 'handle_verification_test' ) as $handler ) {
			$exit = self::run_handler( array( $admin, $handler ) );
			$this->assertSame( 'redirect', $exit->kind, $handler );
			$this->assertStringContainsString( 'sitelemetry_notice=verify_shared_root', $exit->target, $handler );
			$this->assertStringContainsString( '#sitelemetry-audit-verify', $exit->target, $handler );
		}
		unset( $_POST['sitelemetry_audit_token'] );
		$this->assertSame( array( 'sitelemetry_audit_verification_one_click', 'sitelemetry_audit_verification_save', 'sitelemetry_audit_verification_test' ), $GLOBALS['sitelemetry_test_nonces'], 'the nonce is checked first' );
		$this->assertCount( 0, $log, 'no request' );
		$this->assertSame( self::TOKEN, Sitelemetry_Audit_Verification::stored()['token'], 'the pasted token was not stored' );
		$this->assertNull( Sitelemetry_Audit_Verification::stored()['last_test'] );
		$this->assertNull( Sitelemetry_Audit_Verification::api_state()['last'], 'nothing recorded as a failure' );

		$this->assertSame(
			array(
				'ok'   => false,
				'code' => 'shared_root',
			),
			Sitelemetry_Audit_Verification::request_one_click()
		);
		$saved = Sitelemetry_Audit_Verification::save_token( 'sitelemetry-' . str_repeat( 'y', 32 ) );
		$this->assertSame( 'shared_root', $saved->get_error_code() );
		$this->assertSame( Sitelemetry_Audit_Verification::shared_root_notice(), $saved->get_error_message() );
		$this->assertCount( 0, $log );

		// The notice after the redirect.
		$_GET['sitelemetry_notice'] = 'verify_shared_root';
		ob_start();
		try {
			$admin->render_page();
		} finally {
			$html = ob_get_clean();
			unset( $_GET['sitelemetry_notice'] );
		}
		$this->assertStringContainsString( '<div class="notice notice-warning is-dismissible"><p>This site cannot publish the verification file: on this network the root of its host, where Sitelemetry fetches the file, is answered by another site. How to verify the host instead is shown under Verify this site.</p></div>', $html );

		// Remove token works.
		$_POST['sitelemetry_audit_remove_token'] = 'Remove token';
		$exit                                    = self::run_handler( array( $admin, 'handle_verification_save' ) );
		unset( $_POST['sitelemetry_audit_remove_token'] );
		$this->assertStringContainsString( 'sitelemetry_notice=token_removed', $exit->target );
		$this->assertSame( '', Sitelemetry_Audit_Verification::stored()['token'] );
		restore_current_blog();

		// The main site and a site with its own domain are not refused.
		foreach ( array( 1, 3 ) as $id ) {
			switch_to_blog( $id );
			$this->assertFalse( Sitelemetry_Audit_Verification::root_answered_by_other_site() );
			$this->assertTrue( Sitelemetry_Audit_Verification::save_token( self::TOKEN ), 'site ' . $id );
			$exit = self::run_handler( array( $admin, 'handle_verification_test' ) );
			$this->assertStringContainsString( 'sitelemetry_notice=tested', $exit->target, 'site ' . $id );
			restore_current_blog();
		}
	}

	/**
	 * The results call to action, the dashboard widget and the weekly-audit notice
	 * of such a site never send the user to its own helper: they point to the site
	 * at the root of the host (for a network administrator, where the plugin is
	 * active) or to the app.
	 *
	 * @return void
	 */
	public function test_shared_root_calls_to_action() {
		$this->network( self::settings( false ) );
		self::record_requests();
		switch_to_blog( 2 );
		$model = self::gated_model( 'target_verification_required' );
		$cta   = Sitelemetry_Audit_Verification::call_to_action( $model );
		$this->assertSame( array( false, false, true, 'https://example.org/', '', false, false, false ), array( $cta['helper'], $cta['restricted'], $cta['shared_root'], $cta['root_url'], $cta['root_admin_url'], $cta['root_plugin'], $cta['one_click'], $cta['renews'] ) );
		$this->assertSame( 'This audit runs only after ownership of example.org is verified.', $cta['text'] );

		$html = $this->results_page( $model );
		$this->assertStringContainsString( 'which on this network is answered by another site: <code>https://example.org/</code>', $html );
		$this->assertStringContainsString( 'a network administrator activates Sitelemetry Audit on that site', $html );
		$this->assertStringContainsString( 'https://sitelemetry.com/app#verifiedDomains', $html );
		foreach ( array( Sitelemetry_Audit_Admin::verification_url(), 'paste the token', 'with one click', 'A verification lasts 30 days', 'only a network administrator can publish the verification file for this site', 'The audited target is not this WordPress site', 'Verify from the site at the root of the host' ) as $absent ) {
			$this->assertStringNotContainsString( $absent, $html );
		}

		// Network-active: the panel of the site at the root of the host.
		self::network_activate();
		$cta = Sitelemetry_Audit_Verification::call_to_action( $model );
		$this->assertSame( array( self::ROOT_PANEL, true ), array( $cta['root_admin_url'], $cta['root_plugin'] ) );
		$html = $this->results_page( $model );
		$this->assertStringContainsString( '<a class="button button-primary" href="' . self::ROOT_PANEL . '">Verify from the site at the root of the host</a>', $html );
		$this->assertStringContainsString( 'a network administrator verifies it in Settings &gt; Sitelemetry of that site', $html );

		$html = $this->widget( $model );
		$this->assertStringContainsString( '<a href="' . self::ROOT_PANEL . '">Verify from the site at the root of the host</a>', $html );
		$this->assertStringNotContainsString( Sitelemetry_Audit_Admin::verification_url(), $html );
		$this->assertStringNotContainsString( 'A verification lasts 30 days', $html );

		// An expired verification: where to verify again, no promise about renewal.
		$renew = self::gated_model( 'target_reverification_required' );
		$cta   = Sitelemetry_Audit_Verification::call_to_action( $renew );
		$this->assertSame( 'The ownership verification of example.org has expired.', $cta['text'] );
		Sitelemetry_Audit_Results::store( 'security', $renew );
		$GLOBALS['sitelemetry_test_screen'] = 'dashboard';
		$admin                              = new Sitelemetry_Audit_Admin( new Sitelemetry_Audit_Runner() );
		ob_start();
		$admin->render_weekly_notice();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'The ownership verification of example.org has expired.', $html );
		$this->assertStringContainsString( '<a class="button button-primary" href="' . self::ROOT_PANEL . '">Verify from the site at the root of the host</a>', $html );
		$this->assertStringNotContainsString( 'Renew the verification', $html );

		// A site administrator: the app, not a panel they cannot open.
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options' );
		$html                             = $this->widget( $model );
		$this->assertStringContainsString( 'Verified Domains in the app', $html );
		$this->assertStringNotContainsString( 'Verify from the site at the root of the host', $html );
		ob_start();
		$admin->render_weekly_notice();
		$html = ob_get_clean();
		$this->assertStringNotContainsString( 'Verify from the site at the root of the host', $html );
		$this->assertStringNotContainsString( 'Renew the verification', $html );
		restore_current_blog();

		// The main site of the network keeps its own helper.
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options', 'manage_network_options' );
		$cta                              = Sitelemetry_Audit_Verification::call_to_action( self::gated_model( 'target_verification_required' ) );
		$this->assertSame( array( true, false ), array( $cta['helper'], $cta['shared_root'] ) );
	}

	/**
	 * On a network the panel says why a stored token is not served: a token saved
	 * by a user who may not publish the file needs a network administrator to save
	 * it again; a token saved for another host keeps the host message.
	 *
	 * @return void
	 */
	public function test_unserved_token_message_follows_the_cause() {
		$this->network( self::settings( false ) );
		self::record_requests();
		switch_to_blog( 3 );
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options' );
		$this->assertTrue( Sitelemetry_Audit_Verification::save_token( self::TOKEN ) );
		$GLOBALS['sitelemetry_test_caps'] = array( 'manage_options', 'manage_network_options' );
		$this->assertFalse( Sitelemetry_Audit_Verification::stored()['authorized'] );

		$view = Sitelemetry_Audit_Admin::verification_view( Sitelemetry_Audit_Settings::get() );
		$this->assertSame( array( false, 'unauthorized' ), array( $view['served'], $view['unserved'] ) );
		$html = $this->settings_page();
		$this->assertStringContainsString( 'The file is not published: the token was saved by a user who may not publish the verification file on this network. Save the token again to publish it.', $html );
		$this->assertStringNotContainsString( 'which is not this site&#039;s current host', $html );
		$this->assertStringNotContainsString( 'Open the file', $html );

		// Saved for another host: the host is the cause.
		$stored         = get_option( Sitelemetry_Audit_Verification::OPTION );
		$stored['host'] = 'old.example.net';
		update_option( Sitelemetry_Audit_Verification::OPTION, $stored );
		$this->assertSame( 'host', Sitelemetry_Audit_Admin::verification_view( Sitelemetry_Audit_Settings::get() )['unserved'] );
		$html = $this->settings_page();
		$this->assertStringContainsString( 'the token was saved for <code>old.example.net</code>, which is not this site&#039;s current host', $html );
		$this->assertStringNotContainsString( 'saved by a user who may not publish', $html );

		// Saved again by a network administrator: served, no warning.
		$this->assertTrue( Sitelemetry_Audit_Verification::save_token( self::TOKEN ) );
		$view = Sitelemetry_Audit_Admin::verification_view( Sitelemetry_Audit_Settings::get() );
		$this->assertSame( array( true, '' ), array( $view['served'], $view['unserved'] ) );
		$html = $this->settings_page();
		$this->assertStringContainsString( 'Open the file', $html );
		$this->assertStringNotContainsString( 'The file is not published', $html );
		restore_current_blog();
	}
}
