<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\CommunityRequests\Api;

use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\CommunityRequests\AbstractWishlistEntity;
use MediaWiki\Extension\CommunityRequests\AbstractWishlistStore;
use MediaWiki\Extension\CommunityRequests\ChangesProcessorFactory;
use MediaWiki\Extension\CommunityRequests\WishlistConfig;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Title\Title;
use Psr\Log\LoggerInterface;
use StatusValue;
use Throwable;

/**
 * Common logic between ApiWishEdit and ApiFocusAreaEdit.
 * These are internal APIs for editing wishlist entities.
 */
abstract class ApiWishlistEntityBase extends ApiWishlistEditBase {

	protected Title $title;

	public function __construct(
		ApiMain $main,
		string $name,
		WishlistConfig $config,
		LoggerInterface $logger,
		WikiPageFactory $wikiPageFactory,
		protected readonly AbstractWishlistStore $store,
		protected readonly ChangesProcessorFactory $changesProcessorFactory,
	) {
		parent::__construct( $main, $name, $config, $logger, $wikiPageFactory );
	}

	/** @inheritDoc */
	public function execute() {
		parent::execute();

		// We use a dummy title for validations to avoid prematurely generating a new ID.
		$dummyEntity = $this->getEntity(
			Title::newFromText( $this->store->getPagePrefix() . '99999999' ),
			$this->params
		);

		// Confirm we can parse and then re-create the same wikitext.
		$wikitext = $dummyEntity->toWikitext( $this->config );
		$validationsPassed = false;
		try {
			$validateEntity = $this->getEntity(
				$dummyEntity->getPage(),
				(array)$this->store->getDataFromWikitextContent( $wikitext ),
			);
			if ( $wikitext->getText() === $validateEntity->toWikitext( $this->config )->getText() ) {
				$validationsPassed = true;
			}
		} catch ( Throwable ) {
			// Ignore and fail validations.
		}
		if ( !$validationsPassed ) {
			$this->dieWithError( 'apierror-wishlist-entity-parse' );
		}

		$oldEntity = null;

		// Validations passed; Now we can safely generate a new ID.
		$title = $this->getExistingEntityTitle();
		if ( $title ) {
			$oldEntity = $this->store->get( $title, null, AbstractWishlistStore::FETCH_WIKITEXT_TRANSLATED );
		} else {
			$id = $this->store->getNewId();
			$title = Title::newFromTextThrow( $this->store->getPagePrefix() . $id );
		}
		$entity = $this->getEntity( $title, $this->params );

		$saveStatus = $this->save(
			$entity,
			$this->params['token'],
			$this->params[AbstractWishlistEntity::PARAM_BASE_REV_ID] ?? null,
			$oldEntity
		);

		if ( $saveStatus->isOK() === false ) {
			$this->dieWithError( $saveStatus->getMessages()[0] );
		}

		$resultData = $saveStatus->getValue()->getResultData()['edit'];
		// API adds the 'title' key to the result data, but we want to use static::entityParam().
		$resultData[static::entityParam()] = $resultData['title'];
		unset( $resultData['title'] );
		// 'newtimestamp' should be 'updated'.
		if ( isset( $resultData['newtimestamp'] ) ) {
			$resultData[AbstractWishlistEntity::PARAM_UPDATED] = $resultData['newtimestamp'];
			unset( $resultData['newtimestamp'] );
		}
		$ret = $resultData + $entity->toArray( $this->config );
		$this->getResult()->addValue( null, $this->getModuleName(), $ret );
	}

	/**
	 * Get the title of the entity to edit, from the entity parameter (static::entityParam()).
	 *
	 * The parameter can be a full page title or only the ID, such as 'W123' or '123'.
	 * This can run before execute(), so it does not use $this->params.
	 * The page does not need to exist.
	 *
	 * @return ?Title Null if the parameter is not set, which means a new entity is to be created.
	 */
	protected function getExistingEntityTitle(): ?Title {
		$input = $this->extractRequestParams()[static::entityParam()] ?? null;
		if ( $input === null ) {
			return null;
		}
		$id = $this->store->getIdFromInput( $input );
		if ( !$id ) {
			$this->dieWithError( [ 'apierror-invalidtitle', wfEscapeWikiText( $input ) ] );
		}
		return Title::newFromText( $this->store->getPagePrefix() . $id );
	}

	/**
	 * Save a wishlist item to the wiki through ApiEditPage.
	 *
	 * @param AbstractWishlistEntity $entity
	 * @param string $token
	 * @param ?int $baseRevId
	 * @param ?AbstractWishlistEntity $oldEntity
	 * @return StatusValue
	 */
	protected function save(
		AbstractWishlistEntity $entity,
		string $token,
		?int $baseRevId = null,
		?AbstractWishlistEntity $oldEntity = null,
	): StatusValue {
		$changes = $this->changesProcessorFactory->newChangesProcessor( $this->getContext(), $entity, $oldEntity );
		$status = $this->saveInternal(
			Title::newFromPageIdentity( $entity->getPage() )->getPrefixedDBkey(),
			$entity->toWikitext( $this->config )->getText(),
			$changes->getEditSummary(),
			$token,
			$baseRevId
		);
		if ( $status->isOK() ) {
			$changes->addLogEntries();

			$newRevId = $status->getValue()->getResultData()['edit']['newrevid'] ?? null;
			if ( $this->config->isNotificationsEnabled() && $newRevId ) {
				$changes->notifySubscribers( $newRevId );
			}
		}
		return $status;
	}

	/**
	 * The API parameter name for the entity. Either 'wish' or 'focusarea'.
	 *
	 * @return string
	 */
	abstract protected static function entityParam(): string;

	/**
	 * Create a new entity built using AbstractWishlistStore::newFromWikitextParams()
	 * with the provided $params.
	 *
	 * The arguments are necessary so we can first run validations with a dummy title
	 * before generating a new ID or using the real title. The $identity and $params will
	 * either be dummy data or the actual title and $this->params.
	 *
	 * @param PageIdentity $identity
	 * @param array $params
	 * @return AbstractWishlistEntity
	 */
	abstract protected function getEntity( PageIdentity $identity, array $params ): AbstractWishlistEntity;
}
