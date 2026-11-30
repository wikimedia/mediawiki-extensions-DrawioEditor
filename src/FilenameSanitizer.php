<?php

namespace MediaWiki\Extension\DrawioEditor;

use MediaWiki\Config\Config;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

class FilenameSanitizer {
	public function __construct(
		private readonly Config $config,
		private readonly ExtensionRegistry $registry
	) {
	}

	/**
	 * Like wfStripIllegalFilenameChars(), but allows extensions to exempt individual
	 * _literal_, _unescaped_ characters from regex $wgIllegalFileChars through the
	 * DrawioEditorAllowedFilenameChars attribute. Title restrictions still apply.
	 *
	 * This keeps the result independent of runtime changes to $wgIllegalFileChars,
	 * which may differ between web and CLI (e.g. NSFileRepo allowing ':' only on web).
	 *
	 * @param string $name Filename to process
	 * @return string
	 */
	public function sanitize( string $name ): string {
		$illegalFileChars = $this->config->get( 'IllegalFileChars' );
		$allowedChars = $this->registry->getAttribute( 'DrawioEditorAllowedFilenameChars' );

		$illegalFileChars = str_replace( $allowedChars, '', $illegalFileChars ?? '' );
		$illegalFileChars = $illegalFileChars ? "|[" . $illegalFileChars . "]" : '';
		$name = preg_replace(
			"/[^" . Title::legalChars() . "]" . $illegalFileChars . "/",
			'-',
			$name
		);
		return wfBaseName( $name );
	}
}
