<?php

declare ( strict_types=1 );

namespace J7\Powerhouse\Utils;

use J7\Powerhouse\Plugin;

if ( class_exists( 'J7\Powerhouse\Utils\Base' ) ) {
	return;
}

/**
 * Class Base
 */
abstract class Base {
	const PRIMARY_COLOR = 'var(--fallback-p,oklch(var(--p)/1))';
	const APP1_SELECTOR = '#powerhouse_settings';

	/**
	 * 簡單加密 array
	 *
	 * @param array<string, mixed> $data 要加密的陣列
	 * @return string 加密後的字串
	 */
	public static function simple_encrypt( array $data ): string {
		// 先將陣列轉成 JSON 字串
		$json_str = json_encode($data, JSON_UNESCAPED_UNICODE);
		// 先轉成 base64
		$encoded = $json_str ? base64_encode($json_str) : '[]';

		// 對每個字元做位移
		$result = '';
		$strlen = strlen($encoded);
		for ($i = 0; $i < $strlen; $i++) {
			$result .= chr(ord($encoded[ $i ]) + 1);
		}

		return $result;
	}

	/**
	 * 渲染 admin layout
	 *
	 * @param array{title: string, id: string} $args 參數
	 * @return void
	 */
	public static function render_admin_layout( array $args ): void {
		Plugin::load_template('admin-layout', $args, true, true);
	}

	/**
	 * 取得插件連結，用於顯示在 admin-layout 的 admin bar 上
	 *
	 * @return array<array{label: string, url: string, current: bool, disabled: bool}>
	 */
	public static function get_plugin_links(): array {
		$show_plugins = [
			'power-course/plugin.php',
			'power-docs/plugin.php',
			'power-partner/plugin.php',
			'power-payment/plugin.php',
			'power-shop/plugin.php',
		];
		if (\current_user_can('manage_options')) {
			$show_plugins = [
				'powerhouse/plugin.php',
				...$show_plugins,
			];
		}
		$active_plugins = \get_option( 'active_plugins', [] );
		$active_plugins = is_array($active_plugins) ? $active_plugins : [];

		$plugin_links = [];
		foreach ( $show_plugins as $plugin ) {
			$plugin_slug    = str_replace('/plugin.php', '', $plugin);
			$plugin_links[] = [
				'label'    => self::get_plugin_name($plugin_slug),
				'url'      => \admin_url("admin.php?page={$plugin_slug}"),
				'current'  => \is_admin() && @$_GET['page'] === $plugin_slug, // phpcs:ignore
				'disabled' => !in_array($plugin, $active_plugins, true),
			];
		}

		return $plugin_links;
	}

	/**
	 * 取得插件名稱
	 * - 轉成 空白，首字母大寫
	 *
	 * @param string $plugin 插件名稱
	 * @return string
	 */
	public static function get_plugin_name( string $plugin ): string {
		// 把 $plugin 用 - 拆成 array
		$names = explode('-', $plugin);
		// 把每個片段第一個字大寫，並且用空白連接
		$name = implode(' ', array_map(fn( $name ) => ucfirst($name), $names));
		return $name;
	}

	/**
	 * 通用批次處理高階函數
	 *
	 * @param array<int, mixed> $items 需要處理的項目陣列
	 * @param callable          $callback 處理每個項目的回調函數，接收項目和索引參數，回傳布林值表示成功或失敗
	 * @param array{
	 *  batch_size?: int,
	 *  pause_ms?: int,
	 *  flush_cache?: bool,
	 *  memory_limit?: string,
	 * }    $options 設定選項；memory_limit 是「下限」：目前上限較低時才暫時拉高、結束後恢復，
	 *      絕不往下調，目前為 -1（無上限）時不動
	 * @return array<string, mixed> 處理結果統計
	 * @throws \Throwable 如果處理過程中發生錯誤，則拋出 \Throwable 異常
	 */
	public static function batch_process( array $items, callable $callback, array $options = [] ): array {
		$default_options = [
			'batch_size'   => 100,  // 每批次處理的項目數量
			'pause_ms'     => 750, // 每批次之間暫停的毫秒數
			'flush_cache'  => true, // 每批次後是否清除 WordPress 快取
			'memory_limit' => '128M', // 記憶體上限下限：目前上限較低時才拉高到此值，絕不往下調
		];
		// 記住原本的記憶體限制
		$original_limit = (string) ini_get('memory_limit');

		// ⚠️ 只往上調、不往下調：舊版預設把上限「設成」128M，呼叫端程序原本若是 2048M
		// 反而被壓到 128M，長時間累積記憶體的 cron（例如每日扣點）會在跨過 128MB 時 Fatal
		$requested_limit = (string) ( $options['memory_limit'] ?? $default_options['memory_limit'] );
		$raised          = self::maybe_raise_memory_limit( $requested_limit );

		try {
			// 合併選項
			$options = \wp_parse_args( $options, $default_options );

			// 初始化結果統計
			$result = [
				'total'        => count($items),
				'success'      => 0,
				'failed'       => 0,
				'failed_items' => [],
			];

			// 分批處理
			$batch_size = max(1, (int) $options['batch_size']);
			$batches    = array_chunk($items, $batch_size);

			foreach ($batches as $batch_index => $batch) {
				// 處理每一批
				foreach ($batch as $index => $item) {
					$success = call_user_func($callback, $item, $index);

					if ($success) {
						++$result['success'];
					} else {
						++$result['failed'];
						$result['failed_items'][] = $item;
					}
				}

				// 如果不是最後一批，執行批次間操作
				if ($batch_index < count($batches) - 1) {
					// 清除快取，釋放記憶體
					if ($options['flush_cache']) {
						\wp_cache_flush();
					}

					// 暫停指定時間
					if ($options['pause_ms'] > 0) {
						usleep($options['pause_ms'] * 1000); // 轉換為微秒
					}
				}
			}
			return $result;
		} finally {
			// 有調過才恢復原本的記憶體限制；若 callback 執行期間又自行改過上限（例如
			// wp_raise_memory_limit() 拉得更高），尊重它的決定，不把上限覆蓋回去
			if ( $raised && (string) ini_get('memory_limit') === $requested_limit ) {
				// 目前用量已超過原上限時，PHP 8 會拒絕調降並噴 E_WARNING（可能被錯誤處理器
				// 轉成例外）；此時維持較高上限，只會更寬鬆
				if ( memory_get_usage( true ) < \wp_convert_hr_to_bytes( $original_limit ) ) {
					ini_set('memory_limit', $original_limit); // phpcs:ignore
				}
			}
		}
	}

