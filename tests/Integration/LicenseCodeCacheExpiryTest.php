<?php
/**
 * 授權快取過期不可讓已啟用的授權掉線（issue #17）
 *
 * 依賴外掛（power-course 等）在 plugins_loaded priority 10（PluginTrait::check_required_plugins）呼叫 LC::ia()，
 * 早於重新取得授權的 Bootstrap::check_lc_array（priority 999）。修正前 ia() 只讀 transient，快取一過期，
 * 那個請求的依賴外掛就整個不載入（REST 404、後台 500）。
 *
 * 修正後的設計（授權伺服器臨時出問題時不斷授權，只有 CloudServer 明確判定才斷）：
 * - 快取不存在、有已存的碼、沒有這組碼的未授權紀錄 → 沿用上一次的「已啟用」
 * - 有未授權紀錄（CloudServer 判定的過期／停用）→ 維持未授權
 * - 系統檢查加鎖：同一時間只有一個請求打 activate
 * - 401 只有 CloudServer 的 JSON 判定（{ message[, reason] }、沒有 code）才算授權判定；WAF / CDN 的 HTML 401 當暫時性錯誤
 * - 匿名 lc/invalidate（沒以授權碼驗證）清快取有頻率限制
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\Powerhouse\Bootstrap;
use J7\Powerhouse\Domains\LC\Utils\Base as LCBase;

/**
 * Class LicenseCodeCacheExpiryTest
 *
 * @group license-code
 */
class LicenseCodeCacheExpiryTest extends TestCase {

	private const PRODUCT_SLUG = 'power-course';

	private const SAVED_CODE = 'TEST-ISSUE-17-CODE';

	/** 模擬依賴外掛註冊的 REST 路由 */
	private const DEPENDENT_ROUTE = '/power-course/courses';

	/** @var int 打 license-codes/activate 的次數 */
	private int $activate_calls = 0;

	/**
	 * 下一次 activate 的回應
	 *
	 * @var array{status: int, body: string}|\WP_Error|null
	 */
	private $activate_response = null;

