<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\ArticleGuidance\Services;

use MediaWiki\Category\Category;
use MediaWiki\Extension\ArticleGuidance\WikidataProperties;
use MediaWiki\Language\Language;
use MediaWiki\Message\Message;
use MediaWiki\Page\PageProps;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;

/**
 * Service for managing article guidance outlines
 */
class OutlineService {

	/**
	 * Marks the generic guidance outline, which is not linked to a Wikidata
	 * item (T435605). It is the value of the article-type tag attribute, and
	 * the value that identifies the outline where a Q ID is otherwise used.
	 */
	public const GENERIC_ARTICLE_TYPE = '*';

	/** Each article type costs Wikidata requests when an outline is saved */
	public const MAX_ARTICLE_TYPES = 10;

	/** Parent page, in the project namespace, of new outlines when the wiki has none */
	private const DEFAULT_PAGE_PREFIX_MESSAGE = 'articleguidance-outline-page-prefix';

	/** Blob fields of an articleTypes entry that are not served */
	private const ITEM_FIELDS = [ 'itemLabel' => true, 'itemDescription' => true, 'itemImage' => true ];

	/**
	 * Page title of the default generic outline (T437432). The workflow passes
	 * it to the editor as the preload page. Core preloads a page in the
	 * MediaWiki namespace from the i18n message of the same name, so the page
	 * does not have to exist.
	 */
	public const DEFAULT_GENERIC_OUTLINE_TITLE = 'MediaWiki:Articleguidance-default-outline-preload';

	/** Messages of the default generic outline (T437432) */
	private const DEFAULT_INSTRUCTIONS_MESSAGE = 'articleguidance-default-outline-instructions';
	private const DEFAULT_NOTABILITY_RISK = [ 'junior', 'sources' ];
	private const DEFAULT_RECOMMENDED_SOURCE_MESSAGES = [
		'articleguidance-default-outline-recommended-source-1',
		'articleguidance-default-outline-recommended-source-2',
		'articleguidance-default-outline-recommended-source-3',
	];
	private const DEFAULT_DISCOURAGED_SOURCE_MESSAGES = [
		'articleguidance-default-outline-discouraged-source-1',
		'articleguidance-default-outline-discouraged-source-2',
		'articleguidance-default-outline-discouraged-source-3',
		'articleguidance-default-outline-discouraged-source-4',
	];

	/**
	 * @var array{outlines: array, generic: ?array, lastModified: ?string, claims: array<string,array<int,Title>>}|null
	 */
	private ?array $cache = null;

	/** @var array|null The default generic outline, built when first needed */
	private ?array $defaultGenericOutline = null;

	public function __construct(
		private readonly TitleFactory $titleFactory,
		private readonly PageProps $pageProps,
		private readonly Language $contentLanguage,
	) {
	}

	/**
	 * Get all outlines in the wiki. If the wiki has no generic outline, the
	 * default generic outline comes last (T437432).
	 *
	 * @return array Array of outline data
	 */
	public function getOutlines(): array {
		$data = $this->getData();
		if ( $data['generic'] !== null ) {
			return $data['outlines'];
		}
		return array_merge( $data['outlines'], [ $this->getDefaultGenericOutline() ] );
	}

	/**
	 * Get a single outline by any of its Wikidata Q-IDs, or null if not found.
	 *
	 * A generic outline has no Q-ID, so this method never returns one.
	 *
	 * @param string $qId
	 * @return array|null
	 */
	public function getOutlineByQId( string $qId ): ?array {
		// Only the wiki's outlines have Q IDs. Do not build the default one.
		foreach ( $this->getData()['outlines'] as $outline ) {
			foreach ( $outline['articleTypes'] as $typeEntry ) {
				if ( $typeEntry['id'] === $qId ) {
					return $outline;
				}
			}
		}
		return null;
	}

