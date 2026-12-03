<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Hooks;

use InvalidArgumentException;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\ArticleGuidance\Services\EditSessionOutlineLookup;
use MediaWiki\Extension\ArticleGuidance\Services\SourceGuidance;
use MediaWiki\Extension\ArticleGuidance\Services\SourceValidator;
use MediaWiki\Extension\VisualEditor\VisualEditorEditCheckReferenceUrlHook;
use MediaWiki\Message\Message;
use MediaWiki\Page\PageReference;

/**
 * Refuse citations to sources that the chosen outline discourages, or that the
 * reference-risk model rates low, while an article started in Article Guidance is
 * being edited. Warn about sources that the model rates a bit higher.
 *
 * VisualEditor asks this through its editcheckreferenceurl API, which the citation
 * tools call. The outline comes from the session, recorded when the editor arrived
 * from the workflow.
 */
class EditCheckReferenceUrlHandler implements VisualEditorEditCheckReferenceUrlHook {

	/** Name of the handler in the verdicts. The client uses the same name. */
	public const HANDLER = 'articleguidance';

	public function __construct(
		private readonly SourceValidator $sourceValidator,
		private readonly EditSessionOutlineLookup $sessionOutlineLookup,
	) {
	}

	/** @inheritDoc */
	public function onVisualEditorEditCheckReferenceUrl(
		string $url,
		?PageReference $page,
		?string $source,
		IContextSource $context,
		array &$verdicts
	): void {
		// Only citations: the outline's lists are about sources, not every link
		if ( $source !== 'citation' || $page === null ) {
			return;
		}
		$outline = $this->sessionOutlineLookup->getOutline( $page, $context->getRequest()->getSession() );
		if ( $outline === null ) {
			return;
		}

		try {
			// VisualEditor has already checked the spam blacklist
			$classification = $this->sourceValidator->classify( $url, $context->getUser(), $outline['title'] );
		} catch ( InvalidArgumentException ) {
			// Not a URL we can classify. Let it through rather than block a real source.
			return;
		}
		// As in the sources step. The reference-risk model classifies the sources that
		// the outline does not list.
		if ( $classification === 'discouraged' || $classification === 'risky' ) {
			$verdicts[] = $this->makeVerdict( 'blocked', 'articleguidance-editcheck-not-accepted', $outline );
		} elseif ( $classification === 'rarely-accepted' ) {
			// The editor can still insert the citation
			$verdicts[] = $this->makeVerdict( 'discouraged', 'articleguidance-editcheck-rarely-accepted', $outline );
		}
	}

	/**
	 * A verdict with a link to the outline's source tips. The client of the API finds
	 * the verdicts of Article Guidance by the handler name, and opens the tips.
	 */
	private function makeVerdict( string $result, string $key, array $outline ): array {
		$verdict = [ 'result' => $result, 'message' => new Message( $key ), 'handler' => self::HANDLER ];
		// Without tips, there is nothing for the link to open
		if ( SourceGuidance::hasTips( $outline ) ) {
			$verdict['link'] = new Message( 'articleguidance-editcheck-reason-link' );
		}
		return $verdict;
	}
}
