<?php
/**
 * Utils\Base::batch_process 記憶體上限整合測試
 *
 * 背景：batch_process 曾預設把 memory_limit 改成 128M。呼叫端所在的程序上限若更高
 * （例如 cloud.luke.cafe 的 2048M），反而被「降」到 128M，長時間累積記憶體的 cron
 * （power-partner-server 每日扣點）在跨過 128MB 時直接 Fatal，跑到一半就停。
 * 規則：batch_process 只可「往上調」記憶體上限，絕不往下調；結束後恢復原值。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\Powerhouse\Utils\Base;

/**
 * Class BatchProcessMemoryLimitTest
 *
 * @group misc
 */
class BatchProcessMemoryLimitTest extends TestCase {

	/** @var string 測試前的 memory_limit */
	private string $original_limit = '';

	/** 記住原值 */
	public function set_up(): void {
		parent::set_up();
		$this->original_limit = (string) ini_get( 'memory_limit' );
	}

	/** 恢復原值 */
	public function tear_down(): void {
		ini_set( 'memory_limit', $this->original_limit ); // phpcs:ignore
		parent::tear_down();
	}

	/**
	 * 執行 batch_process 並回傳 callback 內看到的 memory_limit
	 *
	 * @param array<string, mixed> $options batch_process 選項
	 * @return string
	 */
	private function limit_seen_inside( array $options = [] ): string {
		$seen = '';
		Base::batch_process(
			[ 1 ],
			static function () use ( &$seen ) {
				$seen = (string) ini_get( 'memory_limit' );
				return true;
			},
			$options
		);
		return $seen;
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 未指定記憶體上限時_不得把較高的上限降到128M(): void {
		ini_set( 'memory_limit', '512M' ); // phpcs:ignore

		$this->assertSame( '512M', $this->limit_seen_inside() );
		$this->assertSame( '512M', ini_get( 'memory_limit' ), '結束後應維持原值' );
	}

	/**
	 * 與舊版相容：其他外掛（power-course 匯出 CSV 等）在低上限主機上仍享有「至少 128M」
	 *
	 * @test
	 * @group happy
	 */
	public function 原本上限低於128M時_未指定仍拉高到128M_結束後恢復(): void {
		ini_set( 'memory_limit', '120M' ); // phpcs:ignore（測試程序本身約用 95MB，不能設更低）

		$this->assertSame( '128M', $this->limit_seen_inside() );
		$this->assertSame( '120M', ini_get( 'memory_limit' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 指定較小的上限時_也不得往下調(): void {
		ini_set( 'memory_limit', '512M' ); // phpcs:ignore

		$this->assertSame( '512M', $this->limit_seen_inside( [ 'memory_limit' => '128M' ] ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 原本無上限時_維持無上限(): void {
		ini_set( 'memory_limit', '-1' ); // phpcs:ignore

		$this->assertSame( '-1', $this->limit_seen_inside() );
		$this->assertSame( '-1', $this->limit_seen_inside( [ 'memory_limit' => '256M' ] ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 指定較大的上限時_處理期間往上調_結束後恢復(): void {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore

		$this->assertSame( '1024M', $this->limit_seen_inside( [ 'memory_limit' => '1024M' ] ) );
		$this->assertSame( '256M', ini_get( 'memory_limit' ) );
	}

	/**
	 * @test
	 * @group error
	 */
	public function callback拋例外時_仍恢復原本上限(): void {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore

		try {
			Base::batch_process(
				[ 1 ],
				static function () {
					throw new \RuntimeException( 'boom' );
				},
				[ 'memory_limit' => '1024M' ]
			);
			$this->fail( '應拋出例外' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertSame( '256M', ini_get( 'memory_limit' ) );
	}
	/**
	 * callback 自己把上限拉得更高時（例如 wp_raise_memory_limit），結束後不得覆蓋回原值
	 *
	 * @test
	 * @group edge
	 */
	public function callback自行調高上限時_結束後尊重callback的設定(): void {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore

		Base::batch_process(
			[ 1 ],
			static function () {
				ini_set( 'memory_limit', '2048M' ); // phpcs:ignore
				return true;
			},
			[ 'memory_limit' => '1024M' ]
		);

		$this->assertSame( '2048M', ini_get( 'memory_limit' ) );
	}

	/**
	 * 結束時用量已超過原上限：調降會被 PHP 拒絕並噴 E_WARNING，應維持較高上限而不是噴錯
	 *
	 * @test
	 * @group edge
	 */
	public function 結束時用量已超過原上限_不恢復也不噴警告(): void {
		$base = (int) ceil( memory_get_usage( true ) / 1048576 );
		$low  = ( $base + 8 ) . 'M';
		ini_set( 'memory_limit', $low ); // phpcs:ignore

		$hog = '';
		Base::batch_process(
			[ 1 ],
			static function () use ( &$hog ) {
				$hog = str_repeat( 'x', 32 * 1024 * 1024 ); // 留到 batch_process 結束後仍佔用
				return true;
			},
			[ 'memory_limit' => '1024M' ]
		);

		$this->assertSame( '1024M', ini_get( 'memory_limit' ), '用量超過原上限時維持較高上限' );
		$hog = '';
	}

	/**
	 * @test
	 * @group edge
	 */
	public function maybe_raise_memory_limit_回傳值反映是否實際調整(): void {
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore

		$this->assertFalse( Base::maybe_raise_memory_limit( '' ), '空字串不調整' );
		$this->assertFalse( Base::maybe_raise_memory_limit( '128M' ), '較小值不調整' );
		$this->assertFalse( Base::maybe_raise_memory_limit( '256M' ), '相同值不調整' );
		$this->assertSame( '256M', ini_get( 'memory_limit' ) );

		$this->assertTrue( Base::maybe_raise_memory_limit( '512M' ) );
		$this->assertSame( '512M', ini_get( 'memory_limit' ) );

		$this->assertTrue( Base::maybe_raise_memory_limit( '-1' ), '-1 視為最大' );
		$this->assertSame( '-1', ini_get( 'memory_limit' ) );
		$this->assertFalse( Base::maybe_raise_memory_limit( '4096M' ), '已無上限時不調整' );
	}
}
