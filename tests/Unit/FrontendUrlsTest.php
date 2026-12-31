<?php
/**
 * Unit tests for the frontend URLs.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;

/**
 * Frontend URLs are absolute https URLs (http on local hosts only), normalized so the same
 * frontend is always written the same way.
 */
final class FrontendUrlsTest extends TestCase {

	/**
	 * Valid URLs and their normalized form.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function valid(): array {
		return array(
			'https'                        => array( 'https://www.example.com', 'https://www.example.com' ),
			'a trailing slash is dropped'  => array( 'https://www.example.com/', 'https://www.example.com' ),
			'scheme and host in lowercase' => array( 'HTTPS://WWW.Example.COM', 'https://www.example.com' ),
			'the path keeps its case'      => array( 'https://example.com/Site/', 'https://example.com/Site' ),
			'a path'                       => array( 'https://example.com/en/site', 'https://example.com/en/site' ),
			'a port'                       => array( 'https://example.com:8443', 'https://example.com:8443' ),
			'the default port is dropped'  => array( 'https://example.com:443/', 'https://example.com' ),
			'http on localhost'            => array( 'http://localhost:4321', 'http://localhost:4321' ),
			'http on a .localhost name'    => array( 'http://site.localhost', 'http://site.localhost' ),
			'http on 127.0.0.1'            => array( 'http://127.0.0.1:4321/', 'http://127.0.0.1:4321' ),
			'http on another loopback'     => array( 'http://127.1.2.3', 'http://127.1.2.3' ),
			'http on [::1]'                => array( 'http://[::1]:4321', 'http://[::1]:4321' ),
			'http on its default port'     => array( 'http://localhost:80', 'http://localhost' ),
			'https on localhost'           => array( 'https://localhost', 'https://localhost' ),
			'an IPv6 address'              => array( 'https://[2001:DB8::1]', 'https://[2001:db8::1]' ),
			'an IPv4 address'              => array( 'https://192.0.2.10', 'https://192.0.2.10' ),
			'a punycode name'              => array( 'https://xn--bcher-kva.example', 'https://xn--bcher-kva.example' ),
			'a percent-encoded path'       => array( 'https://example.com/caf%C3%A9', 'https://example.com/caf%C3%A9' ),
			'several slashes are trimmed'  => array( 'https://example.com/site//', 'https://example.com/site' ),
		);
	}

	/**
	 * A valid URL is accepted in its normalized form.
	 *
	 * @param string $url      The URL.
	 * @param string $expected Its normalized form.
	 */
	#[DataProvider( 'valid' )]
	public function test_valid_urls_are_normalized( string $url, string $expected ): void {
		$this->assertSame( $expected, FrontendUrls::normalize( $url ) );
	}

	/**
	 * URLs that are refused.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid(): array {
		return array(
			'http on a public host'               => array( 'http://www.example.com' ),
			'http on a name with localhost in it' => array( 'http://localhost.example.com' ),
			'http on a private address'           => array( 'http://192.168.1.10' ),
			'no scheme'                           => array( 'www.example.com' ),
			'a relative path'                     => array( '/site' ),
			'scheme-relative'                     => array( '//www.example.com' ),
			'another scheme'                      => array( 'ftp://example.com' ),
			'javascript'                          => array( 'javascript:alert(1)' ),
			'credentials'                         => array( 'https://user:secret@example.com' ),
			'a user name'                         => array( 'https://user@example.com' ),
			'a query string'                      => array( 'https://example.com/?preview=1' ),
			'an empty query string'               => array( 'https://example.com/?' ),
			'a fragment'                          => array( 'https://example.com/#top' ),
			'a space'                             => array( 'https://exa mple.com' ),
			'a tab'                               => array( "https://example.com/\tsite" ),
			'a non-ASCII host'                    => array( 'https://bücher.example' ),
			'a non-ASCII path'                    => array( 'https://example.com/café' ),
			'an underscore in the host'           => array( 'https://my_site.example.com' ),
			'a label starting with a hyphen'      => array( 'https://-site.example.com' ),
			'an empty label'                      => array( 'https://site..example.com' ),
			'no host'                             => array( 'https://' ),
			'a bad port'                          => array( 'https://example.com:99999' ),
			'a bad IPv6 address'                  => array( 'https://[2001:db8::zz]' ),
			'an unclosed IPv6 bracket'            => array( 'https://[::1' ),
			'too long'                            => array( 'https://example.com/' . str_repeat( 'a', FrontendUrls::MAX_LENGTH ) ),
			'empty'                               => array( '' ),
		);
	}

	/**
	 * An invalid URL is refused.
	 *
	 * @param string $url The URL.
	 */
	#[DataProvider( 'invalid' )]
	public function test_invalid_urls_are_refused( string $url ): void {
		$this->assertNull( FrontendUrls::normalize( $url ) );
	}

	/**
	 * The form's text is read line by line: blank lines are skipped, repeats dropped, and invalid
	 * lines reported as typed.
	 */
	public function test_parse_reads_one_url_per_line(): void {
		$this->assertSame(
			array(
				'urls'    => array( 'https://www.example.com', 'http://localhost:4321' ),
				'invalid' => array( 'http://staging.example.com', 'not a url' ),
			),
			FrontendUrls::parse( "https://www.example.com/\r\n\n  http://localhost:4321  \nhttp://staging.example.com\nHTTPS://WWW.EXAMPLE.COM\nnot a url\n" )
		);
	}

	/**
	 * A list, as stored or as given by code, is read the same way; entries that aren't strings
	 * are invalid.
	 */
	public function test_parse_reads_a_list(): void {
		$this->assertSame(
			array(
				'urls'    => array( 'https://a.example.com', 'https://b.example.com' ),
				'invalid' => array( '42', 'array' ),
			),
			FrontendUrls::parse(
				array(
					'x' => 'https://a.example.com',
					'https://b.example.com/',
					42,
					array( 'https://c.example.com' ),
					'',
				)
			)
		);
	}

	/**
	 * Anything else is an empty list.
	 */
	public function test_parse_reads_nothing_from_other_values(): void {
		$empty = array(
			'urls'    => array(),
			'invalid' => array(),
		);
		$this->assertSame( $empty, FrontendUrls::parse( null ) );
		$this->assertSame( $empty, FrontendUrls::parse( false ) );
		$this->assertSame( $empty, FrontendUrls::parse( "\n \n" ) );
	}

	/**
	 * Local hosts are recognized; look-alikes are not.
	 */
	public function test_local_hosts(): void {
		foreach ( array( 'localhost', 'astro.localhost', '127.0.0.1', '127.255.255.254', '[::1]' ) as $host ) {
			$this->assertTrue( FrontendUrls::is_local_host( $host ), $host );
		}
		foreach ( array( 'localhost.example.com', 'mylocalhost', '127.0.0.256', '128.0.0.1', '[::2]', '0.0.0.0' ) as $host ) {
			$this->assertFalse( FrontendUrls::is_local_host( $host ), $host );
		}
	}
}
