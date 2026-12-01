<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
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

	/** Value of ArticleGuidanceEnabled that the page under test gets. */
	private bool $enabled = true;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( 'ArticleGuidanceSuggestedArticleTypes', [] );
	}

	protected function newSpecialPage(): SpecialOutlines {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlines' )->willReturn( [ self::DEFAULT_GENERIC_OUTLINE ] );
		$outlineService->method( 'getGenericOutline' )->willReturn( self::DEFAULT_GENERIC_OUTLINE );
		$outlineService->method( 'getDefaultGenericOutlineWikitext' )->willReturn( 'Default generic guidance' );

		$infoFetcher = $this->createMock( WikidataInfoFetcher::class );
		$infoFetcher->method( 'fetchEntitiesCached' )->willReturnCallback(
			static fn ( array $ids, string $languageCode, ?string $matchVia ): array => array_fill_keys(
				$ids, [ 'label' => 'human', 'matchVia' => $matchVia ]
			)
		);
		$infoFetcher->method( 'fetchBasicEntities' )->willReturn( [ 'Q5' => [ 'label' => 'human' ] ] );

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
			] ) )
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
