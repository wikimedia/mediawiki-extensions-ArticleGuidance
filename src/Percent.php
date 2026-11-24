<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance;

/**
 * Percentages to show to users.
 */
class Percent {

	/**
	 * Round a share to a whole percentage, or to more decimals when that rounds a
	 * partial share to 0 or 100. 0% only means none, and 100% only means all.
	 *
	 * @param float $share Share between 0 and 1
	 * @return float Percentage
	 */
	public static function fromShare( float $share ): float {
		$percent = $share * 100;
		if ( $percent <= 0 ) {
			return 0.0;
		}
		if ( $percent >= 100 ) {
			return 100.0;
		}
		foreach ( [ 0, 1 ] as $precision ) {
			$rounded = round( $percent, $precision );
			if ( $rounded > 0 && $rounded < 100 ) {
				return $rounded;
			}
		}
		return min( max( round( $percent, 2 ), 0.01 ), 99.99 );
	}
}
