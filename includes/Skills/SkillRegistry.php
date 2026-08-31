<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Skills;

/**
 * Scans a directory of "<name>/SKILL.md" files at construction and holds
 * them in memory — built fresh per request, matching this server's
 * stateless architecture (see McpPostHandler::buildToolRegistry() for the
 * established pattern this mirrors).
 */
final class SkillRegistry {

	/** @var array<string, Skill> URI => Skill */
	private array $skills = [];

	public function __construct( string $skillsDirectory ) {
		foreach ( glob( $skillsDirectory . '/*/SKILL.md' ) ?: [] as $path ) {
			$skill = self::loadSkill( $path );
			if ( $skill !== null ) {
				$this->skills[$skill->getUri()] = $skill;
			}
		}
	}

	private static function loadSkill( string $path ): ?Skill {
		$raw = file_get_contents( $path );
		if ( $raw === false ) {
			return null;
		}

		$frontmatter = self::parseFrontmatter( $raw );
		if ( $frontmatter === null || !isset( $frontmatter['name'] ) || !isset( $frontmatter['description'] )
			|| $frontmatter['name'] === '' || $frontmatter['description'] === ''
		) {
			return null;
		}

		$name = $frontmatter['name'];
		return new Skill( $name, $frontmatter['description'], "skill://$name/SKILL.md", $raw );
	}

	/** @return array<string,string>|null Null if no frontmatter block is found at all. */
	private static function parseFrontmatter( string $raw ): ?array {
		if ( !preg_match( '/\A---\r?\n(.*?)\r?\n---\r?\n/s', $raw, $matches ) ) {
			return null;
		}

		$fields = [];
		foreach ( explode( "\n", $matches[1] ) as $line ) {
			if ( preg_match( '/^([A-Za-z0-9_-]+):\s*(.*)$/', trim( $line ), $lineMatch ) ) {
				$fields[$lineMatch[1]] = trim( $lineMatch[2], " \t\"'" );
			}
		}
		return $fields;
	}

	public function has( string $uri ): bool {
		return isset( $this->skills[$uri] );
	}

	public function get( string $uri ): ?Skill {
		return $this->skills[$uri] ?? null;
	}

	/** @return Skill[] */
	public function list(): array {
		return array_values( $this->skills );
	}
}
