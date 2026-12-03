<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Unit;

use InvalidArgumentException;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\ReferenceRiskClient;
use MediaWiki\Extension\ArticleGuidance\Services\SourceValidator;
use MediaWiki\Extension\ArticleGuidance\Services\UrlAsciiEncoder;
use MediaWiki\Extension\SpamBlacklist\SpamBlacklist;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\SourceValidator
 */
class SourceValidatorTest extends MediaWikiUnitTestCase {

	private const JUNIOR_EDITOR_THRESHOLD = 100;
	private const OUTLINE_TITLE = 'Article guidance/Actor';
	private const OUTLINE_QID = 'Q33999';

	private const GENERIC_OUTLINE = [
		'title' => 'Wikipedia:Article guidance/General guidance',
		'label' => 'General guidance',
		'generic' => true,
		'articleTypes' => [],
		'recommendedSources' => [
			'info' => [ 'News organisations with editorial oversight' ],
			'urls' => [ 'reuters.com' ],
		],
		'discouragedSources' => [
			'info' => [ 'Self-published material' ],
			'urls' => [ 'facebook.com' ],
		],
	];

	private const COMPANY_OUTLINE = [
		'title' => 'Wikipedia:Article guidance/Company',
		'label' => 'Company',
		'generic' => false,
		'articleTypes' => [ [ 'id' => 'Q4830453', 'hierarchyDepth' => 5, 'matchVia' => null ] ],
		'recommendedSources' => [ 'info' => [], 'urls' => [ 'ft.com' ] ],
		'discouragedSources' => [ 'info' => [], 'urls' => [ 'prnewswire.com' ] ],
	];

	/**
	 * An edit tracker that knows the edit counts of the users in provideEditors()
	 */
	private function getEditTracker(): UserEditTracker {
		$editTracker = $this->createMock( UserEditTracker::class );
		$editTracker->method( 'getUserEditCount' )->willReturnCallback(
			static fn ( $user ) => [ 'Junior' => 99, 'Experienced' => 100 ][ $user->getName() ] ?? null
		);
		return $editTracker;
	}

	/**
	 * Build a validator over a wiki that has the given outlines.
	 *
	 * @param array $genericOutline What getGenericOutline() returns
	 * @param array|null $qIdOutline What getOutlineByQId() returns
	 * @param ReferenceRiskClient|null $referenceRiskClient
	 * @return SourceValidator
	 */
	private function getValidator(
		array $genericOutline,
		?array $qIdOutline = null,
		?ReferenceRiskClient $referenceRiskClient = null
	): SourceValidator {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getGenericOutline' )->willReturn( $genericOutline );
		$outlineService->method( 'getOutlineByQId' )->willReturn( $qIdOutline );

		$encoder = $this->createMock( UrlAsciiEncoder::class );
		$encoder->method( 'encode' )->willReturnArgument( 0 );
		$encoder->method( 'encodeHost' )->willReturnArgument( 0 );

		return new SourceValidator(
			null,
			$this->createMock( UserFactory::class ),
			$outlineService,
			$encoder,
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD,
			$referenceRiskClient
		);
	}

