<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Hooks;

use MediaWiki\Config\Config;
use MediaWiki\Extension\ArticleGuidance\Services\ArticleGuidanceInstrumentFactory;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\TitleExtractor;
use MediaWiki\Extension\ArticleGuidance\WikidataProperties;
use MediaWiki\Hook\BeforeInitializeHook;
use MediaWiki\Logging\DatabaseLogEntry;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\WebRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IConnectionProvider;

class RedLinkRedirectHandler implements BeforeInitializeHook {

	public function __construct(
		private readonly TitleExtractor $titleExtractor,
		private readonly Config $config,
		private readonly TitleFactory $titleFactory,
		private readonly ArticleGuidanceInstrumentFactory $instrumentFactory,
		private readonly UserOptionsLookup $userOptionsLookup,
		private readonly IConnectionProvider $connectionProvider,
		private readonly FeatureState $featureState,
		private readonly OutlineService $outlineService,
	) {
	}

	/**
	 * Check whether a title has a deletion or move log entry, i.e. the article
	 * was previously deleted or moved away (a move without leaving a redirect
	 * also turns the old title into a red link). Matches any 'move' entry, since
	 * a move that left a redirect makes the title exist and so cannot reach here.
	 */
	private function hasDeletionOrMoveLog( Title $title ): bool {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$row = DatabaseLogEntry::newSelectQueryBuilder( $dbr )
			->where( [
				'log_namespace' => $title->getNamespace(),
				'log_title' => $title->getDBkey(),
				'log_type' => [ 'delete', 'move' ],
			] )
			->caller( __METHOD__ )
			->fetchRow();
		return $row !== false;
	}

	private function hasArticleGuidanceEnabled( User $user ): bool {
		return $this->userOptionsLookup->getBoolOption( $user, 'articleguidance-enable' );
	}

	/**
	 * Check if a title is a red-link article edit request.
	 *
	 * @param Title $title
	 * @param WebRequest $request
	 * @return bool
	 */
	private function isArticleRedLink( Title $title, WebRequest $request ): bool {
		return $request->getVal( 'action' ) === 'edit'
			&& $request->getVal( 'redlink' ) === '1'
			&& $title->getNamespace() === NS_MAIN
			&& !$title->exists();
	}

	/**
	 * Resolve the referer URL from a request to a Title object.
	 *
	 * @param WebRequest $request
	 * @return Title|null
	 */
	private function getRefererTitle( WebRequest $request ): ?Title {
		$refererUrl = $request->getHeader( 'Referer' );
		$refererTitle = $this->titleExtractor->extractPageTitle( $refererUrl ?: '' );
		if ( $refererTitle === null ) {
			return null;
		}
		return $this->titleFactory->newFromText( $refererTitle );
	}

	/**
	 * Check whether the request's referer page is within the configured scope.
	 *
	 * Title matching normalises both sides to DB keys to handle spaces/underscores and namespace
	 * aliases. Category matching performs a DB query and only runs when the title list produces
	 * no match. If both lists are empty, all referers are considered in scope.
	 *
	 * @param WebRequest $request
	 * @return bool
	 */
	private function isRefererInScope( WebRequest $request ): bool {
		$refererTitles = $this->config->get( 'ArticleGuidanceRedirectRefererTitles' );
		$refererCategories = $this->config->get( 'ArticleGuidanceRedirectRefererCategories' );

		if ( !is_array( $refererTitles ) || !is_array( $refererCategories ) ) {
			return false;
		}

		$refererTitles = array_filter( $refererTitles, 'is_string' );
		$refererCategories = array_filter( $refererCategories, 'is_string' );

		if ( $refererTitles === [] && $refererCategories === [] ) {
			return true;
		}

		$refTitle = $this->getRefererTitle( $request );
		if ( $refTitle === null ) {
			return false;
		}

		if ( $refererTitles !== [] ) {
			$refererDBKey = $refTitle->getPrefixedDBkey();
			foreach ( $refererTitles as $configuredTitle ) {
				$configTitle = $this->titleFactory->newFromText( $configuredTitle );
				if ( $configTitle !== null && $configTitle->getPrefixedDBkey() === $refererDBKey ) {
					return true;
				}
			}
		}

		if ( $refererCategories !== [] ) {
			$parentCategoryKeys = array_map(
				static fn ( Title $c ) => $c->getDBkey(),
				array_filter( array_map(
					fn ( $c ) => $this->titleFactory->newFromText( $c ),
					array_keys( $refTitle->getParentCategories() )
				) )
			);
			return array_intersect( $refererCategories, $parentCategoryKeys ) !== [];
		}

		return false;
	}

