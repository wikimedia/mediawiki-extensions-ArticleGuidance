<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use MediaWiki\Html\Html;
use MediaWiki\Language\MessageLocalizer;

/**
 * The guidance about sources that an outline gives while its article is being edited:
 * the source tips, and how to name the outline in messages.
 */
class SourceGuidance {

	/** Codex icons, so the tips need no stylesheet of their own */
	private const ICON_PATHS = [
		'check' => 'M18.154 3.837 8 16.8H6.65l-4.8-3.6 1.2-1.6 4.02 3.015 9.517-12.02z',
		'close' => 'M16.707 4.707 11.414 10l5.293 5.293-1.414 1.414L10 11.414l-5.293 5.293-1.414-1.414' .
			'L8.586 10 3.293 4.707l1.414-1.414L10 8.586l5.293-5.293z',
	];

	/**
	 * Whether the outline has tips about sources, which the guidance shows.
	 */
	public static function hasTips( array $outline ): bool {
		return ( $outline['recommendedSources']['info'] ?? [] ) !== [] ||
			( $outline['discouragedSources']['info'] ?? [] ) !== [];
	}

	/**
	 * Whether the outline has no article type to name, as with generic guidance.
	 */
	public static function isGeneric( array $outline ): bool {
		return ( $outline['generic'] ?? false ) || ( $outline['label'] ?? '' ) === '';
	}

	/**
	 * The outline's source tips: what is accepted, and what is rarely accepted.
	 *
	 * @return string HTML. Empty when the outline has no tips.
	 */
	public static function formatTips( MessageLocalizer $localizer, array $outline ): string {
		$sections = [
			[
				'articleguidance-sources-tips-accepted',
				'check',
				'var( --color-success, #177860 )',
				$outline['recommendedSources']['info'] ?? [],
			],
			[
				'articleguidance-sources-tips-rarely-accepted',
				'close',
				'var( --color-error, #bf3c2c )',
				$outline['discouragedSources']['info'] ?? [],
			],
		];
		$html = '';
		foreach ( $sections as [ $heading, $icon, $color, $items ] ) {
			if ( $items === [] ) {
				continue;
			}
			// The list lines up with the heading's text, after the icon
			$html .= Html::rawElement( 'p', [
					'style' => 'display: flex; align-items: center; gap: 0.5em; margin: 0 0 0.75em; ' .
						"font-size: 1.125em; font-weight: bold; color: $color;",
				], self::formatIcon( $icon ) . htmlspecialchars( $localizer->msg( $heading )->text() ) ) .
				Html::rawElement( 'ul', [
					'style' => 'margin: 0 0 0.75em 1.75em; padding: 0; color: var( --color-subtle, #54595d );',
				], implode( '', array_map(
					static fn ( string $item ) => Html::rawElement( 'li', [], $item ),
					$items
				) ) );
		}
		return $html;
	}

	private static function formatIcon( string $name ): string {
		return Html::rawElement( 'svg', [
			'xmlns' => 'http://www.w3.org/2000/svg',
			'width' => 20,
			'height' => 20,
			'viewBox' => '0 0 20 20',
			'aria-hidden' => 'true',
			'style' => 'flex-shrink: 0; fill: currentColor;',
		], Html::element( 'path', [ 'd' => self::ICON_PATHS[ $name ] ] ) );
	}
}
