<?php

namespace MediaWiki\Extension\DrawioEditor\Hook;

use MediaWiki\Content\Content;
use MediaWiki\Content\TextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Hook\EditFilterMergedContentHook;
use MediaWiki\User\User;
use StatusValue;

class ValidateDrawioFilename implements EditFilterMergedContentHook {

	private const FILENAME_PATTERN = '/^[\w,\-.\s:]+$/u';

	/** Innermost {{{param}}} or {{magic word / parser function / template}} */
	private const BRACE_EXPRESSION_PATTERN = '/\{\{\{[^{}]*\}\}\}|\{\{[^{}]*\}\}/';

	/**
	 * @inheritDoc
	 */
	public function onEditFilterMergedContent(
		IContextSource $context,
		Content $content,
		StatusValue $status,
		$summary,
		User $user,
		$minoredit
	) {
		if ( !( $content instanceof TextContent ) ) {
			return;
		}

		$text = $content->getText();
		$invalidNames = $this->findInvalidDrawioFilenames( $text );
		if ( $invalidNames ) {
			$status->fatal(
				'drawioeditor-error-invalid-filename',
				implode( ', ', $invalidNames )
			);
			return false;
		}
	}

	/**
	 * @param string $text
	 * @return string[]
	 */
	private function findInvalidDrawioFilenames( string $text ): array {
		$invalidNames = [];

		// Match <drawio filename="..." /> and <bs:drawio filename="..." />
		if ( preg_match_all(
			'/<(?:bs:)?drawio\b[^>]*?\bfilename\s*=\s*"([^"]*)"[^>]*\/?>/i',
			$text,
			$matches
		) ) {
			foreach ( $matches[1] as $name ) {
				if ( !$this->isValidFilename( $name ) ) {
					$invalidNames[] = $name;
				}
			}
		}

		// Match <drawio filename=value /> without quotes
		if ( preg_match_all(
			'/<(?:bs:)?drawio\b[^>]*?\bfilename\s*=\s*([^\s"\/>][^\s\/>]*)/i',
			$text,
			$matches
		) ) {
			foreach ( $matches[1] as $name ) {
				if ( !$this->isValidFilename( $name ) ) {
					$invalidNames[] = $name;
				}
			}
		}

		// Match {{#drawio:filename|...}} legacy parser function,
		// where filename may contain nested (balanced) brace expressions
		if ( preg_match_all(
			'/\{\{#drawio:\s*((?:[^|{}]++|(?<brace>\{(?:[^{}]++|(?&brace))*\}))+)/i',
			$text,
			$matches
		) ) {
			foreach ( $matches[1] as $name ) {
				$name = trim( $name );
				if ( $name !== '' && !$this->isValidFilename( $name ) ) {
					$invalidNames[] = $name;
				}
			}
		}

		return array_unique( $invalidNames );
	}

	/**
	 * Brace expressions are expanded on render, so they are replaced by a valid
	 * placeholder (innermost first, to support nesting) before checking the rest
	 *
	 * @param string $name
	 * @return bool
	 */
	private function isValidFilename( string $name ): bool {
		do {
			$name = preg_replace( self::BRACE_EXPRESSION_PATTERN, '_', $name, -1, $count );
		} while ( $count > 0 );
		return (bool)preg_match( self::FILENAME_PATTERN, $name );
	}
}
