<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Language\Language;
use MediaWiki\Page\PageProps;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\OutlineService
 */
class OutlineServiceTest extends MediaWikiIntegrationTestCase {

	private function makeMember( int $pageId, string $titleText ): Title {
		$member = $this->createMock( Title::class );
		$member->method( 'getArticleID' )->willReturn( $pageId );
		$member->method( 'getPrefixedText' )->willReturn( $titleText );
		$member->method( 'getTouched' )->willReturn( '20260101000000' );
		return $member;
	}

	/**
	 * Build an OutlineService with injectable category members, bypassing the DB lookup.
	 *
	 * @param Title[] $members Category members
	 * @param array<int,string> $propsById articleguidance-data JSON blobs by page ID
	 */
	private function getService( array $members, array $propsById ): OutlineService {
		$pageProps = $this->createMock( PageProps::class );
		$pageProps->method( 'getProperties' )->willReturn( $propsById );

		$services = $this->getServiceContainer();
		return new class (
			$services->getTitleFactory(),
			$pageProps,
			$services->getContentLanguage(),
			$members
		) extends OutlineService {

			/** @var Title[] */
			private array $members;

			/**
			 * @param TitleFactory $titleFactory
			 * @param PageProps $pageProps
			 * @param Language $contentLanguage
			 * @param Title[] $members
			 */
			public function __construct(
				TitleFactory $titleFactory,
				PageProps $pageProps,
				Language $contentLanguage,
				array $members
			) {
				parent::__construct( $titleFactory, $pageProps, $contentLanguage );
				$this->members = $members;
			}

			/** @inheritDoc */
			protected function getCategoryMembers( Title $categoryTitle ): iterable {
				return $this->members;
			}
		};
	}

	/**
	 * @param string[] $qIds
	 * @return string articleguidance-data JSON blob
	 */
	private function makeBlob( array $qIds ): string {
		return json_encode( [
			'articleTypes' => array_map(
				static fn ( string $qId ) => [ 'id' => $qId, 'hierarchyDepth' => null, 'matchVia' => null ],
				$qIds
			),
		] );
	}

	/**
	 * Get the outlines that come from wiki pages, without the default generic
	 * outline that the service adds when the wiki has no generic outline.
	 *
	 * @param OutlineService $service
	 * @return array
	 */
	private function getWikiOutlines( OutlineService $service ): array {
		return array_values( array_filter(
			$service->getOutlines(),
			static fn ( array $outline ): bool => !( $outline['default'] ?? false )
		) );
	}

	public function testSynthesizesArticleTypesFromLegacyBlob(): void {
		// Blob persisted before multi-item support (T421260): singular fields only
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Company outline' ) ],
			[
				1 => json_encode( [
					'articleType' => 'Q4830453',
					'label' => 'Company',
					'hierarchyDepth' => 5,
				] ),
			]
		);

		$outlines = $this->getWikiOutlines( $service );

