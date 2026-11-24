<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Tests\Unit;

use MediaWiki\Extension\ArticleGuidance\Percent;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\ArticleGuidance\Percent
 */
class PercentTest extends MediaWikiUnitTestCase {

	public static function provideFromShare(): iterable {
		yield 'none' => [ 0.0, 0.0 ];
		yield 'all' => [ 1.0, 100.0 ];
		yield 'whole percentage' => [ 0.5, 50.0 ];
		yield 'rounded to a whole percentage' => [ 1 / 3, 33.0 ];
		yield 'one decimal, not 0%' => [ 0.004, 0.4 ];
		yield 'one decimal, not 100%' => [ 0.995, 99.5 ];
		yield 'two decimals, not 100%' => [ 0.9996, 99.96 ];
		yield 'smallest partial share' => [ 0.000001, 0.01 ];
		yield 'largest partial share' => [ 0.999999, 99.99 ];
	}

	/**
	 * @dataProvider provideFromShare
	 */
	public function testFromShare( float $share, float $expected ): void {
		$this->assertSame( $expected, Percent::fromShare( $share ) );
	}
}