	public function set_up(): void {
		parent::set_up();
		$this->activate_calls    = 0;
		$this->activate_response = null;

		\add_filter(
			'pre_http_request',
			/**
			 * @param false|array<string, mixed>|\WP_Error $preempt
			 * @param array<string, mixed>                 $args
			 * @param string                               $url
			 * @return false|array<string, mixed>|\WP_Error
			 */
			function ( $preempt, array $args, string $url ) {
				if ( ! str_contains( $url, 'power-partner-server/license-codes/activate' ) ) {
					return $preempt;
				}
				++$this->activate_calls;
				if ( \is_wp_error( $this->activate_response ) ) {
					return $this->activate_response;
				}
				if ( null === $this->activate_response ) {
					return new \WP_Error( 'http_request_failed', '測試沒有設定 activate 回應' );
				}
				return [
					'response' => [
						'code'    => $this->activate_response['status'],
						'message' => '',
					],
					'body'     => $this->activate_response['body'],
					'headers'  => [],
				];
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		$this->remove_http_stubs();
		\remove_all_filters( 'powerhouse_product_infos' );
		\remove_all_actions( 'rest_api_init_test_dependent_plugin' );
		LCBase::release_check_lock( self::PRODUCT_SLUG );
		\delete_transient( 'lc_' . self::PRODUCT_SLUG );
		\delete_transient( LCBase::UNVERIFIED_INVALIDATE_THROTTLE_PREFIX . md5( self::PRODUCT_SLUG ) );
		\delete_option( LCBase::KEY );
		\delete_option( LCBase::UNAUTHORIZED_KEY );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	// ========== Helpers ==========

	/**
	 * 本站已啟用過授權碼，但快取（transient）已過期 / 被清掉
	 */
	private function given_saved_code_without_cache(): void {
		$this->register_lc_product( self::PRODUCT_SLUG, 'Power Course' );
		\update_option( LCBase::KEY, [ self::PRODUCT_SLUG => self::SAVED_CODE ] );
		\delete_transient( 'lc_' . self::PRODUCT_SLUG );
	}

	/**
	 * @param int                  $status HTTP 狀態碼
	 * @param array<string, mixed> $body   JSON body
	 */
	private function respond_json( int $status, array $body ): void {
		$this->activate_response = [
			'status' => $status,
			'body'   => (string) \wp_json_encode( $body ),
		];
	}

	private function respond_activated(): void {
		$this->respond_json(
			200,
			[
				'id'           => 1,
				'post_status'  => 'activated',
				'code'         => self::SAVED_CODE,
				'type'         => 'standard',
				'expire_date'  => 0,
				'domain'       => 'example.org',
				'product_id'   => 1,
				'product_slug' => self::PRODUCT_SLUG,
				'product_name' => 'Power Course',
			]
		);
	}

	/**
	 * 模擬一個請求的生命週期：
	 * plugins_loaded:10 依賴外掛呼叫 LC::ia()（與 PluginTrait::check_required_plugins 相同），true 才註冊 REST 路由；
	 * plugins_loaded:999 Bootstrap::check_lc_array() 重新檢查授權；最後打依賴外掛的 REST 路由
	 *
	 * @return array{ia: bool, status: int}
	 */
	private function simulate_dependent_plugin_request(): array {
		// 與 PluginTrait::check_required_plugins 一樣透過舊版 class 名稱呼叫
		$ia = \J7\Powerhouse\LC::ia( self::PRODUCT_SLUG );
		if ( $ia ) {
			\add_action(
				'rest_api_init',
				static function (): void {
					\register_rest_route(
						'power-course',
						'/courses',
						[
							'methods'             => 'GET',
							'callback'            => static fn() => new \WP_REST_Response( [], 200 ),
							'permission_callback' => static fn() => \current_user_can( 'manage_options' ),
						]
					);
				}
			);
		}

		Bootstrap::check_lc_array();

		// 重建 REST server，讓 rest_api_init 重新觸發（等同新請求）
		$GLOBALS['wp_rest_server'] = null;
		$response                  = $this->rest_request_as_guest( 'GET', self::DEPENDENT_ROUTE );

		return [
			'ia'     => $ia,
			'status' => $response->get_status(),
		];
	}

	/**
	 * @return array<string, mixed>|false
	 */
	private function cached_lc() {
		$lc = \get_transient( 'lc_' . self::PRODUCT_SLUG );
		return false === $lc ? false : LCBase::decode( (string) $lc );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function lc_from_array(): array {
		foreach ( LCBase::get_lc_array() as $lc ) {
			if ( $lc['product_slug'] === self::PRODUCT_SLUG ) {
				return $lc;
			}
		}
		$this->fail( 'get_lc_array() 沒有回傳 ' . self::PRODUCT_SLUG );
	}

	private function saved_code(): string {
		/** @var array<string, string> $codes */
		$codes = \get_option( LCBase::KEY, [] );
		return (string) ( $codes[ self::PRODUCT_SLUG ] ?? '' );
	}

	// ========== 主因：快取過期的第一個請求 ==========

	/**
	 * @test
	 * @group happy
	 */
	public function 快取過期_有已存的碼且沒有未授權紀錄_ia_視為已啟用(): void {
		$this->given_saved_code_without_cache();

		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ) );
		$this->assertTrue( \J7\Powerhouse\LC::ia( self::PRODUCT_SLUG ), '依賴外掛用的舊 class 名稱結果相同' );
		$this->assertSame( 0, $this->activate_calls, 'ia() 不打 API、不阻塞' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 快取過期的第一個請求_依賴外掛就載入_REST_不是_404(): void {
		$this->given_saved_code_without_cache();
		$this->respond_activated();

		$result = $this->simulate_dependent_plugin_request();

		$this->assertTrue( $result['ia'], 'plugins_loaded:10 就判定已啟用' );
		$this->assertSame( 401, $result['status'], '路由存在（未登入所以 401），不是 rest_no_route 404' );
		$this->assertSame( 1, $this->activate_calls, '同一個請求稍後（check_lc_array）重新向 CloudServer 確認一次' );
		$cached = $this->cached_lc();
		$this->assertIsArray( $cached );
		$this->assertSame( 'activated', $cached['post_status'] );
	}

	/**
	 * @test
	 * @group error
	 */
	public function 有未授權紀錄時_快取過期仍判未授權_依賴外掛不載入(): void {
		$this->given_saved_code_without_cache();
		LCBase::mark_unauthorized( self::PRODUCT_SLUG, self::SAVED_CODE, 'status_expired' );
		$this->respond_json(
			401,
			[
				'message' => '授權碼已過期',
				'reason'  => 'status_expired',
			]
		);

		$result = $this->simulate_dependent_plugin_request();

		$this->assertFalse( $result['ia'] );
		$this->assertSame( 404, $result['status'] );
		$this->assertSame( self::SAVED_CODE, $this->saved_code(), '過期照 PR #15 保留碼' );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 有未授權紀錄時_快取過期遇到_5xx_仍維持未授權(): void {
		$this->given_saved_code_without_cache();
		LCBase::mark_unauthorized( self::PRODUCT_SLUG, self::SAVED_CODE, 'status_deactivated' );
		$this->respond_json( 503, [ 'message' => 'Service Unavailable' ] );

		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
		$lc = $this->lc_from_array();
		$this->assertSame( 'deactivated', $lc['post_status'] );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 沒有已存的碼_快取不存在時_ia_為_false(): void {
		$this->register_lc_product( self::PRODUCT_SLUG, 'Power Course' );

		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group edge
	 *
	 * 未授權紀錄是舊碼留下的（之後換了新碼），不適用於目前已存的碼
	 */
	public function 未授權紀錄的碼與已存的碼不同_視為已啟用(): void {
		$this->given_saved_code_without_cache();
		LCBase::mark_unauthorized( self::PRODUCT_SLUG, 'OLD-CODE', 'status_expired' );

		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group edge
	 *
	 * 損壞的 transient 不是 CloudServer 的判定 → 當成快取不存在，沿用上一次已知狀態並重新檢查
	 */
	public function 快取損壞_有已存的碼_視為已啟用並重新檢查(): void {
		$this->given_saved_code_without_cache();
		\set_transient( 'lc_' . self::PRODUCT_SLUG, 'corrupted-data', HOUR_IN_SECONDS );
		$this->respond_activated();

		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ) );
		$lc = $this->lc_from_array();
		$this->assertSame( 'activated', $lc['post_status'] );
		$this->assertSame( 1, $this->activate_calls );
	}

	// ========== 授權伺服器暫時性錯誤：fail-open ==========

	/**
	 * @return array<string, array{0: int|null, 1: string}>
	 */
	public function temporary_error_provider(): array {
		return [
			'HTTP 500'                       => [ 500, '{"message":"Internal Server Error"}' ],
			'502 HTML'                       => [ 502, '<html><body>Bad Gateway</body></html>' ],
			'HTTP 503'                       => [ 503, '' ],
			'HTTP 429'                       => [ 429, '{"message":"Too Many Requests"}' ],
			'逾時（WP_Error）'                  => [ null, '' ],
			'401 HTML（WAF / CDN）'            => [ 401, '<html><head><title>401 Authorization Required</title></head></html>' ],
			'401 空 body'                     => [ 401, '' ],
			'401 JSON 陣列不是物件'                 => [ 401, '["blocked"]' ],
			'401 JSON 沒有 message'            => [ 401, '{"error":"unauthorized"}' ],
			'401 WP 認證錯誤（帶 code）'             => [ 401, '{"code":"rest_forbidden","message":"Sorry","data":{"status":401}}' ],
			'200 但 body 是 HTML（proxy 維護頁）'    => [ 200, '<html>maintenance</html>' ],
			'200 但 body 不是授權碼'               => [ 200, '{"foo":"bar"}' ],
		];
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider temporary_error_provider
	 *
	 * @param int|null $status HTTP 狀態碼；null 表示連線逾時
	 * @param string   $body   回應 body
	 */
	public function 授權伺服器暫時性錯誤_不掉授權_不刪碼( ?int $status, string $body ): void {
		$this->given_saved_code_without_cache();
		$this->activate_response = null === $status
			? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' )
			: [
				'status' => $status,
				'body'   => $body,
			];

		$result = $this->simulate_dependent_plugin_request();

		$this->assertTrue( $result['ia'] );
		$this->assertSame( 401, $result['status'], '依賴外掛的路由存在' );
		$this->assertSame( 1, $this->activate_calls );
		$this->assertSame( self::SAVED_CODE, $this->saved_code(), '碼保留' );
		$cached = $this->cached_lc();
		$this->assertIsArray( $cached );
		$this->assertSame( 'activated', $cached['post_status'], '維持已啟用（fail-open）' );
		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group error
	 *
	 * 使用者手動啟用時，200 但 body 不是授權碼 → 回錯誤，不寫入奇怪的資料、不 fatal
	 */
	public function 手動啟用_200_但_body_不是授權碼_回錯誤(): void {
		$this->register_lc_product( self::PRODUCT_SLUG, 'Power Course' );
		$this->activate_response = [
			'status' => 200,
			'body'   => '<html>maintenance</html>',
		];

		$response = $this->rest_request_as_admin(
			'POST',
			'/v2/powerhouse/lc/activate',
			[
				'code'         => self::SAVED_CODE,
				'product_slug' => self::PRODUCT_SLUG,
			]
		);

		$this->assertNotSame( 200, $response->get_status() );
		$this->assertSame( '', $this->saved_code() );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	// ========== CloudServer 的 JSON 401 判定照舊 ==========

	/**
	 * @test
	 * @group happy
	 *
	 * 舊版 CloudServer：401 + { message }（沒有 reason）→ 照舊刪碼
	 */
	public function CloudServer_JSON_401_沒有_reason_照舊刪碼(): void {
		$this->given_saved_code_without_cache();
		$this->respond_json( 401, [ 'message' => '《' . self::SAVED_CODE . '》 授權碼無法被啟用' ] );

		$lc = $this->lc_from_array();

		$this->assertSame( '', $lc['code'] );
		$this->assertSame( '', $this->saved_code() );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ), '碼被刪後不再沿用上一次的狀態' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function CloudServer_JSON_401_status_expired_保留碼並判未授權(): void {
		$this->given_saved_code_without_cache();
		$this->respond_json(
			401,
			[
				'message' => '授權碼已過期',
				'reason'  => 'status_expired',
			]
		);

		$lc = $this->lc_from_array();

		$this->assertSame( 'expired', $lc['post_status'] );
		$this->assertSame( self::SAVED_CODE, $this->saved_code() );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );

		// 快取再過期：有未授權紀錄 → 仍是未授權
		\delete_transient( 'lc_' . self::PRODUCT_SLUG );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function CloudServer_JSON_401_bound_elsewhere_照舊刪碼(): void {
		$this->given_saved_code_without_cache();
		$this->respond_json(
			401,
			[
				'message' => '授權碼已綁定其他網域',
				'reason'  => 'bound_elsewhere',
			]
		);

		$this->lc_from_array();

		$this->assertSame( '', $this->saved_code() );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ) );
	}

	// ========== 鎖（stampede 防護） ==========

	/**
	 * @test
	 * @group happy
	 */
	public function 鎖被別的請求持有時_不打_API_沿用已啟用(): void {
		$this->given_saved_code_without_cache();
		$this->respond_activated();
		$this->assertTrue( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '模擬另一個請求正在檢查' );

		$lc = $this->lc_from_array();

		$this->assertSame( 0, $this->activate_calls, '拿不到鎖就不打 activate' );
		$this->assertSame( 'activated', $lc['post_status'] );
		$this->assertSame( self::SAVED_CODE, $lc['code'] );
		$this->assertFalse( $this->cached_lc(), '沒拿到鎖的請求不寫快取（交給持有鎖的請求）' );
		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ) );

		LCBase::release_check_lock( self::PRODUCT_SLUG );
		$this->lc_from_array();
		$this->assertSame( 1, $this->activate_calls, '鎖釋放後下一個請求才打 activate' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 鎖被別的請求持有時_有未授權紀錄_沿用未授權(): void {
		$this->given_saved_code_without_cache();
		LCBase::mark_unauthorized( self::PRODUCT_SLUG, self::SAVED_CODE, 'status_expired' );
		LCBase::acquire_check_lock( self::PRODUCT_SLUG );

		$lc = $this->lc_from_array();

		$this->assertSame( 0, $this->activate_calls );
		$this->assertSame( 'expired', $lc['post_status'] );
		$this->assertSame( 'status_expired', $lc['unauthorized_reason'] ?? '' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 同時間只有一個請求拿得到鎖_過期的鎖可以接手(): void {
		$this->assertTrue( LCBase::acquire_check_lock( self::PRODUCT_SLUG ) );
		$this->assertFalse( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '第二個請求拿不到' );

		// 模擬持有鎖的請求中斷沒有釋放，且鎖已過期
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			[ 'option_value' => (string) ( time() - 1 ) ],
			[ 'option_name' => LCBase::CHECK_LOCK_PREFIX . self::PRODUCT_SLUG ]
		);
		$this->assertTrue( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '過期的鎖可以接手' );
		$this->assertFalse( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '接手後又是唯一持有者' );

		LCBase::release_check_lock( self::PRODUCT_SLUG );
		$this->assertTrue( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '釋放後可以再拿' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function activate_丟例外後鎖仍會釋放(): void {
		$this->given_saved_code_without_cache();
		$this->respond_json( 500, [ 'message' => 'boom' ] );

		$this->lc_from_array();

		$this->assertTrue( LCBase::acquire_check_lock( self::PRODUCT_SLUG ), '檢查結束後鎖已釋放' );
	}

	// ========== 匿名 lc/invalidate ==========

	/**
	 * @test
	 * @group security
	 */
	public function 匿名_invalidate_沒帶碼_清快取有頻率限制_且不掉授權(): void {
		$this->given_saved_code_without_cache();
		$this->set_activated_lc_transient( self::PRODUCT_SLUG, self::SAVED_CODE );

		$first = $this->rest_request_as_guest( 'POST', '/powerhouse/lc/invalidate', [ 'product_slug' => self::PRODUCT_SLUG ] );
		$this->assertSame( 200, $first->get_status() );
		$this->assertFalse( \get_transient( 'lc_' . self::PRODUCT_SLUG ), '第一次照舊清快取（舊版 CloudServer 不帶 code）' );
		$this->assertTrue( LCBase::ia( self::PRODUCT_SLUG ), '清快取不會讓授權掉' );
		$this->assertSame( self::SAVED_CODE, $this->saved_code() );

		// 系統檢查重寫快取後，馬上再被打一次
		$this->set_activated_lc_transient( self::PRODUCT_SLUG, self::SAVED_CODE );
		$second = $this->rest_request_as_guest( 'POST', '/powerhouse/lc/invalidate', [ 'product_slug' => self::PRODUCT_SLUG ] );
		$this->assertSame( 200, $second->get_status(), '回應格式不變' );
		$this->assertNotFalse( \get_transient( 'lc_' . self::PRODUCT_SLUG ), '頻率限制內不再清快取' );

		// 碼不符的匿名請求同樣受限
		$third = $this->rest_request_as_guest(
			'POST',
			'/powerhouse/lc/invalidate',
			[
				'product_slug' => self::PRODUCT_SLUG,
				'code'         => 'WRONG-CODE',
			]
		);
		$this->assertSame( 200, $third->get_status() );
		$this->assertNotFalse( \get_transient( 'lc_' . self::PRODUCT_SLUG ) );
		$this->assertSame( self::SAVED_CODE, $this->saved_code() );
	}

	/**
	 * @test
	 * @group happy
	 *
	 * 以授權碼驗證的 invalidate（CloudServer 帶相符的 code）不受頻率限制
	 */
	public function 帶相符碼的_invalidate_不受頻率限制(): void {
		$this->given_saved_code_without_cache();
		$this->set_activated_lc_transient( self::PRODUCT_SLUG, self::SAVED_CODE );
		$this->rest_request_as_guest( 'POST', '/powerhouse/lc/invalidate', [ 'product_slug' => self::PRODUCT_SLUG ] );
		$this->set_activated_lc_transient( self::PRODUCT_SLUG, self::SAVED_CODE );

		$this->rest_request_as_guest(
			'POST',
			'/powerhouse/lc/invalidate',
			[
				'product_slug' => self::PRODUCT_SLUG,
				'code'         => self::SAVED_CODE,
				'status'       => 'expired',
			]
		);

		$this->assertFalse( \get_transient( 'lc_' . self::PRODUCT_SLUG ) );
		$this->assertSame( self::SAVED_CODE, $this->saved_code() );
		$this->assertFalse( LCBase::ia( self::PRODUCT_SLUG ), 'CloudServer 明確通知過期 → 未授權' );
	}

	/**
	 * @test
	 * @group security
	 */
	public function 匿名_invalidate_body_格式錯誤回_400_不產生_warning(): void {
		$request = new \WP_REST_Request( 'POST', '/powerhouse/lc/invalidate' );
		$request->set_body( 'not-json' );
		$request->set_header( 'Content-Type', 'application/json' );
		$response = \rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );

		$response = $this->rest_request_as_guest( 'POST', '/powerhouse/lc/invalidate', [ 'product_slug' => [ 'a', 'b' ] ] );
		$this->assertSame( 400, $response->get_status() );
	}
}
