<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Unit;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\ArticleGuidance\Rest\ListOutlinesHandler;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher;
use MediaWiki\Language\Language;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Rest\ListOutlinesHandler
 */
class ListOutlinesHandlerTest extends MediaWikiUnitTestCase {
	use HandlerTestTrait;

	public function testSuggestedTypes(): void {
		$cityOutline = [ 'title' => 'City', 'articleTypes' => [ [ 'id' => 'Q515' ] ] ];
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlines' )->willReturn( [ $cityOutline ] );
		$outlineService->method( 'getOutlineByQId' )
			->willReturnCallback( static fn ( string $qId ) => $qId === 'Q515' ? $cityOutline : null );

		$wikidataInfoFetcher = $this->createMock( WikidataInfoFetcher::class );
		$wikidataInfoFetcher->method( 'fetchEntitiesCached' )->willReturnMap( [
			[ [ 'Q5', 'Q7889' ], 'en', null, [
				'Q5' => [
					'label' => 'human', 'description' => 'any member of Homo sapiens',
					'matchVia' => null, 'hierarchyDepth' => 4,
				],
				'Q7889' => [ 'label' => 'video game', 'matchVia' => 'P279', 'hierarchyDepth' => 6 ],
			] ],
			[ [ 'Q33999' ], 'en', 'P106', [
				'Q33999' => [
					'label' => 'actor', 'description' => 'person who acts in a production',
					'matchVia' => 'P106', 'hierarchyDepth' => 3,
				],
			] ],
		] );

		$language = $this->createMock( Language::class );
		$language->method( 'getCode' )->willReturn( 'en' );

		$config = new HashConfig( [
			'ArticleGuidanceSuggestedArticleTypes' => [
				[ 'id' => 'Q33999', 'matchVia' => 'P106' ],
				[ 'id' => 'Q515' ],
				[ 'id' => 'Q5' ],
				[ 'id' => 'Q7889' ],
			],
		] );
		$handler = new ListOutlinesHandler( $outlineService, $wikidataInfoFetcher, $config, $language );

		$data = $this->executeHandlerAndGetBodyData( $handler, new RequestData() );

		$this->assertSame( [ $cityOutline ], $data['outlines'] );
		$this->assertSame( [
			[
				'id' => 'Q33999', 'label' => 'actor', 'description' => 'person who acts in a production',
				'matchVia' => 'P106', 'hierarchyDepth' => 3,
			],
			[
				'id' => 'Q5', 'label' => 'human', 'description' => 'any member of Homo sapiens',
				'matchVia' => null, 'hierarchyDepth' => 4,
			],
			[
				'id' => 'Q7889', 'label' => 'video game', 'description' => null,
				'matchVia' => 'P279', 'hierarchyDepth' => 6,
			],
		], $data['suggestedTypes'] );
	}
}
