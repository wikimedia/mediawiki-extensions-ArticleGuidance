<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Specials;

use MediaWiki\Config\Config;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\ArticleGuidance\Percent;
use MediaWiki\Extension\ArticleGuidance\Services\CommonsThumb;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlinePageNamer;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineStatsLookup;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataUrls;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Minify\CSSMin;

/**
 * Special:Outlines lists the outlines of the wiki, and the article types from
 * ArticleGuidanceSuggestedArticleTypes that do not have an outline yet.
 * Special:Outlines/<Q IDs> is the outline builder, which drafts a new outline
 * for one or more article types. Special:Outlines/* shows the default generic
 * guidance, when the wiki has no generic outline.
 */
class SpecialOutlines extends SpecialPage {

	/**
	 * Widths of the card thumbnails: standard Commons thumbnail widths, at about
	 * twice the shown size for high-density screens
	 */
	private const THUMBNAIL_WIDTH = 120;
	private const LARGE_THUMBNAIL_WIDTH = 250;

	/** Number of most requested suggested types that show first */
	private const HIGH_DEMAND_COUNT = 3;

	/** @var array<int|string,array{created:int,deletionRate:?float}>|null From OutlineStatsLookup */
	private ?array $outlineStats = null;

	public function __construct(
		private readonly OutlineService $outlineService,
		private readonly WikidataUrls $wikidataUrls,
		private readonly WikidataInfoFetcher $wikidataInfoFetcher,
		private readonly TitleFactory $titleFactory,
		private readonly Config $config,
		private readonly OutlinePageNamer $outlinePageNamer,
		private readonly FeatureState $featureState,
		private readonly OutlineStatsLookup $outlineStatsLookup,
	) {
		parent::__construct( 'Outlines' );
	}

	/** @inheritDoc */
	public function isListed() {
		return $this->featureState->isEnabled();
	}

