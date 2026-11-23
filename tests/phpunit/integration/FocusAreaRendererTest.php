<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\CommunityRequests\Tests\Integration;

use MediaWiki\Extension\CommunityRequests\FocusArea\FocusArea;
use MediaWiki\Extension\CommunityRequests\FocusArea\FocusAreaStore;
use MediaWiki\Extension\CommunityRequests\WishlistConfig;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @group CommunityRequests
 * @group Database
 * @covers \MediaWiki\Extension\CommunityRequests\FocusArea\FocusAreaRenderer
 * @covers \MediaWiki\Extension\CommunityRequests\AbstractRenderer
 * @covers \MediaWiki\Extension\CommunityRequests\RendererFactory
 */
class FocusAreaRendererTest extends MediaWikiIntegrationTestCase {
	use WishlistTestTrait;

	protected function getStore(): FocusAreaStore {
		return $this->getServiceContainer()->get( 'CommunityRequests.FocusAreaStore' );
	}

	/**
	 * Test that a focus area can be created from a wiki page.
	 */
	public function testCreateFocusAreaFromWikiPage(): void {
		$focusArea = $this->insertTestFocusArea( null, 'en', [
			FocusArea::PARAM_TITLE => 'Test Focus Area',
			FocusArea::PARAM_STATUS => 'in-progress',
			FocusArea::PARAM_SHORT_DESCRIPTION => 'A brief description of the focus area.',
			FocusArea::PARAM_CREATED => '2023-10-01T12:00:00Z',
		] );
		$this->assertGreaterThan( 0, $focusArea->getPage()->getId() );
		$this->assertSame( $this->config->getStatusIdFromWikitextVal( 'in-progress' ), $focusArea->getStatus() );
		$this->assertSame( 'Test Focus Area', $focusArea->getTitle() );
		$this->assertSame( 'A brief description of the focus area.', $focusArea->getShortDescription() );
		$this->assertSame( '2023-10-01T12:00:00Z', $focusArea->getCreated() );
	}

