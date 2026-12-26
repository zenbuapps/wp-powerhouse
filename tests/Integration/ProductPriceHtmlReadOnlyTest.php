<?php
/**
 * 讀取商品價格不得寫入資料庫
 *
 * CRUD::get_price_html() 曾在每次讀取沒特價的商品時寫 _price 並儲存商品，
 * 造成修改時間失真、觸發儲存 hook，並清空可變／組合商品的 _price。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\Powerhouse\Domains\Product\Utils\CRUD;

/**
 * Class ProductPriceHtmlReadOnlyTest
 *
 * @group product
 */
class ProductPriceHtmlReadOnlyTest extends TestCase {

	private const OLD_DATE = '2020-01-01 00:00:00';

	/** 設定（每個測試前執行） */
	public function set_up(): void {
		parent::set_up();
		if ( ! \class_exists( '\WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not available' );
		}
	}

	/**
	 * 建立商品
	 *
	 * @param array<string, mixed> $props 商品屬性
	 * @param string               $class 商品類別
	 */
	private function make( array $props, string $class = \WC_Product_Simple::class ): int {
		/** @var \WC_Product $product */
		$product = new $class();
		$product->set_props( array_merge( [ 'name' => '測試商品', 'status' => 'publish' ], $props ) );
		return (int) $product->save();
	}

	/**
	 * 建立「特價剛到期、WooCommerce 排程還沒執行」的商品
	 *
	 * @param string $class 商品類別
	 */
	private function make_expired( string $class = \WC_Product_Simple::class ): int {
		$id = $this->make( [ 'regular_price' => '500', 'sale_price' => '400', 'date_on_sale_to' => time() + DAY_IN_SECONDS ], $class );
		\update_post_meta( $id, '_sale_price_dates_to', time() - 60 );
		\wp_cache_flush();
		$this->assertSame( '400', \get_post_meta( $id, '_price', true ) );
		return $id;
	}

	/**
	 * 建立兩個變體的可變商品
	 */
	private function make_variable(): int {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( [ 's', 'm' ] );
		$attribute->set_variation( true );
		$id = $this->make( [ 'attributes' => [ $attribute ] ], \WC_Product_Variable::class );
		foreach ( [ 's' => '300', 'm' => '500' ] as $size => $price ) {
			$this->make( [ 'parent_id' => $id, 'attributes' => [ 'size' => $size ], 'regular_price' => $price ], \WC_Product_Variation::class );
		}
		\WC_Product_Variable::sync( $id );
		return $id;
	}

