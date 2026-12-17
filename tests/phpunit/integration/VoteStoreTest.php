<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\CommunityRequests\Tests\Integration;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\CommunityRequests\Vote\Vote;
use MediaWiki\Extension\CommunityRequests\Vote\VoteStore;
use MediaWiki\Extension\CommunityRequests\Wish\Wish;
use MediaWiki\Extension\CommunityRequests\Wish\WishStore;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\EmptyBagOStuff;

/**
 * @group CommunityRequests
 * @group Database
 * @covers \MediaWiki\Extension\CommunityRequests\Vote\VoteStore
 * @covers \MediaWiki\Extension\CommunityRequests\Vote\Vote
 */
class VoteStoreTest extends MediaWikiIntegrationTestCase {

	use WishlistTestTrait;

	protected VoteStore $voteStore;
	private array $userObjs = [];

	protected function setUp(): void {
		parent::setUp();
		$this->voteStore = $this->getServiceContainer()->get( 'CommunityRequests.VoteStore' );
		$this->config = $this->getServiceContainer()->get( 'CommunityRequests.WishlistConfig' );
		$this->overrideConfigValues( [
			MainConfigNames::NamespacesWithSubpages => [ NS_MAIN => true ],
			MainConfigNames::LanguageCode => 'en',
			MainConfigNames::PageLanguageUseDB => true,
		] );
		$this->setService( 'LocalServerObjectCache', new EmptyBagOStuff() );

		$this->userObjs[] = User::createNew( 'UserA' );
		$this->userObjs[] = User::createNew( 'UserB' );
		$this->userObjs[] = User::createNew( 'UserC' );
	}

	protected function getStore(): WishStore {
		return $this->getServiceContainer()->get( 'CommunityRequests.WishStore' );
	}

	public function testGetAll(): void {
		$wish = $this->insertTestWishWithVotes();
		$votes = $this->voteStore->getAll( $wish );

		$this->assertCount( 3, $votes );
		$this->assertSame( 'UserA', $votes[0]->getUser()->getName() );
		$this->assertSame( 'First vote!', $votes[0]->getComment() );
		$this->assertSame( '2025-01-01T12:00:00Z', $votes[0]->getTimestamp() );
		$this->assertSame( 'UserB', $votes[1]->getUser()->getName() );
		$this->assertSame( 'Second vote!', $votes[1]->getComment() );
		$this->assertSame( '2025-02-02T12:00:00Z', $votes[1]->getTimestamp() );
		$this->assertSame( 'UserC', $votes[2]->getUser()->getName() );
		$this->assertSame( '', $votes[2]->getComment() );
		$this->assertSame( '2025-03-03T12:00:00Z', $votes[2]->getTimestamp() );
	}

	public function testGetForUser(): void {
		$wish = $this->insertTestWishWithVotes();
		$vote = $this->voteStore->getForUser( $wish, $this->userObjs[1] );
		$this->assertNotNull( $vote );
		$this->assertSame( 'UserB', $vote->getUser()->getName() );
		$this->assertSame( 'Second vote!', $vote->getComment() );
		$this->assertSame( '2025-02-02T12:00:00Z', $vote->getTimestamp() );
	}

	public function testGetWikitextWithVoteAdded(): void {
		$wish = $this->insertTestWishWithVotes();
		$userD = User::createNew( 'UserD' );
		$newVote1 = new Vote( $wish, $userD, 'Another vote!', '2025-04-04T12:00:00Z' );
		[ $wikitext ] = $this->voteStore->getWikitextWithVoteAdded( $newVote1 );
		$this->assertStringContainsString(
			"{{#CommunityRequests:vote|userid={$userD->getId()}|comment=Another vote!|timestamp=2025-04-04T12:00:00Z}}",
			$wikitext
		);
		// Adding a vote for a user who already voted should replace their old vote.
		$newVote2 = new Vote( $wish, $this->userObjs[2], 'Modifying my vote', '2025-05-05T12:00:00Z' );
		[ $wikitext ] = $this->voteStore->getWikitextWithVoteAdded( $newVote2 );
		$this->assertStringContainsString(
			'{{#CommunityRequests:vote|userid=3|comment=Modifying my vote|timestamp=2025-05-05T12:00:00Z}}',
			$wikitext
		);
	}

