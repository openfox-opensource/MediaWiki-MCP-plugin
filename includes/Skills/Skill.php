<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

/**
 * One extension-bundled best-practice guide, per the draft
 * io.modelcontextprotocol/skills extension SEP — see the Phase 5 design
 * spec §3.4. v1 is single-file only: getRawContent() is the whole skill.
 */
final class Skill {

	private string $name;
	private string $description;
	private string $uri;
	private string $rawContent;

	public function __construct( string $name, string $description, string $uri, string $rawContent ) {
		$this->name = $name;
		$this->description = $description;
		$this->uri = $uri;
		$this->rawContent = $rawContent;
	}

	public function getName(): string {
		return $this->name;
	}

	public function getUri(): string {
		return $this->uri;
	}

	public function getRawContent(): string {
		return $this->rawContent;
	}

	/** The skills/list and skills/get entry shape. */
	public function toArray(): array {
		return [
			'uri' => $this->uri,
			'frontmatter' => [
				'name' => $this->name,
				'description' => $this->description,
			],
			'resources' => [
				[
					'uri' => $this->uri,
					'digest' => 'sha256:' . hash( 'sha256', $this->rawContent ),
					'size' => strlen( $this->rawContent ),
				],
			],
		];
	}
}