	/**
	 * Check whether the user can create an article.
	 *
	 * @param User $user
	 * @return bool
	 */
	private function isUserAllowed( User $user ): bool {
		return $user->isAllowed( 'createpage' ) && $user->getBlock() === null;
	}

	/**
	 * Check whether the user is within the target audience. All users are, unless
	 * ArticleGuidanceRedirectJuniorEditorsOnly limits the audience to junior editors.
	 *
	 * @param User $user
	 * @return bool
	 */
	private function isEditorInScope( User $user ): bool {
		if ( !$this->config->get( 'ArticleGuidanceRedirectJuniorEditorsOnly' ) ) {
			return true;
		}
		$editCount = $user->getEditCount() ?? 0;
		return $editCount < $this->config->get( 'ArticleGuidanceJuniorEditorThreshold' );
	}

	/**
	 * Perform redirect to Special:NewArticle
	 *
	 * @param OutputPage $output
	 * @param array $params Parameters to pass to the URL (e.g. 'newarticletitle', 'source').
	 * @return void
	 */
	private function performRedirect( OutputPage $output, array $params ): void {
		$specialPage = SpecialPage::getTitleFor( 'NewArticle' );
		$output->redirect( $specialPage->getFullURL( $params ) );
	}

	/**
	 * Send an event when a user is sent to Article Guidance from an entry point.
	 *
	 * @param string $source Entry point: 'redlink'.
	 */
	private function sendEntryPointEvent( string $source ): void {
		$this->instrumentFactory->getInstrument()?->send( 'entry_point', [
			'action_source' => $source,
		] );
	}

	/**
	 * Send an event when the user comes back from Article Guidance to edit a new article.
	 *
	 * @param Title $title
	 */
	private function sendEditingStartedEvent( Title $title ): void {
		$this->instrumentFactory->getInstrument()?->send( 'editing_start', [
			'action_source' => 'articleguidance',
			'page' => [
				'title' => $title->getPrefixedText(),
			]
		] );
	}

