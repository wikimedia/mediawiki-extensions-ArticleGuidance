<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Maintenance;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Json\FormatJson;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\IResultWrapper;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Add the outline to the params of the articleguidance tag on articles that were
 * created before EditTagHandler wrote tag params (T444536).
 */
class BackfillOutlineTagParams extends Maintenance {

	private const COLUMNS = [ 'wiki_db', 'page_id', 'outline', 'matched_qid' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'ArticleGuidance' );
		$this->addDescription(
			'Add the outline to the params of the articleguidance tag on the first revision of articles. ' .
			'Only tags without params change. The CSV file has the columns ' . implode( ', ', self::COLUMNS ) .
			'. Rows of other wikis are skipped.'
		);
		$this->addArg( 'file', 'CSV file with the outline of each article' );
		$this->addOption( 'dry-run', 'Show the changes, but do not make them' );
		$this->setBatchSize( 100 );
	}

	public function execute(): void {
		$tagParamsByPage = $this->readTagParams( $this->getArg( 0 ) );
		$dryRun = $this->hasOption( 'dry-run' );
		$changeTagsStore = $this->getServiceContainer()->getChangeTagsStore();
		$dbr = $this->getReplicaDB();

		$lastTagRowId = 0;
		$updatedCount = 0;
		do {
			$rows = $this->fetchTagRowsWithoutParams( $dbr, $lastTagRowId );
			foreach ( $rows as $row ) {
				$lastTagRowId = (int)$row->ct_id;
				$revId = (int)$row->ct_rev_id;
				$pageId = (int)( $row->rev_page ?? $row->ar_page_id );
				$tagParams = $tagParamsByPage[$pageId] ?? null;
				if ( $tagParams === null ) {
					continue;
				}
				if ( $dryRun ) {
					$this->output( "Page $pageId, revision $revId: $tagParams\n" );
					$updatedCount++;
				} elseif ( $changeTagsStore->updateTagParams( EditTagHandler::TAG, $tagParams, revId: $revId ) ) {
					$updatedCount++;
				}
			}
			if ( !$dryRun ) {
				$this->waitForReplication();
			}
		} while ( $rows->numRows() === $this->getBatchSize() );

		$verb = $dryRun ? 'Would update' : 'Updated';
		$this->output( "$verb the tag params of $updatedCount of " . count( $tagParamsByPage ) . " pages\n" );
	}

	/**
	 * Fetch the tags without params on the first revision of existing and deleted pages.
	 * Before 2026-04-01, later revisions also got the tag. The query starts from the tag,
	 * because archive has no index on the page ID.
	 *
	 * @param IReadableDatabase $dbr
	 * @param int $afterTagRowId Fetch the rows after this ct_id
	 * @return IResultWrapper
	 */
	private function fetchTagRowsWithoutParams( IReadableDatabase $dbr, int $afterTagRowId ): IResultWrapper {
		return $dbr->newSelectQueryBuilder()
			->select( [ 'ct_id', 'ct_rev_id', 'rev_page', 'ar_page_id' ] )
			->from( 'change_tag_def' )
			->join( 'change_tag', null, 'ct_tag_id = ctd_id' )
			->leftJoin( 'revision', null, 'rev_id = ct_rev_id' )
			->leftJoin( 'archive', null, 'ar_rev_id = ct_rev_id' )
			->where( [
				'ctd_name' => EditTagHandler::TAG,
				'ct_params' => null,
				$dbr->expr( 'ct_rev_id', '!=', null ),
				$dbr->expr( 'rev_parent_id', '=', 0 )->or( 'ar_parent_id', '=', 0 ),
				$dbr->expr( 'ct_id', '>', $afterTagRowId ),
			] )
			->orderBy( 'ct_id' )
			->limit( $this->getBatchSize() )
			->caller( __METHOD__ )
			->fetchResultSet();
	}

	/**
	 * @param string $path
	 * @return array<int,string> Tag params as JSON, keyed by page ID, for the current wiki
	 */
	private function readTagParams( string $path ): array {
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
		$tagParamsByPage = [];
		while ( true ) {
			$row = fgetcsv( $handle, 0, ',', '"', '' );
			if ( $row === false ) {
				break;
			}
			$values = [];
			foreach ( self::COLUMNS as $column ) {
				$values[$column] = (string)( $row[$columnIndexes[$column]] ?? '' );
			}
			$pageId = (int)$values['page_id'];
			if ( $values['wiki_db'] !== $wikiId || $pageId <= 0 || $values['outline'] === '' ) {
				continue;
			}
			// Same format as EditTagHandler
			$tagParamsByPage[$pageId] = FormatJson::encode(
				array_filter( [ 'outline' => $values['outline'], 'matched_qid' => $values['matched_qid'] ] ),
				false,
				FormatJson::UTF8_OK
			);
		}
		fclose( $handle );
		return $tagParamsByPage;
	}
}

// @codeCoverageIgnoreStart
$maintClass = BackfillOutlineTagParams::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