	/**
	 * Get a single outline by its page title, or null if not found.
	 *
	 * Unlike getOutlineByQId(), this finds generic outlines too, including the
	 * default one. The editing session records the chosen outline by title.
	 *
	 * Underscores are accepted, so a title taken straight from a URL works.
	 */
	public function getOutlineByTitle( string $title ): ?array {
		$title = strtr( trim( $title ), '_', ' ' );
		if ( $title === '' ) {
			return null;
		}
		foreach ( $this->getOutlines() as $outline ) {
			if ( $outline['title'] === $title ) {
				return $outline;
			}
		}
		return null;
	}

	/**
	 * Get the generic guidance outline.
	 *
	 * The generic outline has no Q ID, so getOutlineByQId() cannot find it.
	 * Callers that resolve an outline from a Q ID must come here instead when
	 * that Q ID is self::GENERIC_ARTICLE_TYPE.
	 *
	 * If the wiki has more than one, the oldest one wins (T424186).
	 * If the wiki has none, this is the default generic outline (T437432).
	 *
	 * @return array
	 */
	public function getGenericOutline(): array {
		return $this->getData()['generic'] ?? $this->getDefaultGenericOutline();
	}

	/**
	 * Check whether a title is a generic outline: the default one, or a page with a
	 * generic outline. A page that lost the generic outline to an older one still counts.
	 *
	 * @param Title $outline
	 * @return bool
	 */
	public function isGenericOutline( Title $outline ): bool {
		if ( $outline->equals( $this->titleFactory->newFromTextThrow( self::DEFAULT_GENERIC_OUTLINE_TITLE ) ) ) {
			return true;
		}
		$pageId = $outline->getArticleID();
		if ( !$pageId ) {
			return false;
		}
		// One page prop: fetchData() would load every outline
		$blob = $this->pageProps->getProperties( $outline, 'articleguidance-data' )[$pageId] ?? null;
		$pageData = is_string( $blob ) ? json_decode( $blob, true ) : null;
		return is_array( $pageData ) && (bool)( $pageData['generic'] ?? false );
	}

	/**
	 * Find the other outlines that claim the same Wikidata items as a page.
	 *
	 * The page is a candidate with its own page ID and Q-IDs, so the result is
	 * correct before LinksUpdate stores its new page property.
	 *
	 * @param int $pageId Page being viewed
	 * @param string[] $qIds Q-IDs from the page's current ParserOutput, or
	 *   self::GENERIC_ARTICLE_TYPE for a generic outline
	 * @return array<string,array{owner:?Title,others:Title[]}> Keyed by Q-ID. The
	 *   owner is null when the page owns the Q-ID. The others are the remaining
	 *   outlines that claim it. Q-IDs that no other outline claims are left out.
	 */
	public function getDuplicates( int $pageId, array $qIds ): array {
		$claims = $this->getData()['claims'];
		$duplicates = [];
		foreach ( $qIds as $qId ) {
			$claimants = $claims[$qId] ?? [];
			unset( $claimants[$pageId] );
			if ( $claimants === [] ) {
				continue;
			}
			$ownerId = min( array_keys( $claimants ) );
			if ( $pageId < $ownerId ) {
				$duplicates[$qId] = [ 'owner' => null, 'others' => array_values( $claimants ) ];
			} else {
				$owner = $claimants[$ownerId];
				unset( $claimants[$ownerId] );
				$duplicates[$qId] = [ 'owner' => $owner, 'others' => array_values( $claimants ) ];
			}
		}
		return $duplicates;
	}

	/**
	 * Parse the article types of a new outline, as in Special:Outlines/<Q IDs>.
	 *
	 * @param string $types Comma-separated Wikidata Q IDs. The first is the primary type.
	 * @return string[] The valid Q IDs, without duplicates, in the same order
	 */
	public static function parseArticleTypes( string $types ): array {
		return array_slice( array_values( array_unique( array_filter(
			array_map( 'trim', explode( ',', $types ) ),
			WikidataProperties::isItemId( ... )
		) ) ), 0, self::MAX_ARTICLE_TYPES );
	}