	/**
	 * 讀取價格 HTML，並確認 _price、post_modified、儲存 hook 都沒有變化
	 *
	 * @param int $id 商品 ID
	 *
	 * @return string 價格文字
	 */
	private function read_without_write( int $id ): string {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_modified' => self::OLD_DATE, 'post_modified_gmt' => self::OLD_DATE ], [ 'ID' => $id ] );
		\wp_cache_flush();
		$before = \get_post_meta( $id );
		$saved  = \did_action( 'woocommerce_update_product' ) + \did_action( 'woocommerce_update_product_variation' );

		$html = CRUD::get_price_html( \wc_get_product( $id ) );

		\wp_cache_flush();
		$this->assertSame( $before, \get_post_meta( $id ), '讀取不應改變 post meta' );
		$this->assertSame( self::OLD_DATE, \get_post( $id )->post_modified, '讀取不應改變修改時間' );
		$this->assertSame( $saved, \did_action( 'woocommerce_update_product' ) + \did_action( 'woocommerce_update_product_variation' ), '讀取不應觸發儲存 hook' );

		return $html;
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider simple_products
	 *
	 * @param array<string, mixed> $props    商品屬性
	 * @param string               $expected 預期價格（空字串代表沒有價格）
	 */
	public function 讀取簡單商品不寫資料庫且價格正確( array $props, string $expected ): void {
		$html = $this->read_without_write( $this->make( $props ) );
		$this->assertSame( '' === $expected ? '' : \wc_price( (float) $expected ), $html );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public function simple_products(): array {
		$now = time();
		return [
			'無特價'       => [ [ 'regular_price' => '500' ], '500' ],
			'0 元'         => [ [ 'regular_price' => '0' ], '0' ],
			'沒填價格'     => [ [], '' ],
			'特價未開始'   => [ [ 'regular_price' => '500', 'sale_price' => '400', 'date_on_sale_from' => $now + DAY_IN_SECONDS ], '500' ],
			'特價過期已同步' => [ [ 'regular_price' => '500', 'sale_price' => '400', 'date_on_sale_to' => $now - DAY_IN_SECONDS ], '500' ],
		];
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 特價中的商品顯示劃線原價與特價(): void {
		$id = $this->make( [ 'regular_price' => '500', 'sale_price' => '400' ] );
		$this->assertSame( \wc_format_sale_price( '500', '400' ), $this->read_without_write( $id ) );
		$this->assertSame( '400', \wc_get_product( $id )->get_price() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 可變商品與組合商品讀取後價格不會被清空(): void {
		$variable = $this->make_variable();
		$grouped  = $this->make( [ 'children' => [ $this->make( [ 'regular_price' => '300' ] ) ] ], \WC_Product_Grouped::class );

		$this->assertSame( \wc_format_price_range( 300, 500 ), $this->read_without_write( $variable ) );
		$this->assertSame( [ '300', '500' ], \get_post_meta( $variable, '_price' ) );
		$this->assertTrue( \wc_get_product( $variable )->is_purchasable() );

		$this->assertSame( \wc_price( 300 ), $this->read_without_write( $grouped ) );
		$this->assertSame( '300', \get_post_meta( $grouped, '_price', true ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 特價剛到期時顯示與售價都是原價且不寫資料庫(): void {
		foreach ( [ \WC_Product_Simple::class, \WC_Product_External::class ] as $class ) {
			$id = $this->make_expired( $class );
			$this->assertSame( \wc_price( 500 ), $this->read_without_write( $id ) );
			$this->assertSame( '500', \wc_get_product( $id )->get_price() );
			$this->assertSame( '400', \wc_get_product( $id )->get_price( 'edit' ), 'edit context 應維持資料庫原值' );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 特價到期且被讀取過後_WooCommerce_排程仍會清理(): void {
		global $wpdb;
		$id = $this->make_expired();
		$this->read_without_write( $id );

		\wc_scheduled_sales();
		\wp_cache_flush();

		$this->assertSame( '500', \get_post_meta( $id, '_price', true ) );
		$this->assertSame( '', \wc_get_product( $id )->get_sale_price( 'edit' ) );
		$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, onsale FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $id ) );
		$this->assertSame( 500.0, (float) $lookup->min_price );
		$this->assertSame( '0', (string) $lookup->onsale );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 購物車以原價計算且尊重其他外掛指定的價格(): void {
		$product = \wc_get_product( $this->make_expired() );
		$item    = \apply_filters( 'woocommerce_get_cart_item_from_session', [ 'data' => $product, 'quantity' => 1 ], [], 'key' );
		$this->assertSame( '500', $item['data']->get_price() );

		// 指定的金額剛好等於已過期的特價
		$item['data']->set_price( '400' );
		$this->assertSame( '400', $item['data']->get_price() );
		$item['data']->set_price( '350' );
		$this->assertSame( '350', $item['data']->get_price() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 沒有特價但_price_與原價不同時顯示實際售價(): void {
		$id = $this->make( [ 'regular_price' => '500' ] );
		\update_post_meta( $id, '_price', '450' );
		$this->assertSame( \wc_price( 450 ), $this->read_without_write( $id ) );
		$this->assertSame( '450', \wc_get_product( $id )->get_price() );
	}

	/**
	 * @test
	 * @group subscription
	 */
	public function 訂閱商品讀取不寫資料庫且到期後回到原價(): void {
		$this->skipIfSubscriptionsMissing();
		foreach ( [ $this->make( [ 'regular_price' => '500' ], \WC_Product_Subscription::class ), $this->make_expired( \WC_Product_Subscription::class ) ] as $id ) {
			\update_post_meta( $id, '_subscription_price', '500' );
			\update_post_meta( $id, '_subscription_period', 'month' );
			\update_post_meta( $id, '_subscription_period_interval', '1' );
			$this->assertStringContainsString( '500', $this->read_without_write( $id ) );
			$this->assertSame( '500', \wc_get_product( $id )->get_price() );
		}
	}
}
