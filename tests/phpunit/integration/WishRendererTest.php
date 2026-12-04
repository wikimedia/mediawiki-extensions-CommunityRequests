<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\CommunityRequests\Tests\Integration;

use MediaWiki\Extension\CommunityRequests\Wish\Wish;
use MediaWiki\Extension\CommunityRequests\Wish\WishStore;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @group CommunityRequests
 * @group Database
 * @covers \MediaWiki\Extension\CommunityRequests\HookHandler\CommunityRequestsHooks
 * @covers \MediaWiki\Extension\CommunityRequests\Wish\WishRenderer
 * @covers \MediaWiki\Extension\CommunityRequests\Wish\WishStore
 * @covers \MediaWiki\Extension\CommunityRequests\AbstractRenderer
 * @covers \MediaWiki\Extension\CommunityRequests\AbstractWishlistStore
 * @covers \MediaWiki\Extension\CommunityRequests\RendererFactory
 */
class WishRendererTest extends MediaWikiIntegrationTestCase {
	use WishlistTestTrait;

	protected function getStore(): WishStore {
		return $this->getServiceContainer()->get( 'CommunityRequests.WishStore' );
	}

	protected function getWikiPageFactory(): WikiPageFactory {
		return $this->getServiceContainer()->getWikiPageFactory();
	}

	/**
	 * Test that a wish can be created from a wiki page.
	 */
	public function testCreateWishFromWikiPage(): void {
		$user = $this->getTestUser()->getUser();
		$wish = $this->insertTestWish( null, 'en', [
			Wish::PARAM_TYPE => 'change',
			Wish::PARAM_STATUS => 'in-progress',
			Wish::PARAM_TITLE => 'Test Wish',
			Wish::PARAM_DESCRIPTION => 'This is a [[test]] {{wish}}.',
			Wish::PARAM_TAGS => 'multimedia',
			Wish::PARAM_CREATED => '2023-10-01T12:00:00Z',
			Wish::PARAM_PROPOSER => $user->getName(),
		] );

		$this->assertSame( 'Test Wish', $wish->getTitle() );
		$this->assertSame( $this->config->getStatusIdFromWikitextVal( 'in-progress' ), $wish->getStatus() );
		$this->assertSame( $this->config->getWishTypeIdFromWikitextVal( 'change' ), $wish->getType() );
		$this->assertSame( [ $this->config->getTagIdFromWikitextVal( 'multimedia' ) ], $wish->getTags() );
		$this->assertSame( $user->getName(), $wish->getProposer()->getName() );
		$this->assertSame( '2023-10-01T12:00:00Z', $wish->getCreated() );
	}

	public function testCategories(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'Translate' );

