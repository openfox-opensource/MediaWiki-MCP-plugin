<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Mcp\Tools;

final class UploadFileTool extends NotImplementedFileTool {

	public function getName(): string {
		return 'upload-file';
	}

	public function getDescription(): string {
		return 'Not implemented yet. Uploading new files is planned for a future release; '
			. 'this tool is registered for API-discovery purposes only. Do not call it — '
			. 'calling it always fails.';
	}
}
