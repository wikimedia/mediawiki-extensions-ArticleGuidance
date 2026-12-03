<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiResult;
use MediaWiki\Extension\ArticleGuidance\Services\EditSessionOutlineLookup;
use MediaWiki\Extension\ArticleGuidance\Services\SourceGuidance;
use MediaWiki\Html\Html;
use MediaWiki\Message\Message;
use MediaWiki\Title\TitleFactory;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * The outline's source tips for a page that is being edited from Article Guidance, and
 * a short line to show under the URL field of the citation tools, with a link to them.
 *
 * The result also gives the article type of the outline, which the client names in its
 * own messages. Without an outline in the session for the page, the result is empty.
 * Without tips, it has only the article type.
 */
class ApiSourceTips extends ApiBase {

	public function __construct(
		ApiMain $main,
		string $name,
		private readonly TitleFactory $titleFactory,
		private readonly EditSessionOutlineLookup $sessionOutlineLookup,
	) {
		parent::__construct( $main, $name );
	}

	/** @inheritDoc */
	public function execute() {
		$page = $this->titleFactory->newFromText( $this->getParameter( 'page' ) );
		$outline = $page ? $this->sessionOutlineLookup->getOutline( $page, $this->getRequest()->getSession() ) : null;

		$result = [ ApiResult::META_TYPE => 'assoc' ];
		if ( $outline !== null ) {
			// Empty when the outline has no article type to name
			$result['label'] = SourceGuidance::isGeneric( $outline ) ? '' : $outline['label'];
			if ( SourceGuidance::hasTips( $outline ) ) {
				$result += $this->format( $outline );
			}
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
	}

	/**
	 * @return string[] The guidance line and the tips, as HTML, and the title of the tips
	 */
	private function format( array $outline ): array {
		// The client opens the tips from this link
		$link = Message::rawParam( Html::element( 'a', [
			'href' => '#',
			'role' => 'button',
			'class' => 'ext-articleguidance-sourceGuidance-link',
		], $this->msg( 'articleguidance-editcheck-guidance-link' )->text() ) );

		$isGeneric = SourceGuidance::isGeneric( $outline );
		return [
			'message' => $isGeneric ?
				$this->msg( 'articleguidance-editcheck-guidance-generic', $link )->parse() :
				$this->msg( 'articleguidance-editcheck-guidance', $outline['label'], $link )->parse(),
			'title' => $isGeneric ?
				$this->msg( 'articleguidance-sources-tips-title-generic' )->text() :
				$this->msg( 'articleguidance-sources-tips-title', $outline['label'] )->text(),
			// The tips are already HTML, parsed when the outline was saved
			'html' => SourceGuidance::formatTips( $this, $outline ),
		];
	}

	/** @inheritDoc */
	public function getAllowedParams() {
		return [
			'page' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}

	/** @inheritDoc */
	public function isInternal() {
		return true;
	}
}