		$this->assertCount( 1, $outlines );
		$this->assertSame(
			[ [ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ] ],
			$outlines[0]['articleTypes']
		);
	}

	public function testLabelFallsBackToPrimaryQId(): void {
		// Outline blob without a stored label: the (ucfirst'd) primary Q ID is used
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Company outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => [
						[ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ],
					],
				] ),
			]
		);

		$outlines = $this->getWikiOutlines( $service );

		$this->assertCount( 1, $outlines );
		$this->assertSame( 'Q4830453', $outlines[0]['label'] );
	}

	public function testPassesThroughStoredArticleTypes(): void {
		$articleTypes = [
			[ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ],
			[ 'id' => 'Q783794', 'hierarchyDepth' => 7, 'matchVia' => null ],
		];
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Company outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => $articleTypes,
					'label' => 'Company',
				] ),
			]
		);

		$outlines = $this->getWikiOutlines( $service );

		$this->assertCount( 1, $outlines );
		$this->assertSame( $articleTypes, $outlines[0]['articleTypes'] );
	}

	public function testPassesThroughNotabilityThresholds(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Company outline' ),
				$this->makeMember( 2, 'Wikipedia:Album outline' ),
			],
			[
				1 => json_encode( [
					'articleTypes' => [ [ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ] ],
					'notabilityRisk' => [ 'sources' ],
					'notabilityThresholds' => [ 'sources' => 3 ],
				] ),
				2 => $this->makeBlob( [ 'Q482994' ] ),
			]
		);

		$outlines = $this->getWikiOutlines( $service );

		$this->assertCount( 2, $outlines );
		$this->assertSame( [ 'sources' => 3 ], $outlines[0]['notabilityThresholds'] );
		$this->assertSame( [], $outlines[1]['notabilityThresholds'] );
	}

	public function testGetOutlineByQIdMatchesAnyListedId(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Company outline' ),
				$this->makeMember( 2, 'Wikipedia:Person outline' ),
			],
			[
				1 => json_encode( [
					'articleTypes' => [
						[ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ],
						[ 'id' => 'Q783794', 'hierarchyDepth' => 7, 'matchVia' => null ],
					],
					'label' => 'Company',
				] ),
				2 => json_encode( [
					'articleTypes' => [
						[ 'id' => 'Q5', 'hierarchyDepth' => 10, 'matchVia' => null ],
					],
					'label' => 'Person',
				] ),
			]
		);

		// Primary and secondary IDs both resolve to the multi-item outline
		$byPrimary = $service->getOutlineByQId( 'Q4830453' );
		$bySecondary = $service->getOutlineByQId( 'Q783794' );
		$this->assertNotNull( $byPrimary );
		$this->assertNotNull( $bySecondary );
		$this->assertSame( 'Wikipedia:Company outline', $byPrimary['title'] );
		$this->assertSame( 'Wikipedia:Company outline', $bySecondary['title'] );

		$person = $service->getOutlineByQId( 'Q5' );
		$this->assertNotNull( $person );
		$this->assertSame( 'Wikipedia:Person outline', $person['title'] );

		$this->assertNull( $service->getOutlineByQId( 'Q999999' ) );
	}

	public function testGetOutlineByTitleFindsWikiAndDefaultOutlines(): void {
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Company outline' ) ],
			[ 1 => $this->makeBlob( [ 'Q4830453' ] ) ]
		);

		$this->assertSame(
			'Wikipedia:Company outline',
			$service->getOutlineByTitle( 'Wikipedia:Company outline' )['title']
		);
		$this->assertSame(
			'Wikipedia:Company outline',
			$service->getOutlineByTitle( 'Wikipedia:Company_outline' )['title'],
			'a title taken from a URL works'
		);
		// Unlike getOutlineByQId(), the generic outline is found too
		$this->assertTrue(
			$service->getOutlineByTitle( OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE )['default']
		);
		$this->assertNull( $service->getOutlineByTitle( 'Wikipedia:No such outline' ) );
		$this->assertNull( $service->getOutlineByTitle( '' ) );
	}

	public function testServesGenericOutlineWithNoArticleTypes(): void {
		// A generic outline has no Wikidata item (T435605), so its blob has
		// neither articleTypes nor the description and image that come with it
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:General outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => [],
					'label' => 'General guidance',
					'generic' => true,
					'instructions' => '<p>Write a lead.</p>',
				] ),
			]
		);

		$outlines = $service->getOutlines();
		$this->assertCount( 1, $outlines );
		$this->assertTrue( $outlines[0]['generic'] );
		$this->assertSame( [], $outlines[0]['articleTypes'] );
		$this->assertSame( 'General guidance', $outlines[0]['label'] );
		$this->assertSame( '<p>Write a lead.</p>', $outlines[0]['instructions'] );
	}

	public static function provideIsGenericOutline(): iterable {
		yield 'a page with a generic outline' => [
			5, json_encode( [ 'articleTypes' => [], 'generic' => true ] ), true,
		];
		yield 'a page with a regular outline' => [
			5, json_encode( [ 'articleTypes' => [ [ 'id' => 'Q5' ] ] ] ), false,
		];
		yield 'a page with no outline data' => [ 5, null, false ];
		yield 'a page with data that is not JSON' => [ 5, 'not JSON', false ];
		yield 'a page that does not exist' => [ 0, null, false ];
	}

	/**
	 * @dataProvider provideIsGenericOutline
	 */
	public function testIsGenericOutline( int $pageId, ?string $blob, bool $expected ): void {
		$service = $this->getService( [], $blob !== null ? [ $pageId => $blob ] : [] );

		$this->assertSame(
			$expected,
			$service->isGenericOutline( $this->makeMember( $pageId, 'Wikipedia:Some outline' ) )
		);
	}

	public function testDefaultOutlineIsGenericWithoutAPage(): void {
		$service = $this->getService( [], [] );
		$title = $this->getServiceContainer()->getTitleFactory()
			->newFromTextThrow( OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE );

		$this->assertTrue( $service->isGenericOutline( $title ) );
	}

	public function testGenericOutlineIsDistinctFromRegularOnes(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Company outline' ),
				$this->makeMember( 2, 'Wikipedia:General outline' ),
			],
			[
				1 => json_encode( [
					'articleTypes' => [
						[ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ],
					],
					'label' => 'Company',
				] ),
				2 => json_encode( [
					'articleTypes' => [],
					'label' => 'General guidance',
					'generic' => true,
				] ),
			]
		);

		$outlines = $service->getOutlines();
		// A regular outline is never mistaken for the generic one
		$this->assertFalse( $outlines[0]['generic'] );
		$this->assertTrue( $outlines[1]['generic'] );

		// The generic outline has no Q ID, so no Q ID lookup finds it
		$this->assertNull( $service->getOutlineByQId( OutlineService::GENERIC_ARTICLE_TYPE ) );

		// It is reachable by the dedicated lookup instead. SourceValidator uses
		// this when the client sends the sentinel as the outline Q ID.
		$generic = $service->getGenericOutline();
		$this->assertSame( 'Wikipedia:General outline', $generic['title'] );
	}

	public function testAddsDefaultGenericOutlineWhenThereIsNone(): void {
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Company outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => [
						[ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ],
					],
					'label' => 'Company',
				] ),
			]
		);

		$outlines = $service->getOutlines();
		$this->assertCount( 2, $outlines );
		$this->assertSame( 'Wikipedia:Company outline', $outlines[0]['title'] );

		// The default comes last and has the same keys as a wiki outline
		$default = $outlines[1];
		$this->assertSame(
			array_keys( $outlines[0] ),
			array_values( array_diff( array_keys( $default ), [ 'default' ] ) )
		);
		$this->assertTrue( $default['generic'] );
		$this->assertTrue( $default['default'] );
		$this->assertSame( OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE, $default['title'] );
		$this->assertSame( [], $default['articleTypes'] );
		$this->assertSame( [ 'junior', 'sources' ], $default['notabilityRisk'] );
		$this->assertSame( [], $default['notabilityThresholds'] );
		$this->assertSame( '', $default['label'] );
		$this->assertNotSame( '', trim( $default['instructions'] ) );
		$this->assertCount( 3, $default['recommendedSources']['info'] );
		$this->assertCount( 4, $default['discouragedSources']['info'] );
		// No domain lists, so only SpamBlacklist classifies a source
		$this->assertSame( [], $default['recommendedSources']['urls'] );
		$this->assertSame( [], $default['discouragedSources']['urls'] );

		$this->assertSame( $default, $service->getGenericOutline() );
		// No Q ID lookup finds it
		$this->assertNull( $service->getOutlineByQId( OutlineService::GENERIC_ARTICLE_TYPE ) );
	}

	public function testWritesDefaultGenericOutlineAsWikitext(): void {
		$wikitext = $this->getService( [], [] )->getDefaultGenericOutlineWikitext();

		$this->assertStringStartsWith(
			'<article-guidance article-type="*" notability-risk="junior sources">',
			$wikitext
		);
		$this->assertStringContainsString(
			"<instructions>\n" .
				wfMessage( 'articleguidance-default-outline-instructions' )->inContentLanguage()->plain() .
				"\n</instructions>",
			$wikitext
		);
		$this->assertStringContainsString(
			'  <info>' .
				wfMessage( 'articleguidance-default-outline-recommended-source-1' )->inContentLanguage()->plain() .
				'</info>',
			$wikitext
		);
		$this->assertSame( 7, substr_count( $wikitext, '<info>' ) );
		$this->assertStringEndsWith(
			"</article-guidance>\n\n" .
				wfMessage( 'articleguidance-default-outline-preload' )->inContentLanguage()->plain() . "\n",
			$wikitext
		);
	}

	public function testAddsDefaultGenericOutlineToAnEmptyCategory(): void {
		$service = $this->getService( [], [] );

		$outlines = $service->getOutlines();
		$this->assertCount( 1, $outlines );
		$this->assertTrue( $outlines[0]['default'] );
		$this->assertNull( $service->getLastModified() );
	}

	public function testWikiGenericOutlineReplacesTheDefault(): void {
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:General outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => [],
					'label' => 'General guidance',
					'generic' => true,
				] ),
			]
		);

		$outlines = $service->getOutlines();
		$this->assertCount( 1, $outlines );
		$this->assertArrayNotHasKey( 'default', $outlines[0] );
		$this->assertSame( 'Wikipedia:General outline', $service->getGenericOutline()['title'] );
	}

	/**
	 * A generic outline can list source domains, and they survive the page
	 * property round trip like any other outline's (T435605). SourceValidator
	 * reads exactly these keys to classify a source.
	 */
	public function testGenericOutlineCarriesSourceLists(): void {
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:General outline' ) ],
			[
				1 => json_encode( [
					'articleTypes' => [],
					'label' => 'General guidance',
					'generic' => true,
					'recommendedSources' => [
						'info' => [ 'News organisations with editorial oversight' ],
						'urls' => [ 'reuters.com' ],
					],
					'discouragedSources' => [
						'info' => [ 'Self-published material' ],
						'urls' => [ 'facebook.com' ],
					],
				] ),
			]
		);

		$generic = $service->getGenericOutline();
		$this->assertSame( [ 'reuters.com' ], $generic['recommendedSources']['urls'] );
		$this->assertSame( [ 'facebook.com' ], $generic['discouragedSources']['urls'] );
	}

	public function testOldestGenericOutlineWins(): void {
		$genericBlob = json_encode( [ 'articleTypes' => [], 'label' => 'General guidance', 'generic' => true ] );
		// Members are in sort-key order, which is not creation order
		$service = $this->getService(
			[
				$this->makeMember( 5, 'Wikipedia:General outline' ),
				$this->makeMember( 2, 'Wikipedia:Generic' ),
				$this->makeMember( 9, 'Wikipedia:Other generic' ),
			],
			[ 5 => $genericBlob, 2 => $genericBlob, 9 => $genericBlob ]
		);

		$this->assertSame( [ 'Wikipedia:Generic' ], array_column( $service->getOutlines(), 'title' ) );
		$this->assertSame( 'Wikipedia:Generic', $service->getGenericOutline()['title'] );

		$duplicates = $service->getDuplicates( 5, [ OutlineService::GENERIC_ARTICLE_TYPE ] );
		$this->assertSame(
			'Wikipedia:Generic',
			$duplicates[OutlineService::GENERIC_ARTICLE_TYPE]['owner']->getPrefixedText()
		);
		$this->assertSame(
			[ 'Wikipedia:Other generic' ],
			array_map(
				static fn ( Title $title ) => $title->getPrefixedText(),
				$duplicates[OutlineService::GENERIC_ARTICLE_TYPE]['others']
			)
		);
	}

	public function testOldestOutlineOwnsSharedQIdWhateverTheMemberOrder(): void {
		// Members are in sort-key order, which is not creation order
		$service = $this->getService(
			[
				$this->makeMember( 7, 'Wikipedia:Citrus' ),
				$this->makeMember( 3, 'Wikipedia:Fruit' ),
			],
			[ 7 => $this->makeBlob( [ 'Q3314483' ] ), 3 => $this->makeBlob( [ 'Q3314483' ] ) ]
		);

		$outlines = $this->getWikiOutlines( $service );

		$this->assertSame( [ 'Wikipedia:Fruit' ], array_column( $outlines, 'title' ) );
		$this->assertSame( 'Wikipedia:Fruit', $service->getOutlineByQId( 'Q3314483' )['title'] );
	}

	public function testPartialOverlapKeepsOnlyOwnedQIds(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Company' ),
				$this->makeMember( 2, 'Wikipedia:Research group' ),
			],
			[
				1 => $this->makeBlob( [ 'Q1', 'Q2' ] ),
				2 => $this->makeBlob( [ 'Q2', 'Q3' ] ),
			]
		);

		$outlines = $service->getOutlines();

		$this->assertSame( [ 'Q1', 'Q2' ], array_column( $outlines[0]['articleTypes'], 'id' ) );
		$this->assertSame( [ 'Q3' ], array_column( $outlines[1]['articleTypes'], 'id' ) );
		$this->assertSame( 'Wikipedia:Company', $service->getOutlineByQId( 'Q2' )['title'] );
	}

	public function testGetDuplicatesForOwner(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Person' ),
				$this->makeMember( 2, 'Wikipedia:People' ),
				$this->makeMember( 3, 'Wikipedia:Human' ),
				$this->makeMember( 4, 'Wikipedia:Company' ),
			],
			[
				1 => $this->makeBlob( [ 'Q5' ] ),
				2 => $this->makeBlob( [ 'Q5' ] ),
				3 => $this->makeBlob( [ 'Q5' ] ),
				4 => $this->makeBlob( [ 'Q4830453' ] ),
			]
		);

		$duplicates = $service->getDuplicates( 1, [ 'Q5' ] );

		$this->assertSame( [ 'Q5' ], array_keys( $duplicates ) );
		$this->assertNull( $duplicates['Q5']['owner'] );
		$this->assertSame(
			[ 'Wikipedia:People', 'Wikipedia:Human' ],
			array_map( static fn ( Title $title ) => $title->getPrefixedText(), $duplicates['Q5']['others'] )
		);
		$this->assertSame( [], $service->getDuplicates( 4, [ 'Q4830453' ] ) );
	}

	public function testGetDuplicatesForShadowedOutline(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Person' ),
				$this->makeMember( 2, 'Wikipedia:People' ),
				$this->makeMember( 3, 'Wikipedia:Human' ),
			],
			[
				1 => $this->makeBlob( [ 'Q5' ] ),
				2 => $this->makeBlob( [ 'Q5' ] ),
				3 => $this->makeBlob( [ 'Q5', 'Q215627' ] ),
			]
		);

		$duplicates = $service->getDuplicates( 3, [ 'Q5', 'Q215627' ] );

		$this->assertSame( [ 'Q5' ], array_keys( $duplicates ) );
		$this->assertSame( 'Wikipedia:Person', $duplicates['Q5']['owner']->getPrefixedText() );
		$this->assertSame(
			[ 'Wikipedia:People' ],
			array_map( static fn ( Title $title ) => $title->getPrefixedText(), $duplicates['Q5']['others'] )
		);
	}

	public function testGetDuplicatesUsesTheGivenQIdsForTheViewedPage(): void {
		// Page 9 is new: it is not a category member yet, and its stored
		// QIDs are not in page_props yet
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Person' ),
				$this->makeMember( 12, 'Wikipedia:Human' ),
			],
			[
				1 => $this->makeBlob( [ 'Q5' ] ),
				12 => $this->makeBlob( [ 'Q215627' ] ),
			]
		);

		$duplicates = $service->getDuplicates( 9, [ 'Q5', 'Q215627' ] );

		$this->assertSame( 'Wikipedia:Person', $duplicates['Q5']['owner']->getPrefixedText() );
		$this->assertNull( $duplicates['Q215627']['owner'] );
		$this->assertSame(
			[ 'Wikipedia:Human' ],
			array_map( static fn ( Title $title ) => $title->getPrefixedText(), $duplicates['Q215627']['others'] )
		);
	}

	public function testDescriptionAndImageComeFromFirstOwnedItem(): void {
		$entry = static fn ( string $qId ) => [
			'id' => $qId,
			'hierarchyDepth' => null,
			'matchVia' => null,
			'itemLabel' => "label $qId",
			'itemDescription' => "Description $qId",
			'itemImage' => "https://example.org/$qId.jpg",
		];
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Business' ),
				$this->makeMember( 2, 'Wikipedia:Research group' ),
			],
			[
				1 => json_encode( [
					'articleTypes' => [ $entry( 'Q2' ) ],
					'description' => 'Description Q2',
					'image' => 'https://example.org/Q2.jpg',
				] ),
				2 => json_encode( [
					'articleTypes' => [ $entry( 'Q2' ), $entry( 'Q3' ) ],
					'description' => 'Description Q2',
					'image' => 'https://example.org/Q2.jpg',
				] ),
			]
		);

		$outlines = $service->getOutlines();

		$this->assertSame( 'Description Q2', $outlines[0]['description'] );
		$this->assertSame( 'Description Q3', $outlines[1]['description'] );
		$this->assertSame( 'https://example.org/Q3.jpg', $outlines[1]['thumbnail'] );
		// The item fields are for the page notice, not for the client
		$this->assertSame(
			[ [ 'id' => 'Q3', 'hierarchyDepth' => null, 'matchVia' => null ] ],
			$outlines[1]['articleTypes']
		);
	}

	public function testOlderBlobDropsDescriptionAndImageOfShadowedPrimaryItem(): void {
		// Blobs saved before the item fields: only the primary item's description and image
		$makeBlob = static fn ( array $qIds ) => json_encode( [
			'articleType' => $qIds[0],
			'articleTypes' => array_map(
				static fn ( string $qId ) => [ 'id' => $qId, 'hierarchyDepth' => null, 'matchVia' => null ],
				$qIds
			),
			'description' => "Description $qIds[0]",
			'image' => "https://example.org/$qIds[0].jpg",
		] );
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Wikipedia:Business' ),
				$this->makeMember( 2, 'Wikipedia:Research group' ),
			],
			[ 1 => $makeBlob( [ 'Q2' ] ), 2 => $makeBlob( [ 'Q2', 'Q3' ] ) ]
		);

		$outlines = $service->getOutlines();

		$this->assertSame( 'Description Q2', $outlines[0]['description'] );
		$this->assertSame( 'https://example.org/Q2.jpg', $outlines[0]['thumbnail'] );
		$this->assertSame( '', $outlines[1]['description'] );
		$this->assertNull( $outlines[1]['thumbnail'] );
	}

	public function testPagePrefixIsParentOfMostOutlines(): void {
		$service = $this->getService(
			[
				$this->makeMember( 1, 'Projet:Aide/Entreprise' ),
				$this->makeMember( 2, 'Projet:Guide/Film' ),
				$this->makeMember( 3, 'Projet:Guide/Livre' ),
			],
			[
				1 => $this->makeBlob( [ 'Q4830453' ] ),
				2 => $this->makeBlob( [ 'Q11424' ] ),
				3 => $this->makeBlob( [ 'Q7725634' ] ),
			]
		);

		$this->assertSame( 'Projet:Guide', $service->getPagePrefix() );
	}

	public function testPagePrefixTieGoesToOldestOutline(): void {
		// Members are in sort-key order, which is not creation order
		$service = $this->getService(
			[
				$this->makeMember( 7, 'Projet:Aide/Entreprise' ),
				$this->makeMember( 3, 'Projet:Guide/Film' ),
			],
			[ 7 => $this->makeBlob( [ 'Q4830453' ] ), 3 => $this->makeBlob( [ 'Q11424' ] ) ]
		);

		$this->assertSame( 'Projet:Guide', $service->getPagePrefix() );
	}

	public function testPagePrefixIsParentOfDeepestLevel(): void {
		$service = $this->getService(
			[ $this->makeMember( 1, 'Wikipedia:Guide/Outlines/Company' ) ],
			[ 1 => $this->makeBlob( [ 'Q4830453' ] ) ]
		);

		$this->assertSame( 'Wikipedia:Guide/Outlines', $service->getPagePrefix() );
	}

	public static function provideDefaultPagePrefix(): iterable {
		yield 'no outlines' => [ [], [] ];
		yield 'no outline is a subpage' => [
			[ [ 1, 'Wikipedia:Company outline' ] ],
			[ 1 => [ 'Q4830453' ] ],
		];
		yield 'subpage without outline data' => [
			[ [ 1, 'Wikipedia:Guide/Company' ] ],
			[],
		];
	}

	/**
	 * @dataProvider provideDefaultPagePrefix
	 */
	public function testDefaultPagePrefixIsMessageInProjectNamespace( array $members, array $qIdsById ): void {
		$service = $this->getService(
			array_map( fn ( array $member ) => $this->makeMember( ...$member ), $members ),
			array_map( fn ( array $qIds ) => $this->makeBlob( $qIds ), $qIdsById )
		);

		$this->assertSame(
			Title::makeTitle( NS_PROJECT, 'Article guidance' )->getPrefixedText(),
			$service->getPagePrefix()
		);
	}
}