	public function testExtensionTagInFieldsParsoid(): void {
		$focusArea = $this->insertTestFocusArea( null, 'en', [
			FocusArea::PARAM_DESCRIPTION => 'Code: <pre>x & y</pre> done. See [[Main Page]].',
			FocusArea::PARAM_OWNERS => '[[Main Page]] owners',
			FocusArea::PARAM_VOLUNTEERS => 'Volunteers use <pre>v</pre>',
		] );
		$parserOptions = ParserOptions::newFromAnon();
		$parserOptions->setUseParsoid();
		$text = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $focusArea->getPage() )
			->getParserOutput( $parserOptions )
			->getContentHolderText();
		$this->assertStringNotContainsString( 'UNIQ', $text );
		$this->assertStringNotContainsString( '<!--LINK', $text );
		$this->assertStringContainsString( '<pre>x &amp; y</pre>', $text );
		$this->assertStringContainsString( '<pre>v</pre>', $text );
		$this->assertStringContainsString( 'Main Page</a>', $text );
	}

	public function testWishCountMarkerReplacedOnIndex(): void {
		$this->insertTestFocusArea();
		$indexTitle = Title::newFromText( $this->config->getFocusAreaIndexPage() );
		$this->insertPage( $indexTitle, '{{#CommunityRequests:focus-area-index|lang=en}}' );

		foreach ( [ true, false ] as $useParsoid ) {
			$parserOptions = ParserOptions::newFromAnon();
			$parserOptions->setUserLang( 'qqx' );
			if ( $useParsoid ) {
				$parserOptions->setUseParsoid();
			}
			$text = $this->getServiceContainer()->getWikiPageFactory()
				->newFromTitle( $indexTitle )
				->getParserOutput( $parserOptions, null, true )
				->getContentHolderText();
			$parser = $useParsoid ? 'Parsoid' : 'legacy';
			$this->assertStringNotContainsString( 'UNIQ', $text, "$parser output has a strip marker" );
			$this->assertStringContainsString(
				'(communityrequests-focus-area-view-wishes: 0, 0)',
				$text,
				"$parser output is missing the wish count"
			);
		}
	}

	public function testIndexFocusAreasDisabled(): void {
		$this->overrideConfigValue( WishlistConfig::FOCUS_AREAS_ENABLED, false );
		$this->insertTestFocusArea();
		$indexTitle = Title::newFromText( $this->config->getFocusAreaIndexPage() );
		$this->insertPage( $indexTitle, '{{#CommunityRequests:focus-area-index|lang=en}}' );
		$text = $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $indexTitle )
			->getParserOutput( ParserOptions::newFromAnon(), null, true )
			->getContentHolderText();
		$this->assertStringContainsString( 'Test Focus Area', $text );
	}

	/**
	 * @dataProvider provideTestErrorCategory
	 */
	public function testErrorCategory( string $wikitext, bool $shouldBeInCategory, bool $enabled = true ): void {
		if ( !$enabled ) {
			$this->overrideConfigValue( WishlistConfig::FOCUS_AREAS_ENABLED, false );
		}
		$ret = $this->insertPage(
			Title::newFromText( $this->config->getFocusAreaPagePrefix() . '123' ),
			$wikitext,
			NS_MAIN
		);
		$categories = array_keys( $ret['title']->getParentCategories() );
		$this->assertContains( 'Category:Community_Wishlist/Focus_areas', $categories );
		if ( $shouldBeInCategory ) {
			$this->assertContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		} else {
			$this->assertNotContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		}
	}

	// phpcs:disable Generic.Files.LineLength.TooLong
	public static function provideTestErrorCategory(): array {
		return [
			'valid focus area' => [
				'{{#CommunityRequests: focus-area | title=Valid FA | status=under-review | created=2023-10-01T12:00:00Z | baselang=en | description=A valid FA}}',
				false,
			],
			'missing title' => [
				'{{#CommunityRequests: focus-area | status=under-review | created=2023-10-01T12:00:00Z | baselang=en }}',
				true,
			],
			'unknown status' => [
				'{{#CommunityRequests: focus-area | title=Invalid Status FA | status=bogus | created=2023-10-01T12:00:00Z | baselang=en | description=Unknown status}}',
				true,
			],
			'focus areas disabled' => [
				'{{#CommunityRequests: focus-area | title=FA when disabled | status=under-review | created=2023-10-01T12:00:00Z | baselang=en | description=Focus areas are disabled}}',
				false,
				false,
			],
		];
	}

	// phpcs:enable Generic.Files.LineLength.TooLong

	public function testTrackingCategories(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'Translate' );

		$focusAreaTitle = Title::newFromText( $this->config->getFocusAreaPagePrefix() . '456' );
		$this->insertTestFocusArea( $focusAreaTitle, 'fr', [
			FocusArea::PARAM_TITLE => '<translate>Test Focus Area</translate>',
		] );
		$categories = array_keys( $focusAreaTitle->getParentCategories() );
		$this->assertContains( 'Category:Community_Wishlist/Focus_areas', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist/Focus_areas/fr', $categories );
		$this->assertNotContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		// Add translation
		$focusAreaDe = $this->insertTestFocusArea( $focusAreaTitle, 'de', [
			FocusArea::PARAM_TITLE => 'Test Focus Area auf Deutsch',
			FocusArea::PARAM_BASE_LANG => 'fr',
		] );
		$categories = array_keys(
			Title::newFromPageReference( $focusAreaDe->getTranslationSubpage() )->getParentCategories()
		);
		$this->assertNotContains( 'Category:Community_Wishlist/Focus_areas', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Focus_areas/de', $categories );
		$this->assertNotContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist', $categories );
	}

	public function testFocusAreasDisabled(): void {
		$this->overrideConfigValue( WishlistConfig::FOCUS_AREAS_ENABLED, false );
		$focusArea = $this->insertTestFocusArea();
		$this->assertGreaterThan( 0, $focusArea->getPage()->getId() );
		$this->assertSame( 'Test Focus Area', $focusArea->getTitle() );
	}
}
