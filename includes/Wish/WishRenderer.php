<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\CommunityRequests\Wish;

use MediaWiki\Extension\CommunityRequests\AbstractRenderer;
use MediaWiki\Html\Html;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use Wikimedia\Codex\Localization\MediaWikiLocalization;
use Wikimedia\Codex\Utility\Codex;

class WishRenderer extends AbstractRenderer {
	public const WISH_TRACKING_CATEGORY = 'communityrequests-wish-category';

	protected string $rendererType = 'wish';

	/**
	 * Render {{#CommunityRequests: wish}}
	 *
	 * @return string HTML
	 */
	public function render(): string {
		if ( !$this->config->isEnabled() || !$this->config->isWishPage( $this->parser->getPage() ) ) {
			return '';
		}

		$this->addTrackingCategory( self::WISH_TRACKING_CATEGORY );
		$this->parser->getOptions()->setSuppressSectionEditLinks();

		$args = $this->getArgs();

		$requiredFields = [
			Wish::PARAM_CREATED,
			Wish::PARAM_TITLE,
			Wish::PARAM_PROPOSER,
			Wish::PARAM_BASE_LANG
		];

		$missingFields = $this->validateArguments( $args, $requiredFields );
		if ( $missingFields ) {
			return $this->getMissingFieldsErrorMessage( $missingFields );
		}

		// Validate the proposer.
		$proposerActorId = $this->wishStore->getActorId( $args[Wish::PARAM_PROPOSER] );
		if ( $proposerActorId === null ) {
			return $this->getErrorMessage( 'communityrequests-error-invalid-proposer', $args[Wish::PARAM_PROPOSER] );
		}

		// These need to be set here because we need them for display in ::renderWishInternal().
		$args[Wish::PARAM_UPDATED] = $this->parser->getRevisionTimestamp();
		$args[Wish::PARAM_CREATED] ??= $args[Wish::PARAM_UPDATED];

		$args[Wish::PARAM_ENTITY_TYPE] = 'wish';
		$args[Wish::PARAM_LANG] = $this->parser->getTargetLanguage()->getCode();

		// Cache the wish data for storage after the links update.
		$this->parser->getOutput()->setExtensionData( self::EXT_DATA_KEY, $args );

		return $this->getEntityTopSection() . $this->renderWishInternal( $args );
	}

