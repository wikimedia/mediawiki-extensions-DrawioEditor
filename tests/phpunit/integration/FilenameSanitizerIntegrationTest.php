<?php

namespace MediaWiki\Extension\DrawioEditor\Tests;

use MediaWiki\Extension\DrawioEditor\FilenameSanitizer;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\DrawioEditor\FilenameSanitizer
 */
class FilenameSanitizerIntegrationTest extends MediaWikiIntegrationTestCase {

	public function testMatchesCoreWithoutExceptions(): void {
		$sanitizer = new FilenameSanitizer(
			$this->getServiceContainer()->getMainConfig(),
			new ExtensionRegistry()
		);
		$filename = 'Project:My/Diagram\\Draft#1';
		$this->assertSame( wfStripIllegalFilenameChars( $filename ), $sanitizer->sanitize( $filename ) );
	}
}
