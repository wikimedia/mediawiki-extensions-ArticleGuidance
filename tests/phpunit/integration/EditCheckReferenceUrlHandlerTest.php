<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditCheckReferenceUrlHandler;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Services\EditSessionOutlineLookup;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\SourceValidator;
use MediaWiki\Message\Message;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Request\FauxRequest;
use MediaWiki\User\UserIdentity;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Hooks\EditCheckReferenceUrlHandler
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\EditSessionOutlineLookup
 */
class EditCheckReferenceUrlHandlerTest extends MediaWikiIntegrationTestCase {

	private const PAGE = 'Some new article';
	private const URL = 'https://www.imdb.com/name/nm1';
	private const OUTLINE_TITLE = 'Wikipedia:Article guidance/Actor';

	private const GENERIC_OUTLINE_TITLE = 'Wikipedia:Article guidance/Any article';

	private const OUTLINE = [
		'title' => self::OUTLINE_TITLE,
		'label' => 'Actor',
		'generic' => false,
		'recommendedSources' => [ 'info' => [ 'Major <i>newspapers</i>' ], 'urls' => [ 'variety.com' ] ],
		'discouragedSources' => [ 'info' => [ 'User-generated databases' ], 'urls' => [ 'imdb.com' ] ],
	];

	protected function setUp(): void {
		parent::setUp();
		// The handler implements VisualEditor's hook interface
		$this->markTestSkippedIfExtensionNotLoaded( 'VisualEditor' );
		RequestContext::getMain()->setRequest( new FauxRequest() );
		$this->setUserLang( 'qqx' );
	}

	private function rememberOutline( string $outlineTitle = self::OUTLINE_TITLE ): void {
		RequestContext::getMain()->getRequest()->getSession()->set(
			EditTagHandler::SESSION_EDITING,
			[ self::PAGE => [ 'item' => null, 'outline' => $outlineTitle, 'matchedQid' => null ] ]
		);
	}

	private function getHandler(
		// What the validator returns, or throws
		string|InvalidArgumentException $classification = 'discouraged',
		?array $outline = self::OUTLINE,
		bool $enabled = true
	): EditCheckReferenceUrlHandler {
		$validator = $this->createMock( SourceValidator::class );
		// VisualEditor has already checked the spam blacklist, so the handler does not
		$validator->expects( $this->never() )->method( 'validate' );
		if ( $classification instanceof InvalidArgumentException ) {
			$validator->method( 'classify' )->willThrowException( $classification );
		} else {
			$validator->method( 'classify' )
				// The rules depend on the editor
				->with( self::URL, $this->isInstanceOf( UserIdentity::class ), $outline['title'] ?? '' )
				->willReturn( $classification );
		}
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlineByTitle' )->willReturnCallback(
			static fn ( string $title ) => $outline !== null && $outline['title'] === $title ? $outline : null
		);
		$outlineService->method( 'getGenericOutline' )->willReturn(
			[ 'title' => self::GENERIC_OUTLINE_TITLE, 'label' => '', 'generic' => true ] + self::OUTLINE
		);

