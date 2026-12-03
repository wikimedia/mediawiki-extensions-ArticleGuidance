<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Hooks\RedLinkRedirectHandler;
use MediaWiki\Extension\ArticleGuidance\Services\ArticleGuidanceInstrumentFactory;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Extension\ArticleGuidance\Services\TitleExtractor;
use MediaWiki\Extension\TestKitchen\Sdk\InstrumentInterface;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Hooks\RedLinkRedirectHandler
 * @group Database
 */
class RedLinkRedirectHandlerTest extends MediaWikiIntegrationTestCase {

	private function getHandler(
		bool $redirectEnabled = true,
		bool $enabled = true,
		?string $refererTitle = null,
		?InstrumentInterface $instrument = null,
		?OutlineService $outlineService = null
	): RedLinkRedirectHandler {
		// Empty referer/category lists => every referer is in scope; junior gate off.
		$config = new HashConfig( [
			'ArticleGuidanceEnabled' => $enabled,
			'ArticleGuidanceRedirectEnabled' => $redirectEnabled,
			'ArticleGuidanceRedirectRefererTitles' => [],
			'ArticleGuidanceRedirectRefererCategories' => [],
			'ArticleGuidanceRedirectJuniorEditorsOnly' => false,
			'ArticleGuidanceJuniorEditorThreshold' => 100,
		] );
		$featureState = new FeatureState( $config );

		// An empty instrument name and no instrument manager make the factory return
		// null, so no event is sent and TestKitchen stays out of the test.
		$instrumentFactory = new ArticleGuidanceInstrumentFactory(
			new HashConfig( [ 'ArticleGuidanceInstrumentName' => '' ] ),
			null,
			$featureState
		);
		if ( $instrument !== null ) {
			$instrumentFactory = $this->createMock( ArticleGuidanceInstrumentFactory::class );
			$instrumentFactory->method( 'getInstrument' )->willReturn( $instrument );
		}

		$userOptionsLookup = $this->createMock( UserOptionsLookup::class );
		$userOptionsLookup->method( 'getBoolOption' )->willReturn( true );

		$titleExtractor = $this->createMock( TitleExtractor::class );
		$titleExtractor->method( 'extractPageTitle' )->willReturn( $refererTitle );

		return new RedLinkRedirectHandler(
			$titleExtractor,
			$config,
			$this->getServiceContainer()->getTitleFactory(),
			$instrumentFactory,
			$userOptionsLookup,
			$this->getServiceContainer()->getConnectionProvider(),
			$featureState,
			$outlineService ?? $this->getServiceContainer()->getService( 'ArticleGuidanceOutlineService' ),
		);
	}

	private function markTestSkippedWithoutTestKitchen(): void {
		if ( !interface_exists( InstrumentInterface::class ) ) {
			$this->markTestSkipped( 'The TestKitchen extension is not installed.' );
		}
	}

	private function makeRedLinkRequest(): WebRequest {
		$request = $this->createMock( WebRequest::class );
		$request->method( 'getVal' )->willReturnCallback(
			static fn ( $name ) => match ( $name ) {
				'action' => 'edit',
				'redlink' => '1',
				default => null,
			}
		);
		$request->method( 'getCheck' )->willReturn( false );
		$request->method( 'getHeader' )->willReturn( false );
		return $request;
	}

	/**
	 * Build a request that comes back to the editor from Article Guidance.
	 */
	private function makeArticleGuidanceRequest(): WebRequest {
		$request = $this->createMock( WebRequest::class );
		$request->method( 'getVal' )->willReturnCallback(
			static fn ( $name ) => $name === 'action' ? 'edit' : null
		);
		$request->method( 'getCheck' )->willReturn( true );
		$request->method( 'getHeader' )->willReturn( false );
		return $request;
	}

