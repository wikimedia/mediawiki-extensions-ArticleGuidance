<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Rest;

use MediaWiki\Config\Config;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\WikidataInfoFetcher;
use MediaWiki\Language\Language;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\Response;

/**
 * REST handler for listing article guidance outlines.
 *
 * Serves /v1/outlines.
 *
 * The ETag is a hash of the payload, so the validator comes from the response
 * bytes. The page_touched timestamp that getLastModified() returns comes from
 * page edits instead. It does not move when a refreshLinks run rewrites
 * page_props, and it does not move when the response shape changes. It cannot
 * be the only validator.
 *
 * A breaking change to the response shape still needs a new path version. Keep
 * the old path for one release, because JS bundles cached across the deploy
 * request it and must not get a 404 (T421260).
 */
class ListOutlinesHandler extends Handler {

	private ?array $payload = null;

	public function __construct(
		private readonly OutlineService $outlineService,
		private readonly WikidataInfoFetcher $wikidataInfoFetcher,
		private readonly Config $config,
		private readonly Language $contentLanguage,
	) {
	}

	/**
	 * @return Response
	 */
	public function execute(): Response {
		$response = $this->getResponseFactory()->createJson( $this->getPayload() );
		// s-maxage applies to shared caches only. It gives a browser no
		// freshness lifetime, and the browser then computes one from
		// Last-Modified and sends no conditional request. max-age=0 and
		// must-revalidate remove that lifetime.
		$response->setHeader( 'Cache-Control', 'public, s-maxage=300, max-age=0, must-revalidate' );
		return $response;
	}

	/** @inheritDoc */
	protected function getLastModified() {
		return $this->outlineService->getLastModified();
	}

	/** @inheritDoc */
	protected function getETag(): ?string {
		// OutlineService memoizes the data per request, so this adds no query.
		// getLastModified() above already does the same fetch.
		$json = json_encode( $this->getPayload() );
		if ( $json === false ) {
			return null;
		}
		return '"' . sha1( $json ) . '"';
	}

	/**
	 * Build the response payload.
	 *
	 * execute() and getETag() both call this, so the hash covers the same data
	 * that the body contains.
	 *
	 * @return array
	 */
	private function getPayload(): array {
		$this->payload ??= [
			'outlines' => $this->outlineService->getOutlines(),
			'suggestedTypes' => $this->getSuggestedTypes(),
		];
		return $this->payload;
	}

	/**
	 * Get the suggested article types that have no outline. The client matches
	 * the subject of an article against them to measure the demand for outlines,
	 * and lists them for manual selection.
	 *
	 * The match-via and the hierarchy depth come from the same source as for an
	 * outline, so that the client uses the same matching rules for both.
	 *
	 * @return array[] Entries with 'id', 'label', 'description', 'matchVia' and 'hierarchyDepth'
	 */
	private function getSuggestedTypes(): array {
		$configuredTypes = $this->config->get( 'ArticleGuidanceSuggestedArticleTypes' );
		$idsByMatchVia = [];
		foreach ( $configuredTypes as $type ) {
			if ( $this->outlineService->getOutlineByQId( $type['id'] ) === null ) {
				// A configured matchVia overrides the inferred one, as the match-via attribute does
				$idsByMatchVia[$type['matchVia'] ?? ''][] = $type['id'];
			}
		}

		$languageCode = $this->contentLanguage->getCode();
		$typesById = [];
		foreach ( $idsByMatchVia as $matchVia => $ids ) {
			$explicitMatchVia = $matchVia === '' ? null : (string)$matchVia;
			foreach ( $this->wikidataInfoFetcher->fetchEntitiesCached( $ids, $languageCode, $explicitMatchVia )
				as $id => $entity
			) {
				$typesById[$id] = [
					'id' => $id,
					'label' => $entity['label'] ?? null,
					'description' => $entity['description'] ?? null,
					'matchVia' => $explicitMatchVia ?? $entity['matchVia'] ?? null,
					'hierarchyDepth' => $entity['hierarchyDepth'] ?? null,
				];
			}
		}

		// Keep the config order
		$suggestedTypes = [];
		foreach ( $configuredTypes as $type ) {
			if ( isset( $typesById[$type['id']] ) ) {
				$suggestedTypes[] = $typesById[$type['id']];
			}
		}
		return $suggestedTypes;
	}

	/**
	 * @return bool
	 */
	public function needsWriteAccess(): bool {
		return false;
	}

	/**
	 * @return array
	 */
	public function getParamSettings(): array {
		return [];
	}
}
