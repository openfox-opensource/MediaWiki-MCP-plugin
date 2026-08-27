<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

use MediaWiki\Permissions\Authority;

final class WhoamiTool implements Tool {

	public function getName(): string {
		return 'whoami';
	}

	public function getDescription(): string {
		return 'Report which wiki user, if any, the current request is authenticated as. '
			. 'Useful after authenticating via OAuth to confirm which account a token resolved to.';
	}

	public function getInputSchema(): array {
		// No arguments. `properties` must serialize as a JSON object ({}),
		// not an array ([]) — an empty PHP array would encode as the latter,
		// which violates the JSON Schema "object" type this represents.
		return [
			'type' => 'object',
			'properties' => (object)[],
		];
	}

	public function execute( array $arguments, Authority $authority ): ToolResult {
		if ( !$authority->isRegistered() ) {
			return ToolResult::text( 'Not authenticated (anonymous request).' );
		}

		$user = $authority->getUser();
		return ToolResult::text(
			'Authenticated as ' . $user->getName() . ' (user ID ' . $user->getId() . ').'
		);
	}
}