	/**
	 * 只在「要求的上限」比目前上限高時才調整 memory_limit
	 *
	 * @param string $requested 要求的上限（例如 '512M'、'-1'），空字串表示不調整
	 * @return bool 是否有實際調整
	 */
	public static function maybe_raise_memory_limit( string $requested ): bool {
		if ( '' === $requested ) {
			return false;
		}

		$current = (string) ini_get('memory_limit');

		// 讀不到目前上限（理論上不會發生）時不動它，避免之後無法恢復；
		// 目前已無上限（-1）時，任何數值都只會變小
		if ( '' === $current || '-1' === $current ) {
			return false;
		}

		// wp_convert_hr_to_bytes() 定義在 wp-includes/load.php，WP 啟動早期即載入；
		// 保險起見仍提供後備，避免在極早期（例如 mu-plugin）被呼叫時 Fatal
		if ( ! \function_exists( 'wp_convert_hr_to_bytes' ) ) {
			return false;
		}

		$current_bytes   = \wp_convert_hr_to_bytes( $current );
		$requested_bytes = '-1' === $requested ? PHP_INT_MAX : \wp_convert_hr_to_bytes( $requested );

		if ( $requested_bytes <= $current_bytes ) {
			return false;
		}

		return false !== ini_set('memory_limit', $requested); // phpcs:ignore
	}

	/**
	 * Get taxonomy options
	 *
	 * @param array<string, mixed> $args 參數
	 * @see https://developer.wordpress.org/reference/functions/get_taxonomies/
	 * @return array<array{value: string, label: string, hierarchical: bool}>
	 */
	public static function get_taxonomy_options( array $args = [
		'object_type' => [ 'product' ],
		'public'      => true,
	] ): array {

		$taxonomies = \get_taxonomies(
		$args,
		'objects'
		);

		$object_taxonomies_array = [];

		foreach ( $taxonomies as $taxonomy ) {
			// 如果是商品屬性就不拿
			if (\str_starts_with($taxonomy->name, 'pa_')) {
				continue;
			}

			$object_taxonomies_array[] = [
				'value'              => $taxonomy->name,
				'label'              => $taxonomy->label,
				'hierarchical'       => $taxonomy->hierarchical, // 是否為階層式分類
				'publicly_queryable' => $taxonomy->publicly_queryable, // 是否為公開分類
			];
		}
		return $object_taxonomies_array;
	}

	/**
	 * 將陣列轉換為 HTML 表格
	 *
	 * @deprecated 使用 \J7\WpUtils\Classes\WP::array_to_html 取代
	 * @param array<string, mixed> $arr 要轉換的陣列
	 * @param array{
	 *  title?: string,
	 *  br?: bool,
	 * } $options 選項
	 * @return string
	 */
	public static function array_to_html( array $arr, array $options = [] ): string {
		$title = $options['title'] ?? null;
		$br    = $options['br'] ?? null;

		$html = '';

		if ( $title ) {
			$html .= "<h3>{$title}</h3>";
		}

		$html .= $br ? '' : '<table>';
		foreach ( $arr as $key => $value ) {
			try {
				$value_stringify = (string) match (gettype($value)) {
					'array' => json_encode($value),
					'object' => $value instanceof \stdClass ? json_encode($value) : $value::class,
					'boolean' => $value ? 'true' : 'false',
					'NULL' => 'null',
					default => (string) $value,
				};
			} catch (\Throwable $e) {
				\J7\WpUtils\Classes\WC::logger(
					$e->getMessage(),
					'error',
					[
						'arr' => $arr,
					]
					);
				$value_stringify = (string) json_encode($value);
			}

			if ( $br ) {
				$html .= "{$value_stringify}<br>";
				continue;
			}
			$html .= '<tr>';
			$html .= "<td>{$key}</td>";
			$html .= "<td>{$value_stringify}</td>";
			$html .= '</tr>';
		}

		$html .= $br ? '' : '</table>';

		return $html;
	}


	/**
	 * 格式化 SQL 語句
	 * 移除 \n\r\t 斷行、tab 產生的文字
	 *
	 * @param string $sql SQL 語句
	 * @return string
	 */
	public static function format_sql( string $sql ): string {
		$formatted = preg_replace('/\s+/', ' ', trim($sql));
		return (string) \wp_unslash( $formatted ?? $sql );
	}
}
