<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Api\ApiEditPage;
use MediaWiki\Api\ApiQuery;
use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Services\ArticleGuidanceInstrumentFactory;
use MediaWiki\Extension\TestKitchen\Sdk\InstrumentInterface;
use MediaWiki\Page\WikiPage;
use MediaWiki\RecentChanges\RecentChange;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler
 */
class EditTagHandlerTest extends MediaWikiIntegrationTestCase {

	private const TITLE = 'ArticleGuidanceTaggedPage';
	private const REV_ID = 456;

	/**
	 * Both strings are contracts rather than internals: the change tag is wiki
	 * facing, and the request parameter is hardcoded by the client. Spelling them
	 * out here means a rename has to be a deliberate change to this test too.
	 */
	private const TAG = 'articleguidance';
	private const API_PARAM = 'articleguidance';

	private function getHandler(
		?InstrumentInterface $instrument = null,
		?ChangeTagsStore $changeTagsStore = null
	): EditTagHandler {
		$instrumentFactory = $this->createMock( ArticleGuidanceInstrumentFactory::class );
		$instrumentFactory->method( 'getInstrument' )->willReturn( $instrument );
		return new EditTagHandler(
			$instrumentFactory,
			$changeTagsStore ?? $this->createMock( ChangeTagsStore::class )
		);
	}

	private function markTestSkippedWithoutTestKitchen(): void {
		if ( !interface_exists( InstrumentInterface::class ) ) {
			$this->markTestSkipped( 'The TestKitchen extension is not installed.' );
		}
	}

	/**
	 * Put a request carrying the given parameters on the main context, which is
	 * where the hook reads from.
	 *
	 * @param array $params
	 */
	private function setMainRequest( array $params ): void {
		RequestContext::getMain()->setRequest( new FauxRequest( $params ) );
	}

	/**
	 * @param bool $isRedirect Whether the saved content is a redirect
	 * @return array{0: WikiPage, 1: RevisionRecord}
	 */
	private function makeFirstRevision( bool $isRedirect = true ): array {
		$title = Title::makeTitle( NS_MAIN, self::TITLE );

		$wikiPage = $this->createMock( WikiPage::class );
		$wikiPage->method( 'getTitle' )->willReturn( $title );
		$wikiPage->method( 'getId' )->willReturn( 123 );

		$content = $this->getServiceContainer()
			->getContentHandlerFactory()
			->getContentHandler( CONTENT_MODEL_WIKITEXT )
			->makeRedirectContent( Title::makeTitle( NS_MAIN, 'Target' ) );

		$rev = $this->createMock( RevisionRecord::class );
		$rev->method( 'getId' )->willReturn( self::REV_ID );
		// A first revision; later revisions are ignored by the hook.
		$rev->method( 'getParentId' )->willReturn( 0 );
		$rev->method( 'getContent' )->willReturn( $isRedirect ? $content : null );

		return [ $wikiPage, $rev ];
	}

	public function testTagsAnEditCarryingTheMarkerParameter(): void {
		$this->setMainRequest( [ self::API_PARAM => 1 ] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision();

		$tags = [];
		$this->getHandler()->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);

		$this->assertContains( self::TAG, $tags );
	}

	public function testLeavesAnOrdinaryEditUntagged(): void {
		$this->setMainRequest( [] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision();

		$tags = [];
		$this->getHandler()->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);

		$this->assertSame( [], $tags );
	}

	public function testTagsAnEditRecordedInTheSession(): void {
		// The publish flow's path: BeforeInitialize recorded the title on the way
		// into the editor, and no marker parameter is present on the save.
		$this->setMainRequest( [] );
		$session = RequestContext::getMain()->getRequest()->getSession();
		$session->set( EditTagHandler::SESSION_EDITING, [
			Title::makeTitle( NS_MAIN, self::TITLE )->getPrefixedText() => true,
		] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision( false );

		$tags = [];
		$this->getHandler()->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);

		$this->assertContains( self::TAG, $tags );
		$published = $session->get( EditTagHandler::SESSION_PUBLISHED );
		$this->assertArrayHasKey(
			Title::makeTitle( NS_MAIN, self::TITLE )->getPrefixedText(),
			$published,
			'the title moves to the published set for the follow-up module'
		);
	}

	public function testSendsArticleSavedForAnArticleGuidanceCreation(): void {
		$this->markTestSkippedWithoutTestKitchen();
		$this->setMainRequest( [] );
		RequestContext::getMain()->getRequest()->getSession()->set( EditTagHandler::SESSION_EDITING, [
			Title::makeTitle( NS_MAIN, self::TITLE )->getPrefixedText() => true,
		] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision( false );

		$instrument = $this->createMock( InstrumentInterface::class );
		$instrument->expects( $this->once() )->method( 'send' )
			->with( 'article_saved', $this->callback(
				static fn ( array $data ) => $data['action_source'] === 'articleguidance'
			) );

		$tags = [];
		$this->getHandler( $instrument )->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);
	}

