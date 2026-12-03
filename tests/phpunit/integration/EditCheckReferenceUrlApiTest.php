<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\ArticleGuidance\Hooks\EditTagHandler;
use MediaWiki\Extension\ArticleGuidance\Services\FeatureState;
use MediaWiki\Extension\ArticleGuidance\Services\OutlineService;
use MediaWiki\Tests\Api\ApiTestCase;

/**
 * VisualEditor's editcheckreferenceurl API, with Article Guidance's hook handler
 * registered as extension.json declares it.
 *
 * @covers \MediaWiki\Extension\ArticleGuidance\Hooks\EditCheckReferenceUrlHandler
 * @group medium
 */
class EditCheckReferenceUrlApiTest extends ApiTestCase {

	private const URL = 'https://www.imdb.com/name/nm1';
	private const OUTLINE_TITLE = 'Wikipedia:Article guidance/Actor';

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'VisualEditor' );

		$outline = [
			'title' => self::OUTLINE_TITLE,
			'label' => 'Actor',
			'generic' => false,
			'recommendedSources' => [ 'info' => [], 'urls' => [] ],
			'discouragedSources' => [ 'info' => [ 'User-generated databases' ], 'urls' => [ 'imdb.com' ] ],
		];
		$outlineService = $this->createMock( OutlineService::class );
		$outlineService->method( 'getOutlineByTitle' )->willReturnCallback(
			static fn ( string $title ) => $title === self::OUTLINE_TITLE ? $outline : null
		);
		$this->setService( 'ArticleGuidanceOutlineService', $outlineService );
		$this->setService( 'ArticleGuidanceFeatureState',
			new FeatureState( new HashConfig( [ 'ArticleGuidanceEnabled' => true ] ) ) );
	}

	private function check( array $session ): array {
		return $this->doApiRequest( [
			'action' => 'editcheckreferenceurl',
			'url' => self::URL,
			'page' => 'Some_new_article',
			'source' => 'citation',
			'formatversion' => 2,
			'uselang' => 'qqx',
		], $session )[0];
	}

	public function testDiscouragedSourceIsBlockedDuringAnArticleGuidanceEdit(): void {
		$response = $this->check( [
			EditTagHandler::SESSION_EDITING => [
				'Some new article' => [ 'item' => null, 'outline' => self::OUTLINE_TITLE, 'matchedQid' => null ],
			],
		] );

		$this->assertSame( [ self::URL => 'blocked' ], $response['editcheckreferenceurl'] );
		$reasons = $response['editcheckreferenceurl-reasons'][ self::URL ];
		$this->assertSame( [
			'message' => '(articleguidance-editcheck-not-accepted)',
			'handler' => 'articleguidance',
			'link' => [ 'label' => '(articleguidance-editcheck-reason-link)' ],
		], $reasons );
	}

	public function testSameSourceIsAllowedOutsideArticleGuidance(): void {
		$response = $this->check( [] );

		$this->assertSame( [ self::URL => 'allowed' ], $response['editcheckreferenceurl'] );
		$this->assertArrayNotHasKey( 'editcheckreferenceurl-reasons', $response );
	}
}
