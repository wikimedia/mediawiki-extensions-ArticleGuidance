<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use InvalidArgumentException;
use MediaWiki\Extension\SpamBlacklist\SpamBlacklist;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;

/**
 * Service for validating article sources.
 */
class SourceValidator {

	/**
	 * Below this survival ratio, a source is refused for junior editors, and others are
	 * warned. Below WARN_BELOW, all editors are warned (T440961).
	 */
	private const BLOCK_JUNIOR_BELOW = 0.16;
	private const WARN_BELOW = 0.5;

	public function __construct(
		private readonly ?SpamBlacklist $spamBlacklist,
		private readonly UserFactory $userFactory,
		private readonly OutlineService $outlineService,
		private readonly UrlAsciiEncoder $urlAsciiEncoder,
		private readonly UserEditTracker $userEditTracker,
		private readonly int $juniorEditorThreshold,
		private readonly ?ReferenceRiskClient $referenceRiskClient = null,
	) {
	}

	/**
	 * Validate a URL and return a result array with domain, classification, and title.
	 *
	 * The classification is 'spam', 'recommended', 'discouraged', 'risky' (refused, as
	 * the reference-risk model rates the website low), 'rarely-accepted' (added with a
	 * warning, for the same reason), or 'neutral'. The model can refuse a source for a
	 * junior editor and only warn others, so the result depends on the user. Without a
	 * user, the rules for junior editors apply.
	 *
	 * @param string $url
	 * @param string|null $outlineQId Q-ID of the selected outline, for domain classification
	 * @param UserIdentity|null $user The user who adds the source
	 * @return array{domain: string, classification: string, title: string|null}
	 * @throws InvalidArgumentException if the URL is not valid
	 */
	public function validate(
		string $url,
		?string $outlineQId = null,
		?UserIdentity $user = null
	): array {
		if ( str_starts_with( $url, '//' ) ) {
			// Protocol-relative, as citation templates allow
			$url = 'https:' . $url;
		} elseif ( !str_contains( $url, '://' ) ) {
			$url = 'https://' . $url;
		}
		if ( !filter_var( $this->urlAsciiEncoder->encode( $url ), FILTER_VALIDATE_URL ) ) {
			throw new InvalidArgumentException( 'Invalid URL' );
		}

		// A fully qualified host ends in a dot ("example.com."), which browsers
		// resolve to the same site, so it must match the same list entries
		$host = rtrim( parse_url( $url, PHP_URL_HOST ) ?? '', '.' );
		$domain = strtolower( preg_replace( '/^www\./i', '', $host ) );

		if ( $this->spamBlacklist !== null ) {
			$matches = $this->spamBlacklist->filter(
				[ $url ], null, $this->userFactory->newAnonymous(), true
			);
			if ( $matches !== false ) {
				return [
					'domain' => $domain,
					'classification' => 'spam',
					'title' => null,
				];
			}
		}

		$classification = $this->classifyDomain( $domain, $outlineQId );
		// The outline source lists take precedence over the reference-risk model.
		if ( $classification === 'neutral' ) {
			$classification = $this->classifyByReferenceRisk( $domain, $user );
		}
		return [
			'domain' => $domain,
			'classification' => $classification,
			'title' => $this->titleFromPath( $url ),
		];
	}

	/**
	 * Classify a domain that the outline does not list, from what the reference-risk
	 * model knows about it.
	 *
	 * The model is asked about the domain and each parent domain. The perennial sources
	 * list names parent domains, so a subdomain such as "m.example.com" must match an
	 * entry for "example.com".
	 *
	 * Only the survival ratio of the domain itself counts. The ratio of a parent domain
	 * can be different: "books.google.com" is higher than "google.com". And a parent
	 * domain can be a public suffix such as "co.uk", which is not a website.
	 *
	 * @return string 'risky', 'rarely-accepted', or 'neutral'
	 */
	private function classifyByReferenceRisk( string $domain, ?UserIdentity $user ): string {
		if ( $this->referenceRiskClient === null ) {
			return 'neutral';
		}
		$survivalRatio = null;
		$labels = explode( '.', $domain );
		while ( count( $labels ) > 1 ) {
			$name = implode( '.', $labels );
			$risk = $this->referenceRiskClient->getDomainRisk( $name );
			if ( $risk['isRisky'] ) {
				return 'risky';
			}
			if ( $name === $domain ) {
				$survivalRatio = $risk['survivalRatio'];
			}
			array_shift( $labels );
		}

		// The model has no data for most websites. They are added with no warning.
		if ( $survivalRatio === null || $survivalRatio >= self::WARN_BELOW ) {
			return 'neutral';
		}
		if ( $survivalRatio < self::BLOCK_JUNIOR_BELOW && $this->isJuniorEditor( $user ) ) {
			return 'risky';
		}
		return 'rarely-accepted';
	}

	/**
	 * Whether the user is a junior editor: logged out, or with fewer edits than
	 * ArticleGuidanceJuniorEditorThreshold.
	 */
	private function isJuniorEditor( ?UserIdentity $user ): bool {
		if ( $user === null || !$user->isRegistered() ) {
			return true;
		}
		return ( $this->userEditTracker->getUserEditCount( $user ) ?? 0 ) < $this->juniorEditorThreshold;
	}

	/**
	 * Derive a human-readable title from the last path segment of a URL.
	 * e.g. "/posts/my-article-slug" → "My article slug"
	 *
	 * @param string $url
	 * @return string|null
	 */
	private function titleFromPath( string $url ): ?string {
		$path = parse_url( $url, PHP_URL_PATH ) ?? '';
		$slug = basename( $path );
		if ( $slug === '' ) {
			return null;
		}
		return ucfirst( str_replace( [ '-', '_' ], ' ', $slug ) );
	}

	/**
	 * @param string $domain
	 * @param string|null $outlineQId Q ID of the selected outline,
	 *   OutlineService::GENERIC_ARTICLE_TYPE for the generic outline, or null
	 *   when the session has no outline
	 * @return string 'recommended', 'discouraged', or 'neutral'
	 */
	private function classifyDomain( string $domain, ?string $outlineQId ): string {
		if ( $outlineQId === null ) {
			return 'neutral';
		}
		// The generic outline has no Q ID, so it is addressed by sentinel. Its
		// source lists apply to every subject that no other outline matches.
		$outline = $outlineQId === OutlineService::GENERIC_ARTICLE_TYPE
			? $this->outlineService->getGenericOutline()
			: $this->outlineService->getOutlineByQId( $outlineQId );
		if ( $outline === null ) {
			return 'neutral';
		}
		$recommendedUrls = $outline['recommendedSources']['urls'] ?? [];
		$discouragedUrls = $outline['discouragedSources']['urls'] ?? [];
		if ( $this->domainMatches( $domain, $recommendedUrls ) ) {
			return 'recommended';
		}
		if ( $this->domainMatches( $domain, $discouragedUrls ) ) {
			return 'discouraged';
		}
		return 'neutral';
	}

	/**
	 * @param string $domain
	 * @param string[] $allowedDomains
	 * @return bool
	 */
	private function domainMatches( string $domain, array $allowedDomains ): bool {
		foreach ( $allowedDomains as $allowed ) {
			if ( $domain === $allowed || str_ends_with( $domain, '.' . $allowed ) ) {
				return true;
			}
		}
		return false;
	}
}
