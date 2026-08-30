<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;

final class UpdatePageTool implements Tool, WriteTool {

	private TitleFactory $titleFactory;
	private WikiPageFactory $wikiPageFactory;
	private ParserFactory $parserFactory;
	private EditSummarySignature $editSummarySignature;

	public function __construct(
		TitleFactory $titleFactory,
		WikiPageFactory $wikiPageFactory,
		ParserFactory $parserFactory,
		EditSummarySignature $editSummarySignature
	) {
		$this->titleFactory = $titleFactory;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->parserFactory = $parserFactory;
		$this->editSummarySignature = $editSummarySignature;
	}

	public function getName(): string {
		return 'update-page';
	}

	public function getDescription(): string {
		return 'Replace the content of an existing wiki page with new wikitext. '
			. 'Fails if the page does not exist — use create-page instead. '
			. 'Pass baseRevisionId (from get-page or get-revision) to detect and refuse '
			. 'an edit conflict if the page changed since you last read it. For a large page, '
			. 'pass section to update just one section (paired with get-page\'s section '
			. 'parameter, this avoids resending the whole page), or mode to append/prepend '
			. 'a delta instead of replacing. Requires authentication.';
	}

	public function getInputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'title' => [
					'type' => 'string',
					'description' => 'Title of the page to update, e.g. "Sandbox/Draft".',
				],
				'content' => [
					'type' => 'string',
					'description' => 'New wikitext. Replaces the whole page by default; replaces '
						. 'just that section (including its own heading line) when section is set; '
						. 'is added as a delta, with no separator inserted, when mode is set.',
				],
				'summary' => [
					'type' => 'string',
					'description' => 'Edit summary. '
						. $this->editSummarySignature->describeDefault( 'Updated' ),
				],
				'baseRevisionId' => [
					'type' => 'integer',
					'minimum' => 1,
					'description' => 'Revision ID this edit is based on. If the page\'s current '
						. 'revision differs, the edit is refused as a conflict instead of silently '
						. 'overwriting a newer change.',
				],
				'section' => [
					'type' => 'integer',
					'minimum' => 0,
					'description' => 'Section index to update instead of the whole page — 0 = '
						. 'lead, 1..N = heading sections, matching get-page\'s section parameter. '
						. 'A numeric string (e.g. "1") is also accepted. \'new\' is not supported '
						. '— use mode: \'append\' with content that begins with the heading '
						. 'instead, e.g. "\n\n== History ==\n\nBody."',
				],
				'mode' => [
					'type' => 'string',
					'enum' => [ 'append', 'prepend' ],
					'description' => 'Add content to the existing text instead of replacing it: '
						. '"append" to the end, "prepend" to the start. Combine with section to '
						. 'target one section — including every subsection nested under it, so '
						. '"append" lands after the last of those, not after the section\'s own '
						. 'prose. No separator is inserted between old and new text — include '
						. 'your own newlines.',
				],
				'removeSubsections' => [
					'type' => 'boolean',
					'description' => 'Confirms that replacing section\'s content is meant to '
						. 'remove the subsections nested under it — MediaWiki removes those '
						. 'along with the section otherwise. Required only when section is set '
						. '(and not 0), mode is not set, and content has fewer of that section\'s '
						. 'existing subsections than it currently has.',
				],
			],
			'required' => [ 'title', 'content' ],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		$titleText = $arguments['title'] ?? null;
		if ( !is_string( $titleText ) || $titleText === '' ) {
			return ToolResult::error( 'A non-empty "title" argument is required.' );
		}

		$content = $arguments['content'] ?? null;
		if ( !is_string( $content ) || $content === '' ) {
			return ToolResult::error( 'A non-empty "content" argument is required.' );
		}

		$section = null;
		if ( array_key_exists( 'section', $arguments ) && $arguments['section'] !== null ) {
			$rawSection = $arguments['section'];
			if ( is_string( $rawSection ) && strtolower( $rawSection ) === 'new' ) {
				return ToolResult::error(
					'\'new\' is not supported — use mode: \'append\' with content that begins '
					. 'with the heading instead, e.g. "\n\n== History ==\n\nBody."'
				);
			}
			if ( is_int( $rawSection ) ) {
				$section = $rawSection;
			} elseif ( is_string( $rawSection ) && preg_match( '/^\d+$/', $rawSection ) ) {
				$section = (int)$rawSection;
			} else {
				return ToolResult::error(
					'"section" must be a non-negative integer (or numeric string).'
				);
			}
			if ( $section < 0 ) {
				return ToolResult::error(
					'"section" must be a non-negative integer (or numeric string).'
				);
			}
		}

		$mode = null;
		if ( array_key_exists( 'mode', $arguments ) && $arguments['mode'] !== null ) {
			$mode = $arguments['mode'];
			if ( $mode !== 'append' && $mode !== 'prepend' ) {
				return ToolResult::error( '"mode" must be "append" or "prepend".' );
			}
		}

		$removeSubsections = $arguments['removeSubsections'] ?? false;
		if ( !is_bool( $removeSubsections ) ) {
			return ToolResult::error( '"removeSubsections" must be a boolean.' );
		}

		$title = $this->titleFactory->newFromText( $titleText );
		if ( $title === null || !$title->exists() ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		// Build the updater up front and use grabParentRevision() — rather than a
		// RevisionLookup read, which hits a replica — as the source of truth for the
		// conflict check below. grabParentRevision() reads the primary DB and memoizes
		// the result as the same compare-and-swap token saveRevision() itself will use,
		// so the conflict check stays consistent with the actual save.
		$updater = $this->wikiPageFactory->newFromTitle( $title )->newPageUpdater( $authority );
		$parentRevision = $updater->grabParentRevision();
		if ( $parentRevision === null ) {
			return ToolResult::error( "Page not found: $titleText" );
		}

		if ( array_key_exists( 'baseRevisionId', $arguments ) ) {
			$baseRevisionId = $arguments['baseRevisionId'];
			if ( !is_int( $baseRevisionId ) || $baseRevisionId < 1 ) {
				return ToolResult::error( '"baseRevisionId" must be a positive integer.' );
			}
			if ( $baseRevisionId !== $parentRevision->getId() ) {
				return ToolResult::error(
					"Edit conflict: $titleText has been modified since revision $baseRevisionId "
					. '(current revision is ' . $parentRevision->getId() . '). '
					. 'Re-fetch the page and try again.'
				);
			}
		}

		if ( !$authority->authorizeWrite( 'edit', $title ) ) {
			return ToolResult::error( 'You do not have permission to edit this page.' );
		}

		$summary = $arguments['summary'] ?? null;
		$summaryText = is_string( $summary ) && $summary !== ''
			? $this->editSummarySignature->append( $summary )
			: $this->editSummarySignature->defaultFor( 'Updated' );

		if ( $section === null && $mode === null ) {
			$newContent = new WikitextContent( $content );
		} else {
			$parentContent = $parentRevision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC, $authority );
			if ( $parentContent === null ) {
				return ToolResult::error( "Content of $titleText is not accessible." );
			}

			$wikiPage = $this->wikiPageFactory->newFromTitle( $title );

			if ( $section !== null ) {
				if ( !$wikiPage->supportsSections() ) {
					return ToolResult::error( "$titleText's content model does not support sections." );
				}
				$targetContent = $parentContent->getSection( (string)$section );
				if ( !$targetContent ) {
					return ToolResult::error( "Section $section not found in $titleText." );
				}
			} else {
				$targetContent = $parentContent;
			}

			$targetText = $targetContent instanceof TextContent
				? $targetContent->getText()
				: $targetContent->serialize();

			$newText = $mode === null
				? $content
				: ( $mode === 'append' ? $targetText . $content : $content . $targetText );

			if ( $section === null ) {
				$newContent = new WikitextContent( $newText );
			} else {
				if ( $mode === null && !$removeSubsections ) {
					$guardError = $this->checkSubsectionRemoval( $parentContent, $section, $newText, $title );
					if ( $guardError !== null ) {
						return ToolResult::error( $guardError );
					}
				}
				$newContent = $wikiPage->replaceSectionAtRev(
					$section,
					new WikitextContent( $newText ),
					'',
					$parentRevision->getId()
				);
				if ( $newContent === null ) {
					return ToolResult::error( "Failed to merge section $section into $titleText." );
				}
			}
		}

		$updater->setContent( SlotRecord::MAIN, $newContent );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( $summaryText ), EDIT_UPDATE );
		$status = $updater->getStatus();

		if ( !$status->isOK() ) {
			return ToolResult::error( "Failed to update $titleText: " . $status->getMessage()->text() );
		}

		if ( !$updater->wasRevisionCreated() ) {
			// A "null edit": the submitted content is identical to the current revision, so
			// PageUpdater took the no-change branch. This is a successful no-op, not a failure.
			return ToolResult::text(
				"No change to $titleText — submitted content is identical to the current revision."
			);
		}

		$revision = $status->getNewRevision();
		return ToolResult::text( "Updated $titleText (revision " . $revision->getId() . ').' );
	}

	/**
	 * Replacing a section replaces everything nested under it (MediaWiki's own
	 * Parser::extractSections breaks on curLevel <= targetLevel). Refuse a plain
	 * section replace whose new content has fewer of those nested headings than
	 * the section currently has, unless the caller confirms the loss is deliberate.
	 * Not applied to mode=append/prepend (which can only add text, never drop
	 * existing headings) or to section 0 (the lead, which cannot have subsections).
	 *
	 * This is a heading COUNT comparison, not identity — renaming, reordering, or
	 * promoting/demoting heading levels while keeping the same number of deeper
	 * headings all pass silently, matching the upstream tool this mirrors. It also
	 * only counts headings a caller could plausibly carry back in plain wikitext:
	 * a raw <hN> HTML heading or a template-transcluded subsection has no numeric
	 * section index, so it is invisible to this check on both sides — replacing a
	 * section that has one of those as its only nested heading is NOT refused, and
	 * silently drops it, same as calling MediaWiki's own section-edit API would.
	 *
	 * @return string|null Error message, or null if the edit is safe to proceed.
	 */
	private function checkSubsectionRemoval(
		Content $currentPageContent,
		int $section,
		string $newSectionText,
		Title $title
	): ?string {
		if ( $section === 0 ) {
			return null;
		}

		$currentText = $currentPageContent instanceof TextContent
			? $currentPageContent->getText()
			: $currentPageContent->serialize();

		$currentToc = $this->parserFactory->create()
			->parse( $currentText, $title, ParserOptions::newFromAnon() )
			->getTOCData();
		if ( $currentToc === null ) {
			return null;
		}

		$children = array_values( array_filter(
			$this->childrenOf( $currentToc->getSections(), (string)$section ),
			static function ( $entry ) {
				return (bool)preg_match( '/^[1-9]\d*$/', $entry->index );
			}
		) );
		if ( $children === [] ) {
			return null;
		}

		$parentEntry = null;
		foreach ( $currentToc->getSections() as $entry ) {
			if ( $entry->index === (string)$section ) {
				$parentEntry = $entry;
				break;
			}
		}
		if ( $parentEntry === null ) {
			return null;
		}

		$newToc = $this->parserFactory->create()
			->parse( $newSectionText, $title, ParserOptions::newFromAnon() )
			->getTOCData();
		$carriedBack = 0;
		if ( $newToc !== null ) {
			foreach ( $newToc->getSections() as $entry ) {
				if ( $entry->hLevel > $parentEntry->hLevel && preg_match( '/^[1-9]\d*$/', $entry->index ) ) {
					$carriedBack++;
				}
			}
		}
		if ( $carriedBack >= count( $children ) ) {
			return null;
		}

		$count = count( $children );
		$names = implode( ', ', array_map( static function ( $entry ) {
			return $entry->line;
		}, $children ) );

		return "Section $section ({$parentEntry->line}) currently has $count nested subsection"
			. ( $count === 1 ? '' : 's' ) . ": $names. The content supplied appears to have fewer "
			. '— MediaWiki removes subsections along with a replaced section. Include them in '
			. 'content to keep them, or pass removeSubsections: true if dropping them is intended.';
	}

	/**
	 * @param \Wikimedia\Parsoid\Core\SectionMetadata[] $sections Flat, document-order section list.
	 * @return \Wikimedia\Parsoid\Core\SectionMetadata[] Entries nested under $index.
	 */
	private function childrenOf( array $sections, string $index ): array {
		$position = null;
		foreach ( $sections as $i => $entry ) {
			if ( $entry->index === $index ) {
				$position = $i;
				break;
			}
		}
		if ( $position === null ) {
			return [];
		}

		$parentLevel = $sections[$position]->hLevel;
		$children = [];
		for ( $i = $position + 1, $count = count( $sections ); $i < $count; $i++ ) {
			if ( $sections[$i]->hLevel <= $parentLevel ) {
				break;
			}
			$children[] = $sections[$i];
		}
		return $children;
	}
}
