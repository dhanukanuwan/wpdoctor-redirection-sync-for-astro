<?php
/**
 * Unit tests for the Markdown of release notes and readme sections.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Updater\Markdown;

/**
 * Release notes as changesets writes them, and readme sections, become HTML with nothing in it
 * but what the converter writes: any HTML in the text is escaped.
 */
final class MarkdownTest extends TestCase {

	/**
	 * Markdown, and the HTML it becomes.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function conversions(): array {
		return array(
			'a paragraph over lines'         => array( "One line\nand the next.\n\nAnother.", "<p>One line and the next.</p>\n<p>Another.</p>" ),
			'headings two levels down'       => array( "# One\n### Three\n###### Six", "<h3>One</h3>\n<h5>Three</h5>\n<h6>Six</h6>" ),
			'closing hashes'                 => array( '## Two ##', '<h4>Two</h4>' ),
			'a readme heading'               => array( '= 1.2.3 =', '<h4>1.2.3</h4>' ),
			'a list'                         => array( "- one\n* two\n+ three", '<ul><li>one</li><li>two</li><li>three</li></ul>' ),
			'an ordered list'                => array( "1. one\n2) two", '<ol><li>one</li><li>two</li></ol>' ),
			'an item over lines'             => array( "- one\n  and more\n- two", '<ul><li>one and more</li><li>two</li></ul>' ),
			'a nested item, flat'            => array( "- one\n  - inner\n- two", '<ul><li>one</li><li>inner</li><li>two</li></ul>' ),
			'a list after a paragraph'       => array( "Text\n- item", "<p>Text</p>\n<ul><li>item</li></ul>" ),
			'a list, then an ordered one'    => array( "- a\n1. b", "<ul><li>a</li></ul>\n<ol><li>b</li></ol>" ),
			'a code block'                   => array( "```php\n<?php echo 1;\n\n```", '<pre><code>&lt;?php echo 1;' . "\n" . '</code></pre>' ),
			'an unclosed code block'         => array( "~~~\ncode", '<pre><code>code</code></pre>' ),
			'code spans'                     => array( 'Run `wp **not bold**` now.', '<p>Run <code>wp **not bold**</code> now.</p>' ),
			'double backticks'               => array( 'A ``co`de`` span.', '<p>A <code>co`de</code> span.</p>' ),
			'bold and emphasis'              => array( '**Bold**, *emphasis* and 2 * 3 * 4.', '<p><strong>Bold</strong>, <em>emphasis</em> and 2 * 3 * 4.</p>' ),
			'a link'                         => array( 'See [the docs](https://wpdoctor.se/docs?a=1&b=2).', '<p>See <a href="https://wpdoctor.se/docs?a=1&amp;b=2">the docs</a>.</p>' ),
			'a link that is not http'        => array( '[click](javascript:alert(1))', '<p>[click](javascript:alert(1))</p>' ),
			'a link with a quote in its URL' => array( '[x](https://example.com/"onmouseover="a)', '<p><a href="https://example.com/&quot;onmouseover=&quot;a">x</a></p>' ),
			'HTML is escaped'                => array( '<script>alert("x")</script> & <b>', '<p>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &lt;b&gt;</p>' ),
			'HTML in a heading and a list'   => array( "# <i>x</i>\n- <img src=x>", "<h3>&lt;i&gt;x&lt;/i&gt;</h3>\n<ul><li>&lt;img src=x&gt;</li></ul>" ),
			'a NUL byte in the text'         => array( "a\x00b `c`", '<p>ab <code>c</code></p>' ),
			'Windows line endings'           => array( "# T\r\n\r\n- a\r\n- b", "<h3>T</h3>\n<ul><li>a</li><li>b</li></ul>" ),
			'nothing'                        => array( "\n\n", '' ),
			'a changesets entry with links'  => array(
				"### Minor Changes\n\n- [#6](https://github.com/example/plugin/pull/6) [`2b06c26`](https://github.com/example/plugin/commit/2b06c26) Thanks [@someone](https://github.com/someone)! - Adds the status panel.",
				"<h5>Minor Changes</h5>\n<ul><li><a href=\"https://github.com/example/plugin/pull/6\">#6</a> <a href=\"https://github.com/example/plugin/commit/2b06c26\"><code>2b06c26</code></a> Thanks <a href=\"https://github.com/someone\">@someone</a>! - Adds the status panel.</li></ul>",
			),
		);
	}

	/**
	 * Each piece of Markdown becomes its HTML.
	 *
	 * @param string $markdown The Markdown.
	 * @param string $html     The HTML.
	 */
	#[DataProvider( 'conversions' )]
	public function test_markdown_as_html( string $markdown, string $html ): void {
		$this->assertSame( $html, Markdown::to_html( $markdown ) );
	}
}