	public function testGetWikitextWithVoteRemoved(): void {
		$wish = $this->insertTestWishWithVotes();
		[ $wikitext ] = $this->voteStore->getWikitextWithVoteRemoved( $wish, $this->userObjs[1] );
		$this->assertSame(
			"{{#CommunityRequests:vote|userid=1|comment=First vote!|timestamp=2025-01-01T12:00:00Z}}\n" .
				'{{#CommunityRequests:vote|userid=3|comment=|timestamp=2025-03-03T12:00:00Z}}',
			$wikitext
		);
	}

	public function testGetDataFromWikitext(): void {
		$data = $this->voteStore->getDataFromWikitext(
			new WikitextContent(
				"{{#CommunityRequests:vote|userid=1|comment=First vote!\n\nMultiple lines" .
					"|timestamp=2025-01-01T12:00:00Z}}\n"
			)
		);
		$this->assertSame( [
			Vote::PARAM_USER_ID => '1',
			Vote::PARAM_COMMENT => "First vote!\n\nMultiple lines",
			Vote::PARAM_TIMESTAMP => '2025-01-01T12:00:00Z',
		], $data );
	}

	public function testVoteWithMultipleLines(): void {
		$wish = $this->insertTestWish();
		$vote1 = new Vote( $wish, $this->userObjs[0], "Line 1\nLine 2\n\nLine 3" );
		$vote2 = new Vote( $wish, $this->userObjs[1], "\n\nThis should not replace the first vote\n\n" );
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			$vote1->toWikitext()->getText() . $vote2->toWikitext()->getText()
		);
		$votes = $this->voteStore->getAll( $wish );
		$this->assertCount( 2, $votes );
		$this->assertSame( "Line 1\nLine 2\n\nLine 3", $votes[0]->getComment() );
		$this->assertSame( 'This should not replace the first vote', $votes[1]->getComment() );
	}

	public function testVoteWithNoEntityThrowsNoException(): void {
		$this->insertPage(
			'Community Wishlist/W123/Votes',
			"{{#CommunityRequests:vote|userid=1|comment=Vote without entity|timestamp=2025-06-06T12:00:00Z}}"
		);
		$this->assertNull( $this->getStore()->get( Title::newFromText( 'Community Wishlist/W123' ) ) );
	}

	public function testVoteWithUsername(): void {
		$wish = $this->insertTestWish();
		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			"{{#CommunityRequests:vote|username=UserA|comment=|timestamp=2025-07-07T12:00:00Z}}\n" .
				"{{#CommunityRequests:vote|username=UserB|comment=|timestamp=2025-08-08T12:00:00Z}}\n" .
				"{{#CommunityRequests:vote|userid=3|comment=|timestamp=2025-09-09T12:00:00Z}}\n"
		);
		$votes = $this->voteStore->getAll( $wish );
		$this->assertCount( 3, $votes );
		// Add a vote, and the username parameters should be replaced with user IDs.
		$userD = User::createNew( 'UserD' );
		$newVote = new Vote( $wish, $userD, 'New vote!', '2025-10-10T12:00:00Z' );
		[ $wikitext ] = $this->voteStore->getWikitextWithVoteAdded( $newVote );
		$this->assertSame(
			"{{#CommunityRequests:vote|userid=1|comment=|timestamp=2025-07-07T12:00:00Z}}\n" .
				"{{#CommunityRequests:vote|userid=2|comment=|timestamp=2025-08-08T12:00:00Z}}\n" .
				"{{#CommunityRequests:vote|userid=3|comment=|timestamp=2025-09-09T12:00:00Z}}\n" .
				"{{#CommunityRequests:vote|userid={$userD->getId()}|comment=New vote!|timestamp=2025-10-10T12:00:00Z}}",
			$wikitext
		);
	}

	private function insertTestWishWithVotes(): Wish {
		$wish = $this->insertTestWish();
		$vote1 = new Vote( $wish, $this->userObjs[0], 'First vote!', '2025-01-01T12:00:00Z' );
		$vote2 = new Vote( $wish, $this->userObjs[1], 'Second vote!', '2025-02-02T12:00:00Z' );
		$vote3 = new Vote( $wish, $this->userObjs[2], '', '2025-03-03T12:00:00Z' );

		$this->insertPage(
			$wish->getPage()->getDBkey() . $this->config->getVotesPageSuffix(),
			$vote1->toWikitext()->getText() .
			$vote2->toWikitext()->getText() .
			$vote3->toWikitext()->getText()
		);

		return $wish;
	}
}
