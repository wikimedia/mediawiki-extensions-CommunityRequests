<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\CommunityRequests\FocusArea;

use MediaWiki\Extension\CommunityRequests\AbstractWishlistSpecialPage;
use MediaWiki\Extension\CommunityRequests\WishlistConfig;
use MediaWiki\Extension\ConfirmEdit\Services\CaptchaFactory;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Message\Message;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleParser;
use Psr\Log\LoggerInterface;

class SpecialEditFocusArea extends AbstractWishlistSpecialPage {

	/** @inheritDoc */
	public function __construct(
		protected WishlistConfig $config,
		protected FocusAreaStore $focusAreaStore,
		protected TitleParser $titleParser,
		protected LoggerInterface $logger,
		?CaptchaFactory $captchaFactory,
	) {
		parent::__construct(
			$config,
			$focusAreaStore,
			$titleParser,
			$logger,
			$captchaFactory,
			'EditFocusArea'
		);
	}

	/** @inheritDoc */
	public function execute( $par ) {
		// Allow edits to existing focus areas, but not the creation of new ones.
		if ( !$this->config->isFocusAreasEnabled() && !$par ) {
			$this->setHeaders();
			$this->getOutput()->showErrorPage(
				'communityrequests-editfocusarea',
				'communityrequests-focus-areas-disabled',
				[],
				$this->config->getHomepage(),
			);
			return;
		}
		parent::execute( $par );
	}

	/** @inheritDoc */
	public function getDescription(): Message {
		return $this->msg( 'communityrequests-editfocusarea' );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'manage-wishlist';
	}

	/** @inheritDoc */
	public function isRestricted(): bool {
		return true;
	}

	/** @inheritDoc */
	protected function showErrorPage( Title $title ): void {
		$this->getOutput()->showErrorPage(
			'communityrequests-editfocusarea',
			'communityrequests-focus-area-not-found',
			[ $title->getPrefixedText(), $title->getSubpageText() ],
			$this->config->getHomepage()
		);
	}

	/** @inheritDoc */
	public function onSubmit( array $data, ?HTMLForm $form = null ) {
		$status = parent::onSubmit( $data, $form );

		// Invalidate the cache for the focus area index page.
		if ( $status->isOK() ) {
			Title::newFromText( $this->config->getFocusAreaIndexPage() )->invalidateCache();
		}

		return $status;
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		// FIXME: Use form descriptor and leverage FormSpecialPage once Codex PHP is ready (T379662)
		return [];
	}

	/** @inheritDoc */
	protected function getApiPath(): string {
		return 'focusarea';
	}

	/** @inheritDoc */
	public function isListed(): bool {
		return parent::isListed() && $this->config->isFocusAreasEnabled();
	}
}
