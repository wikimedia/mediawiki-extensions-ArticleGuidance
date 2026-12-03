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
		$url = $this->toFullUrl( $url );
		// The Unicode form is what gets returned and shown to the user; matching happens
		// against the punycode form as well, so an IDN domain is found whichever way the
		// outline happens to spell it.
		$domain = $this->normaliseHost( parse_url( $url, PHP_URL_HOST ) ?? '' );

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

		return [
			'domain' => $domain,
			'classification' => $this->classifyHost( $domain, $outlineQId, null, $user ),
			'title' => $this->titleFromPath( $url ),
		];
	}

	/**
	 * Classify a URL as validate() does, but without the check against the spam
	 * blacklist. For a caller that has already done that check.
	 *
	 * The outline is identified by its page title, not by an article-type Q-ID: the title
	 * identifies an outline uniquely, while several outlines can claim the same article
	 * type. A title that identifies no outline gives no outline classification.
	 *
	 * @param string $url
	 * @param UserIdentity|null $user The user who adds the source
	 * @param string $outlineTitle Page title of the selected outline
	 * @return string 'recommended', 'discouraged', 'risky', 'rarely-accepted', or 'neutral'
	 * @throws InvalidArgumentException if the URL is not valid
	 */
	public function classify( string $url, ?UserIdentity $user, string $outlineTitle ): string {
		$host = parse_url( $this->toFullUrl( $url ), PHP_URL_HOST ) ?? '';
		return $this->classifyHost( $this->normaliseHost( $host ), null, $outlineTitle, $user );
	}

	/**
	 * @param string $url A URL, or a URL without a scheme, as people type it
	 * @return string The URL with a scheme
	 * @throws InvalidArgumentException if the URL is not valid
	 */
	private function toFullUrl( string $url ): string {
		if ( str_starts_with( $url, '//' ) ) {
			// Protocol-relative, as citation templates allow
			$url = 'https:' . $url;
		} elseif ( !str_contains( $url, '://' ) ) {
			$url = 'https://' . $url;
		}
		if ( !filter_var( $this->urlAsciiEncoder->encode( $url ), FILTER_VALIDATE_URL ) ) {
			throw new InvalidArgumentException( 'Invalid URL' );
		}
		return $url;
	}

	private function classifyHost(
		string $domain,
		?string $outlineQId,
		?string $outlineTitle,
		?UserIdentity $user
	): string {
		$classification = $this->classifyDomain( $domain, $outlineQId, $outlineTitle );
		// The outline source lists take precedence over the reference-risk model.
		if ( $classification === 'neutral' ) {
			$classification = $this->classifyByReferenceRisk( $domain, $user );
		}
		return $classification;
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
	 * Reduce a hostname to the form used for comparison: trimmed, lowercased, and with
	 * any leading "www." removed. Applied to both sides of every comparison, because
	 * outline <source> entries are stored exactly as an editor typed them.
	 *
	 * A fully qualified host ends in a dot ("example.com."), which browsers resolve to
	 * the same site, so the trailing dot is removed too.
	 */
	private function normaliseHost( string $host ): string {
		return preg_replace( '/^www\./', '', rtrim( strtolower( trim( $host ) ), '.' ) );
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
	 * @param string|null $outlineTitle Page title of the selected outline
	 * @return string 'recommended', 'discouraged', or 'neutral'
	 */
	private function classifyDomain(
		string $domain,
		?string $outlineQId,
		?string $outlineTitle
	): string {
		// A supplied title is authoritative: if it resolves to nothing, treat the outline
		// as unknown rather than falling back to the Q-ID. Falling back would classify
		// against whichever outline happens to claim that article type, which can wrongly
		// block a legitimate source — worse than letting an unclassified one through.
		if ( $outlineTitle !== null ) {
			$outline = $this->outlineService->getOutlineByTitle( $outlineTitle );
		} elseif ( $outlineQId !== null ) {
			// The generic outline has no Q ID, so it is addressed by sentinel. Its
			// source lists apply to every subject that no other outline matches.
			$outline = $outlineQId === OutlineService::GENERIC_ARTICLE_TYPE
				? $this->outlineService->getGenericOutline()
				: $this->outlineService->getOutlineByQId( $outlineQId );
		} else {
			return 'neutral';
		}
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
	 * Whether a domain is in a list, matching the domain itself or any subdomain of it.
	 *
	 * Both sides are normalised on every comparison rather than at extraction time,
	 * because outline <source> entries already sit in page_props exactly as they were
	 * authored — normalising here fixes existing wikis without a reparse.
	 *
	 * @param string $domain
	 * @param string[] $allowedDomains
	 */
	private function domainMatches( string $domain, array $allowedDomains ): bool {
		$asciiDomain = $this->urlAsciiEncoder->encodeHost( $domain );
		foreach ( $allowedDomains as $allowed ) {
			$allowed = $this->normaliseHost( $allowed );
			if ( $allowed === '' ) {
				continue;
			}
			$candidates = [ [ $domain, $allowed ] ];
			$asciiAllowed = $this->urlAsciiEncoder->encodeHost( $allowed );
			if ( $asciiDomain !== $domain || $asciiAllowed !== $allowed ) {
				$candidates[] = [ $asciiDomain, $asciiAllowed ];
			}
			foreach ( $candidates as [ $host, $entry ] ) {
				if ( $host === $entry || str_ends_with( $host, '.' . $entry ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