	/**
	 * A wiki can list source domains on its generic guidance outline, and those
	 * lists classify sources for every subject that no other outline matches
	 * (T435605). The generic outline has no Q ID, so the client addresses it by
	 * the GENERIC_ARTICLE_TYPE sentinel instead.
	 */
	public function testGenericOutlineSourceListsApply(): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE );

		$recommended = $validator->validate(
			'https://reuters.com/world/article',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'recommended', $recommended['classification'] );

		$discouraged = $validator->validate(
			'https://facebook.com/some-page',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'discouraged', $discouraged['classification'] );

		$neutral = $validator->validate(
			'https://example.org/page',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'neutral', $neutral['classification'] );
	}

	/**
	 * Subdomains of a listed domain are covered, as they are for a regular
	 * outline.
	 */
	public function testGenericOutlineSourceListsCoverSubdomains(): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE );

		$result = $validator->validate(
			'https://uk.reuters.com/business',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'recommended', $result['classification'] );
	}

	/**
	 * The sentinel is not a Q ID, so it must never reach the Q ID lookup.
	 */
	public function testSentinelDoesNotUseTheQIdLookup(): void {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getGenericOutline' )->willReturn( self::GENERIC_OUTLINE );
		$outlineService->expects( $this->never() )->method( 'getOutlineByQId' );

		$encoder = $this->createMock( UrlAsciiEncoder::class );
		$encoder->method( 'encode' )->willReturnArgument( 0 );
		$encoder->method( 'encodeHost' )->willReturnArgument( 0 );

		$validator = new SourceValidator(
			null,
			$this->createMock( UserFactory::class ),
			$outlineService,
			$encoder,
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD
		);

		$result = $validator->validate(
			'https://reuters.com/world',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'recommended', $result['classification'] );
	}

	/**
	 * A wiki with no generic outline gets the default one (T437432). It has
	 * no domain lists, so the sentinel classifies no source.
	 */
	public function testSentinelIsNeutralForTheDefaultGenericOutline(): void {
		$validator = $this->getValidator( [
			'title' => OutlineService::DEFAULT_GENERIC_OUTLINE_TITLE,
			'generic' => true,
			'default' => true,
			'articleTypes' => [],
			'recommendedSources' => [ 'info' => [ 'News organisations' ], 'urls' => [] ],
			'discouragedSources' => [ 'info' => [ 'Blogs' ], 'urls' => [] ],
		] );

		$result = $validator->validate(
			'https://reuters.com/world',
			OutlineService::GENERIC_ARTICLE_TYPE
		);
		$this->assertSame( 'neutral', $result['classification'] );
	}

	/**
	 * A regular outline still resolves through the Q ID lookup.
	 */
	public function testRegularOutlineStillResolvesByQId(): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE, self::COMPANY_OUTLINE );

		$recommended = $validator->validate( 'https://ft.com/content/x', 'Q4830453' );
		$this->assertSame( 'recommended', $recommended['classification'] );

		$discouraged = $validator->validate( 'https://prnewswire.com/pr/x', 'Q4830453' );
		$this->assertSame( 'discouraged', $discouraged['classification'] );
	}

	/**
	 * A session with no outline selected passes null, which must not pick up
	 * the generic outline's lists.
	 */
	public function testNullOutlineDoesNotUseTheGenericLists(): void {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->expects( $this->never() )->method( 'getGenericOutline' );
		$outlineService->expects( $this->never() )->method( 'getOutlineByQId' );

		$encoder = $this->createMock( UrlAsciiEncoder::class );
		$encoder->method( 'encode' )->willReturnArgument( 0 );
		$encoder->method( 'encodeHost' )->willReturnArgument( 0 );

		$validator = new SourceValidator(
			null,
			$this->createMock( UserFactory::class ),
			$outlineService,
			$encoder,
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD
		);

		$result = $validator->validate( 'https://facebook.com/some-page', null );
		$this->assertSame( 'neutral', $result['classification'] );
	}

	/**
	 * @param array<string,array> $risks What the model knows, by domain
	 * @return ReferenceRiskClient
	 */
	private function getReferenceRiskClient( array $risks ): ReferenceRiskClient {
		$referenceRiskClient = $this->createMock( ReferenceRiskClient::class );
		$referenceRiskClient->method( 'getDomainRisk' )->willReturnCallback(
			static fn ( string $domain ) => ( $risks[ $domain ] ?? [] ) +
				[ 'isRisky' => false, 'survivalRatio' => null ]
		);
		return $referenceRiskClient;
	}

	public static function provideEditors(): array {
		return [
			'logged out' => [ UserIdentityValue::newAnonymous( '127.0.0.1' ), true ],
			'junior editor' => [ new UserIdentityValue( 1, 'Junior' ), true ],
			'experienced editor' => [ new UserIdentityValue( 2, 'Experienced' ), false ],
			'no user' => [ null, true ],
		];
	}

	public static function provideReferenceRisk(): iterable {
		$cases = [
			'marked as risky' => [ [ 'isRisky' => true, 'survivalRatio' => 0.9 ], 'risky', 'risky' ],
			'no data' => [ [], 'neutral', 'neutral' ],
			'survival ratio 0.08' => [ [ 'survivalRatio' => 0.08 ], 'risky', 'rarely-accepted' ],
			'survival ratio 0.15' => [ [ 'survivalRatio' => 0.15 ], 'risky', 'rarely-accepted' ],
			'survival ratio 0.16' => [ [ 'survivalRatio' => 0.16 ], 'rarely-accepted', 'rarely-accepted' ],
			'survival ratio 0.49' => [ [ 'survivalRatio' => 0.49 ], 'rarely-accepted', 'rarely-accepted' ],
			'survival ratio 0.5' => [ [ 'survivalRatio' => 0.5 ], 'neutral', 'neutral' ],
		];
		foreach ( $cases as $case => [ $risk, $forJunior, $forExperienced ] ) {
			foreach ( self::provideEditors() as $editor => [ $user, $isJunior ] ) {
				yield "$case, $editor" => [ $risk, $user, $isJunior ? $forJunior : $forExperienced ];
			}
		}
	}

	/**
	 * The model classifies a domain that the outline does not list. A low survival
	 * ratio refuses the source for a junior editor, and only warns others (T440961).
	 *
	 * @dataProvider provideReferenceRisk
	 */
	public function testReferenceRiskClassifiesNeutralSources(
		array $risk, ?UserIdentityValue $user, string $expected
	): void {
		$validator = $this->getValidator(
			self::GENERIC_OUTLINE, null, $this->getReferenceRiskClient( [ 'example.org' => $risk ] )
		);

		$result = $validator->validate( 'https://www.example.org/page', null, $user );
		$this->assertSame( $expected, $result['classification'] );
	}

	public function testReferenceRiskClassifiesSubdomainOfRiskyDomain(): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE, null, $this->getReferenceRiskClient( [
			'unreliable.example' => [ 'isRisky' => true ],
		] ) );

		$result = $validator->validate( 'https://m.unreliable.example/news/article', null );
		$this->assertSame( 'risky', $result['classification'] );
		$this->assertSame( 'm.unreliable.example', $result['domain'] );
	}

	public static function provideDomainLevels(): array {
		// Survival ratios of the model for English Wikipedia. The ratio of google.com is
		// 0.6, and here it is low, so that it would cause a warning.
		$model = [
			'books.google.com' => [ 'survivalRatio' => 0.89 ],
			'google.com' => [ 'survivalRatio' => 0.3 ],
			'telegraph.co.uk' => [ 'survivalRatio' => 0.86 ],
			'co.uk' => [ 'survivalRatio' => 0.03 ],
		];
		return [
			'the ratio of the subdomain counts, not the low ratio of the parent domain' => [
				$model,
				'https://books.google.com/books?id=1',
				'neutral',
			],
			'a low ratio of the subdomain counts' => [
				[ 'news.example.org' => [ 'survivalRatio' => 0.3 ], 'example.org' => [ 'survivalRatio' => 0.9 ] ],
				'https://news.example.org/article',
				'rarely-accepted',
			],
			'a subdomain with no data is added, also when the parent domain is low' => [
				$model,
				'https://maps.google.com/place',
				'neutral',
			],
			'a known website is not affected by a public suffix' => [
				$model,
				'https://www.telegraph.co.uk/news/article',
				'neutral',
			],
			'an unknown website is not affected by a public suffix' => [
				$model,
				'https://smallpaper.co.uk/article',
				'neutral',
			],
		];
	}

	/**
	 * Only the survival ratio of the domain itself counts, not the ratio of a parent
	 * domain.
	 *
	 * @dataProvider provideDomainLevels
	 */
	public function testOnlyTheSurvivalRatioOfTheDomainCounts(
		array $risks, string $url, string $expected
	): void {
		$validator = $this->getValidator(
			self::GENERIC_OUTLINE, null, $this->getReferenceRiskClient( $risks )
		);

		$result = $validator->validate( $url, null, new UserIdentityValue( 2, 'Experienced' ) );
		$this->assertSame( $expected, $result['classification'] );
	}

	public function testRiskyParentDomainCountsOverAGoodSubdomain(): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE, null, $this->getReferenceRiskClient( [
			'truth.junknews.example' => [ 'survivalRatio' => 0.9 ],
			'junknews.example' => [ 'isRisky' => true ],
		] ) );

		$result = $validator->validate(
			'https://truth.junknews.example/article', null, new UserIdentityValue( 2, 'Experienced' )
		);
		$this->assertSame( 'risky', $result['classification'] );
	}

	public static function provideOutlineSourceLists(): array {
		return [
			'recommended' => [ 'https://reuters.com/world/article', 'recommended' ],
			'discouraged' => [ 'https://facebook.com/some-page', 'discouraged' ],
		];
	}

	/**
	 * The outline source lists take precedence over the model.
	 *
	 * @dataProvider provideOutlineSourceLists
	 */
	public function testOutlineSourceListsTakePrecedenceOverReferenceRisk( string $url, string $expected ): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE, null, $this->getReferenceRiskClient( [
			'reuters.com' => [ 'isRisky' => true ],
			'facebook.com' => [ 'survivalRatio' => 0.01 ],
		] ) );

		$result = $validator->validate( $url, OutlineService::GENERIC_ARTICLE_TYPE );
		$this->assertSame( $expected, $result['classification'] );
	}

	public static function provideEquivalentHosts(): array {
		return [
			'trailing dot' => [ 'https://facebook.com./some-page', 'facebook.com' ],
			'trailing dot, www and upper case' => [ 'https://WWW.FACEBOOK.COM./some-page', 'facebook.com' ],
			'subdomain with trailing dot' => [ 'https://m.facebook.com./some-page', 'm.facebook.com' ],
			'protocol-relative' => [ '//facebook.com/some-page', 'facebook.com' ],
			'protocol-relative with trailing dot' => [ '//www.facebook.com./some-page', 'facebook.com' ],
			'no scheme with trailing dot' => [ 'facebook.com./some-page', 'facebook.com' ],
		];
	}

	/**
	 * Other spellings of a listed host reach the same site and get the same
	 * classification (T439785).
	 *
	 * @dataProvider provideEquivalentHosts
	 */
	public function testEquivalentHostSpellingsMatchTheLists( string $url, string $expectedDomain ): void {
		$validator = $this->getValidator( self::GENERIC_OUTLINE );

		$result = $validator->validate( $url, OutlineService::GENERIC_ARTICLE_TYPE );
		$this->assertSame( 'discouraged', $result['classification'] );
		$this->assertSame( $expectedDomain, $result['domain'] );
	}

	public function testSpamTakesPrecedenceOverReferenceRisk(): void {
		if ( !class_exists( SpamBlacklist::class ) ) {
			$this->markTestSkipped( 'SpamBlacklist is not installed' );
		}

		$referenceRiskClient = $this->getReferenceRiskClient( [ 'spam.example' => [ 'isRisky' => true ] ] );

		$spamBlacklist = $this->createMock( SpamBlacklist::class );
		$spamBlacklist->method( 'filter' )->willReturn( [ 'spam.example' ] );

		$encoder = $this->createMock( UrlAsciiEncoder::class );
		$encoder->method( 'encode' )->willReturnArgument( 0 );

		$validator = new SourceValidator(
			$spamBlacklist,
			$this->createMock( UserFactory::class ),
			$this->createMock( OutlineService::class ),
			$encoder,
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD,
			$referenceRiskClient
		);

		$result = $validator->validate( 'https://spam.example/page', null );
		$this->assertSame( 'spam', $result['classification'] );
	}

	/**
	 * VisualEditor checks the spam blacklist before it asks Article Guidance, so classify()
	 * does not check it again.
	 */
	public function testClassifyDoesNotCheckTheSpamBlacklist(): void {
		if ( !class_exists( SpamBlacklist::class ) ) {
			$this->markTestSkipped( 'SpamBlacklist is not installed' );
		}
		$spamBlacklist = $this->createMock( SpamBlacklist::class );
		$spamBlacklist->expects( $this->never() )->method( 'filter' );
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlineByTitle' )->willReturn( [
			'title' => self::OUTLINE_TITLE,
			'recommendedSources' => [ 'urls' => [ 'variety.com' ] ],
			'discouragedSources' => [ 'urls' => [ 'imdb.com' ] ],
		] );
		$validator = new SourceValidator(
			$spamBlacklist,
			$this->createMock( UserFactory::class ),
			$outlineService,
			new UrlAsciiEncoder(),
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD
		);

		$this->assertSame( 'discouraged', $validator->classify( 'https://www.imdb.com/x', null, self::OUTLINE_TITLE ) );
		$this->assertSame( 'recommended', $validator->classify( 'variety.com/x', null, self::OUTLINE_TITLE ),
			'a URL without a scheme is classified too' );
		$this->assertSame( 'neutral', $validator->classify( 'https://example.org', null, self::OUTLINE_TITLE ) );

		$this->expectException( InvalidArgumentException::class );
		$validator->classify( 'not a url', null, self::OUTLINE_TITLE );
	}

	/**
	 * A validator whose only outline is the one below. SpamBlacklist is left out: it is
	 * an optional dependency and every case here is about domain classification.
	 *
	 * @param string[] $recommended
	 * @param string[] $discouraged
	 */
	private function newValidator(
		array $recommended = [],
		array $discouraged = []
	): SourceValidator {
		$outline = [
			'title' => self::OUTLINE_TITLE,
			'articleTypes' => [ [ 'id' => self::OUTLINE_QID ] ],
			'recommendedSources' => [ 'urls' => $recommended ],
			'discouragedSources' => [ 'urls' => $discouraged ],
		];

		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlines' )->willReturn( [ $outline ] );
		$outlineService->method( 'getOutlineByTitle' )
			->willReturnCallback(
				static fn ( string $title ) => strtr( trim( $title ), '_', ' ' ) === self::OUTLINE_TITLE
					? $outline
					: null
			);
		$outlineService->method( 'getOutlineByQId' )
			->willReturnCallback(
				static fn ( string $qId ) => $qId === self::OUTLINE_QID ? $outline : null
			);

		return new SourceValidator(
			null,
			$this->createMock( UserFactory::class ),
			$outlineService,
			new UrlAsciiEncoder(),
			$this->getEditTracker(),
			self::JUNIOR_EDITOR_THRESHOLD
		);
	}

	private function classify( string $url, array $discouraged ): string {
		return $this->newValidator( [], $discouraged )->classify( $url, null, self::OUTLINE_TITLE );
	}

	/**
	 * @dataProvider provideDomainMatching
	 */
	public function testDomainMatching( string $url, array $discouraged, string $expected ) {
		$this->assertSame( $expected, $this->classify( $url, $discouraged ) );
	}

	public static function provideDomainMatching(): array {
		return [
			'exact domain match' => [
				'https://imdb.com/name/nm1', [ 'imdb.com' ], 'discouraged',
			],
			'subdomain matches the listed domain' => [
				'https://www2.imdb.com/name/nm1', [ 'imdb.com' ], 'discouraged',
			],
			'deep subdomain matches' => [
				'https://a.b.imdb.com/x', [ 'imdb.com' ], 'discouraged',
			],
			'leading www. is stripped from the URL host' => [
				'https://www.imdb.com/name/nm1', [ 'imdb.com' ], 'discouraged',
			],
			'leading www. is stripped from the list entry' => [
				'https://imdb.com/name/nm1', [ 'www.imdb.com' ], 'discouraged',
			],
			'a domain ending in the listed one is not a match' => [
				'https://notimdb.com/x', [ 'imdb.com' ], 'neutral',
			],
			'a domain merely containing the listed one is not a match' => [
				'https://imdb.com.evil.test/x', [ 'imdb.com' ], 'neutral',
			],
			'unlisted domain is neutral' => [
				'https://example.org/x', [ 'imdb.com' ], 'neutral',
			],
			'uppercase in the URL host' => [
				'https://IMDb.COM/x', [ 'imdb.com' ], 'discouraged',
			],
			'uppercase in the list entry' => [
				'https://imdb.com/x', [ 'IMDb.com' ], 'discouraged',
			],
			'uppercase and www. together in the list entry' => [
				'https://twitter.com/x', [ 'WWW.Twitter.com' ], 'discouraged',
			],
			'whitespace around the list entry' => [
				'https://imdb.com/x', [ '  imdb.com  ' ], 'discouraged',
			],
			'empty list entries are skipped' => [
				'https://imdb.com/x', [ '', '   ', 'imdb.com' ], 'discouraged',
			],
			'unicode host against a unicode list entry' => [
				'https://bücher.example/x', [ 'bücher.example' ], 'discouraged',
			],
			'unicode host against a punycode list entry' => [
				'https://bücher.example/x', [ 'xn--bcher-kva.example' ], 'discouraged',
			],
			'punycode host against a unicode list entry' => [
				'https://xn--bcher-kva.example/x', [ 'bücher.example' ], 'discouraged',
			],
			'subdomain of a unicode entry' => [
				'https://shop.bücher.example/x', [ 'bücher.example' ], 'discouraged',
			],
		];
	}

	public function testRecommendedBeatsDiscouraged() {
		$this->assertSame( 'recommended', $this->newValidator( [ 'imdb.com' ], [ 'imdb.com' ] )
			->classify( 'https://imdb.com/x', null, self::OUTLINE_TITLE ) );
	}

	public function testNoOutlineIsNeutral() {
		$result = $this->newValidator( [], [ 'imdb.com' ] )->validate( 'https://imdb.com/x' );
		$this->assertSame( 'neutral', $result['classification'] );
	}

	public function testUnknownOutlineIsNeutral() {
		$this->assertSame( 'neutral', $this->newValidator( [], [ 'imdb.com' ] )
			->classify( 'https://imdb.com/x', null, 'Article guidance/Nope' ) );
	}

	public function testOutlineIsIdentifiedByQId() {
		$result = $this->newValidator( [], [ 'imdb.com' ] )
			->validate( 'https://imdb.com/x', self::OUTLINE_QID );
		$this->assertSame( 'discouraged', $result['classification'] );
	}

	public function testOutlineTitleAcceptsUnderscores() {
		$this->assertSame( 'discouraged', $this->newValidator( [], [ 'imdb.com' ] )
			->classify( 'https://imdb.com/x', null, 'Article_guidance/Actor' ) );
	}

	public function testReturnedDomainStaysInUnicodeForDisplay() {
		// The UI shows this string back to the editor, so it must not become punycode.
		$result = $this->newValidator( [], [ 'xn--bcher-kva.example' ] )
			->validate( 'https://www.bücher.example/x', self::OUTLINE_QID );
		$this->assertSame( 'bücher.example', $result['domain'] );
		$this->assertSame( 'discouraged', $result['classification'] );
	}

	public function testSchemeIsOptional() {
		$result = $this->newValidator( [], [ 'imdb.com' ] )
			->validate( 'imdb.com/name/nm1', self::OUTLINE_QID );
		$this->assertSame( 'imdb.com', $result['domain'] );
		$this->assertSame( 'discouraged', $result['classification'] );
	}

	public function testTitleIsDerivedFromTheLastPathSegment() {
		$result = $this->newValidator()->validate( 'https://example.org/posts/my-article-slug' );
		$this->assertSame( 'My article slug', $result['title'] );
	}

	public function testTitleIsNullWithoutAPath() {
		$result = $this->newValidator()->validate( 'https://example.org' );
		$this->assertNull( $result['title'] );
	}

	public function testInvalidUrlThrows() {
		$this->expectException( InvalidArgumentException::class );
		$this->newValidator()->validate( 'not a url' );
	}
}