	/**
	 * @param string|null $subPage
	 */
	public function execute( $subPage ) {
		if ( !$this->featureState->isEnabled() ) {
			throw new ErrorPageError(
				'articleguidance-disabled-title',
				'articleguidance-disabled'
			);
		}
		$this->setHeaders();

		$subPage = $subPage !== null ? trim( $subPage ) : '';
		if ( $subPage === OutlineService::GENERIC_ARTICLE_TYPE ) {
			$this->showGenericOutline();
			return;
		}
		if ( $subPage !== '' ) {
			$this->launchOutlineBuilder( $subPage );
			return;
		}

		// The summary describes the list below, so it is printed only for the
		// list view. The outline builder returns before this point.
		$this->outputHeader( 'outlines-summary' );

		$out = $this->getOutput();
		$out->addModuleStyles( [ 'ext.articleguidance.outlines.styles' ] );
		$out->addModules( [ 'ext.articleguidance.outlines' ] );

		$definedTypes = [];
		$outlineCards = [];
		$genericOutline = null;
		foreach ( $this->outlineService->getOutlines() as $outline ) {
			if ( $outline['generic'] ) {
				$genericOutline = $outline;
				continue;
			}
			foreach ( $outline['articleTypes'] as $typeEntry ) {
				$definedTypes[$typeEntry['id']] = true;
			}
			// Taint-check cannot tell the keys of an outline apart. Only the instructions
			// and source lists hold parsed HTML. The card escapes the label and the
			// description, which are plain text, so they are not escaped twice.
			// @phan-suppress-next-line SecurityCheck-DoubleEscaped
			$outlineCards[] = $this->buildOutlineCard( $outline );
		}

		$suggestedTypes = array_column( $this->config->get( 'ArticleGuidanceSuggestedArticleTypes' ), 'id' );
		$missing = [];
		foreach ( $suggestedTypes as $qId ) {
			if ( !isset( $definedTypes[$qId] ) ) {
				$missing[] = $qId;
			}
		}

		// Batched wbgetentities requests fill the missing cards' label, description and
		// thumbnail. The heavier match-via and hierarchy-depth inference waits until a
		// builder opens (Special:Outlines/<Q IDs>).
		// Core's SpecialPageFatalTest runs this page and fails on any HTTP request.
		// The cards then show Q IDs.
		$missingInfo = defined( 'MW_PHPUNIT_TEST' )
			? []
			: $this->wikidataInfoFetcher->fetchBasicEntities( $missing, $this->getLanguage()->getCode() );
		// getOutlines() always has a generic outline. The default one has no page,
		// so the wiki has not customized it yet.
		$genericCustomized = !( $genericOutline['default'] ?? false );

		$requestCounts = array_intersect_key(
			$this->outlineStatsLookup->getSuggestedTypeCounts(),
			array_fill_keys( $missing, true )
		);
		$demandRanks = array_flip( $this->getMostRequested( $requestCounts, $missingInfo ) );
		$suggestedCards = [];
		foreach ( $missing as $qId ) {
			$suggestedCards[] = $this->buildSuggestedCard(
				$qId,
				$missingInfo[$qId] ?? [],
				$demandRanks[$qId] ?? null,
				$requestCounts[$qId] ?? 0
			);
		}
		$genericCard = $genericCustomized
			? $this->renderCustomizedGenericCard( $genericOutline )
			: $this->renderDefaultGenericCard();

		$outlineCount = count( $outlineCards ) + ( $genericCustomized ? 1 : 0 );
		if ( $outlineCount > 0 ) {
			$out->addHTML( $this->renderSection(
				$this->msg( 'articleguidance-outlines-heading' )->text(),
				'',
				$outlineCards,
				$genericCustomized ? $genericCard : ''
			) );
		}
		$suggestedCount = count( $suggestedCards ) + ( $genericCustomized ? 0 : 1 );
		if ( $suggestedCount > 0 ) {
			// The generic outline is a suggestion too, so it counts in the coverage
			$suggestedTotal = count( $suggestedTypes ) + 1;
			$out->addHTML( $this->renderSection(
				$this->msg( 'articleguidance-outlines-suggested-heading' )->text(),
				$this->msg( 'articleguidance-outlines-suggested-subtext' )
					->numParams( $suggestedTotal - $suggestedCount, $suggestedTotal )
					->text(),
				$suggestedCards,
				$genericCustomized ? '' : $genericCard,
				true
			) );
		}

		$out->addHTML(
			Html::element( 'h2', [], $this->msg( 'articleguidance-outlines-custom-heading' )->text() ) .
			Html::element(
				'p',
				[ 'class' => 'mw-articleguidance-outlines__subtext' ],
				$this->msg( 'articleguidance-outlines-custom-subtext' )->text()
			) .
			// The ext.articleguidance.outlines module replaces the content with a search
			Html::rawElement(
				'div',
				[ 'id' => 'mw-articleguidance-outlines-custom' ],
				Html::element(
					'p',
					[ 'class' => 'mw-articleguidance-outlines__nojs' ],
					$this->msg( 'articleguidance-outlines-custom-nojs' )->text()
				)
			)
		);
	}

	/**
	 * @param string $heading Plain-text heading
	 * @param string $subtext Plain-text intro under the heading (empty to omit)
	 * @param array[] $cards Cards from buildOutlineCard() or buildSuggestedCard(). Ranked cards
	 *  come first, by rank, and then the other cards by label.
	 * @param string $lastCardHtml HTML of a card to show after the sorted cards (empty to omit)
	 * @param bool $collapsible Show two rows of cards until the user expands the grid
	 * @return string HTML
	 */
	private function renderSection(
		string $heading,
		string $subtext,
		array $cards,
		string $lastCardHtml,
		bool $collapsible = false
	): string {
		usort( $cards, static fn ( array $a, array $b ): int =>
			( ( $a['rank'] ?? PHP_INT_MAX ) <=> ( $b['rank'] ?? PHP_INT_MAX ) )
				?: strcasecmp( $a['sortKey'], $b['sortKey'] )
		);

		$html = Html::element( 'h2', [], $heading );
		if ( $subtext !== '' ) {
			$html .= Html::element( 'p', [ 'class' => 'mw-articleguidance-outlines__subtext' ], $subtext );
		}
		return $html . Html::rawElement(
			'div',
			[ 'class' => [
				'mw-articleguidance-outlines__grid',
				'mw-articleguidance-outlines__grid--collapsible' => $collapsible,
			] ],
			implode( '', array_column( $cards, 'html' ) ) . $lastCardHtml
		);
	}

