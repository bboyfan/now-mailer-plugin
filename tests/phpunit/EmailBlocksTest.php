<?php
/**
 * Email-safe rendering of Gutenberg blocks.
 *
 * @package NowCRM
 */

use NowCRM\Editor\Patterns;
use NowCRM\Email\EmailRenderer;

final class EmailBlocksTest extends NowCrmTestCase {

	private function render_blocks( string $blocks ): string {
		return ( new EmailRenderer() )->render_blocks( $blocks );
	}

	public function test_columns_are_rendered_as_a_table_not_flexbox(): void {
		$blocks = '<!-- wp:columns --><div class="wp-block-columns">'
			. '<!-- wp:column {"width":"33.33%"} --><div class="wp-block-column"><!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column {"width":"33.33%"} --><div class="wp-block-column"><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column {"width":"33.34%"} --><div class="wp-block-column"><!-- wp:paragraph --><p>Three</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringNotContainsString( 'wp-block-columns', $html );
		$this->assertStringNotContainsString( 'display:flex', $html );
		$this->assertStringContainsString( 'nowcrm-columns--stack', $html, 'Mobile stacking class is present.' );
		$this->assertSame( 3, substr_count( $html, 'class="nowcrm-column"' ) );
		$this->assertSame( 3, substr_count( $html, '<td ' ) );
		$this->assertStringContainsString( 'width="33.33%"', $html );
	}

	public function test_group_background_and_padding_are_inline(): void {
		$blocks = '<!-- wp:group {"style":{"color":{"background":"#edf5f0"},"spacing":{"padding":{"top":"24px","right":"24px","bottom":"22px","left":"24px"}}}} -->'
			. '<div class="wp-block-group"><!-- wp:paragraph --><p>Notes</p><!-- /wp:paragraph --></div><!-- /wp:group -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringContainsString( 'background-color:#edf5f0', $html );
		$this->assertStringContainsString( 'padding:24px 24px 22px 24px', $html );
		$this->assertStringContainsString( 'Notes', $html );
	}

	public function test_buttons_are_rendered_as_anchors_with_inline_colours(): void {
		$blocks = '<!-- wp:buttons {"layout":{"justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"text":"Buy","url":"https://example.test/shop","style":{"color":{"background":"#243e31","text":"#ffffff"},"border":{"radius":"4px"}}} -->'
			. '<div class="wp-block-button"><a class="wp-block-button__link" href="https://example.test/shop">Buy</a></div>'
			. '<!-- /wp:button --></div><!-- /wp:buttons -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringContainsString( 'href="https://example.test/shop"', $html );
		$this->assertStringContainsString( 'background-color:#243e31', $html );
		$this->assertStringContainsString( 'color:#ffffff', $html );
		$this->assertStringContainsString( 'border-radius:4px', $html );
		$this->assertStringNotContainsString( 'wp-block-button__link', $html );
	}

	public function test_wrapper_has_mobile_stacking_but_no_generic_cell_borders(): void {
		$blocks = '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:column --></div><!-- /wp:columns -->';

		$html = ( new EmailRenderer() )->render(
			array(
				'mode'     => 'blocks',
				'content'  => $blocks,
				'subject'  => 'Test',
				'footer_text' => 'Footer',
				'design'   => array( 'body' => '', 'content' => '', 'heading' => '', 'text' => '', 'link' => '' ),
			),
			array( 'email' => 'test@example.test', 'unsubscribe_url' => 'https://example.test/u' )
		)['html'];

		$this->assertStringContainsString( '@media only screen and (max-width:600px)', $html );
		$this->assertStringContainsString( '.nowcrm-columns--stack', $html );
		$this->assertStringNotContainsString( '.nowcrm-body td{border', $html );
	}

	public function test_paragraph_typography_and_colour_are_inlined(): void {
		$blocks = '<!-- wp:paragraph {"style":{"typography":{"fontSize":"18px","lineHeight":"1.7"},"color":{"text":"#123456"}}} -->'
			. '<p>Styled</p><!-- /wp:paragraph -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringContainsString( 'font-size:18px', $html );
		$this->assertStringContainsString( 'line-height:1.7', $html );
		$this->assertStringContainsString( 'color:#123456', $html );
	}

	public function test_font_family_and_preset_sizes_resolve_to_email_tokens(): void {
		$blocks = '<!-- wp:paragraph {"style":{"typography":{"fontSize":"var:preset|font-size|x-large","fontFamily":"var:preset|font-family|sans"},"spacing":{"margin":{"top":"var:preset|spacing|40"}}}} -->'
			. '<p style="font-size:var:preset|font-size|x-large">Token</p><!-- /wp:paragraph -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringContainsString( 'font-size:26px', $html );
		$this->assertStringContainsString( 'font-family:', $html );
		$this->assertStringContainsString( 'PingFang TC', $html );
		$this->assertStringContainsString( 'margin:40px 0 0 0', $html );
		$this->assertStringNotContainsString( 'var:', $html );
	}

