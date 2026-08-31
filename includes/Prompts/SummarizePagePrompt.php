<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Prompts;

final class SummarizePagePrompt implements Prompt {

	public function getName(): string {
		return 'summarize-page';
	}

	public function getDescription(): string {
		return 'Summarize a wiki page: fetches it with get-page and produces a concise summary.';
	}

	public function getArguments(): array {
		return [
			[ 'name' => 'title', 'description' => 'Page title to summarize.', 'required' => true ],
		];
	}

	public function getMessages( array $arguments ): array {
		$title = (string)( $arguments['title'] ?? '' );
		return [
			[
				'role' => 'user',
				'content' => [
					'type' => 'text',
					'text' => "Use the get-page tool to fetch \"$title\", then write a concise "
						. 'summary (2-4 sentences) of its content.',
				],
			],
		];
	}
}