	/**
	 * Run the handler for an arrival from Article Guidance and return the outline it
	 * recorded for the edit.
	 */
	private function arriveWithOutline(
		string $titleText,
		string $outline,
		array $params = [ 'action' => 'edit' ]
	): ?string {
		$title = $this->getServiceContainer()->getTitleFactory()->makeTitle( NS_MAIN, $titleText );
		$request = new FauxRequest( [ 'articleguidance' => '1', 'preload' => $outline ] + $params );
		$this->getHandler()->onBeforeInitialize(
			$title, null, $this->createMock( OutputPage::class ), $this->makeUser(), $request, null
		);
		$editing = $request->getSession()->get( EditTagHandler::SESSION_EDITING );
		$this->assertArrayHasKey( $titleText, $editing, 'the edit is tracked' );
		return $editing[ $titleText ]['outline'];
	}

	private function makeUser(): User {
		$user = $this->createMock( User::class );
		$user->method( 'isAnon' )->willReturn( false );
		$user->method( 'isAllowed' )->willReturn( true );
		$user->method( 'getBlock' )->willReturn( null );
		$user->method( 'getEditCount' )->willReturn( 5 );
		return $user;
	}

	private function createAndDeletePage( Title $title ): void {
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		$this->editPage( $page, 'Content to be deleted' );
		$deletePage = $this->getServiceContainer()->getDeletePageFactory()
			->newDeletePage( $page, $this->getTestSysop()->getAuthority() );
		$deletePage->deleteUnsafe( 'Test deletion for ArticleGuidance' );
		// Drop cached existence so the handler sees a genuine red link.
		$this->getServiceContainer()->getLinkCache()->clear();
	}