	/**
	 * Show the article types of the new outline, and mount the outline builder Vue
	 * app, which drafts the outline while the maintainer reads the details.
	 *
	 * @param string $subPage Comma-separated Wikidata Q IDs. The first is the primary type.
	 */
	private function launchOutlineBuilder( string $subPage ): void {
		$out = $this->getOutput();

		$qIds = OutlineService::parseArticleTypes( $subPage );
		if ( $qIds === [] ) {
			$out->addHTML( Html::errorBox(
				$this->msg( 'articleguidance-outlinebuilder-invalid-types' )->parse()
			) );
			return;
		}

		$entities = $this->fetchTypeEntities( $qIds );
		$types = [];
		$cards = '';
		foreach ( $qIds as $qId ) {
			$entity = $entities[$qId] ?? [];
			$label = (string)( $entity['label'] ?? '' );
			// matchVia and hierarchyDepth are inferred here (from ArticleGuidanceMatchViaRules,
			// via WikidataInfoFetcher) so the client can reproduce the search feature's
			// specificity ranking without re-inferring the strategy itself.
			$types[] = [
				'id' => $qId,
				'label' => $label,
				'matchVia' => $entity['matchVia'] ?? null,
				'hierarchyDepth' => $entity['hierarchyDepth'] ?? 0,
			];
			$cards .= $this->renderCard(
				(string)( $entity['image'] ?? '' ),
				$label !== '' ? $label : $qId,
				(string)( $entity['description'] ?? '' ),
				null,
				true,
				[],
				$this->renderWikidataLink( $qId )
			);
		}

		$labels = array_map(
			static fn ( array $type ): string => $type['label'] !== '' ? $type['label'] : $type['id'],
			$types
		);
		$out->setPageTitle( $this->msg( 'articleguidance-outlinebuilder-title' )
			->params( $this->getLanguage()->commaList( $labels ), $this->getLanguage()->commaList( $qIds ) )
			->text() );

		$out->addModuleStyles( [ 'ext.articleguidance.outlines.styles' ] );
		$out->addModules( [ 'ext.articleguidance.outlinebuilder' ] );
		$out->addHTML(
			Html::rawElement( 'div', [ 'class' => 'mw-articleguidance-outlines__types' ], $cards ) .
			Html::element( 'div', [
				'id' => 'ext-articleguidance-outlinebuilder',
				'data-types' => json_encode( $types ),
				'data-page-name' => $this->getDefaultPageName( $types[0] ),
			] )
		);
	}

	/**
	 * A suggested type uses its configured match-via, as in ListOutlinesHandler, so
	 * both share the cached hierarchy. Other types infer it.
	 *
	 * @param string[] $qIds Wikidata Q IDs of the article types
	 * @return array<string,array|null> Entity data by Q ID, from WikidataInfoFetcher::fetchEntitiesCached()
	 */
	private function fetchTypeEntities( array $qIds ): array {
		$configuredMatchVia = array_column(
			$this->config->get( 'ArticleGuidanceSuggestedArticleTypes' ), 'matchVia', 'id'
		);
		$idsByMatchVia = [];
		foreach ( $qIds as $qId ) {
			$idsByMatchVia[$configuredMatchVia[$qId] ?? ''][] = $qId;
		}
		$entities = [];
		foreach ( $idsByMatchVia as $matchVia => $ids ) {
			$entities += $this->wikidataInfoFetcher->fetchEntitiesCached(
				$ids, $this->getLanguage()->getCode(), $matchVia === '' ? null : (string)$matchVia
			);
		}
		return $entities;
	}

	/**
	 * Show the default generic guidance, with a link to start the wiki's own
	 * generic outline from it. When the wiki has a generic outline, go to its page.
	 */
	private function showGenericOutline(): void {
		$out = $this->getOutput();
		$genericOutline = $this->outlineService->getGenericOutline();
		if ( !( $genericOutline['default'] ?? false ) ) {
			$pageTitle = $this->titleFactory->newFromText( $genericOutline['title'] );
			if ( $pageTitle ) {
				$out->redirect( $pageTitle->getFullURL() );
				return;
			}
		}

		$out->setPageTitle( $this->msg( 'articleguidance-outlines-generic-label' )->text() );
		$out->addModuleStyles( [ 'ext.articleguidance.outlines.styles', 'ext.articleguidance.tag.styles' ] );

		$html = Html::element(
			'p',
			[ 'class' => 'mw-articleguidance-outlines__subtext' ],
			$this->msg( 'articleguidance-outlines-generic-default-intro' )->text()
		);
		// The page name is for the wiki's editors, so it is in the content language
		$genericLabel = $this->msg( 'articleguidance-outlines-generic-label' )->inContentLanguage()->text();
		$outlineTitle = $this->outlinePageNamer->getFreeTitles( [
			OutlineService::GENERIC_ARTICLE_TYPE => [
				$genericLabel,
				"$genericLabel (" . OutlineService::GENERIC_ARTICLE_TYPE . ')',
			],
		] )[OutlineService::GENERIC_ARTICLE_TYPE] ?? null;
		if ( $outlineTitle ) {
			$html .= Html::element( 'a', [
				'href' => $outlineTitle->getLocalURL( [
					'action' => 'edit',
					'preload' => $this->getPageTitle( OutlineService::GENERIC_ARTICLE_TYPE )->getPrefixedText(),
				] ),
				'class' => [
					'cdx-button',
					'cdx-button--fake-button',
					'cdx-button--fake-button--enabled',
					'cdx-button--action-progressive',
					'cdx-button--weight-primary',
				],
			], $this->msg( 'articleguidance-outlines-generic-customize' )->text() );
		}
		$out->addHTML( $html );
		// Parse the guidance as an outline page, so it looks the same
		$out->addHTML( $out->parseAsContent( $this->outlineService->getDefaultGenericOutlineWikitext() ) );
	}