	public function test_section_patterns_are_registered_for_the_editor_only(): void {
		$registry = WP_Block_Patterns_Registry::get_instance();

		foreach ( array( 'nowcrm/hero', 'nowcrm/product-grid', 'nowcrm/cta' ) as $name ) {
			$pattern = $registry->get_registered( $name );
			$this->assertIsArray( $pattern, $name . ' is registered.' );
			$this->assertSame( array( 'nowcrm_editor' ), $pattern['postTypes'] );
			$this->assertSame( array( 'nowcrm-email' ), $pattern['categories'] );
		}
	}

	public function test_section_patterns_render_as_email_tables(): void {
		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'nowcrm/product-grid' );
		$this->assertIsArray( $pattern );

		$html = $this->render_blocks( (string) $pattern['content'] );

		$this->assertStringContainsString( '<table', $html );
		$this->assertStringContainsString( 'nowcrm-columns--stack', $html );
		$this->assertStringNotContainsString( 'wp-block-columns', $html );
		$this->assertStringNotContainsString( 'display:flex', $html );
		$this->assertStringNotContainsString( 'var:', $html );
		$this->assertStringNotContainsString( 'clamp(', $html );
		$this->assertStringNotContainsString( 'rem;', $html );
	}

	public function test_editor_settings_use_pixel_tokens_only_for_editor_posts(): void {
		$patterns = new Patterns();
		$settings = $patterns->editor_settings(
			array( '__experimentalFeatures' => array() ),
			(object) array( 'post' => (object) array( 'post_type' => 'nowcrm_editor' ) )
		);

		$this->assertSame( '14px', $settings['fontSizes'][0]['size'] );
		$this->assertSame( '40px', $settings['spacingSizes'][3]['size'] );
		$this->assertSame( 'sans', $settings['fontFamilies'][0]['slug'] );

		$unchanged = $patterns->editor_settings(
			array( 'fontSizes' => array( 'untouched' ) ),
			(object) array( 'post' => (object) array( 'post_type' => 'post' ) )
		);
		$this->assertSame( array( 'untouched' ), $unchanged['fontSizes'] );
	}

	public function test_paragraph_sanitizes_active_content_and_keeps_nested_formatting(): void {
		$blocks = '<!-- wp:paragraph -->'
			. '<p>Intro <strong>bold</strong> <a href="https://example.test/story" onclick="alert(1)">link</a> '
			. '<script>alert(2)</script><span onmouseover="alert(3)">hover</span> '
			. '<a href="javascript:alert(4)">unsafe</a></p>'
			. '<!-- /wp:paragraph -->';

		$html = $this->render_blocks( $blocks );

		$this->assertStringContainsString( '<strong>bold</strong>', $html );
		$this->assertStringContainsString( 'href="https://example.test/story"', $html );
		$this->assertStringContainsString( '>link</a>', $html );
		$this->assertStringContainsString( '>hover</span>', $html );
		$this->assertStringNotContainsString( '<script', strtolower( $html ) );
		$this->assertStringNotContainsString( 'onclick', strtolower( $html ) );
		$this->assertStringNotContainsString( 'onmouseover', strtolower( $html ) );
		$this->assertStringNotContainsString( 'javascript:', strtolower( $html ) );
	}

	public function test_complete_document_keeps_doctype_css_child_selector_and_structure(): void {
		$document = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
			. '<style>.outer > .inner{color:#123456;} .outer > .inner > strong{font-weight:bold;}</style>'
			. '<script>alert("head")</script></head>'
			. '<body class="mail"><div class="outer"><div class="inner"><strong>Hello</strong>'
			. '<script>alert("body")</script></div></div></body></html>';

		$html = ( new EmailRenderer() )->render(
			array(
				'mode'    => 'html',
				'content' => $document,
			),
			array( 'email' => 'test@example.test', 'unsubscribe_url' => 'https://example.test/u' )
		)['html'];

		$this->assertStringContainsString( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( '.outer > .inner{color:#123456;}', $html );
		$this->assertStringContainsString( '.outer > .inner > strong{font-weight:bold;}', $html );
		$this->assertStringContainsString( '<body class="mail">', $html );
		$this->assertStringContainsString( '<div class="outer"><div class="inner"><strong>Hello</strong>', $html );
		$this->assertStringNotContainsString( '<script', strtolower( $html ) );
		$this->assertStringNotContainsString( 'alert(', $html );
	}
}
