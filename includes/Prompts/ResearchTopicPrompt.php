<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

final class ResearchTopicPrompt implements Prompt {

	public function getName(): string {
		return 'research-topic';
	}

	public function getDescription(): string {
		return 'Research a topic on this wiki: search-page for relevant pages, read the best '
			. 'matches, and synthesize an answer.';
	}

	public function getArguments(): array {
		return [
			[ 'name' => 'topic', 'description' => 'Topic to research.', 'required' => true ],
		];
	}

	public function getMessages( array $arguments ): array {
		$topic = (string)( $arguments['topic'] ?? '' );
		return [
			[
				'role' => 'user',
				'content' => [
					'type' => 'text',
					'text' => "Use the search-page tool to find pages about \"$topic\", read the most "
						. 'relevant results with get-page, and synthesize an answer from their content.',
				],
			],
		];
	}
}