	/**
	 * @param array{id: string, label: string} $primary Primary article type of the outline
	 * @return string Prefixed title of a free outline page, or empty if no name is free
	 */
	private function getDefaultPageName( array $primary ): string {
		// The page name is for the wiki's editors, so it is in the content language
		$contentLanguage = $this->getContentLanguage()->getCode();
		$label = $contentLanguage === $this->getLanguage()->getCode()
			? $primary['label']
			: (string)( $this->wikidataInfoFetcher->fetchBasicEntities(
				[ $primary['id'] ], $contentLanguage
			)[$primary['id']]['label'] ?? '' );
		$outlineTitle = $this->outlinePageNamer->getFreeTitles(
			[ $primary['id'] => OutlinePageNamer::getNamesForType( $primary['id'], $label ) ]
		)[$primary['id']] ?? null;
		return $outlineTitle ? $outlineTitle->getPrefixedText() : '';
	}

	/**
	 * @param array $outline Outline from OutlineService::getOutlines()
	 * @return array{sortKey: string, html: string}
	 */
	private function buildOutlineCard( array $outline ): array {
		$label = (string)$outline['label'];
		$pageTitle = $this->titleFactory->newFromText( $outline['title'] );

		return [
			'sortKey' => $label,
			'html' => $this->renderCard(
				(string)( $outline['thumbnail'] ?? '' ),
				$label,
				(string)( $outline['description'] ?? '' ),
				$pageTitle?->getLocalURL(),
				statLineHtml: $this->renderStatLine(
					$this->renderStats( $this->getOutlineStats()[$outline['pageId']] ?? null )
				)
			),
		];
	}

	/**
	 * Find the suggested types that the most articles with the generic guidance were about.
	 *
	 * @param array<string,int> $requestCounts Article counts of the suggested types, keyed by Q ID
	 * @param array<string,array> $info Wikidata labels by Q ID, if known
	 * @return string[] Q IDs of the HIGH_DEMAND_COUNT types with the most articles, from the highest count
	 */
	private function getMostRequested( array $requestCounts, array $info ): array {
		$rankedQIds = array_map( 'strval', array_keys( $requestCounts ) );
		usort(
			$rankedQIds,
			static fn ( string $a, string $b ): int => ( $requestCounts[$b] <=> $requestCounts[$a] ) ?: strcasecmp(
				self::getSuggestedLabel( $a, $info[$a] ?? [] ),
				self::getSuggestedLabel( $b, $info[$b] ?? [] )
			)
		);
		return array_slice( $rankedQIds, 0, self::HIGH_DEMAND_COUNT );
	}

	/**
	 * @param string $qId Suggested article type with no outline
	 * @param array $info Wikidata label, description, and image, if known
	 * @param int|null $demandRank Rank from 0 in getMostRequested(), or null when the type is not
	 *  one of the most requested
	 * @param int $requestCount Number of articles about the type that used the generic guidance
	 * @return array{sortKey: string, rank: ?int, html: string}
	 */
	private function buildSuggestedCard( string $qId, array $info, ?int $demandRank, int $requestCount ): array {
		$label = self::getSuggestedLabel( $qId, $info );
		$statsHtml = $requestCount > 0
			? Html::element(
				'span',
				[],
				$this->msg( 'articleguidance-outlines-requested' )->numParams( $requestCount )->text()
			)
			: '';

		return [
			'sortKey' => $label,
			'rank' => $demandRank,
			'html' => $this->renderCard(
				(string)( $info['image'] ?? '' ),
				$label,
				(string)( $info['description'] ?? '' ),
				null,
				statLineHtml: $this->renderStatLine(
					$statsHtml,
					$this->renderAction( $this->getPageTitle( $qId )->getLocalURL(), 'create' )
				)
			),
		];
	}

