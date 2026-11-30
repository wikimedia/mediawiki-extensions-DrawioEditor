<?php

namespace MediaWiki\Extension\DrawioEditor\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\DrawioEditor\FilenameSanitizer;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\DrawioEditor\FilenameSanitizer
 */
class FilenameSanitizerTest extends MediaWikiUnitTestCase {

	/**
	 * @dataProvider provideFilenames
	 */
	public function testSanitize(
		string $illegalChars,
		array $allowedChars,
		string $filename,
		string $expected
	): void {
		$config = new HashConfig( [ 'IllegalFileChars' => $illegalChars ] );
		$registry = $this->createStub( ExtensionRegistry::class );
		$registry->method( 'getAttribute' )->willReturnMap( [
			[ 'DrawioEditorAllowedFilenameChars', $allowedChars ],
		] );

		$sanitizer = new FilenameSanitizer( $config, $registry );
		$this->assertSame( $expected, $sanitizer->sanitize( $filename ) );
	}

	public static function provideFilenames(): array {
		$default = ':\\/\\\\';
		return [
			'No exception replaces the colon' => [
				$default, [], 'Project:Diagram', 'Project-Diagram'
			],
			'CLI: colon still in the illegal character list' => [
				$default, [ ':' ], 'Project:Diagram', 'Project:Diagram'
			],
			'Web: colon already removed by NSFileRepo' => [
				'\\/\\\\', [ ':' ], 'Project:Diagram', 'Project:Diagram'
			],
			'Colon exception leaves both path separators illegal' => [
				$default, [ ':' ], 'A:B/C\\D', 'A:B-C-D'
			],
			'Exceptions cannot override title restrictions' => [
				$default, [ '#' ], 'A#B', 'A-B'
			],
			'Multiple literal exceptions' => [
				':;\\/\\\\', [ ':', ';' ], 'A:B;C', 'A:B;C'
			],
		];
	}
}
