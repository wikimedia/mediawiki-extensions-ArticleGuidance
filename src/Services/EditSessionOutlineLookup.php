<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Page\PageReference;
use MediaWiki\Session\Session;
use MediaWiki\Title\TitleFormatter;

/**
 * Find the outline chosen in Article Guidance for a page that is being edited.
 *
 * The outline is in the session, recorded when the editor arrived from the workflow.
 * Publishing removes it, so later edits of the page get nothing. The session data also
 * expires, so a long edit can lose it.
 */
class EditSessionOutlineLookup {

	public function __construct(
		private readonly OutlineService $outlineService,
		private readonly FeatureState $featureState,
		private readonly TitleFormatter $titleFormatter,
	) {
	}

	/**
	 * @return array|null The outline, as OutlineService gives it. Null when the page is not
	 *  being edited from Article Guidance, or when Article Guidance is disabled.
	 */
	public function getOutline( PageReference $page, Session $session ): ?array {
		if ( !$this->featureState->isEnabled() ) {
			return null;
		}
		$editing = $session->get( EditTagHandler::SESSION_EDITING );
		$tracked = is_array( $editing ) ?
			( $editing[ $this->titleFormatter->getPrefixedText( $page ) ] ?? null ) :
			null;
		$outlineTitle = EditTagHandler::readTrackedEdit( $tracked )['outline'];
		if ( $outlineTitle === null ) {
			return null;
		}
		// The session records all generic outlines as '*'
		return $outlineTitle === OutlineService::GENERIC_ARTICLE_TYPE ?
			$this->outlineService->getGenericOutline() :
			$this->outlineService->getOutlineByTitle( $outlineTitle );
	}
}
