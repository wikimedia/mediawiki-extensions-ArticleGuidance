<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Json\FormatJson;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\DBQueryTimeoutError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Usage statistics of each outline and of each suggested article type, from the
 * tag params that EditTagHandler stores on the first revision of each article
 * created with Article Guidance.
 */
class OutlineStatsLookup {

	/**
	 * @param IConnectionProvider $connectionProvider
	 * @param WANObjectCache $cache
	 * @param OutlineService $outlineService
	 * @param int $deletionRateMinAgeDays Minimum age in days of the articles that the deletion rate counts
	 * @param int $maxExecutionTime Maximum time of the stats query, in milliseconds, or 0 for no limit
	 */
	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly WANObjectCache $cache,
		private readonly OutlineService $outlineService,
		private readonly int $deletionRateMinAgeDays,
		private readonly int $maxExecutionTime,
	) {
	}

	/**
	 * @return int Minimum age in days of the articles that the deletion rate counts
	 */
	public function getDeletionRateMinAgeDays(): int {
		return $this->deletionRateMinAgeDays;
	}

	/**
	 * @return array<int|string,array{created:int,deletionRate:?float}> Keyed by outline page
	 *  ID, or by OutlineService::GENERIC_ARTICLE_TYPE for the generic outline and the default
	 *  generic guidance together. created is the number of articles created with the outline.
	 *  deletionRate is the share of its articles older than getDeletionRateMinAgeDays() days
	 *  that are deleted or are redirects, in any namespace. It is null when the outline
	 *  has no article that old.
	 */
	public function getOutlineStats(): array {
		$counts = $this->getCounts()['outlines'];

		// The generic outline can change after the cache is filled, so the merge happens here
		$genericPageId = $this->outlineService->getGenericOutline()['pageId'] ?? null;
		if ( $genericPageId !== null && isset( $counts[$genericPageId] ) ) {
			$counts[OutlineService::GENERIC_ARTICLE_TYPE] = self::addCounts(
				$counts[OutlineService::GENERIC_ARTICLE_TYPE] ?? null,
				$counts[$genericPageId]
			);
			unset( $counts[$genericPageId] );
		}
		return array_map( self::toStats( ... ), $counts );
	}

	/**
	 * Number of articles that used the generic guidance, by the suggested article
	 * type with no outline that their subject matched. It shows the demand for
	 * these outlines.
	 *
	 * @return array<string,int> Keyed by suggested type Q ID
	 */
	public function getSuggestedTypeCounts(): array {
		return $this->getCounts()['suggestedTypes'];
	}

	/**
	 * @return array{outlines:array<int|string,array>,suggestedTypes:array<string,int>}
	 */
	private function getCounts(): array {
		return $this->cache->getWithSetCallback(
			// A change of the minimum age gives new counts at once
			$this->cache->makeKey( 'articleguidance', 'outlinestats', 'v2', $this->deletionRateMinAgeDays ),
			WANObjectCache::TTL_HOUR,
			function ( $oldValue, &$ttl ) {
				try {
					return $this->fetchCounts();
				} catch ( DBQueryTimeoutError ) {
					// The page shows no stats. Try again soon, but not on each request.
					$ttl = WANObjectCache::TTL_MINUTE * 5;
					return [ 'outlines' => [], 'suggestedTypes' => [] ];
				}
			},
			[
				// The page reads the counts two times
				'pcTTL' => WANObjectCache::TTL_PROC_LONG,
				// When the value expires, one request runs the query and the others use the old value
				'lockTSE' => 30,
			]
		);
	}

	/**
	 * @param array{created:int,mature:int,deleted:int} $count
	 * @return array{created:int,deletionRate:?float}
	 */
	private static function toStats( array $count ): array {
		return [
			'created' => $count['created'],
			'deletionRate' => $count['mature'] > 0 ? (float)( $count['deleted'] / $count['mature'] ) : null,
		];
	}

	/**
	 * @return array{outlines:array<int|string,array>,suggestedTypes:array<string,int>} Counts
	 *  keyed by outline page ID, or by OutlineService::GENERIC_ARTICLE_TYPE for the default
	 *  generic guidance, and article counts keyed by suggested type Q ID
	 */
	private function fetchCounts(): array {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$cutoff = $dbr->timestamp( ConvertibleTimestamp::time() - $this->deletionRateMinAgeDays * 86400 );
		$isMature = $dbr->expr( 'rev_timestamp', '<', $cutoff )->or( 'ar_timestamp', '<', $cutoff );
		// A deleted article has no revision row, and so no page row
		$isDeleted = $dbr->expr( 'rev_id', '=', null )->or( 'page_is_redirect', '=', 1 );

		// The outline is inside the JSON params, which SQL cannot read on all the
		// supported databases. The rows are grouped by params, and then by outline below.
		$rows = $dbr->newSelectQueryBuilder()
			->select( [
				'ct_params',
				'created' => 'COUNT(*)',
				'mature' => $this->sumIf( $dbr, [ $isMature ] ),
				'deleted' => $this->sumIf( $dbr, [ $isMature, $isDeleted ] ),
			] )
			->from( 'change_tag_def' )
			->join( 'change_tag', null, 'ct_tag_id = ctd_id' )
			->leftJoin( 'revision', null, 'rev_id = ct_rev_id' )
			->leftJoin( 'page', null, 'page_id = rev_page' )
			->leftJoin( 'archive', null, [ 'ar_rev_id = ct_rev_id', 'rev_id' => null ] )
			->where( [
				'ctd_name' => EditTagHandler::TAG,
				$dbr->expr( 'ct_params', '!=', null ),
				$dbr->expr( 'rev_id', '!=', null )->or( 'ar_rev_id', '!=', null ),
			] )
			->groupBy( 'ct_params' )
			->setMaxExecutionTime( $this->maxExecutionTime )
			->caller( __METHOD__ )
			->fetchResultSet();

		$outlineCounts = [];
		$suggestedTypeCounts = [];
		foreach ( $rows as $row ) {
			$count = [
				'created' => (int)$row->created,
				'mature' => (int)$row->mature,
				'deleted' => (int)$row->deleted,
			];
			$params = FormatJson::decode( (string)$row->ct_params, true );
			if ( !is_array( $params ) ) {
				continue;
			}
			// The default outline has no page. The page ID of an outline stays the same
			// when the page is moved.
			$outlineKey = null;
			if ( ( $params['outline'] ?? null ) === OutlineService::GENERIC_ARTICLE_TYPE ) {
				$outlineKey = OutlineService::GENERIC_ARTICLE_TYPE;
			} elseif ( is_int( $params['outline_id'] ?? null ) ) {
				$outlineKey = $params['outline_id'];
			}
			if ( $outlineKey !== null ) {
				$outlineCounts[$outlineKey] = self::addCounts( $outlineCounts[$outlineKey] ?? null, $count );
			}
			$suggestedQId = $params['suggested_qid'] ?? null;
			if ( is_string( $suggestedQId ) ) {
				$suggestedTypeCounts[$suggestedQId] = ( $suggestedTypeCounts[$suggestedQId] ?? 0 ) + $count['created'];
			}
		}
		return [ 'outlines' => $outlineCounts, 'suggestedTypes' => $suggestedTypeCounts ];
	}

	/**
	 * @param IReadableDatabase $dbr
	 * @param array $conds Conditions, joined with AND
	 * @return string SQL that counts the rows that match the conditions
	 */
	private function sumIf( IReadableDatabase $dbr, array $conds ): string {
		return 'SUM(' . $dbr->conditional( $conds, '1', '0' ) . ')';
	}

	/**
	 * @param array{created:int,mature:int,deleted:int}|null $sum
	 * @param array{created:int,mature:int,deleted:int} $count
	 * @return array{created:int,mature:int,deleted:int}
	 */
	private static function addCounts( ?array $sum, array $count ): array {
		return [
			'created' => ( $sum['created'] ?? 0 ) + $count['created'],
			'mature' => ( $sum['mature'] ?? 0 ) + $count['mature'],
			'deleted' => ( $sum['deleted'] ?? 0 ) + $count['deleted'],
		];
	}
}