	/**
	 * Get the per-ID type list of an articleguidance-data blob.
	 *
	 * @param array $pageData Decoded articleguidance-data blob
	 * @return array[]
	 */
	public static function getArticleTypes( array $pageData ): array {
		// Synthesize the per-ID list for blobs persisted before multi-item
		// support (T421260), so consumers can rely on articleTypes. A generic
		// outline has neither key (T435605).
		return $pageData['articleTypes'] ?? ( isset( $pageData['articleType'] ) ? [ [
			'id' => $pageData['articleType'],
			'hierarchyDepth' => $pageData['hierarchyDepth'] ?? null,
			'matchVia' => $pageData['matchVia'] ?? null,
		] ] : [] );
	}

	/**
	 * Get the keys that an articleguidance-data blob claims.
	 *
	 * @param array $pageData Decoded articleguidance-data blob
	 * @return string[] The Q-IDs, or self::GENERIC_ARTICLE_TYPE for a generic outline
	 */
	public static function getClaimKeys( array $pageData ): array {
		// The generic outline claims the sentinel, so the uniqueness rule for
		// Q-IDs also applies to it
		if ( $pageData['generic'] ?? false ) {
			return [ self::GENERIC_ARTICLE_TYPE ];
		}
		return array_column( self::getArticleTypes( $pageData ), 'id' );
	}

	/**
	 * Get the timestamp of the most recently touched category member.
	 * Used by the REST handler for Last-Modified / 304 support.
	 *
	 * @return string|null MW timestamp, or null if the category is empty
	 */
	public function getLastModified(): ?string {
		return $this->getData()['lastModified'];
	}

	/**
	 * Get the parent page of most outline pages, so that new outlines go next
	 * to the wiki's outlines. On a tie, the parent of the oldest outline wins.
	 * When no outline page is a subpage, it is a default page in the project namespace.
	 *
	 * @return string Prefixed title text, without the trailing slash. Empty if
	 *   the default message makes no valid title.
	 */
	public function getPagePrefix(): string {
		// Every outline page claims at least one key
		$pages = [];
		foreach ( $this->getData()['claims'] as $claimPages ) {
			$pages += $claimPages;
		}
		// Count from the oldest page, so that the stable sort keeps it first on a tie
		ksort( $pages );
		$counts = [];
		foreach ( $pages as $member ) {
			$fullName = $member->getPrefixedText();
			$slash = strrpos( $fullName, '/' );
			if ( $slash !== false ) {
				$parent = substr( $fullName, 0, $slash );
				$counts[$parent] = ( $counts[$parent] ?? 0 ) + 1;
			}
		}
		arsort( $counts );
		$parent = array_key_first( $counts );
		if ( $parent !== null ) {
			return (string)$parent;
		}
		$defaultTitle = $this->titleFactory->makeTitleSafe(
			NS_PROJECT,
			$this->contentMessage( self::DEFAULT_PAGE_PREFIX_MESSAGE )->text()
		);
		return $defaultTitle ? $defaultTitle->getPrefixedText() : '';
	}

	/**
	 * @return array{outlines: array, generic: ?array, lastModified: ?string, claims: array<string,array<int,Title>>}
	 */
	private function getData(): array {
		$this->cache ??= $this->fetchData();
		return $this->cache;
	}