	/**
	 * @param string $statsHtml HTML of the stats, on the left (empty to omit)
	 * @param string $actionHtml HTML of the action button, on the right (empty to omit)
	 * @return string HTML of the line under the thumbnail and the text, or empty when it has no content
	 */
	private function renderStatLine( string $statsHtml, string $actionHtml = '' ): string {
		if ( $statsHtml !== '' ) {
			$statsHtml = Html::rawElement(
				'span',
				[ 'class' => 'mw-articleguidance-outlines__card-stats' ],
				// The icon is decorative: the text says what the numbers are
				Html::element( 'span', [
					'class' => 'mw-articleguidance-outlines__card-stats-icon',
					'aria-hidden' => 'true',
				] ) . $statsHtml
			);
		}
		if ( $statsHtml === '' && $actionHtml === '' ) {
			return '';
		}
		return Html::rawElement(
			'div',
			[ 'class' => 'mw-articleguidance-outlines__card-stat-line' ],
			$statsHtml . $actionHtml
		);
	}

	/**
	 * @param string $url Link target
	 * @param string $messageKey Message of the button label
	 * @return string HTML of a quiet progressive link button
	 */
	private function renderAction( string $url, string $messageKey ): string {
		return Html::element(
			'a',
			[
				'href' => $url,
				'class' => 'cdx-button cdx-button--fake-button cdx-button--fake-button--enabled ' .
					'cdx-button--action-progressive cdx-button--weight-quiet mw-articleguidance-outlines__card-action',
			],
			$this->msg( $messageKey )->text()
		);
	}

	/**
	 * @param string $qId Suggested article type with no outline
	 * @param array $info Wikidata label, if known
	 * @return string Label to show, or the Q ID for an item with no label
	 */
	private static function getSuggestedLabel( string $qId, array $info ): string {
		$label = (string)( $info['label'] ?? '' );
		return $label !== '' ? $label : $qId;
	}

	/**
	 * The generic outline applies to all article types, so its card has a fixed
	 * label, description, and icon.
	 *
	 * @param array $outline The wiki's generic outline from OutlineService::getOutlines()
	 * @return string HTML
	 */
	private function renderCustomizedGenericCard( array $outline ): string {
		$pageTitle = $this->titleFactory->newFromText( $outline['title'] );

		return $this->renderCard(
			'',
			$this->msg( 'articleguidance-outlines-generic-label' )->text(),
			$this->msg( 'articleguidance-outlines-generic-description' )->text(),
			$pageTitle?->getLocalURL(),
			false,
			[ 'mw-articleguidance-outlines__card--generic' ],
			statLineHtml: $this->renderStatLine(
				$this->renderStats( $this->getOutlineStats()[OutlineService::GENERIC_ARTICLE_TYPE] ?? null )
			)
		);
	}

	/**
	 * The wiki has no generic outline and uses the default generic guidance. Its
	 * action links to Special:Outlines/*, which shows that guidance and creates the outline.
	 *
	 * @return string HTML
	 */
	private function renderDefaultGenericCard(): string {
		return $this->renderCard(
			'',
			$this->msg( 'articleguidance-outlines-generic-label' )->text(),
			$this->msg( 'articleguidance-outlines-generic-description' )->text(),
			null,
			false,
			[ 'mw-articleguidance-outlines__card--generic' ],
			statLineHtml: $this->renderStatLine(
				$this->renderStats( $this->getOutlineStats()[OutlineService::GENERIC_ARTICLE_TYPE] ?? null ),
				$this->renderAction(
					$this->getPageTitle( OutlineService::GENERIC_ARTICLE_TYPE )->getLocalURL(),
					'create'
				)
			)
		);
	}

