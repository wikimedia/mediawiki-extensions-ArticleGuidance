<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Maintenance;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Json\FormatJson;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\WikiMap\WikiMap;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Write the params of articleguidance tags from a file that is built offline (T444536).
 * The file gives the current params of each tag row, so that a row that changed after
 * the file was built is not overwritten.
 */
class BackfillOutlineTagParams extends Maintenance {

	private const COLUMNS = [ 'wiki_db', 'ct_id', 'old_params', 'new_params' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'ArticleGuidance' );
		$this->addDescription(
			'Write the params of articleguidance tags from a CSV file with the columns ' .
			implode( ', ', self::COLUMNS ) . '. old_params is empty for a tag without params. ' .
			'A row changes only when its current params are old_params. Rows of other wikis are skipped.'
		);
		$this->addArg( 'file', 'CSV file with the old and new params of each tag row' );
		$this->addOption( 'dry-run', 'Show the changes, but do not make them' );
		$this->setBatchSize( 100 );
	}

	public function execute(): void {
		$changes = $this->readChanges( $this->getArg( 0 ) );
		$dryRun = $this->hasOption( 'dry-run' );
		$tagId = $this->getServiceContainer()->getChangeTagDefStore()->getId( EditTagHandler::TAG );
		$changeTagsStore = $this->getServiceContainer()->getChangeTagsStore();
		$dbr = $this->getReplicaDB();

		$updatedCount = 0;
		$changedCount = 0;
		$missingCount = 0;
		foreach ( array_chunk( $changes, $this->getBatchSize(), true ) as $batch ) {
			$currentParams = [];
			$revIds = [];
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'ct_id', 'ct_params', 'ct_rev_id' ] )
				->from( 'change_tag' )
				->where( [
					'ct_id' => array_keys( $batch ),
					'ct_tag_id' => $tagId,
					$dbr->expr( 'ct_rev_id', '!=', null ),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$currentParams[(int)$row->ct_id] = $row->ct_params === null ? null : (string)$row->ct_params;
				$revIds[(int)$row->ct_id] = (int)$row->ct_rev_id;
			}

			foreach ( $batch as $tagRowId => [ $oldParams, $newParams ] ) {
				if ( !array_key_exists( $tagRowId, $currentParams ) ) {
					$missingCount++;
					continue;
				}
				if ( $currentParams[$tagRowId] !== $oldParams ) {
					$changedCount++;
					continue;
				}
				if ( $dryRun ) {
					$this->output( "Tag row $tagRowId: " . ( $oldParams ?? 'no params' ) . " -> $newParams\n" );
					$updatedCount++;
					continue;
				}
				// A revision has at most one row for each tag, so the revision ID finds this row
				if ( $changeTagsStore->updateTagParams( EditTagHandler::TAG, $newParams, revId: $revIds[$tagRowId] ) ) {
					$updatedCount++;
				}
			}
			if ( !$dryRun ) {
				$this->waitForReplication();
			}
		}

		$verb = $dryRun ? 'Would update' : 'Updated';
		$this->output( "$verb $updatedCount of " . count( $changes ) . " tag rows\n" );
		if ( $changedCount > 0 ) {
			$this->output( "Skipped $changedCount tag rows whose params are not old_params\n" );
		}
		if ( $missingCount > 0 ) {
			$this->output( "Skipped $missingCount tag rows that are not articleguidance tags of a revision\n" );
		}
	}

	/**
	 * @param string $path
	 * @return array<int,array{0:?string,1:string}> Old and new params, keyed by tag row ID,
	 *  for the current wiki
	 */
	private function readChanges( string $path ): array {
		$handle = fopen( $path, 'r' );
		if ( $handle === false ) {
			$this->fatalError( "Cannot open $path" );
		}

		$header = fgetcsv( $handle, 0, ',', '"', '' ) ?: [];
		$columnIndexes = array_flip( $header );
		$missingColumns = array_diff( self::COLUMNS, $header );
		if ( $missingColumns ) {
			$this->fatalError( 'The file has no column ' . implode( ', ', $missingColumns ) );
		}

		$wikiId = WikiMap::getCurrentWikiId();
		$changes = [];
		$lineNumber = 1;
		while ( true ) {
			$row = fgetcsv( $handle, 0, ',', '"', '' );
			if ( $row === false ) {
				break;
			}
			$lineNumber++;
			$values = [];
			foreach ( self::COLUMNS as $column ) {
				$values[$column] = (string)( $row[$columnIndexes[$column]] ?? '' );
			}
			if ( $values['wiki_db'] !== $wikiId ) {
				continue;
			}
			$tagRowId = (int)$values['ct_id'];
			if ( $tagRowId <= 0 || !is_array( FormatJson::decode( $values['new_params'], true ) ) ) {
				$this->fatalError( "Line $lineNumber: ct_id must be a row ID, and new_params a JSON object" );
			}
			$changes[$tagRowId] = [
				$values['old_params'] === '' ? null : $values['old_params'],
				$values['new_params'],
			];
		}
		fclose( $handle );
		return $changes;
	}
}

// @codeCoverageIgnoreStart
$maintClass = BackfillOutlineTagParams::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
