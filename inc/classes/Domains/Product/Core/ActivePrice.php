<?php

declare(strict_types=1);

namespace J7\Powerhouse\Domains\Product\Core;

/**
 * 特價不在有效期間時，讓售價回到原價（只在讀取當下計算，不寫資料庫）
 *
 * WooCommerce 靠每日排程 wc_scheduled_sales() 才會把 _price 從特價改回原價，
 * 特價到期後到排程執行前，商品仍會以特價銷售。
 *
 * 變體不需要處理：WC_Product_Variation_Data_Store_CPT 讀取時就會依 is_on_sale() 決定售價，
 * 這裡讓其他商品類型的行為與變體一致。資料庫的 _price 仍由 WooCommerce 排程更新。
 */
final class ActivePrice {
	use \J7\WpUtils\Traits\SingletonTrait;

	/** 會影響售價判斷的商品屬性 */
	private const PRICE_PROPS = [ 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' ];

	/** Constructor */
	public function __construct() {
		// priority 1：先還原成正確的售價，其他外掛（一頁商店、動態定價、多幣別）再以此為基礎覆寫
		\add_filter( 'woocommerce_product_get_price', [ $this, 'filter_price' ], 1, 2 );
		\add_filter( 'woocommerce_add_cart_item', [ $this, 'settle_cart_item_price' ], 1 );
		\add_filter( 'woocommerce_get_cart_item_from_session', [ $this, 'settle_cart_item_price' ], 1 );
	}

	/**
	 * 特價不在有效期間，_price 卻還停在特價時，回傳原價
	 *
	 * @param mixed $price   售價
	 * @param mixed $product 商品
	 *
	 * @return mixed
	 */
	public function filter_price( $price, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return $price;
		}
		return self::get_price_after_sale( $product ) ?? $price;
	}

	/**
	 * 把購物車商品的售價先定下來
	 *
	 * WC_Data 只記錄「與資料庫不同」的變更：若其他外掛 set_price() 的金額剛好等於已過期的特價，
	 * 就看不出價格是被指定的。先 set_price( 原價 ) 之後，任何 set_price() 都會被記錄並受到尊重。
	 *
	 * @param mixed $cart_item 購物車項目
	 *
	 * @return mixed
	 */
	public function settle_cart_item_price( $cart_item ) {
		$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return $cart_item;
		}

		$price = self::get_price_after_sale( $product );
		if ( null !== $price ) {
			$product->set_price( $price );
		}
		return $cart_item;
	}

	/**
	 * 取得特價失效後應有的售價
	 *
	 * 一律用 edit context 讀原始資料，避免觸發其他外掛的 filter 或造成遞迴。
	 *
	 * @param \WC_Product $product 商品
	 *
	 * @return string|null 原價；不需要修正時為 null
	 */
	private static function get_price_after_sale( \WC_Product $product ): ?string {
		$sale_price    = (string) $product->get_sale_price( 'edit' );
		$regular_price = (string) $product->get_regular_price( 'edit' );
		$price         = (string) $product->get_price( 'edit' );

		// 沒有特價，或 _price 不是特價（已同步，或被刻意設成其他金額）
		if ( '' === $sale_price || '' === $regular_price || '' === $price || (float) $price !== (float) $sale_price ) {
			return null;
		}

		if ( (float) $regular_price <= (float) $sale_price || $product->is_on_sale( 'edit' ) ) {
			return null;
		}

		// 價格已在記憶體中被指定（例如購物車的 set_price()），尊重該次指定
		if ( array_intersect( self::PRICE_PROPS, array_keys( $product->get_changes() ) ) ) {
			return null;
		}

		return $regular_price;
	}
}