	/**
	 * Fetch all outlines and the max page_touched timestamp from page props.
	 *
	 * When several outlines claim the same Q-ID, the outline with the lowest page ID
	 * (the oldest page) owns it. The other outlines lose that Q-ID, and outlines
	 * that lose all their Q-IDs are left out (T424186).
	 *
	 * This does not include the default generic outline. It is built from
	 * messages only when a caller needs it, because parsing the messages is
	 * not free and most callers do not need them.
	 *
	 * @return array{outlines: array, generic: ?array, lastModified: ?string, claims: array<string,array<int,Title>>}
	 */
	private function fetchData(): array {
		$categoryTitle = $this->titleFactory->makeTitle( NS_CATEGORY, $this->getCategoryName() );
		$members = $this->getCategoryMembers( $categoryTitle );

		$memberList = [];
		$lastModified = null;
		foreach ( $members as $member ) {
			$touched = $member->getTouched();
			if ( $touched !== null && ( $lastModified === null || $touched > $lastModified ) ) {
				$lastModified = $touched;
			}
			$memberList[] = $member;
		}

		$propsById = $this->pageProps->getProperties( $memberList, 'articleguidance-data' );

		$pages = [];
		$claims = [];
		foreach ( $memberList as $member ) {
			$pageId = $member->getArticleID();
			if ( !isset( $propsById[$pageId] ) ) {
				continue;
			}
			$pageData = json_decode( $propsById[$pageId], true );
			if ( !is_array( $pageData ) ) {
				continue;
			}
			$pages[$pageId] = [ $member, $pageData ];
			foreach ( self::getClaimKeys( $pageData ) as $claimKey ) {
				$claims[$claimKey][$pageId] = $member;
			}
		}

		$outlines = [];
		foreach ( $pages as $pageId => [ $member, $pageData ] ) {
			$isOwner = static fn ( string $claimKey ) => min( array_keys( $claims[$claimKey] ) ) === $pageId;
			$isGeneric = (bool)( $pageData['generic'] ?? false );
			$allArticleTypes = self::getArticleTypes( $pageData );
			$articleTypes = array_values( array_filter(
				$allArticleTypes,
				static fn ( array $typeEntry ) => $isOwner( $typeEntry['id'] )
			) );
			if ( $isGeneric ? !$isOwner( self::GENERIC_ARTICLE_TYPE ) : $articleTypes === [] ) {
				continue;
			}
			$primary = $articleTypes[0] ?? null;
			if ( $primary !== null && array_key_exists( 'itemDescription', $primary ) ) {
				$description = $primary['itemDescription'];
				$image = $primary['itemImage'] ?? null;
			} elseif ( $primary === null || $primary['id'] === $allArticleTypes[0]['id'] ) {
				$description = $pageData['description'] ?? null;
				$image = $pageData['image'] ?? null;
			} else {
				// The top-level fields of an older blob describe an item that another
				// outline owns. Two outlines would show the same description and image.
				$description = null;
				$image = null;
			}
			// Capitalize the first letter at read time so labels persisted in
			// page_props before the capitalization fix (T427201) are corrected
			// without waiting for the pages to be re-parsed. The page title is
			// the last resort: a blob has no label only if it predates the
			// label key, and such a blob always has an article type. The title
			// keeps a blob with neither from getting an empty label.
			$label = $this->contentLanguage->ucfirst(
				$pageData['label'] ?? $primary['id'] ?? $member->getPrefixedText()
			);
			$outlines[] = [
				'title' => $member->getPrefixedText(),
				'pageId' => $pageId,
				'label' => $label,
				'description' => $description ?? '',
				'articleTypes' => array_map(
					static fn ( array $typeEntry ) => array_diff_key( $typeEntry, self::ITEM_FIELDS ),
					$articleTypes
				),
				'generic' => $isGeneric,
				'instructions' => $pageData['instructions'] ?? null,
				'thumbnail' => $image,
				'notabilityRisk' => $pageData['notabilityRisk'] ?? [],
				'notabilityThresholds' => $pageData['notabilityThresholds'] ?? [],
				'recommendedSources' => $pageData['recommendedSources'] ?? [],
				'discouragedSources' => $pageData['discouragedSources'] ?? [],
			];
		}

		// A wiki generic outline replaces the default one (T437432)
		$generic = null;
		foreach ( $outlines as $outline ) {
			if ( $outline['generic'] ) {
				$generic = $outline;
				break;
			}
		}

		return [
			'outlines' => $outlines,
			'generic' => $generic,
			'lastModified' => $lastModified,
			'claims' => $claims,
		];
	}

	private function getDefaultGenericOutline(): array {
		$this->defaultGenericOutline ??= $this->buildDefaultGenericOutline();
		return $this->defaultGenericOutline;
	}

