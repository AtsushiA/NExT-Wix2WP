<?php
/**
 * NExT_Wix2WP_API のユニットテスト。
 *
 * @package NExT_Wix2WP
 */

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

/**
 * RSS フィード URL 解決のテスト。
 */
class WixApiTest extends TestCase {

	/**
	 * Brain Monkey と WP 関数スタブを準備する。
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'wp_parse_url' )->alias(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);
		// フォールバック候補はすべて見つからない扱いにする.
		Functions\when( 'wp_remote_head' )->justReturn( new WP_Error( 'http', 'not found' ) );
		// 内部アドレスを拒否する wp_http_validate_url の簡易スタブ.
		Functions\when( 'wp_http_validate_url' )->alias(
			static function ( $url ) {
				$host = parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				if ( ! $host || in_array( $host, array( '127.0.0.1', 'localhost', '169.254.169.254' ), true ) ) {
					return false;
				}
				return $url;
			}
		);
	}

	/**
	 * Brain Monkey を後始末する。
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * ブログ HTML の link タグから RSS URL を解決する private メソッドを呼ぶ。
	 *
	 * @param string $html ブログページの HTML。
	 * @return string|WP_Error
	 */
	private function resolve_with_html( $html ) {
		Functions\when( 'wp_remote_get' )->justReturn( array( 'body' => $html ) );

		$api    = new NExT_Wix2WP_API( 'https://example.com/blog-1' );
		$method = new ReflectionMethod( $api, 'resolve_rss_url' );
		$method->setAccessible( true );

		return $method->invoke( $api );
	}

	/**
	 * 公開ホストの RSS URL はそのまま採用されること。
	 */
	public function test_public_feed_url_is_accepted(): void {
		$result = $this->resolve_with_html(
			'<link rel="alternate" type="application/rss+xml" href="https://example.com/blog-feed.xml">'
		);

		$this->assertSame( 'https://example.com/blog-feed.xml', $result );
	}

	/**
	 * 相対パスの RSS URL はブログのホストで補完されること。
	 */
	public function test_relative_feed_url_is_resolved_against_base(): void {
		$result = $this->resolve_with_html(
			'<link rel="alternate" type="application/rss+xml" href="/blog-feed.xml">'
		);

		$this->assertSame( 'https://example.com/blog-feed.xml', $result );
	}

	/**
	 * 内部ネットワークを指す RSS URL は採用されないこと（SSRF 対策）。
	 */
	public function test_internal_feed_url_is_rejected(): void {
		$result = $this->resolve_with_html(
			'<link rel="alternate" type="application/rss+xml" href="http://169.254.169.254/latest/meta-data/">'
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rss_not_found', $result->code );
	}
}
