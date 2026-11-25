<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Maintenance\BackfillOutlineTagParams;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\WikiMap\WikiMap;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Maintenance\BackfillOutlineTagParams
 * @group Database
 */
class BackfillOutlineTagParamsTest extends MaintenanceBaseTestCase {

	protected function getMaintenanceClass(): string {
		return BackfillOutlineTagParams::class;
	}

	/**
	 * Create a page, and tag its first revision
	 *
	 * @param string $title
	 * @param string|null $tagParams
	 * @return array{pageId:int,revId:int}
	 */
	private function createTaggedPage( string $title, ?string $tagParams = null ): array {
		$revision = $this->editPage( $title, 'Article text' )->getNewRevision();
		$this->getServiceContainer()->getChangeTagsStore()->addTags(
			EditTagHandler::TAG,
			null,
			$revision->getId(),
			null,
			$tagParams
		);
		return [ 'pageId' => $revision->getPageId(), 'revId' => $revision->getId() ];
	}

	private function getTagParams( int $revId ): ?string {
		return $this->getServiceContainer()->getChangeTagsStore()->getTagsWithData(
			$this->getDb(),
			null,
			$revId
		)[EditTagHandler::TAG];
	}

	public function testExecute(): void {
		$live = $this->createTaggedPage( 'Live' );
		// Before 2026-04-01, later revisions also got the tag
		$laterRevision = $this->editPage( 'Live', 'More text' )->getNewRevision();
		$this->getServiceContainer()->getChangeTagsStore()
			->addTags( EditTagHandler::TAG, null, $laterRevision->getId() );
		$deleted = $this->createTaggedPage( 'Deleted' );
		$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()->newFromID( $deleted['pageId'] ) );
		$withParams = $this->createTaggedPage( 'With params', '{"outline":"Outline C"}' );

		$wikiId = WikiMap::getCurrentWikiId();
		$file = $this->getNewTempFile();
		file_put_contents( $file, implode( "\n", [
			'wiki_db,page_id,outline,matched_qid',
			"$wikiId,{$live['pageId']},\"Outline A, with a comma\",Q5",
			"$wikiId,{$deleted['pageId']},Outline B,",
			"$wikiId,{$withParams['pageId']},Outline D,Q5",
		] ) . "\n" );

		$this->maintenance->loadWithArgv( [ $file ] );
		$this->maintenance->execute();

		$this->assertSame(
			'{"outline":"Outline A, with a comma","matched_qid":"Q5"}',
			$this->getTagParams( $live['revId'] )
		);
		$this->assertSame( '{"outline":"Outline B"}', $this->getTagParams( $deleted['revId'] ) );
		$this->assertSame( '{"outline":"Outline C"}', $this->getTagParams( $withParams['revId'] ) );
		$this->expectOutputString( "Updated the tag params of 2 of 3 pages\n" );
	}
}