	private function createAndMovePage( Title $from, Title $to ): void {
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $from );
		$this->editPage( $page, 'Content to be moved' );
		$movePage = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $from, $to );
		// createRedirect = false: no redirect left behind, so $from becomes a red link.
		$movePage->move( $this->getTestSysop()->getUser(), 'Test move for ArticleGuidance', false );
		// Drop cached existence so the handler sees a genuine red link.
		$this->getServiceContainer()->getLinkCache()->clear();
	}

	public function testMovedAwayArticleDoesNotRedirect(): void {
		$from = Title::makeTitle( NS_MAIN, 'ArticleGuidanceMovedRedLink' );
		$to = Title::makeTitle( NS_MAIN, 'ArticleGuidanceMovedRedLinkTarget' );
		$this->createAndMovePage( $from, $to );
		$freshTitle = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceMovedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'redirect' );

		$result = $this->getHandler( true )->onBeforeInitialize(
			$freshTitle, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);

		$this->assertNull( $result, 'Handler should fall through to the normal editor flow.' );
	}

	public function testDeletedArticleDoesNotRedirect(): void {
		$title = Title::makeTitle( NS_MAIN, 'ArticleGuidanceDeletedRedLink' );
		$this->createAndDeletePage( $title );
		$freshTitle = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceDeletedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'redirect' );

		$result = $this->getHandler( true )->onBeforeInitialize(
			$freshTitle, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);

		$this->assertNull( $result, 'Handler should fall through to the normal editor flow.' );
	}

	public function testNeverDeletedArticleRedirects(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->once() )->method( 'redirect' );

		$result = $this->getHandler( true )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);

		$this->assertFalse( $result, 'A red link with no deletion log should redirect.' );
	}

	public function testRedirectCarriesRefererAsReturnTo(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->once() )->method( 'redirect' )
			->with( $this->stringContains( 'returnto=Solar+System' ) );

		$this->getHandler( true, true, 'Solar_System' )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);
	}

	public function testRedirectOmitsReturnToWithoutReferer(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->once() )->method( 'redirect' )
			->with( $this->logicalNot( $this->stringContains( 'returnto' ) ) );

		$this->getHandler( true )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);
	}

	public function testRedirectOmitsReturnToWhenRefererIsRedLinkTitle(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->once() )->method( 'redirect' )
			->with( $this->logicalNot( $this->stringContains( 'returnto' ) ) );

		$this->getHandler( true, true, 'ArticleGuidanceNeverExistedRedLink' )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);
	}

	public function testDisabledRedirectDoesNotRedirect(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'redirect' );

		$result = $this->getHandler( false )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);

		$this->assertNull( $result, 'Handler should fall through to the normal editor flow.' );
	}

	public function testRedirectSendsEntryPointEvent(): void {
		$this->markTestSkippedWithoutTestKitchen();
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$instrument = $this->createMock( InstrumentInterface::class );
		$instrument->expects( $this->once() )->method( 'send' )
			->with( 'entry_point', [ 'action_source' => 'redlink' ] );

		$this->getHandler( true, true, null, $instrument )->onBeforeInitialize(
			$title,
			null,
			$this->createMock( OutputPage::class ),
			$this->makeUser(),
			$this->makeRedLinkRequest(),
			null
		);
	}

	public function testArticleGuidanceEditTracksItemAndOutline(): void {
		$outlineId = $this->getExistingTestPage( 'Template:Outline/Person' )->getId();
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceTrackedEdit' );
		$request = new FauxRequest( [
			'veaction' => 'edit',
			'articleguidance' => '1',
			'articleguidanceitem' => 'Q42',
			'articleguidancematchedqid' => 'Q5',
			'preload' => 'template:Outline/Person',
		] );

		$this->getHandler()->onBeforeInitialize(
			$title, null, $this->createMock( OutputPage::class ), $this->makeUser(), $request, null
		);

		$this->assertSame(
			[ 'ArticleGuidanceTrackedEdit' => [
				'item' => 'Q42',
				'outline' => 'Template:Outline/Person',
				'outlineId' => $outlineId,
				'matchedQid' => 'Q5',
				'suggestedQid' => null,
			] ],
			$request->getSession()->get( EditTagHandler::SESSION_EDITING )
		);
	}

	public static function provideDefaultOutline(): iterable {
		yield 'the default outline has no page' => [ 'MediaWiki:Articleguidance-default-outline-preload', false ];
		yield 'the namespace name is written differently' => [
			'mediawiki:Articleguidance-default-outline-preload', false,
		];
		yield 'the wiki overrides the message with a page' => [
			'MediaWiki:Articleguidance-default-outline-preload', true,
		];
	}

	/**
	 * @dataProvider provideDefaultOutline
	 */
	public function testArticleGuidanceEditTracksDefaultOutline( string $preload, bool $pageExists ): void {
		if ( $pageExists ) {
			$this->getExistingTestPage( 'MediaWiki:Articleguidance-default-outline-preload' );
		}
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceTrackedEdit' );
		$request = new FauxRequest( [
			'veaction' => 'edit',
			'articleguidance' => '1',
			'articleguidanceitem' => 'Q90',
			'articleguidancesuggestedqid' => 'Q515',
			'preload' => $preload,
		] );

		$this->getHandler()->onBeforeInitialize(
			$title, null, $this->createMock( OutputPage::class ), $this->makeUser(), $request, null
		);

		$this->assertSame(
			[ 'ArticleGuidanceTrackedEdit' => [
				'item' => 'Q90',
				'outline' => '*',
				'outlineId' => null,
				'matchedQid' => null,
				'suggestedQid' => 'Q515',
			] ],
			$request->getSession()->get( EditTagHandler::SESSION_EDITING )
		);
	}

	public function testArticleGuidanceEditTracksWikiGenericOutline(): void {
		$outlineId = $this->getExistingTestPage( 'Wikipedia:General outline' )->getId();
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'isGenericOutline' )->willReturnCallback(
			static fn ( Title $outline ): bool => $outline->getArticleID() === $outlineId
		);
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceTrackedEdit' );
		$request = new FauxRequest( [
			'veaction' => 'edit',
			'articleguidance' => '1',
			'articleguidanceitem' => 'Q90',
			'articleguidancesuggestedqid' => 'Q515',
			'preload' => 'Wikipedia:General outline',
		] );

		$this->getHandler( true, true, null, null, $outlineService )->onBeforeInitialize(
			$title, null, $this->createMock( OutputPage::class ), $this->makeUser(), $request, null
		);

		$this->assertSame(
			[ 'ArticleGuidanceTrackedEdit' => [
				'item' => 'Q90',
				'outline' => '*',
				'outlineId' => $outlineId,
				'matchedQid' => null,
				'suggestedQid' => 'Q515',
			] ],
			$request->getSession()->get( EditTagHandler::SESSION_EDITING )
		);
	}

	public function testDisabledFeatureDoesNotRedirect(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceNeverExistedRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'redirect' );

		// Redirect on, feature off: the global switch has precedence.
		$result = $this->getHandler( true, false )->onBeforeInitialize(
			$title, null, $output, $this->makeUser(), $this->makeRedLinkRequest(), null
		);

		$this->assertNull( $result, 'Handler should fall through to the normal editor flow.' );
	}

	public function testDisabledFeatureIgnoresArticleGuidanceParameter(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceParameterRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'addModules' );

		$result = $this->getHandler( true, false )->onBeforeInitialize(
			$title,
			null,
			$output,
			$this->makeUser(),
			$this->makeArticleGuidanceRequest(),
			null
		);

		$this->assertNull( $result, 'Handler should not track the edit as an Article Guidance edit.' );
	}

	public function testOutlineIsStoredWhenMobileReopensTheEditor(): void {
		// MobileFrontend turns action=edit into #/editor/all on a view URL, keeping
		// preload, so reloading the editor reaches the server without action=edit
		$this->assertSame(
			'Wikipedia:ArticleGuidance/Actor',
			$this->arriveWithOutline( 'MobileReload', 'Wikipedia:ArticleGuidance/Actor', [] )
		);
	}

	public function testPublishedArticleViewDoesNotTrackTheOutlineAgain(): void {
		// On mobile, the view of the published article keeps the URL of the editor
		$title = $this->getExistingTestPage( 'MobilePublished' )->getTitle();
		$request = new FauxRequest( [
			'articleguidance' => '1',
			'preload' => 'Wikipedia:ArticleGuidance/Actor',
		] );
		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'addModules' );

		$this->getHandler()->onBeforeInitialize( $title, null, $output, $this->makeUser(), $request, null );

		$this->assertArrayNotHasKey(
			'MobilePublished',
			$request->getSession()->get( EditTagHandler::SESSION_EDITING ) ?? []
		);
	}

	public function testLoggedOutEditIsTrackedInAPersistedSession(): void {
		$title = $this->getServiceContainer()->getTitleFactory()->makeTitle( NS_MAIN, 'LoggedOutEdit' );
		$request = new FauxRequest( [
			'articleguidance' => '1',
			'action' => 'edit',
			'preload' => 'Wikipedia:ArticleGuidance/Actor',
		] );
		$this->assertFalse( $request->getSession()->isPersistent(), 'precondition' );

		$this->getHandler()->onBeforeInitialize(
			$title, null, $this->createMock( OutputPage::class ),
			$this->getServiceContainer()->getUserFactory()->newAnonymous(), $request, null
		);

		$editing = $request->getSession()->get( EditTagHandler::SESSION_EDITING );
		$this->assertSame( 'Wikipedia:ArticleGuidance/Actor', $editing['LoggedOutEdit']['outline'] );
		// Otherwise the editor and the publish get a new, empty session
		$this->assertTrue( $request->getSession()->isPersistent() );
	}

	public function testLoggedOutRedLinkDoesNotRedirect(): void {
		$title = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_MAIN, 'ArticleGuidanceLoggedOutRedLink' );

		$output = $this->createMock( OutputPage::class );
		$output->expects( $this->never() )->method( 'redirect' );

		$result = $this->getHandler( true )->onBeforeInitialize(
			$title, null, $output,
			$this->getServiceContainer()->getUserFactory()->newAnonymous(), $this->makeRedLinkRequest(), null
		);

		$this->assertNull( $result, 'Handler should fall through to the normal editor flow.' );
	}

	public function testUnusableOutlineTitleIsNotStored(): void {
		$this->assertNull( $this->arriveWithOutline( 'BadOutlineTitle', '[[not a title]]' ) );
	}

	public function testOutlineTitleIsStoredInCanonicalForm(): void {
		$this->assertSame(
			'Wikipedia:ArticleGuidance/Armed Conflict',
			$this->arriveWithOutline( 'UnderscoredOutlineTitle', 'Wikipedia:ArticleGuidance/Armed_Conflict' )
		);
	}
}