		$wishTitle = Title::newFromText( $this->config->getWishPagePrefix() . '123' );
		$this->insertTestWish( $wishTitle, 'fr', [
			Wish::PARAM_TITLE => '<translate>Test title</translate>',
			Wish::PARAM_TAGS => 'multimedia,notifications',
		] );
		$categories = array_keys( $wishTitle->getParentCategories() );
		$this->assertContains( 'Category:Community_Wishlist/Wishes', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist/Wishes/fr', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Wishes/Multimedia_and_Commons', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Wishes/Notifications', $categories );
		$this->assertNotContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist', $categories );
		// Add translation
		$wishDe = $this->insertTestWish( $wishTitle, 'de', [
			Wish::PARAM_TITLE => 'Test title auf Deutsch',
			Wish::PARAM_TAGS => 'multimedia,notifications',
			Wish::PARAM_BASE_LANG => 'fr',
		] );
		$categories = array_keys(
			Title::newFromPageReference( $wishDe->getTranslationSubpage() )->getParentCategories()
		);
		$this->assertNotContains( 'Category:Community_Wishlist/Wishes', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Wishes/de', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Wishes/Multimedia_and_Commons/de', $categories );
		$this->assertContains( 'Category:Community_Wishlist/Wishes/Notifications/de', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist', $categories );

		// Add new wish with a missing title
		$invalidTitle = Title::newFromText( $this->config->getWishPagePrefix() . '124' );
		$this->insertTestWish( $invalidTitle, 'en', [ Wish::PARAM_TITLE => '' ] );
		$categories = array_keys( $invalidTitle->getParentCategories() );
		$this->assertContains( 'Category:Community_Wishlist/Wishes', $categories );
		$this->assertContains( 'Category:Pages_with_Community_Wishlist_errors', $categories );
		$this->assertNotContains( 'Category:Community_Wishlist', $categories );
	}

	/**
	 * @dataProvider provideStatusChipRendering
	 */
	public function testStatusChipRendering( string $entityType, string $status ): void {
		$prefix = $entityType === 'wish'
			? $this->config->getWishPagePrefix()
			: $this->config->getFocusAreaPagePrefix();

		$proposer = $this->getTestUser()->getUser()->getName();

		$page = $this->insertPage(
			Title::newFromText( $prefix . '123' ),
			"{{#CommunityRequests: {$entityType} | title=Test | status={$status} | type=change" .
				" | proposer={$proposer} | created=2026-09-10T12:00:00Z | baselang=en | description=Test }}"
		);
		$output = $this->getWikiPageFactory()
			->newFromTitle( $page['title'] )
			->getParserOutput();

		$this->assertStringContainsString(
			"class=\"ext-communityrequests-{$entityType}\"",
			$output->getContentHolderText()
		);

		$html = $output->getIndicators()["{$entityType}-status"] ?? '';
		$chipClass = "cdx-info-chip ext-communityrequests-{$entityType}--status";

		if ( $status === 'community-opportunity' ) {
			$this->assertStringContainsString( $chipClass, $html );
			$this->assertStringContainsString( 'Help welcome', $html );
			$this->assertStringNotContainsString( 'Invalid status:', $html );
		} elseif ( $status === 'in-progress' ) {
			$this->assertStringContainsString( $chipClass, $html );
			$this->assertStringContainsString( 'In progress', $html );
			$this->assertStringNotContainsString( 'Invalid status:', $html );
		} elseif ( $status === 'bogus' ) {
			$this->assertStringContainsString( $chipClass, $html );
			$this->assertStringContainsString( 'Proposed wish', $html );
			$this->assertStringContainsString( 'Invalid status:', $html );
		} else {
			$this->assertStringContainsString( $chipClass, $html );
			$this->assertStringContainsString( 'Proposed wish', $html );
			$this->assertStringNotContainsString( 'Invalid status:', $html );
		}
	}

	/**
	 * @return array<string,array<int,string>>
	 */
	public static function provideStatusChipRendering(): array {
		return [
			'wish proposed' => [ 'wish', 'under-review' ],
			'wish in progress' => [ 'wish', 'in-progress' ],
			'wish help welcome' => [ 'wish', 'community-opportunity' ],
			'wish invalid status' => [ 'wish', 'bogus' ],
			'focus area proposed' => [ 'focus-area', 'under-review' ],
			'focus area in progress' => [ 'focus-area', 'in-progress' ],
			'focus area help welcome' => [ 'focus-area', 'community-opportunity' ],
			'focus area invalid status' => [ 'focus-area', 'bogus' ],
		];
	}

	/**
	 * @covers \MediaWiki\Extension\CommunityRequests\HookHandler\CommunityRequestsHooks::onParserAfterTidy
	 * @covers \MediaWiki\Extension\CommunityRequests\AbstractRenderer::getVotingSection
	 */
	public function testVoteCountRendering() {
		$wish = $this->insertTestWish(
			'Community Wishlist/W123',
			'en',
			[ 'title' => '<translate>Test wish</translate>', Wish::PARAM_STATUS => 'in-progress' ]
		);
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			"{{#CommunityRequests:vote|username=TestUser1|timestamp=2023-10-01T12:00:00Z|comment=First vote}}\n" .
				"{{#CommunityRequests:vote|username=TestUser2|timestamp=2023-10-01T12:00:00Z|comment=Second vote}}\n"
		);
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );
		$parserOutput = $wikiPage->getParserOutput();
		$this->assertStringContainsString( '<b>2 supporters</b>', $parserOutput->getContentHolderText() );