	private function renderWishInternal( array $args ): string {
		// Title and status.
		$this->setDisplayTitleAndIndicator();

		// Description.
		$descHeading = $this->getHeading( 'communityrequests-wish-description-heading', 2 );
		$descHtml = $this->getDivRaw(
			'description',
			$this->parser->recursiveTagParseFully( $args[Wish::PARAM_DESCRIPTION] ?? '' ),
			$this->parser->getTargetLanguage(),
		);

		// Focus area.
		if ( $this->config->isFocusAreasEnabled() ) {
			$focusAreaHeading = $this->getHeading( 'communityrequests-wish-focus-area-heading', 3 );
			$focusArea = $this->getDivRaw(
				'focus-area',
				$this->getFocusAreaLink( $args[Wish::PARAM_FOCUS_AREA] ?? null )
			);
		} else {
			$focusAreaHeading = '';
			$focusArea = '';
		}

		// Wish type.
		$wishTypeHeading = $this->getHeading( 'communityrequests-wish-type-heading', 3 );

		$typeArg = $this->getArg( Wish::PARAM_TYPE, '' );
		$typeLabel = $this->config->getWishTypeLabelFromWikitextVal( $typeArg );

		if ( $typeLabel === null ) {
			$this->parser->addTrackingCategory( self::ERROR_TRACKING_CATEGORY );
			if ( $this->parser->getOptions()->getIsPreview() ) {
				// In preview mode, if the type is invalid, we want to show the invalid type
				// so that the user can correct it.
				$wishType = Html::element(
					'span',
					[ 'class' => 'error' ],
					$this->msg( 'communityrequests-error-invalid-type', $typeArg )->text()
				);
			} else {
				$wishType = $this->getDiv(
					'wish-type',
					$this->msg( 'communityrequests-wishtype-unknown-label' )->text()
				);
			}
		} else {
			// Messages used in the following block:
			// * communityrequests-wishtype-feature-label
			// * communityrequests-wishtype-bug-label
			// * communityrequests-wishtype-change-label
			// * communityrequests-wishtype-unknown-label
			$wishType = $this->getDiv(
				'wish-type',
				$this->msg( $typeLabel . '-label' )->text()
			);
		}

		// Tags.
		$tagsArgs = array_filter(
			explode( WishStore::ARRAY_DELIMITER_WIKITEXT, $this->getArg( Wish::PARAM_TAGS, '' ) )
		);
		$wishIndexTitle = Title::newFromText( $this->config->getWishIndexPage() );
		$tagLinks = [];
		foreach ( $tagsArgs as $tag ) {
			$label = $this->config->getTagLabelFromWikitextVal( $tag );
			if ( $label === null ) {
				$this->parser->addTrackingCategory( self::ERROR_TRACKING_CATEGORY );
				continue;
			}
			$tagLinks[] = $this->linkRenderer->makePreloadedLink(
				$wishIndexTitle,
				$this->msg( $label )->text(),
				[],
				[],
				[ 'tags' => $tag ]
			);
			$this->msg( $label )->text();
			$tagCategory = $this->config->getTagCategoryFromWikitextVal( $tag );
			if ( $tagCategory ) {
				$this->addTranslationCategory( $tagCategory );
			}
		}
		$tagsHtml = '';
		$tagsHeading = '';
		if ( count( $tagLinks ) > 0 ) {
			$tagsHeading = $this->getHeading( 'communityrequests-tags-heading', 3, 'tags' );
			$tagsHtml = $this->getDivRaw( 'tags', $this->commaList( array_filter( $tagLinks ) ) );
		}

		// Audience.
		$audienceHeading = $this->getHeading( 'communityrequests-wish-audience-heading', 3 );
		$audienceHtml = $this->getDivRaw(
			'audience',
			$this->parseFieldWikitext(
				$this->getArg( Wish::PARAM_AUDIENCE, '' )
			),
			$this->parser->getTargetLanguage(),
		);

		// Phabricator tasks.
		$tasks = array_filter( array_map( function ( $task ) {
			$task = trim( $task );
			if ( $task === '' ) {
				return null;
			}
			if ( !preg_match( '/^T\d+$/', $task ) ) {
				$this->parser->addTrackingCategory( self::ERROR_TRACKING_CATEGORY );
				return null;
			}
			return $this->linkRenderer->makeLink(
				new TitleValue( NS_MAIN, $task, '', 'phab' ),
				$task
			);
		}, explode( WishStore::ARRAY_DELIMITER_WIKITEXT, $this->getArg( Wish::PARAM_PHAB_TASKS, '' ) ) ) );
		$tasksHeading = '';
		$tasksHtml = '';
		if ( count( $tasks ) ) {
			$tasksHeading = $this->getHeading( 'communityrequests-wish-phabricator-heading', 3 );
			$tasksHtml = $this->getDivRaw(
				'phabtasks',
				$this->commaList( array_filter( $tasks ) )
			);
		}

		// Other details.
		$detailsHeading = $this->getHeading( 'communityrequests-wish-other-details-heading', 3 );
		$proposerVal = $this->getArg( Wish::PARAM_PROPOSER, '' );

		$detailsHtml = Html::rawElement(
			'ul',
			[],
			$this->getListItem(
				'created',
				$this->formatDate( $args[Wish::PARAM_CREATED] )
			) .
			$this->getListItem(
				'updated',
				$this->formatDate( $args[Wish::PARAM_UPDATED] )
			) .
			$this->getListItem(
				'proposer',
				$this->msg( 'signature', $proposerVal, $proposerVal )->text()
			)
		);

		// Discussion.
		$discussionHtml = $this->getDivRaw( 'discussion', $this->getTalkPageButton() );

		return Html::rawElement( 'div', [ 'class' => 'ext-communityrequests-wish' ],
			$descHeading . $descHtml .
			$focusAreaHeading . $focusArea .
			$wishTypeHeading . $wishType .
			$tagsHeading . $tagsHtml .
			$audienceHeading . $audienceHtml .
			$tasksHeading . $tasksHtml .
			$detailsHeading . $detailsHtml .
			$discussionHtml .
			$this->getVotingSection( $this->config->isWishVotingEnabled() )
		);
	}

	/**
	 * Render a button that links to the talk page of the wish.
	 *
	 * @return string HTML
	 */
	private function getTalkPageButton(): string {
		$basePage = $this->config->getCanonicalEntityPageRef( $this->parser->getPage() );
		$talkPage = $basePage ? Title::newFromPageReference( $basePage )->getTalkPageIfDefined() : null;
		if ( !$talkPage ) {
			return '';
		}

		$button = ( new Codex( new MediaWikiLocalization( $this ) ) )->button()
			->setLabel( $this->msg( 'communityrequests-discuss-wish' )->text() )
			->setHref( $talkPage->getLocalURL() )
			->setAction( 'progressive' )
			->setWeight( 'primary' )
			->setIconClass( 'ext-communityrequests-wish--speech-bubbles' )
			->getHtml();

		// The parser turns the indented lines of the Codex template into a
		// <pre> block without this.
		return trim( preg_replace( '/\s*\n\s*/', ' ', $button ) ?: $button );
	}

	/**
	 * Take a list of strings and build a locale-friendly comma-separated list,
	 * using the local comma-separator message. Surround the comma-separator message with
	 * a .translate-no span so that it is not submitted for translation when using
	 * MinT (Machine in Translation).
	 *
	 * @param string[] $list Array of strings to put in a comma list
	 * @param-taint $list tainted
	 * @return string
	 */
	private function commaList( array $list ): string {
		return implode(
			Html::element(
				'span',
				[ 'class' => 'translate-no' ],
				$this->msg( 'comma-separator' )->text()
			),
			$list
		);
	}
}
