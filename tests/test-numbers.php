<?php
/**
 * Numbers beyond the integer range from the service or a proxy: PHP 8.5 warns
 * when such a float is cast to int ("not representable as an int"), PHP 7.4 to
 * 8.4 wrapped it silently. Every test runs with warnings turned into exceptions
 * and checks that normal values keep their meaning.
 *
 * @package Sitelemetry_Audit
 */

use PHPUnit\Framework\TestCase;

/**
 * Sitelemetry_Audit_Outcome::number_or_null()/int_or_null(), the Retry-After
 * parsers, the runner, the verification API and the plan catalogue.
 */
class Sitelemetry_Audit_Numbers_Test extends TestCase {

	/**
	 * Reset stores.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		sitelemetry_test_reset();
	}

	/**
	 * Runs $callback with every warning, notice and deprecation turned into an
	 * exception.
	 *
	 * @param callable $callback Code under test.
	 * @return mixed What $callback returns.
	 */
	private static function strict( $callback ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			function ( $severity, $message, $filename, $line ) {
				throw new ErrorException( $message, 0, $severity, $filename, $line );
			}
		);
		try {
			return call_user_func( $callback );
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * A JSON value as the service would send it (1e400 decodes to INF).
	 *
	 * @param string $json JSON number or string.
	 * @return mixed
	 */
	private static function json( $json ) {
		return json_decode( '[' . $json . ']', true )[0];
	}

	/**
	 * number_or_null() keeps ints and floats within the integer range and drops
	 * the rest; int_or_null() also takes numeric strings.
	 *
	 * @return void
	 */
	public function test_number_helpers() {
		self::strict(
			function () {
				$this->assertSame( 42, Sitelemetry_Audit_Outcome::number_or_null( 42 ) );
				$this->assertSame( 82.5, Sitelemetry_Audit_Outcome::number_or_null( 82.5 ) );
				$this->assertSame( -3, Sitelemetry_Audit_Outcome::number_or_null( -3 ) );
				$this->assertSame( (float) PHP_INT_MIN, Sitelemetry_Audit_Outcome::number_or_null( (float) PHP_INT_MIN ) );
				foreach ( array( '1e30', '-1e30', '1e400', '-1e400', '9.3e18' ) as $json ) {
					$this->assertNull( Sitelemetry_Audit_Outcome::number_or_null( self::json( $json ) ), $json );
					$this->assertNull( Sitelemetry_Audit_Outcome::int_or_null( self::json( $json ) ), $json );
					$this->assertNull( Sitelemetry_Audit_Outcome::int_or_null( $json ), '"' . $json . '"' );
				}
				$this->assertNull( Sitelemetry_Audit_Outcome::number_or_null( (float) PHP_INT_MAX ), '2^63 does not fit' );
				$this->assertNull( Sitelemetry_Audit_Outcome::number_or_null( NAN ) );
				$this->assertNull( Sitelemetry_Audit_Outcome::number_or_null( '42' ), 'strings are not numbers here' );
				$this->assertSame( 42, Sitelemetry_Audit_Outcome::int_or_null( '42' ) );
				$this->assertSame( 42, Sitelemetry_Audit_Outcome::int_or_null( 42.9 ) );
				$this->assertSame( -42, Sitelemetry_Audit_Outcome::int_or_null( '-42.9' ) );
				$this->assertSame( 1000, Sitelemetry_Audit_Outcome::int_or_null( '1e3' ) );
				foreach ( array( null, true, 'abc', '', array( 1 ) ) as $value ) {
					$this->assertNull( Sitelemetry_Audit_Outcome::int_or_null( $value ), var_export( $value, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				}
			}
		);
	}

	/**
	 * Retry-After is capped at one day before the cast: "1e30", "1e400" and a date
	 * far ahead wait a day, a negative value not at all; ordinary values are
	 * unchanged.
	 *
	 * @return void
	 */
	public function test_retry_after_header() {
		self::strict(
			function () {
				$day = Sitelemetry_Audit_Client::MAX_RETRY_AFTER_MS;
				$this->assertSame( 86400000, $day );
				$this->assertSame( 5000, Sitelemetry_Audit_Client::parse_retry_after( '5' ) );
				$this->assertSame( 2500, Sitelemetry_Audit_Client::parse_retry_after( '2.5' ) );
				$this->assertSame( 0, Sitelemetry_Audit_Client::parse_retry_after( '0' ) );
				$this->assertSame( 0, Sitelemetry_Audit_Client::parse_retry_after( '-3' ) );
				$this->assertSame( $day, Sitelemetry_Audit_Client::parse_retry_after( '86400' ) );
				$this->assertSame( $day, Sitelemetry_Audit_Client::parse_retry_after( '1e30' ) );
				$this->assertSame( $day, Sitelemetry_Audit_Client::parse_retry_after( '1e400' ) );
				$this->assertSame( 0, Sitelemetry_Audit_Client::parse_retry_after( '-1e30' ) );
				$this->assertSame( $day, Sitelemetry_Audit_Client::parse_retry_after( 'Fri, 31 Dec 9999 23:59:59 GMT' ) );
				$this->assertSame( 0, Sitelemetry_Audit_Client::parse_retry_after( 'Wed, 21 Oct 2015 07:28:00 GMT' ) );

				$error = Sitelemetry_Audit_Client::interpret_http( 429, 'application/json', '{"error":"Too many requests"}', '1e30', 1 );
				$this->assertSame( $day, Sitelemetry_Audit_Client::error_retry_after_ms( $error ) );
			}
		);
	}

	/**
	 * The runner keeps a running job's wait within a day: retryAfterMs beyond the
	 * integer range is ignored (the default wait applies), a huge wait inside it
	 * is capped, a rate limit with Retry-After: 1e30 waits a day; ordinary waits
	 * are unchanged.
	 *
	 * @return void
	 */
	public function test_runner_waits() {
		self::strict(
			function () {
				$job     = Sitelemetry_Audit_Runner::new_job( 'security', 'https://ok.example/', 'manual', 1000 );
				$running = function ( $retry ) use ( $job ) {
					$result = array(
						'structuredContent' => array(
							'status'       => 'running',
							'jobId'        => 'mj_1',
							'retryAfterMs' => $retry,
						),
					);
					return Sitelemetry_Audit_Runner::advance( $job, $result, 1001 )['job']['retry_after_ms'];
				};
				$this->assertSame( 1500, $running( 1500 ) );
				$this->assertSame( 1500, $running( 1500.7 ) );
				$this->assertSame( 0, $running( -5 ) );
				$this->assertSame( Sitelemetry_Audit_Runner::DEFAULT_RETRY_MS, $running( 'soon' ) );
				$this->assertSame( Sitelemetry_Audit_Runner::DEFAULT_RETRY_MS, $running( self::json( '1e30' ) ) );
				$this->assertSame( Sitelemetry_Audit_Runner::DEFAULT_RETRY_MS, $running( self::json( '-1e30' ) ) );
				$this->assertSame( Sitelemetry_Audit_Runner::DEFAULT_RETRY_MS, $running( self::json( '1e400' ) ) );
				$this->assertSame( Sitelemetry_Audit_Client::MAX_RETRY_AFTER_MS, $running( 1e17 ) );

				$limited = Sitelemetry_Audit_Client::interpret_http( 429, 'application/json', '{"error":"Too many requests"}', '1e30', 1 );
				$step    = Sitelemetry_Audit_Runner::advance( $job, $limited, 1001 );
				$this->assertFalse( $step['done'] );
				$this->assertSame( Sitelemetry_Audit_Client::MAX_RETRY_AFTER_MS, $step['job']['retry_after_ms'] );
				$this->assertSame( Sitelemetry_Audit_Client::MAX_RETRY_AFTER_MS, Sitelemetry_Audit_Runner::progress( $step['job'], 1001, 1200 )['retry_after_ms'] );
			}
		);
	}

	/**
	 * Counts, totals and scores beyond the integer range are ignored: the counts
	 * and the total come from the findings, the passing checks from the list, and
	 * no score is shown.
	 *
	 * @return void
	 */
	public function test_result_numbers() {
		$result                                   = sitelemetry_test_fixture( 'security-completed.json' );
		$normal                                   = Sitelemetry_Audit_Outcome::interpret(
			array(
				'outcome' => 'result',
				'result'  => $result,
			),
			'security',
			'https://ok.example/'
		);
		$huge                                     = self::json( '1e30' );
		$result['structuredContent']['counts']    = array(
			'critical' => $huge,
			'high'     => self::json( '-1e30' ),
			'medium'   => self::json( '1e400' ),
			'low'      => 1,
			'info'     => 1,
		);
		$result['structuredContent']['total']         = $huge;
		$result['structuredContent']['passingChecks'] = $huge;
		$result['structuredContent']['score']         = self::json( '1e400' );
		$result['structuredContent']['pillars']       = array(
			'Security' => array(
				'score'    => $huge,
				'findings' => $huge,
			),
		);
		$model = self::strict(
			function () use ( $result ) {
				return Sitelemetry_Audit_Outcome::interpret(
					array(
						'outcome' => 'result',
						'result'  => $result,
					),
					'security',
					'https://ok.example/'
				);
			}
		);
		$this->assertSame( array( 82, 4, 12 ), array( $normal['score'], $normal['total'], $normal['passing_checks'] ), 'ordinary values are unchanged' );
		$this->assertSame( $normal['counts']['critical'], $model['counts']['critical'], 'counted from the findings' );
		$this->assertSame( $normal['counts']['high'], $model['counts']['high'] );
		$this->assertSame( count( $model['findings'] ), $model['total'] );
		$this->assertSame( count( $model['passing_items'] ) > 0 ? count( $model['passing_items'] ) : null, $model['passing_checks'] );
		$this->assertNull( $model['score'] );
		$this->assertSame(
			array(
				'Security' => array(
					'score'    => null,
					'findings' => 0,
				),
			),
			$model['pillars']
		);
	}

	/**
	 * The verification API: retryAfter (body or header) is capped at one day, an
	 * httpStatus outside 100 to 999 and a limit outside 0 to 1,000,000 are
	 * ignored; ordinary values are unchanged.
	 *
	 * @return void
	 */
	public function test_verification_api_numbers() {
		self::strict(
			function () {
				$data = function ( $body, $headers = array() ) {
					$error = Sitelemetry_Audit_Verification_Api::interpret( sitelemetry_test_response( 429, $body, array_merge( array( 'content-type' => 'application/json' ), $headers ) ) );
					return Sitelemetry_Audit_Verification_Api::error_data( $error );
				};
				$day  = Sitelemetry_Audit_Verification_Api::MAX_RETRY_AFTER;
				$this->assertSame( 86400, $day );
				$this->assertSame( 42, $data( '{"ok":false,"code":"rate_limited","retryAfter":42}' )['retry_after'] );
				$this->assertSame( 42, $data( '{"ok":false,"code":"rate_limited","retryAfter":"42"}' )['retry_after'] );
				$this->assertSame( 42, $data( '{"ok":false,"code":"rate_limited"}', array( 'retry-after' => '42' ) )['retry_after'] );
				$this->assertSame( 0, $data( '{"ok":false,"code":"rate_limited","retryAfter":-5}' )['retry_after'] );
				$this->assertNull( $data( '{"ok":false,"code":"rate_limited"}' )['retry_after'] );
				foreach ( array( '1e30', '1e400', '"1e30"', '"1e400"', '99999999999999999999' ) as $json ) {
					$this->assertSame( $day, $data( '{"ok":false,"code":"rate_limited","retryAfter":' . $json . '}' )['retry_after'], $json );
				}
				$this->assertSame( 0, $data( '{"ok":false,"code":"rate_limited","retryAfter":-1e30}' )['retry_after'] );
				$this->assertSame( $day, $data( '{"ok":false,"code":"rate_limited"}', array( 'retry-after' => '1e30' ) )['retry_after'] );

				$failed = $data( '{"ok":false,"code":"verification_failed","reason":"http_status","httpStatus":404,"limit":10}' );
				$this->assertSame( array( 404, 10 ), array( $failed['http_status'], $failed['limit'] ) );
				$this->assertSame( array( 404, 10 ), array_values( array_intersect_key( $data( '{"ok":false,"code":"x","httpStatus":"404","limit":"10"}' ), array_flip( array( 'http_status', 'limit' ) ) ) ) );
				foreach ( array( '1e30', '-1e30', '1e400', '0', '1000', '"abc"' ) as $json ) {
					$this->assertNull( $data( '{"ok":false,"code":"verification_failed","httpStatus":' . $json . '}' )['http_status'], $json );
				}
				foreach ( array( '1e30', '-1', '1e400', '1000001' ) as $json ) {
					$this->assertNull( $data( '{"ok":false,"code":"pending_limit","limit":' . $json . '}' )['limit'], $json );
				}
			}
		);
	}

	/**
	 * A rate limit with retryAfter 1e30 in one click and in the automatic renewal:
	 * the message asks to wait a day and the retry is scheduled a day later, both
	 * without a warning.
	 *
	 * @return void
	 */
	public function test_rate_limit_beyond_the_integer_range() {
		$GLOBALS['sitelemetry_test_home'] = 'https://www.example.org';
		update_option( Sitelemetry_Audit_Settings::OPTION, array( 'api_key' => Sitelemetry_Test_Mock_Service::API_KEY ) );
		$api = new Sitelemetry_Audit_Verification_Api(
			Sitelemetry_Test_Mock_Service::API_KEY,
			Sitelemetry_Audit_Settings::base_url(),
			function () {
				return sitelemetry_test_response( 429, '{"ok":false,"error":"Too many.","code":"rate_limited","retryAfter":1e30}', array( 'content-type' => 'application/json' ) );
			}
		);
		self::strict(
			function () use ( $api ) {
				$result = Sitelemetry_Audit_Verification::request_one_click( $api );
				$this->assertSame( array( false, 'rate_limited', 86400 ), array( $result['ok'], $result['code'], $result['retry_after'] ) );
				$this->assertSame( 'Too many verification attempts. Try again in 1440 mins.', Sitelemetry_Audit_Verification::one_click_message( Sitelemetry_Audit_Verification::api_state()['last'] ) );

				$this->assertSame( 'failed', Sitelemetry_Audit_Verification::renew( $api ) );
				$this->assertSame( time() + 86400, wp_next_scheduled( Sitelemetry_Audit_Verification::RENEW_HOOK ) );
			}
		);
	}

	/**
	 * A date after the year 9999 from the service counts as unknown, so the
	 * renewal time stays a valid timestamp.
	 *
	 * @return void
	 */
	public function test_dates_beyond_the_year_9999() {
		$GLOBALS['sitelemetry_test_home'] = 'https://www.example.org';
		update_option( Sitelemetry_Audit_Settings::OPTION, array( 'api_key' => Sitelemetry_Test_Mock_Service::API_KEY ) );
		update_option(
			Sitelemetry_Audit_Verification::OPTION,
			array(
				'token'      => 'sitelemetry-' . str_repeat( 'a', 32 ),
				'host'       => 'www.example.org',
				'saved_at'   => time(),
				'authorized' => true,
				'source'     => 'api',
			)
		);
		foreach ( array( '@9223372036854775807', '+292277026596-12-04T15:30:07Z', '9999-12-31T23:59:59Z' ) as $date ) {
			delete_transient( Sitelemetry_Audit_Verification::PROBE_TRANSIENT );
			wp_clear_scheduled_hook( Sitelemetry_Audit_Verification::RENEW_HOOK );
			$api = new Sitelemetry_Audit_Verification_Api(
				Sitelemetry_Test_Mock_Service::API_KEY,
				Sitelemetry_Audit_Settings::base_url(),
				function () use ( $date ) {
					return Sitelemetry_Test_Mock_Service::json(
						200,
						array(
							'ok'         => true,
							'status'     => 'verified',
							'expiresAt'  => $date,
							'verifiedAt' => '2026-11-01T00:00:00.000Z',
						)
					);
				}
			);
			self::strict(
				function () use ( $api, $date ) {
					$this->assertSame( 'on', Sitelemetry_Audit_Verification::one_click_state( $api ) );
					$expires = Sitelemetry_Audit_Verification::api_state()['expires_at'];
					if ( '9999-12-31T23:59:59Z' === $date ) {
						$this->assertSame( Sitelemetry_Audit_Verification::MAX_TIMESTAMP, $expires, 'the last accepted date' );
						$this->assertSame( $expires + 60, wp_next_scheduled( Sitelemetry_Audit_Verification::RENEW_HOOK ) );
					} else {
						$this->assertSame( 0, $expires, $date );
						$this->assertFalse( wp_next_scheduled( Sitelemetry_Audit_Verification::RENEW_HOOK ), $date );
					}
					Sitelemetry_Audit_Verification::schedule_known_renewal();
				}
			);
		}
	}

	/**
	 * Plan catalogue numbers beyond the integer range are ignored.
	 *
	 * @return void
	 */
	public function test_plan_numbers() {
		$plans = self::strict(
			function () {
				return Sitelemetry_Audit_Plans::normalize(
					array(
						array(
							'id'          => 'big',
							'label'       => 'Big',
							'price'       => array( 'monthly' => self::json( '1e30' ) ),
							'moduleCount' => self::json( '1e30' ),
							'commercial'  => array( 'securityScans' => self::json( '1e400' ) ),
						),
						array(
							'id'          => 'starter',
							'label'       => 'Starter',
							'price'       => array( 'monthly' => 49 ),
							'moduleCount' => 18,
							'commercial'  => array( 'securityScans' => 100 ),
						),
					)
				);
			}
		);
		$this->assertSame( array( null, null, null ), array( $plans[0]['monthly'], $plans[0]['module_count'], $plans[0]['security_scans'] ) );
		$this->assertSame( 'see pricing', Sitelemetry_Audit_Plans::format_price( $plans[0] ) );
		$this->assertSame( array( 49, 18, 100 ), array( $plans[1]['monthly'], $plans[1]['module_count'], $plans[1]['security_scans'] ) );
	}
}