	public function testArticleSavedCarriesTheItemAndOutline(): void {
		$this->markTestSkippedWithoutTestKitchen();
		$this->setMainRequest( [] );
		RequestContext::getMain()->getRequest()->getSession()->set( EditTagHandler::SESSION_EDITING, [
			Title::makeTitle( NS_MAIN, self::TITLE )->getPrefixedText() => [
				'item' => 'Q42',
				'outline' => 'Template:Outline/Person',
				'outlineId' => 123,
				'matchedQid' => 'Q5',
				'suggestedQid' => null,
			],
		] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision( false );

		$instrument = $this->createMock( InstrumentInterface::class );
		$instrument->expects( $this->once() )->method( 'send' )
			->with( 'article_saved', $this->callback(
				static fn ( array $data ) => $data['action_context'] === [
					'outline' => [
						'title' => 'Template:Outline/Person',
						'id' => 123,
						'matched_qid' => 'Q5',
						'suggested_qid' => null,
					],
				]
			) );

		$tags = [];
		$this->getHandler( $instrument )->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);
	}

	public static function provideTagParams(): array {
		return [
			'matched outline' => [
				[
					'item' => 'Q42',
					'outline' => 'Template:Outline/Person',
					'outlineId' => 123,
					'matchedQid' => 'Q5',
					'suggestedQid' => null,
				],
				'{"outline":"Template:Outline/Person","outline_id":123,"matched_qid":"Q5"}',
			],
			'default outline with a suggested type' => [
				[
					'item' => 'Q90',
					'outline' => '*',
					'outlineId' => null,
					'matchedQid' => null,
					'suggestedQid' => 'Q515',
				],
				'{"outline":"*","suggested_qid":"Q515"}',
			],
		];
	}

	/**
	 * @dataProvider provideTagParams
	 */
	public function testAppliesTheTagWithParams( array $tracked, string $expectedParams ): void {
		$this->setMainRequest( [] );
		RequestContext::getMain()->getRequest()->getSession()->set( EditTagHandler::SESSION_EDITING, [
			Title::makeTitle( NS_MAIN, self::TITLE )->getPrefixedText() => $tracked,
		] );
		[ $wikiPage, $rev ] = $this->makeFirstRevision( false );

		$recentChange = $this->createMock( RecentChange::class );
		$recentChange->method( 'getAttribute' )->willReturnMap( [
			[ 'rc_this_oldid', self::REV_ID ],
			[ 'rc_id', 789 ],
		] );

		$changeTagsStore = $this->createMock( ChangeTagsStore::class );
		$changeTagsStore->expects( $this->once() )->method( 'addTags' )->with(
			self::TAG,
			789,
			self::REV_ID,
			null,
			$expectedParams,
			$recentChange
		);

		$handler = $this->getHandler( null, $changeTagsStore );
		$tags = [];
		$handler->onRevisionFromEditComplete(
			$wikiPage, $rev, false, UserIdentityValue::newRegistered( 1, 'Editor' ), $tags
		);
		$handler->onRecentChange_save( $recentChange );

		$this->assertContains( self::TAG, $tags, 'core still applies the tag if no recent change is saved' );
	}

	public static function provideTrackedEdits(): array {
		return [
			'current value' => [
				[
					'item' => 'Q42',
					'outline' => 'Template:Outline/Person',
					'outlineId' => 123,
					'matchedQid' => null,
					'suggestedQid' => 'Q515',
				],
				[
					'item' => 'Q42',
					'outline' => 'Template:Outline/Person',
					'outlineId' => 123,
					'matchedQid' => null,
					'suggestedQid' => 'Q515',
				],
			],
			'value without page ID and suggested type' => [
				[ 'item' => 'Q42', 'outline' => 'Template:Outline/Person', 'matchedQid' => 'Q5' ],
				[
					'item' => 'Q42',
					'outline' => 'Template:Outline/Person',
					'outlineId' => null,
					'matchedQid' => 'Q5',
					'suggestedQid' => null,
				],
			],
			'legacy item' => [
				'Q42',
				[
					'item' => 'Q42',
					'outline' => null,
					'outlineId' => null,
					'matchedQid' => null,
					'suggestedQid' => null,
				],
			],
			'legacy true' => [
				true,
				[
					'item' => null,
					'outline' => null,
					'outlineId' => null,
					'matchedQid' => null,
					'suggestedQid' => null,
				],
			],
		];
	}

	/**
	 * @dataProvider provideTrackedEdits
	 */
	public function testReadTrackedEdit( mixed $value, array $expected ): void {
		$this->assertSame( $expected, EditTagHandler::readTrackedEdit( $value ) );
	}

	public function testDeclaresTheMarkerParameterOnEditOnly(): void {
		$handler = $this->getHandler();

		$editParams = [];
		$handler->onAPIGetAllowedParams(
			$this->createMock( ApiEditPage::class ), $editParams, 0
		);
		$this->assertArrayHasKey( self::API_PARAM, $editParams );
		$this->assertSame(
			'boolean',
			$editParams[ self::API_PARAM ][ ParamValidator::PARAM_TYPE ]
		);

		$otherParams = [];
		$handler->onAPIGetAllowedParams(
			$this->createMock( ApiQuery::class ), $otherParams, 0
		);
		$this->assertSame( [], $otherParams, 'other modules are left alone' );
	}
}