	/**
	 * @inheritDoc
	 */
	public function onBeforeInitialize( $title, $unused, $output, $user, $request, $mediaWikiEntryPoint ) {
		if ( $title === null ) {
			return;
		}

		// A wiki without Article Guidance keeps the default behaviour on each of the
		// paths below. This hook runs on each request, so the cheap tests come first:
		// most requests stop here, or at the test for logged-out users below.
		if ( !$this->featureState->isEnabled() ) {
			return;
		}

		// Case 1: user arrived at the editor from Article Guidance. On mobile, the editor
		// opens from a view URL: MobileFrontend replaces action=edit with #/editor/all,
		// keeping the preload, so a reload arrives without action=edit. After publish, the
		// view of the article keeps that URL too, so only a page that does not exist yet
		// counts: the published article must not get the outline again.
		if ( $request->getCheck( 'articleguidance' ) && (
			$request->getVal( 'action' ) === 'edit' ||
			$request->getVal( 'veaction' ) === 'edit' ||
			( $request->getVal( 'preload' ) !== null && !$title->exists() )
		) ) {
			// Load the VisualEditor tweaks module when entering VE from Article Guidance.
			$output->addModules( 'ext.articleguidance.ve' );

			$session = $request->getSession();
			$titleText = $title->getPrefixedText();
			// Track each in-flight edit by title so concurrent edits in separate tabs
			// don't clobber one another and all get tagged on publish. The stored value
			// holds the Wikidata item the user selected, so the article can be connected
			// to it once published. It also holds the outline (the preload page), the
			// outline type that the item matched, and the suggested type that the item
			// matched or the user chose when the generic outline was used. They are reported
			// when it is saved.
			// The page ID identifies the outline even after the page is moved.
			// The outline also selects the source guidance in the editor. VisualEditor
			// removes preload from the URL, so the session is the only record of it.
			$item = $request->getVal( 'articleguidanceitem' );
			$matchedQid = $request->getVal( 'articleguidancematchedqid' );
			$suggestedQid = $request->getVal( 'articleguidancesuggestedqid' );
			$preload = $request->getVal( 'preload' );
			$outline = $preload !== null ? $this->titleFactory->newFromText( $preload ) : null;
			// The page name of the default outline depends on the content language, and a wiki
			// can create the page to override the message. Neither identifies the default outline.
			$isDefaultOutline = $outline !== null && $outline->equals(
				$this->titleFactory->newFromTextThrow( OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE )
			);
			// The title of a generic outline tells nothing about the article, so all generic
			// outlines are reported as '*'. The page ID tells a wiki's own one from the default.
			$isGenericOutline = $outline !== null && $this->outlineService->isGenericOutline( $outline );
			$value = [
				'item' => ( $item !== null && WikidataProperties::isItemId( $item ) ) ? $item : null,
				'outline' => $isGenericOutline ? OutlineService::GENERIC_ARTICLE_TYPE : $outline?->getPrefixedText(),
				'outlineId' => $isDefaultOutline ? null : ( $outline?->getArticleID() ?: null ),
				'matchedQid' => ( $matchedQid !== null && WikidataProperties::isItemId( $matchedQid ) )
					? $matchedQid : null,
				'suggestedQid' => ( $suggestedQid !== null && WikidataProperties::isItemId( $suggestedQid ) )
					? $suggestedQid : null,
			];
			$editing = $session->get( EditTagHandler::SESSION_EDITING );
			$editing = is_array( $editing ) ? $editing : [];
			// Re-insert at the end so the most recently started edits survive the cap.
			unset( $editing[ $titleText ] );
			$editing[ $titleText ] = $value;
			$editing = array_slice( $editing, -EditTagHandler::MAX_TRACKED, null, true );
			$session->set( EditTagHandler::SESSION_EDITING, $editing );
			// The session of a logged-out user is not kept unless it is persisted. Without
			// it, the editor and the publish do not know the edit came from Article Guidance.
			if ( !$session->isPersistent() ) {
				$session->persist();
			}
			$this->sendEditingStartedEvent( $title );
			return;
		}

		// Logged-out users only get the editor from Article Guidance, not the redirects
		if ( $user->isAnon() ) {
			return;
		}

		// Case 2: create a new article from a red link
		if ( $this->isArticleRedLink( $title, $request ) ) {
			if ( !$this->isUserAllowed( $user ) ) {
				return;
			}
			if ( !$this->isEditorInScope( $user ) ) {
				return;
			}
			if ( !$this->isRefererInScope( $request ) ) {
				return;
			}

			// Skip Article Guidance entirely for red links to deleted or moved-away
			// articles so the editor opens as usual, showing the deletion/move log
			// and (for those with permission) undelete tools. No entry_point or
			// editing_start event is sent for them. (T428146)
			if ( $this->hasDeletionOrMoveLog( $title ) ) {
				return;
			}

			$shouldRedirect = $this->featureState->isRedirectEnabled()
				&& $this->hasArticleGuidanceEnabled( $user );
			if ( $shouldRedirect ) {
				// Outcome 1: go to Article Guidance
				$this->sendEntryPointEvent( 'redlink' );
				$params = [
					'newarticletitle' => $title->getPrefixedText(),
					'source' => 'redlink',
				];
				// Lets the subject-covered step offer a way back once it has turned
				// the red link into a redirect (T426844).
				$refTitle = $this->getRefererTitle( $request );
				if ( $refTitle !== null && !$refTitle->equals( $title ) ) {
					$params['returnto'] = $refTitle->getPrefixedText();
				}
				$this->performRedirect( $output, $params );
				return false;
			} else {
				// Outcome 2: go directly to the editor
				return;
			}
		}
	}
}
