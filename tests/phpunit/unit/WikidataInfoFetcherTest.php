<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Unit;

use MediaWiki\Extension\ArticleGuidance\Services\CommonsThumb;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataUrls;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Language\Language;
use MediaWiki\Language\LanguageFactory;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher
 */
class WikidataInfoFetcherTest extends MediaWikiUnitTestCase {

	private const WBGETENTITIES_BODY = [
		'entities' => [
			'Q515' => [
				'labels' => [ 'en' => [ 'language' => 'en', 'value' => 'city' ] ],
				'descriptions' => [ 'en' => [ 'value' => 'large human settlement' ] ],
			],
			'Q140' => [
				'labels' => [ 'en' => [ 'language' => 'en', 'value' => 'lion' ] ],
			],
		],
	];

	private const INFERENCE_SPARQL_BODY = [
		'results' => [ 'bindings' => [
			[
				'item' => [ 'value' => 'http://www.wikidata.org/entity/Q515' ],
				'inferredMatchVia' => [ 'value' => '' ],
				'p279depth' => [ 'value' => '66' ],
				'p171depth' => [ 'value' => '1' ],
			],
			[
				'item' => [ 'value' => 'http://www.wikidata.org/entity/Q140' ],
				'inferredMatchVia' => [ 'value' => 'P171' ],
				'p279depth' => [ 'value' => '3' ],
				'p171depth' => [ 'value' => '85' ],
			],
		] ],
	];

	/**
	 * @param array $responses Response by request type ('wbgetentities' or 'sparql'),
	 *   each as [ HTTP code, decoded body ]
	 * @param array &$batches Receives the requests of each runMulti() call
	 * @param WANObjectCache|null $cache Cache of the fetcher, or null for an empty one
	 * @return WikidataInfoFetcher
	 */
	private function getFetcher(
		array $responses,
		array &$batches = [],
		?WANObjectCache $cache = null
	): WikidataInfoFetcher {
		$multiClient = $this->createMock( MultiHttpClient::class );
		$multiClient->method( 'runMulti' )->willReturnCallback(
			static function ( array $reqs ) use ( $responses, &$batches ) {
				$batches[] = $reqs;
				foreach ( $reqs as &$req ) {
					$type = str_contains( $req['url'], 'wbgetentities' ) ? 'wbgetentities' : 'sparql';
					[ $code, $body ] = $responses[$type];
					if ( isset( $body['entities'] ) ) {
						$ids = explode( '|', self::getQueryParams( $req )['ids'] );
						$body['entities'] = array_intersect_key( $body['entities'], array_flip( $ids ) );
					}
					$req['response'] = [ $code, '', [], json_encode( $body ), '' ];
				}
				return $reqs;
			}
		);
		$httpRequestFactory = $this->createMock( HttpRequestFactory::class );
		$httpRequestFactory->method( 'createMultiClient' )->willReturn( $multiClient );

		$language = $this->createMock( Language::class );
		$language->method( 'ucfirst' )->willReturnCallback( 'ucfirst' );
		$languageFactory = $this->createMock( LanguageFactory::class );
		$languageFactory->method( 'getLanguage' )->willReturn( $language );

		return new WikidataInfoFetcher(
			$httpRequestFactory,
			$languageFactory,
			new NullLogger(),
			$cache ?? new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			[
				[ 'superclass' => 'Q12737077', 'matchVia' => 'P106' ],
				[ 'superclass' => 'Q16521', 'matchVia' => 'P171', 'exclude' => 'Q5' ],
			],
			'test-agent',
			new WikidataUrls( [
				'api' => 'https://www.wikidata.org/w/api.php',
				'view' => 'https://www.wikidata.org/wiki/$1',
				'sparql' => 'https://query.wikidata.org/sparql',
			] ),
			new CommonsThumb()
		);
	}