		$wishDe = $this->insertTestWish(
			'Community Wishlist/W123',
			'de',
			[ Wish::PARAM_BASE_LANG => 'en', Wish::PARAM_STATUS => 'in-progress' ]
		);
		$wikiPageDe = $this->getWikiPageFactory()->newFromTitle(
			Title::newFromPageReference( $wishDe->getTranslationSubpage() )
		);
		$parserOutputDe = $wikiPageDe->getParserOutput();
		$this->assertStringContainsString( '<b>2 supporters</b>', $parserOutputDe->getContentHolderText() );
	}

	public function testRenderAfterVotesPageCreation(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'Translate' );

		$wish = $this->insertTestWish( 'Community Wishlist/W123', 'en', [
			Wish::PARAM_STATUS => 'prioritized',
		] );
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			'{{#CommunityRequests:vote|username=TestUser1|timestamp=2023-10-01T12:00:00Z' .
			"|comment=The very first vote!}}\n"
		);
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );
		$parserText = $wikiPage->getParserOutput()->getContentHolderText();
		$this->assertStringContainsString( 'The very first vote!', $parserText );
	}

	public function testVotingSectionVisibleWhenVotingEnabled(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'Translate' );

		// Use the configured under-review status, which allows voting.
		$wish = $this->insertTestWish( 'Community Wishlist/W125', 'en', [
			Wish::PARAM_TITLE => 'Test Wish',
			Wish::PARAM_STATUS => 'under-review',
		] );
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			'{{#CommunityRequests:vote|username=TestUser1|timestamp=2023-10-01T12:00:00Z' .
			"|comment=The very first vote!}}\n"
		);
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );
		$parserText = $wikiPage->getParserOutput()->getContentHolderText();

		// Assert votes are visible
		$this->assertStringContainsString( '<b>1 supporter</b>', $parserText );
		$this->assertStringContainsString( 'The very first vote!', $parserText );
		$this->assertStringContainsString( 'class="ext-communityrequests-voting"', $parserText );
	}

	public function testInvalidProposer(): void {
		$wishTitle = Title::makeTitle( NS_MAIN, 'Community Wishlist/W123' );
		$wish = $this->insertTestWish( $wishTitle, 'en', [
			Wish::PARAM_PROPOSER => 'NonExistentUser',
		] );
		$this->assertNull( $wish );
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wishTitle );
		$parserText = $wikiPage->getParserOutput()->getContentHolderText();
		$this->assertStringContainsString( '"NonExistentUser" is not a valid user.', $parserText );
		$this->assertContains(
			'Category:Pages_with_Community_Wishlist_errors',
			array_keys( $wishTitle->getParentCategories() )
		);
	}

	public function testVotesVisibleWhenVotingDisabled(): void {
		$wish = $this->insertTestWish( data: [ Wish::PARAM_STATUS => 'declined' ] );
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			'{{#CommunityRequests:vote|username=TestUser1|timestamp=2023-10-01T12:00:00Z' .
			"|comment=Past support comment!}}\n"
		);
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );
		$parserText = $wikiPage->getParserOutput()->getContentHolderText();

		// Assert past votes/voters are still visible
		$this->assertStringContainsString( 'Past support comment!', $parserText );
	}

	/**
	 * @dataProvider provideTalkPageButton
	 */
	public function testTalkPageButtonShownRegardlessOfStatus( string $status ): void {
		$wish = $this->insertTestWish( data: [ Wish::PARAM_STATUS => $status ] );
		$wishTitle = Title::newFromPageIdentity( $wish->getPage() );
		$parserText = $this->getWikiPageFactory()->newFromTitle( $wishTitle )
			->getParserOutput()->getContentHolderText();

		$this->assertStringContainsString(
			"href=\"{$wishTitle->getTalkPage()->getLocalURL()}\"",
			$parserText
		);
	}

	public static function provideTalkPageButton(): array {
		return [
			'voting open' => [ 'under-review' ],
			'voting closed' => [ 'declined' ],
		];
	}

	public function testTalkPageButtonOnTranslationSubpage(): void {
		$wish = $this->insertTestWish( data: [ Wish::PARAM_TITLE => '<translate>Test wish</translate>' ] );
		$wishTitle = Title::newFromPageIdentity( $wish->getPage() );
		$wishFr = $this->insertTestWish( $wishTitle, 'fr', [ Wish::PARAM_BASE_LANG => 'en' ] );
		$parserText = $this->getWikiPageFactory()
			->newFromTitle( Title::newFromPageReference( $wishFr->getTranslationSubpage() ) )
			->getParserOutput()->getContentHolderText();

		$this->assertStringContainsString(
			"href=\"{$wishTitle->getTalkPage()->getLocalURL()}\"",
			$parserText
		);
	}

	/**
	 * The wish page must depend on its /Votes subpage, so that creating or
	 * editing the subpage updates the wish page.
	 *
	 * @dataProvider provideUseParsoid
	 */
	public function testVotesPageDependency( bool $useParsoid ): void {
		$wish = $this->insertTestWish( 'Community Wishlist/W123', 'en', [
			Wish::PARAM_STATUS => 'under-review',
		] );
		$votesTitle = Title::newFromText(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix()
		);
		$parserOptions = ParserOptions::newFromAnon();
		$parserOptions->setUseParsoid( $useParsoid );
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );

		// No /Votes subpage yet
		$templates = $wikiPage->getParserOutput( $parserOptions, null, true )
			->getLinkList( ParserOutputLinkTypes::TEMPLATE );
		$this->assertContainsEquals(
			[ 'link' => $votesTitle->getTitleValue(), 'pageid' => 0, 'revid' => 0 ],
			$templates
		);

		$this->insertPage(
			$votesTitle,
			'{{#CommunityRequests:vote|username=TestUser1|timestamp=2023-10-01T12:00:00Z' .
			"|comment=The very first vote!}}\n"
		);
		$votesTitle = Title::newFromText( $votesTitle->getPrefixedText() );
		$templates = $wikiPage->getParserOutput( $parserOptions, null, true )
			->getLinkList( ParserOutputLinkTypes::TEMPLATE );
		$this->assertContainsEquals(
			[
				'link' => $votesTitle->getTitleValue(),
				'pageid' => $votesTitle->getId(),
				'revid' => $votesTitle->getLatestRevID(),
			],
			$templates
		);
		$this->assertNotContainsEquals(
			Title::newFromPageIdentity( $wish->getPage() )->getTitleValue(),
			array_column( $templates, 'link' ),
			'The wish page should not depend on itself'
		);
	}

	public static function provideUseParsoid(): array {
		return [
			'legacy parser' => [ false ],
			'Parsoid' => [ true ],
		];
	}

	public function testExtensionTagInFieldsParsoid(): void {
		$wish = $this->insertTestWish( null, 'en', [
			Wish::PARAM_DESCRIPTION => 'Code: <pre>x & y</pre> done. See [[Main Page]].',
			Wish::PARAM_AUDIENCE => 'Users of <pre>z</pre> and [[Main Page]] readers.',
		] );
		$parserOptions = ParserOptions::newFromAnon();
		$parserOptions->setUseParsoid();
		$text = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() )
			->getParserOutput( $parserOptions )
			->getContentHolderText();
		$this->assertStringNotContainsString( 'UNIQ', $text );
		$this->assertStringNotContainsString( '<!--LINK', $text );
		$this->assertStringContainsString( '<pre>x &amp; y</pre>', $text );
		$this->assertStringContainsString( '<pre>z</pre>', $text );
		$this->assertStringContainsString( 'Main Page</a>', $text );
	}

	public function testExtensionTagInFieldsLegacy(): void {
		$wish = $this->insertTestWish( null, 'en', [
			Wish::PARAM_DESCRIPTION => 'Code: <pre>x & y</pre> done. See [[Main Page]].',
			Wish::PARAM_AUDIENCE => 'Users of <pre>z</pre> and [[Main Page]] readers.',
		] );
		$text = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() )
			->getParserOutput( ParserOptions::newFromAnon() )
			->getContentHolderText();
		$this->assertStringNotContainsString( 'UNIQ', $text );
		$this->assertStringNotContainsString( '<!--LINK', $text );
		$this->assertStringContainsString( '<pre>x &amp; y</pre>', $text );
		$this->assertStringContainsString( '<pre>z</pre>', $text );
		$this->assertStringContainsString( 'Main Page</a>', $text );
	}

	/**
	 * @dataProvider provideMarkupInTitle
	 */
	public function testMarkupInTitle( string $title, string $expectedHtml, string $expectedStorage ): void {
		if ( str_contains( $title, '{{gallery}}' ) ) {
			// Use an example with a Core tag that emits strip markers.
			$this->insertPage( 'Template:Gallery', '<gallery></gallery>' );
		}
		$wish = $this->insertTestWish( null, 'en', [ Wish::PARAM_TITLE => $title ] );
		$wikiPage = $this->getWikiPageFactory()->newFromTitle( $wish->getPage() );
		$this->assertSame( $expectedHtml, $wikiPage->getParserOutput()->getTitleText(), 'HTML assertion failed' );
		$this->assertSame(
			$expectedStorage,
			$this->getStore()->get( $wikiPage )->getTitle(),
			'Storage assertion failed'
		);
	}

	public static function provideMarkupInTitle(): array {
		return [
			'normal' => [
				'Normal Title',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">Normal Title</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'Normal Title'
			],
			'xss' => [
				'<script>alert("XSS")</script>',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">' .
					'&lt;script>alert("XSS")&lt;/script></span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'<script>alert("XSS")</script>'
			],
			'valid wikitext tag (<b>)' => [
				'<b>Bold Title</b>',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">&lt;b>Bold Title&lt;/b></span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'<b>Bold Title</b>'
			],
			'wikilink' => [
				'[[Main Page|Home]]',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">[[Main Page|Home]]</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'[[Main Page|Home]]'
			],
			'magic word and template' => [
				'&#123;&#123;PAGENAME&#125;&#125; &#123;&#123;gallery&#125;&#125;',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">{{PAGENAME}} {{gallery}}</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'{{PAGENAME}} {{gallery}}'
			],
			'unescaped template' => [
				'{{gallery}} improvements',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr"> improvements</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				' improvements'
			],
			'Translate tag' => [
				'<translate>Translated Title</translate>',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">Translated Title</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'Translated Title'
			],
			'Translate-provided span' => [
				'<span lang="he" dir="rtl" class="mw-content-rtl">123 משאלה עברית</span>',
				'<span class="ext-communityrequests-wish--title mw-content-rtl" lang="he" dir="rtl">123 ' .
					'משאלה עברית</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'123 משאלה עברית'
			],
			'span with script' => [
				'<span onclick="evilFunction()">Click me</span>',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">' .
					'&lt;span onclick="evilFunction()">Click me&lt;/span></span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'<span onclick="evilFunction()">Click me</span>'
			],
			'span with styles' => [
				'<span style="color:red; font-size:20px;">Styled Title</span>',
				'<span class="ext-communityrequests-wish--title" lang="en" dir="ltr">' .
					'&lt;span style="color:red; font-size:20px;">Styled Title&lt;/span></span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'<span style="color:red; font-size:20px;">Styled Title</span>'
			],
			'nested Translate tag with template' => [
				'<span lang="de"><translate>Title with &#123;&#123;gallery&#125;&#125;</translate></span>',
				'<span class="ext-communityrequests-wish--title" lang="de" dir="ltr">Title with {{gallery}}</span> ' .
					'<span class="ext-communityrequests-wish--id translate-no">(Community Wishlist/W1)</span>',
				'Title with {{gallery}}'
			],
		];
	}
}
