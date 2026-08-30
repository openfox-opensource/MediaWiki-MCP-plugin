<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

final class UploadFileFromUrlTool extends NotImplementedFileTool {

	public function getName(): string {
		return 'upload-file-from-url';
	}

	public function getDescription(): string {
		return 'Not implemented yet. Uploading files from a URL is planned for a future '
			. 'release; this tool is registered for API-discovery purposes only. Do not '
			. 'call it — calling it always fails.';
	}
}