		return new EditCheckReferenceUrlHandler(
			$validator,
			new EditSessionOutlineLookup(
				$outlineService,
				new FeatureState( new HashConfig( [ 'ArticleGuidanceEnabled' => $enabled ] ) ),
				$this->getServiceContainer()->getTitleFormatter()
			)
		);
	}

	/**
	 * @return array[] The verdicts after the hook has run
	 */
	private function check(
		EditCheckReferenceUrlHandler $handler,
		?string $source = 'citation',
		string $pageDBkey = 'Some_new_article'
	): array {
		$verdicts = [];
		$handler->onVisualEditorEditCheckReferenceUrl(
			self::URL,
			PageReferenceValue::localReference( NS_MAIN, $pageDBkey ),
			$source,
			RequestContext::getMain(),
			$verdicts
		);
		return $verdicts;
	}

	public static function provideBlocked(): array {
		return [
			'source the outline discourages' => [ 'discouraged' ],
			'website the reference-risk model refuses' => [ 'risky' ],
		];
	}

	/**
	 * @dataProvider provideBlocked
	 */
	public function testSourceIsBlockedWithReason( string $classification ): void {
		$this->rememberOutline();

		// The page arrives as a DB key; the session is keyed by prefixed text
		[ $verdict ] = $this->check( $this->getHandler( $classification ) );

		$this->assertSame( 'blocked', $verdict['result'] );
		$this->assertSame( 'articleguidance-editcheck-not-accepted', $verdict['message']->getKey() );
		$this->assertSame( [], $verdict['message']->getParams() );
		$this->assertSame( 'articleguidance', $verdict['handler'], 'the client finds its verdicts by this name' );
		$this->assertSame( 'articleguidance-editcheck-reason-link', $verdict['link']->getKey() );
	}

	public function testRarelyAcceptedSourceIsDiscouragedWithReason(): void {
		$this->rememberOutline();

		[ $verdict ] = $this->check( $this->getHandler( 'rarely-accepted' ) );

		$this->assertSame( 'discouraged', $verdict['result'], 'the citation can still be inserted' );
		$this->assertSame( 'articleguidance-editcheck-rarely-accepted', $verdict['message']->getKey() );
		$this->assertSame( 'articleguidance', $verdict['handler'] );
		$this->assertSame( 'articleguidance-editcheck-reason-link', $verdict['link']->getKey() );
	}

	public function testGenericOutlineGetsTheSameReason(): void {
		// The session records all generic outlines as '*'
		$this->rememberOutline( OutlineService::GENERIC_ARTICLE_TYPE );
		$outline = [ 'title' => self::GENERIC_OUTLINE_TITLE, 'label' => '', 'generic' => true ] + self::OUTLINE;

		[ $verdict ] = $this->check( $this->getHandler( 'discouraged', $outline ) );

		$this->assertSame( 'blocked', $verdict['result'] );
		$this->assertSame( 'articleguidance-editcheck-not-accepted', $verdict['message']->getKey() );
		$this->assertSame( [], $verdict['message']->getParams(), 'the reason does not name the article type' );
		$this->assertSame( 'articleguidance-editcheck-reason-link', $verdict['link']->getKey() );
	}

	public function testReasonHasNoLinkWithoutTips(): void {
		$this->rememberOutline();
		$outline = [ 'recommendedSources' => [ 'info' => [] ], 'discouragedSources' => [ 'info' => [] ] ]
			+ self::OUTLINE;

		[ $verdict ] = $this->check( $this->getHandler( 'discouraged', $outline ) );

		$this->assertArrayNotHasKey( 'link', $verdict, 'there are no tips for the link to open' );
		$this->assertSame(
			'(articleguidance-editcheck-not-accepted)',
			Message::newFromSpecifier( $verdict['message'] )->parse()
		);
	}

	public static function provideLeftAlone(): array {
		return [
			'neutral source' => [ 'neutral' ],
			'recommended source' => [ 'recommended' ],
			'URL the validator rejects' => [ new InvalidArgumentException() ],
		];
	}

	/**
	 * @dataProvider provideLeftAlone
	 */
	public function testOtherClassificationsAreLeftAlone( string|InvalidArgumentException $classification ): void {
		$this->rememberOutline();

		$this->assertSame( [], $this->check( $this->getHandler( $classification ) ) );
	}

	public function testLinksAreLeftAlone(): void {
		$this->rememberOutline();

		$this->assertSame( [], $this->check( $this->getHandler(), 'link' ) );
		$this->assertSame( [], $this->check( $this->getHandler(), null ) );
	}

	public function testPageWithoutAnOutlineIsLeftAlone(): void {
		$this->rememberOutline();

		$this->assertSame( [], $this->check( $this->getHandler(), 'citation', 'Another_article' ) );
	}

	public function testEditTrackedWithoutAnOutlineIsLeftAlone(): void {
		// Entries from before the outline was tracked are the item Q-id or true
		RequestContext::getMain()->getRequest()->getSession()->set(
			EditTagHandler::SESSION_EDITING, [ self::PAGE => true ]
		);

		$this->assertSame( [], $this->check( $this->getHandler() ) );
	}

	public function testUnknownOutlineIsLeftAlone(): void {
		$this->rememberOutline();

		$this->assertSame( [], $this->check( $this->getHandler( 'discouraged', null ) ) );
	}

	public function testDisabledFeatureIsLeftAlone(): void {
		$this->rememberOutline();

		$this->assertSame( [], $this->check( $this->getHandler( 'discouraged', self::OUTLINE, false ) ) );
	}
}
