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
	 * @param string $tag
	 * @return int Tag row ID (ct_id)
	 */
	private function createTaggedPage( string $title, ?string $tagParams, string $tag = EditTagHandler::TAG ): int {
		$revId = $this->editPage( $title, 'Article text' )->getNewRevision()->getId();
		$this->getServiceContainer()->getChangeTagsStore()->addTags( $tag, null, $revId, null, $tagParams );
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'ct_id' )
			->from( 'change_tag' )
			->where( [ 'ct_rev_id' => $revId ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function getTagParams( int $tagRowId ): ?string {
		$params = $this->getDb()->newSelectQueryBuilder()
			->select( 'ct_params' )
			->from( 'change_tag' )
			->where( [ 'ct_id' => $tagRowId ] )
			->caller( __METHOD__ )
			->fetchField();
		return $params === null ? null : (string)$params;
	}

	/**
	 * @param array[] $rows Values of wiki_db, ct_id, old_params and new_params
	 * @return string Path of the CSV file
	 */
	private function writeFile( array $rows ): string {
		$file = $this->getNewTempFile();
		$handle = fopen( $file, 'w' );
		foreach ( [ [ 'wiki_db', 'ct_id', 'old_params', 'new_params' ], ...$rows ] as $row ) {
			fputcsv( $handle, $row, ',', '"', '' );
		}
		fclose( $handle );
		return $file;
	}

	public function testExecute(): void {
		$withoutParams = $this->createTaggedPage( 'Without params', null );
		$titleOnly = $this->createTaggedPage( 'Title only', '{"outline":"Outline A"}' );
		$changed = $this->createTaggedPage( 'Changed', '{"outline":"*"}' );
		$otherTag = $this->createTaggedPage( 'Other tag', null, 'other-tag' );

		$wikiId = WikiMap::getCurrentWikiId();
		$this->maintenance->loadWithArgv( [ $this->writeFile( [
			[ $wikiId, $withoutParams, '', '{"outline":"*"}' ],
			[ $wikiId, $titleOnly, '{"outline":"Outline A"}', '{"outline":"Outline A","outline_id":12}' ],
			// The params changed after the file was built
			[ $wikiId, $changed, '', '{"outline":"Outline B"}' ],
			[ $wikiId, $otherTag, '', '{"outline":"*"}' ],
			[ 'otherwiki', $titleOnly, '', '{"outline":"Outline C"}' ],
		] ) ] );
		$this->maintenance->execute();

		$this->assertSame( '{"outline":"*"}', $this->getTagParams( $withoutParams ) );
		$this->assertSame( '{"outline":"Outline A","outline_id":12}', $this->getTagParams( $titleOnly ) );
		$this->assertSame( '{"outline":"*"}', $this->getTagParams( $changed ) );
		$this->assertNull( $this->getTagParams( $otherTag ) );
		$this->expectOutputString(
			"Updated 2 of 4 tag rows\n" .
			"Skipped 1 tag rows whose params are not old_params\n" .
			"Skipped 1 tag rows that are not articleguidance tags of a revision\n"
		);
	}

	public function testDryRun(): void {
		$withoutParams = $this->createTaggedPage( 'Without params', null );

		$wikiId = WikiMap::getCurrentWikiId();
		$this->maintenance->loadWithArgv( [
			'--dry-run',
			$this->writeFile( [ [ $wikiId, $withoutParams, '', '{"outline":"*"}' ] ] ),
		] );
		$this->maintenance->execute();

		$this->assertNull( $this->getTagParams( $withoutParams ) );
		$this->expectOutputString(
			"Tag row $withoutParams: no params -> {\"outline\":\"*\"}\n" .
			"Would update 1 of 1 tag rows\n"
		);
	}
}
