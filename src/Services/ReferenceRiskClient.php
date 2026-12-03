<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Json\FormatJson;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Client for the LiftWing reference-risk model, in single domain mode.
 *
 * @see https://meta.wikimedia.org/wiki/Machine_learning_models/Production/Language-agnostic_reference_risk
 */
class ReferenceRiskClient {

	private const UNKNOWN = [ 'isRisky' => false, 'survivalRatio' => null ];

	public function __construct(
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly WANObjectCache $cache,
		private readonly LoggerInterface $logger,
		private readonly string $baseUrl,
		private readonly ?string $hostHeader,
		private readonly string $userAgent,
		private readonly string $languageCode,
	) {
	}

	/**
	 * What the model knows about a domain on this wiki.
	 *
	 * - isRisky: the perennial sources list deprecates or blocks the domain.
	 * - survivalRatio: the share of references to the domain that stay in articles,
	 *   from 0 to 1. Null when the model has no data for the domain.
	 *
	 * @param string $domain
	 * @return array{isRisky: bool, survivalRatio: float|null} Nothing is known when the
	 *   model is not available
	 */
	public function getDomainRisk( string $domain ): array {
		return $this->cache->getWithSetCallback(
			// v2: the survival ratio was added
			$this->cache->makeKey( 'articleguidance', 'referencerisk', 'v2', $this->languageCode, $domain ),
			WANObjectCache::TTL_DAY,
			function ( $oldValue, &$ttl ) use ( $domain ) {
				$result = $this->fetchDomain( $domain );
				if ( $result === null ) {
					// Keep the failure for a short time, so that an outage or an unsupported
					// wiki does not send a request and wait for each source.
					$ttl = WANObjectCache::TTL_MINUTE * 5;
					return self::UNKNOWN;
				}
				return $result;
			}
		);
	}

	/**
	 * @param string $domain
	 * @return array|null Null on failure
	 */
	private function fetchDomain( string $domain ): ?array {
		$url = rtrim( $this->baseUrl, '/' ) . '/reference-risk:predict';
		$request = $this->httpRequestFactory->create( $url, [
			'method' => 'POST',
			'postData' => FormatJson::encode( [
				'domain' => $domain,
				'lang' => $this->languageCode,
			] ),
			// The user waits for this request in the sources step.
			'timeout' => 2,
		], __METHOD__ );
		$request->setHeader( 'Content-Type', 'application/json' );
		$request->setHeader( 'User-Agent', $this->userAgent );
		if ( $this->hostHeader ) {
			$request->setHeader( 'Host', $this->hostHeader );
		}

		$status = $request->execute();
		$data = FormatJson::decode( $request->getContent() ?? '', true );
		if ( !$status->isOK() || !is_array( $data ) || !array_key_exists( 'domain_metadata', $data ) ) {
			$this->logger->warning( 'Reference risk request failed', [
				'domain' => $domain,
				'lang' => $this->languageCode,
				'status' => $request->getStatus(),
			] );
			return null;
		}

		// The metadata is null when the model has no data for the domain.
		$metadata = $data['domain_metadata'];
		if ( !is_array( $metadata ) ) {
			return self::UNKNOWN;
		}
		$survivalRatio = $metadata['survival_ratio'] ?? null;
		return [
			'isRisky' => ( $metadata['is_risky'] ?? false ) === true,
			'survivalRatio' => is_int( $survivalRatio ) || is_float( $survivalRatio ) ? (float)$survivalRatio : null,
		];
	}
}