	/**
	 * @param array $req Request sent to runMulti()
	 * @return array Query parameters of the request URL
	 */
	private static function getQueryParams( array $req ): array {
		parse_str( parse_url( $req['url'], PHP_URL_QUERY ), $params );
		return $params;
	}

	/**
	 * @param array[] $batches Requests of each runMulti() call
	 * @param string $type Request type: 'wbgetentities' or 'sparql'
	 * @return array[] The requests of that type, in the order they were sent
	 */
	private static function getRequestsOfType( array $batches, string $type ): array {
		return array_values( array_filter(
			array_merge( ...$batches ),
			static fn ( array $req ) => str_contains( $req['url'], 'wbgetentities' ) === ( $type === 'wbgetentities' )
		) );
	}

	public function testFetchesAllIdsInOneRequestPerSource(): void {
		$batches = [];
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 200, self::WBGETENTITIES_BODY ],
			'sparql' => [ 200, self::INFERENCE_SPARQL_BODY ],
		], $batches );

		$entities = $fetcher->fetchEntitiesCached( [ 'Q515', 'Q140' ], 'en' );

		$wbgetentitiesReqs = self::getRequestsOfType( $batches, 'wbgetentities' );
		$sparqlReqs = self::getRequestsOfType( $batches, 'sparql' );
		$this->assertCount( 1, $wbgetentitiesReqs );
		$this->assertSame( 'Q515|Q140', self::getQueryParams( $wbgetentitiesReqs[0] )['ids'] );
		$this->assertCount( 1, $sparqlReqs );
		$this->assertStringContainsString(
			'VALUES ?item { wd:Q515 wd:Q140 }',
			self::getQueryParams( $sparqlReqs[0] )['query']
		);
		$this->assertSame( [
			'Q515' => [
				'label' => 'City',
				'description' => 'large human settlement',
				'image' => null,
				'matchVia' => null,
				'hierarchyDepth' => 66,
			],
			'Q140' => [
				'label' => 'Lion',
				'description' => null,
				'image' => null,
				'matchVia' => 'P171',
				'hierarchyDepth' => 85,
			],
		], $entities );
	}

	public function testFetchesOnlyIdsMissingFromCache(): void {
		$batches = [];
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 200, self::WBGETENTITIES_BODY ],
			'sparql' => [ 200, self::INFERENCE_SPARQL_BODY ],
		], $batches );

		$fetcher->fetchEntitiesCached( [ 'Q515' ], 'en' );
		$entities = $fetcher->fetchEntitiesCached( [ 'Q515', 'Q140' ], 'en' );

		$this->assertSame(
			[ 'Q515', 'Q140' ],
			array_map(
				static fn ( array $req ) => self::getQueryParams( $req )['ids'],
				self::getRequestsOfType( $batches, 'wbgetentities' )
			)
		);
		$this->assertSame( [ 'Q515', 'Q140' ], array_keys( $entities ) );
		$this->assertSame( 'City', $entities['Q515']['label'] );
	}

	public function testExplicitMatchViaCountsDepthAlongItsChain(): void {
		$batches = [];
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 200, self::WBGETENTITIES_BODY ],
			'sparql' => [ 200, [ 'results' => [ 'bindings' => [ [
				'item' => [ 'value' => 'http://www.wikidata.org/entity/Q140' ],
				'depth' => [ 'value' => '85' ],
			] ] ] ] ],
		], $batches );

		$entities = $fetcher->fetchEntitiesCached( [ 'Q140' ], 'en', 'P171' );

		$this->assertStringContainsString(
			'?item wdt:P171* ?intermediate',
			self::getQueryParams( self::getRequestsOfType( $batches, 'sparql' )[0] )['query']
		);
		$this->assertSame( 'P171', $entities['Q140']['matchVia'] );
		$this->assertSame( 85, $entities['Q140']['hierarchyDepth'] );
	}

	public function testSparqlFailureKeepsEntityData(): void {
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 200, self::WBGETENTITIES_BODY ],
			'sparql' => [ 500, null ],
		] );

		$entities = $fetcher->fetchEntitiesCached( [ 'Q515', 'Q140' ], 'en' );

		$this->assertSame( 'City', $entities['Q515']['label'] );
		$this->assertNull( $entities['Q515']['hierarchyDepth'] );
		$this->assertSame( 'Lion', $entities['Q140']['label'] );
		$this->assertNull( $entities['Q140']['hierarchyDepth'] );
	}

	/**
	 * @param string $property Property ID
	 * @param mixed $value Data value
	 * @param string $rank Statement rank
	 * @return array Statement as in a wbgetentities response
	 */
	private static function statement( string $property, $value, string $rank = 'normal' ): array {
		return [ 'mainsnak' => [ 'property' => $property, 'datavalue' => [ 'value' => $value ] ], 'rank' => $rank ];
	}

	public function testUsesOtherImagePropertyWithoutP18(): void {
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 200, [ 'entities' => [
				'Q65943' => [
					'labels' => [ 'en' => [ 'language' => 'en', 'value' => 'theorem' ] ],
					'claims' => [
						'P18' => [ self::statement( 'P18', 'Deprecated.jpg', 'deprecated' ) ],
						'P8972' => [ self::statement( 'P8972', 'Theorem icon.svg' ) ],
					],
				],
			] ] ],
			'sparql' => [ 200, self::INFERENCE_SPARQL_BODY ],
		] );

		$entities = $fetcher->fetchEntitiesCached( [ 'Q65943' ], 'en' );

		$this->assertSame( ( new CommonsThumb() )->getUrl( 'Theorem icon.svg' ), $entities['Q65943']['image'] );
	}

	public function testWbgetentitiesFailureKeepsHierarchy(): void {
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 500, null ],
			'sparql' => [ 200, self::INFERENCE_SPARQL_BODY ],
		] );

		$entities = $fetcher->fetchEntitiesCached( [ 'Q515', 'Q140' ], 'en' );

		$this->assertNull( $entities['Q140']['label'] );
		$this->assertSame( 'P171', $entities['Q140']['matchVia'] );
		$this->assertSame( 85, $entities['Q140']['hierarchyDepth'] );
	}

	public function testBothFailuresGiveNullForEachId(): void {
		$fetcher = $this->getFetcher( [
			'wbgetentities' => [ 500, null ],
			'sparql' => [ 500, null ],
		] );

		$this->assertSame(
			[ 'Q515' => null, 'Q140' => null ],
			$fetcher->fetchEntitiesCached( [ 'Q515', 'Q140' ], 'en' )
		);
	}

	public function testHierarchyIsSharedByLanguagesAndWikis(): void {
		$bag = new HashBagOStuff( [ 'keyspace' => 'wiki1' ] );
		$responses = [
			'wbgetentities' => [ 200, self::WBGETENTITIES_BODY ],
			'sparql' => [ 200, self::INFERENCE_SPARQL_BODY ],
		];
		$batches = [];
		$this->getFetcher( $responses, $batches, new WANObjectCache( [ 'cache' => $bag ] ) )
			->fetchEntitiesCached( [ 'Q140' ], 'en' );
		$this->getFetcher( $responses, $batches, new WANObjectCache( [ 'cache' => $bag ] ) )
			->fetchEntitiesCached( [ 'Q140' ], 'fr' );
		// Another wiki that uses the same cache servers
		TestingAccessWrapper::newFromObject( $bag )->keyspace = 'wiki2';
		$entities = $this->getFetcher( $responses, $batches, new WANObjectCache( [ 'cache' => $bag ] ) )
			->fetchEntitiesCached( [ 'Q140' ], 'en' );

		$this->assertCount( 1, self::getRequestsOfType( $batches, 'sparql' ) );
		$this->assertCount( 3, self::getRequestsOfType( $batches, 'wbgetentities' ) );
		$this->assertSame( 85, $entities['Q140']['hierarchyDepth'] );
	}
}
