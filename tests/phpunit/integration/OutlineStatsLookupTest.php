<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineStatsLookup;
use MediaWiki\Json\FormatJson;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\OutlineStatsLookup
 * @group Database
 */
class OutlineStatsLookupTest extends MediaWikiIntegrationTestCase {

	private const START_TIME = 1767225600;
	private const DAY = 86400;
	private const DELETION_RATE_MIN_AGE_DAYS = 15;
	private const A_ID = 101;
	private const B_ID = 102;
	private const C_ID = 103;
	private const GENERIC_ID = 200;

	protected function tearDown(): void {
		ConvertibleTimestamp::setFakeTime( false );
		parent::tearDown();
	}

	/**
	 * Create a page, and tag its first revision as EditTagHandler does
	 *
	 * @param string $title
	 * @param array $params Tag params
	 * @return Title
	 */
	private function createTaggedPage( string $title, array $params ): Title {
		$pageTitle = Title::newFromText( $title );
		$revision = $this->editPage( $pageTitle, 'Article text' )->getNewRevision();
		$this->getServiceContainer()->getChangeTagsStore()->addTags(
			EditTagHandler::TAG,
			null,
			$revision->getId(),
			null,
			FormatJson::encode( $params )
		);
		return $pageTitle;
	}

	private function newLookup(): OutlineStatsLookup {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getGenericOutline' )
			->willReturn( [ 'title' => 'Generic outline', 'pageId' => self::GENERIC_ID ] );
		return new OutlineStatsLookup(
			$this->getServiceContainer()->getConnectionProvider(),
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			$outlineService,
			self::DELETION_RATE_MIN_AGE_DAYS,
			0
		);
	}

	public function testGetOutlineStats(): void {
		ConvertibleTimestamp::setFakeTime( self::START_TIME );
		$this->createTaggedPage( 'Live', [ 'outline' => 'Outline A', 'outline_id' => self::A_ID ] );
		// The outline page was moved, and the page ID stays the same
		$this->createTaggedPage( 'User:Moved', [
			'outline' => 'Outline A (moved)', 'outline_id' => self::A_ID, 'matched_qid' => 'Q5',
		] );
		$redirected = $this->createTaggedPage( 'Redirected', [ 'outline' => 'Outline A', 'outline_id' => self::A_ID ] );
		$this->editPage( $redirected, '#REDIRECT [[Live]]' );
		$deleted = $this->createTaggedPage( 'Deleted', [ 'outline' => 'Outline B', 'outline_id' => self::B_ID ] );
		$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $deleted ) );
		$this->createTaggedPage( 'No outline', [ 'matched_qid' => 'Q5' ] );
		$this->createTaggedPage( 'Default generic', [ 'outline' => OutlineService::GENERIC_ARTICLE_TYPE ] );
		$this->createTaggedPage( 'Custom generic', [
			'outline' => 'Generic outline', 'outline_id' => self::GENERIC_ID,
		] );

		ConvertibleTimestamp::setFakeTime( self::START_TIME + self::DELETION_RATE_MIN_AGE_DAYS * self::DAY );
		$this->createTaggedPage( 'Recent B', [ 'outline' => 'Outline B', 'outline_id' => self::B_ID ] );
		$this->createTaggedPage( 'Recent C', [ 'outline' => 'Outline C', 'outline_id' => self::C_ID ] );

		ConvertibleTimestamp::setFakeTime(
			self::START_TIME + ( self::DELETION_RATE_MIN_AGE_DAYS + 1 ) * self::DAY
		);

		$this->assertEquals( [
			self::A_ID => [ 'created' => 3, 'deletionRate' => 1 / 3 ],
			self::B_ID => [ 'created' => 2, 'deletionRate' => 1.0 ],
			self::C_ID => [ 'created' => 1, 'deletionRate' => null ],
			OutlineService::GENERIC_ARTICLE_TYPE => [ 'created' => 2, 'deletionRate' => 0.0 ],
		], $this->newLookup()->getOutlineStats() );
	}

	public function testGetSuggestedTypeCounts(): void {
		$this->createTaggedPage( 'City one', [
			'outline' => OutlineService::GENERIC_ARTICLE_TYPE, 'suggested_qid' => 'Q515',
		] );
		$this->createTaggedPage( 'City two', [
			'outline' => 'Generic outline', 'outline_id' => self::GENERIC_ID, 'suggested_qid' => 'Q515',
		] );
		$this->createTaggedPage( 'No type', [ 'outline' => OutlineService::GENERIC_ARTICLE_TYPE ] );
		$this->createTaggedPage( 'Film', [
			'outline' => OutlineService::GENERIC_ARTICLE_TYPE, 'suggested_qid' => 'Q11424',
		] );

		// The order of the rows depends on the database
		$counts = $this->newLookup()->getSuggestedTypeCounts();
		ksort( $counts );
		$this->assertSame( [ 'Q11424' => 1, 'Q515' => 2 ], $counts );
	}
}