	/**
	 * Build the default generic outline from i18n messages (T437432).
	 *
	 * It has the same keys as an outline read from page props. The default
	 * key tells it apart from a wiki generic outline.
	 *
	 * @return array
	 */
	private function buildDefaultGenericOutline(): array {
		return [
			'title' => self::DEFAULT_GENERIC_OUTLINE_TITLE,
			'pageId' => null,
			'label' => '',
			'description' => '',
			'articleTypes' => [],
			'generic' => true,
			'default' => true,
			'instructions' => $this->contentMessage( self::DEFAULT_INSTRUCTIONS_MESSAGE )->parse(),
			'thumbnail' => null,
			'notabilityRisk' => self::DEFAULT_NOTABILITY_RISK,
			'notabilityThresholds' => [],
			'recommendedSources' => [
				'info' => $this->parseMessages( self::DEFAULT_RECOMMENDED_SOURCE_MESSAGES ),
				'urls' => [],
			],
			'discouragedSources' => [
				'info' => $this->parseMessages( self::DEFAULT_DISCOURAGED_SOURCE_MESSAGES ),
				'urls' => [],
			],
		];
	}

	/**
	 * Write the default generic outline as the wikitext of an outline page, so
	 * a wiki can start its own generic outline from it.
	 *
	 * @return string Outline wikitext: the tag with the guidance, then the article skeleton
	 */
	public function getDefaultGenericOutlineWikitext(): string {
		$lines = [
			'<article-guidance article-type="' . self::GENERIC_ARTICLE_TYPE . '" notability-risk="' .
				implode( ' ', self::DEFAULT_NOTABILITY_RISK ) . '">',
			'',
			'<instructions>',
		];
		$instructions = $this->contentMessage( self::DEFAULT_INSTRUCTIONS_MESSAGE );
		if ( !$instructions->isDisabled() ) {
			$lines[] = $instructions->plain();
		}
		$lines[] = '</instructions>';
		foreach ( [
			'recommended-sources' => self::DEFAULT_RECOMMENDED_SOURCE_MESSAGES,
			'discouraged-sources' => self::DEFAULT_DISCOURAGED_SOURCE_MESSAGES,
		] as $tagName => $keys ) {
			$lines[] = '';
			$lines[] = "<$tagName>";
			foreach ( $keys as $key ) {
				$message = $this->contentMessage( $key );
				if ( !$message->isDisabled() ) {
					$lines[] = '  <info>' . $message->plain() . '</info>';
				}
			}
			$lines[] = "</$tagName>";
		}
		$lines[] = '';
		$lines[] = '</article-guidance>';
		$lines[] = '';

		$skeleton = $this->contentMessage( 'articleguidance-default-outline-preload' );
		if ( !$skeleton->isDisabled() ) {
			$lines[] = $skeleton->plain();
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Parse messages. A message that is disabled ("-") or empty is left out,
	 * so that a translation or an on-wiki override can remove a tip.
	 *
	 * @param string[] $keys Message keys
	 * @return string[] Parsed HTML of each message that is not left out
	 */
	private function parseMessages( array $keys ): array {
		$html = [];
		foreach ( $keys as $key ) {
			$message = $this->contentMessage( $key );
			if ( !$message->isDisabled() ) {
				$html[] = $message->parse();
			}
		}
		return $html;
	}

	private function contentMessage( string $key ): Message {
		return wfMessage( $key )->inContentLanguage();
	}

	/**
	 * Get category members for the given category title.
	 *
	 * Protected to allow overriding in tests.
	 *
	 * @param Title $categoryTitle
	 * @return iterable<Title>
	 */
	protected function getCategoryMembers( Title $categoryTitle ): iterable {
		$category = Category::newFromTitle( $categoryTitle );
		return $category->getMembers();
	}

	private function getCategoryName(): string {
		return wfMessage( 'articleguidance-tracking-category' )
			->inContentLanguage()
			->text();
	}
}
