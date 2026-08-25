<?php

declare( strict_types = 1 );

use MediaWiki\Extension\Mcp\Auth\RequestAuthenticator;
use MediaWiki\MediaWikiServices;

return [
	'Mcp.RequestAuthenticator' => static function ( MediaWikiServices $services ): RequestAuthenticator {
		return new RequestAuthenticator(
			$services->getMainConfig(),
			$services->getUserFactory()
		);
	},
];
