<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineStatsLookup;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher;
use MediaWiki\Extension\ArticleGuidance\Specials\SpecialOutlines;
use MediaWiki\Tests\Specials\SpecialPageTestBase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Specials\SpecialOutlines
 * @group Database
 */
class SpecialOutlinesTest extends SpecialPageTestBase {

	private const DEFAULT_GENERIC_OUTLINE = [
		'title' => OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE,
		'generic' => true,
		'default' => true,
	];

	private const PERSON_OUTLINE = [
		'title' => 'Project:Outlines/Person',
		'pageId' => 11,
		'label' => 'Person',
		'description' => 'Human being',
		'thumbnail' => null,
		'articleTypes' => [ [ 'id' => 'Q5', 'hierarchyDepth' => 3, 'matchVia' => null ] ],
		'generic' => false,
	];

	private const CUSTOMIZED_GENERIC_OUTLINE = [
		'title' => 'Project:Outlines/Generic',
		'pageId' => 12,
		'articleTypes' => [],
		'generic' => true,
	];

	/** @var array[] Outlines that the mocked OutlineService returns */
	private array $outlines = [ self::DEFAULT_GENERIC_OUTLINE ];

	/** Value of ArticleGuidanceEnabled that the page under test gets. */
	private bool $enabled = true;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( 'ArticleGuidanceSuggestedArticleTypes', [] );
	}

	protected function newSpecialPage(): SpecialOutlines {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlines' )->willReturn( $this->outlines );
		$outlineService->method( 'getGenericOutline' )->willReturn(
			array_values( array_filter( $this->outlines, static fn ( array $outline ) => $outline['generic'] ) )[0]
		);
		$outlineService->method( 'getDefaultGenericOutlineWikitext' )->willReturn( 'Default generic guidance' );

		$infoFetcher = $this->createMock( WikidataInfoFetcher::class );
		$infoFetcher->method( 'fetchEntitiesCached' )->willReturnCallback(
			static fn ( array $ids, string $languageCode, ?string $matchVia ): array => array_fill_keys(
				$ids, [ 'label' => 'human', 'matchVia' => $matchVia ]
			)
		);
		$infoFetcher->method( 'fetchBasicEntities' )->willReturn( [ 'Q5' => [ 'label' => 'human' ] ] );

		$statsLookup = $this->createMock( OutlineStatsLookup::class );
		$statsLookup->method( 'getOutlineStats' )->willReturn( [
			OutlineService::GENERIC_ARTICLE_TYPE => [ 'created' => 25, 'deletionRate' => 0.0004 ],
			self::PERSON_OUTLINE['pageId'] => [ 'created' => 7, 'deletionRate' => null ],
		] );
		$statsLookup->method( 'getSuggestedTypeCounts' )->willReturn( [
			'Q20' => 9, 'Q40' => 5, 'Q30' => 2, 'Q50' => 1, 'Q99' => 50,
		] );

		$services = $this->getServiceContainer();
		return new SpecialOutlines(
			$outlineService,
			$services->getService( 'ArticleGuidanceWikidataUrls' ),
			$infoFetcher,
			$services->getTitleFactory(),
			$services->getMainConfig(),
			$services->getService( 'ArticleGuidanceOutlinePageNamer' ),
			new FeatureState( new HashConfig( [
				'ArticleGuidanceEnabled' => $this->enabled,
			] ) ),
			$statsLookup
		);
	}

	public function testErrorWhenFeatureIsDisabled(): void {
		$this->enabled = false;

		$this->expectException( ErrorPageError::class );
		$this->executeSpecialPage();
	}

	public function testListLinksDefaultGenericOutlineToItsPage(): void {
		[ $html ] = $this->executeSpecialPage();

		$this->assertStringContainsString( '(articleguidance-outlines-suggested-heading', $html );
		$this->assertStringContainsString( 'Special:Outlines/*', $html );
	}

	public function testListShowsOutlineStats(): void {
		[ $html ] = $this->executeSpecialPage();

		$this->assertStringContainsString( '(articleguidance-outlines-stats-created-deletion: 25, 0.04)', $html );
	}

	public function testListShowsStatsOfOutlinesAndCustomizedGenericOutline(): void {
		$this->outlines = [ self::PERSON_OUTLINE, self::CUSTOMIZED_GENERIC_OUTLINE ];
		[ $html ] = $this->executeSpecialPage();

		$this->assertStringContainsString( '(articleguidance-outlines-stats-created: 7)', $html );
		$this->assertStringContainsString( '(articleguidance-outlines-stats-created-deletion: 25, 0.04)', $html );
	}

	public function testOutlineCardLinksTitleToPage(): void {
		$this->outlines = [ self::PERSON_OUTLINE, self::CUSTOMIZED_GENERIC_OUTLINE ];
		[ $html ] = $this->executeSpecialPage();

		$this->assertMatchesRegularExpression( '/cdx-card__text__title"><a href="[^"]*Outlines\/Person"/', $html );
	}

	public function testListShowsMostRequestedSuggestedTypesFirst(): void {
		// Q99 is not a suggested type, so it does not rank
		$this->overrideConfigValue(
			'ArticleGuidanceSuggestedArticleTypes',
			[ [ 'id' => 'Q10' ], [ 'id' => 'Q20' ], [ 'id' => 'Q30' ], [ 'id' => 'Q40' ], [ 'id' => 'Q50' ] ]
		);
		[ $html ] = $this->executeSpecialPage();

		// The cards show Q IDs as labels in tests
		preg_match_all( '/cdx-card__text__title">(Q\d+)</', $html, $matches );
		$this->assertSame( [ 'Q20', 'Q40', 'Q30', 'Q10', 'Q50' ], $matches[1] );
		// Q10 has no request, so its card shows no stats
		$this->assertSame( 4, substr_count( $html, '(articleguidance-outlines-requested: ' ) );
		$this->assertStringContainsString( '(articleguidance-outlines-requested: 9)', $html );
	}

	public function testDefaultGenericOutlinePage(): void {
		[ $html ] = $this->executeSpecialPage( '*' );

		$this->assertStringContainsString( '(articleguidance-outlines-generic-customize)', $html );
		$this->assertStringContainsString( 'preload=Special%3AOutlines%2F%2A', $html );
		$this->assertStringContainsString( 'Default generic guidance', $html );
	}

	public function testOutlineBuilder(): void {
		[ $html ] = $this->executeSpecialPage( 'Q5' );

		$this->assertStringContainsString( 'id="ext-articleguidance-outlinebuilder"', $html );
		$this->assertStringContainsString( '&quot;id&quot;:&quot;Q5&quot;', $html );
	}

	public function testOutlineBuilderUsesConfiguredMatchVia(): void {
		$this->overrideConfigValue( 'ArticleGuidanceSuggestedArticleTypes', [
			[ 'id' => 'Q33999', 'matchVia' => 'P106' ],
			[ 'id' => 'Q11424' ],
		] );

		[ $html ] = $this->executeSpecialPage( 'Q33999,Q11424,Q5' );

		$this->assertStringContainsString( '&quot;id&quot;:&quot;Q33999&quot;,&quot;label&quot;:&quot;human&quot;,'
			. '&quot;matchVia&quot;:&quot;P106&quot;', $html );
		$this->assertStringContainsString( '&quot;id&quot;:&quot;Q11424&quot;,&quot;label&quot;:&quot;human&quot;,'
			. '&quot;matchVia&quot;:null', $html );
		$this->assertStringContainsString( '&quot;id&quot;:&quot;Q5&quot;,&quot;label&quot;:&quot;human&quot;,'
			. '&quot;matchVia&quot;:null', $html );
	}

	public function testInvalidTypes(): void {
		[ $html ] = $this->executeSpecialPage( 'not-a-type' );

		$this->assertStringContainsString( '(articleguidance-outlinebuilder-invalid-types)', $html );
	}
}
