window.drawioeditor = window.drawioeditor || {};

drawioeditor.FilenameProcessor = function () {};

OO.initClass( drawioeditor.FilenameProcessor );

/**
 * Suggests initial filename for DrawIO diagram
 *
 * @return {string}
 */
drawioeditor.FilenameProcessor.prototype.initializeFilename = function () {
	const title = mw.config.get( 'wgTitle' ) || mw.msg( 'drawioeditor-ve-drawio-tag-name-placeholder' );
	let filename = title + '-' + ( Math.floor( Math.random() * 100000000 ) + 1 );
	// filename must only contain alphanumeric characters, dashes and underscores
	filename = this.sanitizeFilename( filename );

	return filename;
};

/**
 * Fired after each filename change.
 * Checks if string could be a valid filename
 *
 * @param {string} filename
 * @return {boolean}
 */
drawioeditor.FilenameProcessor.prototype.validateFilename = function ( filename ) {
	if ( filename === '' ) {
		return false;
	}
	// Brace expressions ({{{param}}}, magic words, parser functions, templates) are
	// expanded server-side; replace innermost first to support nesting.
	// Must match ValidateDrawioFilename::isValidFilename
	let previous;
	do {
		previous = filename;
		filename = filename.replace( /\{\{\{[^{}]*\}\}\}|\{\{[^{}]*\}\}/g, '_' );
	} while ( filename !== previous );
	// Must match ValidateDrawioFilename::FILENAME_PATTERN (PHP \w with /u is Unicode-aware)
	return /^[\p{L}\p{N}_,\-.\s:]+$/u.test( filename );
};

/**
 * Sanitizes specified string to be a valid filename.
 *
 * @param {string} filename
 * @return {string}
 */
drawioeditor.FilenameProcessor.prototype.sanitizeFilename = function ( filename ) {
	// filename must only contain alphanumeric characters, and underscores
	filename = filename.replace( /[^a-zA-Z0-9_-]/g, '_' );

	return filename;
};
