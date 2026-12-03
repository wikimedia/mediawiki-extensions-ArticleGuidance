<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Tests\Api\ApiTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Api\ApiSourceTips
 * @covers \MediaWiki\Extension\ArticleGuidance\Services\SourceGuidance
 * @group medium
 */
class ApiSourceTipsTest extends ApiTestCase {

	private const OUTLINE_TITLE = 'Wikipedia:Article guidance/Actor';

	private const OUTLINE = [
		'title' => self::OUTLINE_TITLE,
		'label' => 'Actor',
		'generic' => false,
		'recommendedSources' => [ 'info' => [ 'Major <i>newspapers</i>' ], 'urls' => [] ],
		'discouragedSources' => [ 'info' => [ 'User-generated databases' ], 'urls' => [ 'imdb.com' ] ],
	];

	private const SESSION = [
		EditTagHandler::SESSION_EDITING => [
			'Some new article' => [ 'item' => null, 'outline' => self::OUTLINE_TITLE, 'matchedQid' => null ],
		],
	];

	private function setOutline( array $outline = self::OUTLINE, bool $enabled = true ): void {
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlineByTitle' )->willReturnCallback(
			static fn ( string $title ) => $title === self::OUTLINE_TITLE ? $outline : null
		);
		$outlineService->method( 'getGenericOutline' )->willReturn( $outline );
		$this->setService( 'ArticleGuidanceOutlineService', $outlineService );
		$this->setService( 'ArticleGuidanceFeatureState',
			new FeatureState( new HashConfig( [ 'ArticleGuidanceEnabled' => $enabled ] ) ) );
	}

	private function getGuidance( array $session = self::SESSION, string $page = 'Some_new_article' ): array {
		return $this->doApiRequest( [
			'action' => 'articleguidancesourcetips',
			'page' => $page,
			'formatversion' => 2,
			'uselang' => 'qqx',
		], $session )[0]['articleguidancesourcetips'];
	}

	public function testGuidanceDuringAnArticleGuidanceEdit(): void {
		$this->setOutline();

		$guidance = $this->getGuidance();

		$this->assertSame( 'Actor', $guidance['label'] );
		$this->assertSame(
			'(articleguidance-editcheck-guidance: Actor, <a href="#" role="button" ' .
				'class="ext-articleguidance-sourceGuidance-link">(articleguidance-editcheck-guidance-link)</a>)',
			$guidance['message']
		);
		$this->assertSame( '(articleguidance-sources-tips-title: Actor)', $guidance['title'] );
		$this->assertStringContainsString( '(articleguidance-sources-tips-accepted)', $guidance['html'] );
		$this->assertStringContainsString( '(articleguidance-sources-tips-rarely-accepted)', $guidance['html'] );
		$this->assertStringContainsString(
			'<li>Major <i>newspapers</i></li>',
			$guidance['html'],
			'tips are already HTML and must not be escaped or parsed again'
		);
		$this->assertStringContainsString( '<svg', $guidance['html'], 'sections have icons' );
	}

	public function testGuidanceForGenericOutline(): void {
		$this->setOutline( [ 'generic' => true, 'label' => '' ] + self::OUTLINE );

		// The session records all generic outlines as '*'
		$guidance = $this->getGuidance( [
			EditTagHandler::SESSION_EDITING => [
				'Some new article' => [
					'item' => null, 'outline' => OutlineService::GENERIC_ARTICLE_TYPE, 'matchedQid' => null,
				],
			],
		] );

		$this->assertSame( '', $guidance['label'], 'no article type to name' );
		$this->assertStringStartsWith( '(articleguidance-editcheck-guidance-generic: <a', $guidance['message'] );
		$this->assertSame( '(articleguidance-sources-tips-title-generic)', $guidance['title'] );
	}

	public function testGuidanceOnlyListsWhatTheOutlineHas(): void {
		$this->setOutline( [ 'recommendedSources' => [ 'info' => [] ] ] + self::OUTLINE );

		$html = $this->getGuidance()['html'];

		$this->assertStringNotContainsString( '(articleguidance-sources-tips-accepted)', $html );
		$this->assertStringContainsString( '(articleguidance-sources-tips-rarely-accepted)', $html );
	}

	public function testOnlyLabelWithoutTips(): void {
		$this->setOutline(
			[ 'recommendedSources' => [ 'info' => [] ], 'discouragedSources' => [ 'info' => [] ] ] + self::OUTLINE
		);

		$this->assertSame( [ 'label' => 'Actor' ], $this->getGuidance() );
	}

	public function testNoGuidanceOutsideArticleGuidance(): void {
		$this->setOutline();

		$this->assertSame( [], $this->getGuidance( [] ), 'no outline in the session' );
		$this->assertSame( [], $this->getGuidance( self::SESSION, 'Another_article' ), 'another page' );
		$this->assertSame( [], $this->getGuidance( self::SESSION, '[[Invalid' ), 'invalid page' );
	}

	public function testNoGuidanceWhenArticleGuidanceIsDisabled(): void {
		$this->setOutline( self::OUTLINE, false );

		$this->assertSame( [], $this->getGuidance() );
	}
}