	/**
	 * Build a Codex CSS-only card.
	 *
	 * @param string $thumbnailUrl Image URL from CommonsThumb, or empty for a placeholder
	 * @param string $label Plain-text title
	 * @param string $description Plain-text description (empty to omit)
	 * @param string|null $titleUrl Link target of the title, or null for a title that is not a link
	 * @param bool $large Whether the card has a large thumbnail and all of its text
	 * @param string[] $extraClasses Additional CSS classes for the card
	 * @param string $metaHtml Pre-escaped HTML for the supporting text under the description
	 *   (empty to omit)
	 * @param string $statLineHtml Pre-escaped HTML of the line at the bottom of the card, from
	 *   renderStatLine() (empty to omit)
	 * @return string HTML
	 */
	private function renderCard(
		string $thumbnailUrl,
		string $label,
		string $description,
		?string $titleUrl,
		bool $large = false,
		array $extraClasses = [],
		string $metaHtml = '',
		string $statLineHtml = ''
	): string {
		if ( $thumbnailUrl !== '' ) {
			$width = $large ? self::LARGE_THUMBNAIL_WIDTH : self::THUMBNAIL_WIDTH;
			$thumbnail = Html::element( 'span', [
				'class' => 'cdx-thumbnail__image',
				'style' => 'background-image: ' .
					CSSMin::buildUrlValue( CommonsThumb::resize( $thumbnailUrl, $width ) ) . ';',
			] );
		} else {
			$thumbnail = Html::rawElement(
				'span',
				[ 'class' => 'cdx-thumbnail__placeholder' ],
				Html::element( 'span', [ 'class' => 'cdx-thumbnail__placeholder__icon' ] )
			);
		}

		$text = Html::rawElement(
			'span',
			[ 'class' => 'cdx-card__text__title' ],
			$titleUrl !== null ? Html::element( 'a', [ 'href' => $titleUrl ], $label ) : htmlspecialchars( $label )
		);
		if ( $description !== '' ) {
			$text .= Html::element( 'span', [ 'class' => 'cdx-card__text__description' ], $description );
		}
		if ( $metaHtml !== '' ) {
			$text .= Html::rawElement( 'span', [ 'class' => 'cdx-card__text__supporting-text' ], $metaHtml );
		}

		$attributes = [
			'class' => [
				'cdx-card',
				'cdx-card--thumbnail-size-large',
				'mw-articleguidance-outlines__card',
				$large ? 'mw-articleguidance-outlines__card--large' : null,
				...$extraClasses,
			],
		];
		return Html::rawElement(
			'div',
			$attributes,
			Html::rawElement( 'span', [ 'class' => 'cdx-thumbnail cdx-card__thumbnail' ], $thumbnail ) .
				Html::rawElement( 'span', [ 'class' => 'cdx-card__text' ], $text ) .
				$statLineHtml
		);
	}

	/**
	 * @return array<int|string,array{created:int,deletionRate:?float}> See
	 *  OutlineStatsLookup::getOutlineStats()
	 */
	private function getOutlineStats(): array {
		$this->outlineStats ??= $this->outlineStatsLookup->getOutlineStats();
		return $this->outlineStats;
	}

	/**
	 * @param array{created:int,deletionRate:?float}|null $stats Stats from OutlineStatsLookup
	 * @return string HTML of the stats for the supporting text of the card, or empty when there
	 *  are no stats
	 */
	private function renderStats( ?array $stats ): string {
		if ( $stats === null ) {
			return '';
		}

		if ( $stats['deletionRate'] === null ) {
			return Html::element(
				'span',
				[],
				$this->msg( 'articleguidance-outlines-stats-created' )->numParams( $stats['created'] )->text()
			);
		}
		return Html::element(
			'span',
			[
				'title' => $this->msg( 'articleguidance-outlines-stats-deletion-tooltip' )
					->numParams( $this->outlineStatsLookup->getDeletionRateMinAgeDays() )
					->text(),
			],
			$this->msg( 'articleguidance-outlines-stats-created-deletion' )
				->numParams( $stats['created'], Percent::fromShare( $stats['deletionRate'] ) )
				->text()
		);
	}

	/**
	 * Build a link to the Wikidata item for the given Q ID.
	 *
	 * @param string $qId
	 * @return string HTML
	 */
	private function renderWikidataLink( string $qId ): string {
		return Html::element(
			'a',
			[ 'href' => $this->wikidataUrls->getPageUrl( $qId ), 'target' => '_blank', 'rel' => 'noopener' ],
			$qId
		);
	}

	/**
	 * @return string
	 */
	protected function getGroupName() {
		return 'pages';
	}
}
