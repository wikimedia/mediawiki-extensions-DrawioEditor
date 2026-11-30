<?php

namespace MediaWiki\Extension\DrawioEditor;

use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DrawioEditor\MXDocumentExtractor\PNG;
use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\FileRepo;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

class DrawioEditor {

	/**
	 * @var Config
	 */
	protected $config;

	/**
	 * @var MediaWikiServices
	 */
	protected $services;

	public function __construct() {
		$this->services = MediaWikiServices::getInstance();
		$this->config = $this->services->getMainConfig();
	}

	/**
	 * Parser hook handler for <drawio>
	 *
	 * @param string|null $data A string with the content of the tag, or null.
	 * @param array $attribs The attributes of the tag.
	 * @param Parser $parser Parser instance available to render
	 *                             wikitext into html, or parser methods.
	 * @param PPFrame $frame Can be used to see what template
	 *                             arguments ({{{1}}}) this hook was used with.
	 *
	 * @return string HTML to insert in the page.
	 */
	public function parseExtension( $data, array $attribs, Parser $parser, PPFrame $frame ) {
		// Extract name as option from tag <drawio filename=FileName .../>
		$name = array_key_exists( 'filename', $attribs )
			? $attribs[ 'filename' ]
			: null;

		// Call general parse-generator routine
		return $this->parse( $parser, $name, $attribs );
	}

	/**
	 * Parser hook handler for {{drawio}}
	 *
	 * @param Parser &$parser Parser instance available to render
	 *                             wikitext into html, or parser methods.
	 * @param string|null $name File name of chart.
	 *
	 * @return array HTML to insert in the page.
	 */
	public function parseLegacyParserFunc( Parser &$parser, $name = null ) {
		/* parse named arguments */
		$opts = $this->parseLegacyOpts( array_slice( func_get_args(), 2 ) );

		// Call general parse-generator routine
		return $this->parse( $parser, $name, $opts );
	}

	/**
	 * Parser hook handler for {{#drawio-sketch:}}
	 *
	 * Identical to {@see parseLegacyParserFunc}, but forces the editor into
	 * draw.io's sketch mode.
	 *
	 * @param Parser &$parser Parser instance available to render
	 *                             wikitext into html, or parser methods.
	 * @param string|null $name File name of chart.
	 *
	 * @return array HTML to insert in the page.
	 */
	public function parseLegacyParserFuncSketch( Parser &$parser, $name = null ) {
		/* parse named arguments */
		$opts = $this->parseLegacyOpts( array_slice( func_get_args(), 2 ) );
		$opts[ 'sketch' ] = true;

		// Call general parse-generator routine
		return $this->parse( $parser, $name, $opts );
	}

	/**
	 * Parse the raw "key=value" arguments of a legacy parser function into an
	 * associative options array.
	 *
	 * @param array $rawopts
	 * @return array
	 */
	private function parseLegacyOpts( array $rawopts ): array {
		$opts = [];
		foreach ( $rawopts as $rawopt ) {
			$opt = explode( '=', $rawopt, 2 );
			$opts[ trim( $opt[ 0 ] ) ] = count( $opt ) === 2 ? trim( $opt[ 1 ] ) : true;
		}
		return $opts;
	}

	/**
	 * Generates the HTML required to embed a SVG/PNG DrawIO diagram, supports
	 * a few formatting options to control with width/height, and image format.
	 *
	 * @param Parser &$parser Parser instance available to render
	 *                             wikitext into html, or parser methods.
	 * @param string|null $name File name of chart.
	 * @param array $opts Further attributes as associative array:
	 *                             width, height, max-height, type.
	 *
	 * @return array HTML to insert in the page.
	 */
	public function parse( &$parser, $name, $opts ) {
		/* disable caching before any output is generated */
		$parser->getOutput()->updateCacheExpiry( 0 );

		$opt_type = $opts[ 'type' ] ?? $this->config->get( 'DrawioEditorImageType' );
		if ( !$this->isAllowedFileType( $opt_type ) ) {
			return $this->errorMessage( "\"$opt_type\" files are not permitted on this wiki" );
		}

		$opt_height = $opts[ 'height' ] ?? 'auto';
		$opt_width = $opts[ 'width' ] ?? '100%';
		$opt_max_width = $opts[ 'max-width' ] ?? false;
		$opt_alt = $opts[ 'alt' ] ?? false;
		$alignment = $opts[ 'alignment' ] ?? 'center';
		$edit_mode = $opts[ 'editmode' ] ?? $this->config->get( 'DrawioEditorDefaultEditmode' );
		$theme = $opts[ 'theme' ] ?? 'min';
		$sketch = !empty( $opts[ 'sketch' ] );

		/* process input */
		if ( $name == null || !strlen( $name ) ) {
			return $this->errorMessage( 'Usage Error' );
		}
		$opt_type = strtolower( $opt_type );
		if ( $opt_type === 'svg' ) {
			// allow fallback to png
			$tryTypes = [ 'svg', 'png' ];
		} elseif ( $opt_type === 'png' ) {
			$tryTypes = [ 'png' ];
		} else {
			return $this->errorMessage( 'Invalid type' );
		}

		$len_regex = '/^((0|auto|chart)|[0-9]+(\.[0-9]+)?(px|%|mm|cm|in|em|ex|pt|pc))$/';
		$len_regex_max = '/^((0|none|chart)|[0-9]+(\.[0-9]+)?(px|%|mm|cm|in|em|ex|pt|pc))$/';

		if ( !preg_match( $len_regex, $opt_height ) ) {
			return $this->errorMessage( 'Invalid height' );
		}
		if ( !preg_match( $len_regex, $opt_width ) ) {
			return self::errorMessage( 'Invalid width' );
		}

		if ( $opt_max_width ) {
			if ( !preg_match( '/%$/', $opt_width ) ) {
				return $this->errorMessage( 'max-width is only allowed when width is relative' );
			}
			if ( !preg_match( $len_regex_max, $opt_max_width ) ) {
				return $this->errorMessage( 'Invalid max-width' );
			}
		} else {
			$opt_max_width = 'chart';
		}

		$sanitizer = new FilenameSanitizer( $this->config, ExtensionRegistry::getInstance() );
		$name = $sanitizer->sanitize( $name );
		$dispname = htmlspecialchars( $name, ENT_QUOTES );

		if ( $opt_alt ) {
			$alt = htmlspecialchars( $opt_alt, ENT_QUOTES );
		} else {
			$alt = $name;
		}

		/* random id to reference html elements */
		$id = mt_rand();

		/* prepare image information */
		$repo = $this->services->getRepoGroup();
		$img = null;
		$img_name = "$name.$opt_type";

		foreach ( $tryTypes as $ext ) {
			foreach ( [ "$name.drawio.$ext", "$name.$ext" ] as $imgNameTry ) {
				$img = $repo->findFile( $imgNameTry );
				if ( $img ) {
					$opt_type = $ext;
					$img_name = $imgNameTry;
					break 2;
				}
			}
		}

		$noApproved = false;
		$latest_is_approved = true;

		$img_url_ts = '';
		$img_desc_url = '';
		$img_height = 0;
		$img_width = 0;

		if ( $img ) {
			$displayImage = $img;
			$userFactory = $this->services->getUserFactory();
			$hookRunner = $this->services->getHookContainer();
			$hookRunner->run( 'DrawioGetFile', [
				&$img,
				&$latest_is_approved,
				$userFactory->newFromUserIdentity( $parser->getUserIdentity() ),
				&$noApproved,
				&$displayImage
			] );
			if ( $displayImage !== false ) {
				$img_url_ts = $displayImage->getUrl();
				$ts = $displayImage->getTimestamp();
				if ( $ts ) {
					$img_url_ts .= "?t=$ts";
				}

				$img_desc_url = $displayImage->getDescriptionUrl();
				$img_height = $displayImage->getHeight() . 'px';
				$img_width = $displayImage->getWidth() . 'px';
			}
		}

		$css_img_height = $opt_height === 'chart' ? $img_height : $opt_height;
		$css_img_width = $opt_width === 'chart' ? $img_width : $opt_width;
		$css_img_max_width = $opt_max_width === 'chart' ? $img_width : $opt_max_width;

		/* get and check base url */
		$base_url = filter_var( $this->config->get( 'DrawioEditorBackendUrl' ),
			FILTER_VALIDATE_URL );
		if ( !$base_url ) {
			return $this->errorMessage( 'Invalid base url' );
		}

		// Edit link
		$editLabel = Message::newFromKey( 'edit' )->text();
		$attribs = [
			'class' => 'drawioeditor-edit',
			'title' => $editLabel,
			'data-target-id' => $id,
			'data-img-name' => $img_name,
			'data-edit-mode' => $edit_mode,
			'data-type' => $opt_type,
			'data-height' => $opt_height === 'chart' ? 'true' : 'false',
			'data-width' => $opt_width === 'chart' ? 'true' : 'false',
			'data-max-width' => $opt_max_width === 'chart' ? 'true' : 'false',
			'data-base-url' => $base_url,
			'data-latest-is-approved' => $latest_is_approved ? 'true' : 'false',
			'data-img-url' => $img ? $img->getUrl() : "",
			'data-theme' => $theme,
			'data-sketch' => $sketch ? 'true' : 'false'
		];
		$editLink = Html::element( 'a', $attribs, $editLabel );

		// Details link
		$detailsLabel = Message::newFromKey( 'drawioeditor-details' )->text();
		$detailsLink = Html::element( 'a', [ 'href' => $img_desc_url ], $detailsLabel );

		/* output begin */
		$output = Html::openElement( 'div' );

		$user = RequestContext::getMain()->getUser();
		$permisionManager = $this->services->getPermissionManager();
		$userHasRight = $permisionManager->userHasRight( $user, 'approverevisions' );

		if ( $noApproved ) {
			$output .= Html::element( 'p',
				[ 'class' => 'successbox' ],
				Message::newFromKey( 'drawioeditor-noapproved', $name )->text()
			);

			if ( $userHasRight ) {
				$output .= ' ' . Html::element( 'a',
					[ 'href' => $img_desc_url ],
					Message::newFromKey( 'drawioeditor-approve-link' )->text()
				);
			}

			global $egApprovedRevsBlankFileIfUnapproved;
			if ( $egApprovedRevsBlankFileIfUnapproved ) {
				$img = null;
				$editLink = '';
			}
		} else {
			if ( $img ) {
				if ( !$latest_is_approved ) {
					$output .= Html::element( 'p', [
						'class' => 'successbox',
						'id' => 'approved-displaywarning'
					], Message::newFromKey( 'drawioeditor-approved-displaywarning' )->text()
					);
				}
				if ( $userHasRight ) {
					$output .= ' ' . Html::element( 'a',
						[ 'href' => $img_desc_url ],
						Message::newFromKey( 'drawioeditor-changeapprove-link' )->text()
					);
				}
			}
		}

		// Build links section
		$links = [];
		if ( $editLink ) {
			$links[] = $editLink;
		}
		$links[] = $detailsLink;
		$linksSection = implode( ' | ', $links );

		/* div around the image */
		$output .= Html::openElement( 'div', [ 'id' => "drawio-img-box-$id" ] );

		/* display edit link */
		if ( !$this->isReadOnly( $img, $parser ) ) {
			$output .= Html::openElement( 'div', [
				'class' => 'mw-editdrawio-wrapper',
				'align' => 'right'
			] );
			$output .= Html::openElement( 'span', [ 'class' => 'mw-editdrawio' ] );
			$output .= Html::element( 'span',
				[ 'class' => 'mw-editsection-bracket' ],
				'['
			);
			$output .= $linksSection;
			$output .= Html::element( 'span',
				[ 'class' => 'mw-editsection-bracket' ],
				']'
			);
			$output .= Html::closeElement( 'span' );
			$output .= Html::closeElement( 'div' );
		}

		/* prepare image */
		$img_style = sprintf( 'height: %s; width: %s; max-width: %s;',
			$css_img_height, $css_img_width, $css_img_max_width );
		if ( !$img ) {
			$img_style .= ' display:none;';
		}

		$imgAttribs = [
			'id' => "drawio-img-$id",
			'title' => "drawio: $dispname",
			'style' => $img_style
		];

		if ( $opt_type === 'svg' ) {
			// Only set a source when there actually is one; an empty "data"
			// would make the <object> try to load the current page. The editor
			// fills this in on save (see updateImage() in ext.drawioeditor.js).
			if ( $img_url_ts !== '' ) {
				$imgAttribs['data'] = $img_url_ts;
			}
			$imgAttribs['type'] = 'image/svg+xml';
			$imgAttribs['aria-label'] = $alt;
		} elseif ( $opt_type === 'png' ) {
			if ( $img_url_ts !== '' ) {
				$imgAttribs['src'] = $img_url_ts;
			}
			$imgAttribs['alt'] = $alt;
		}

		$imageMap = null;
		if ( $img && $opt_type === 'png' ) {
			$mxDocumentExtractor = $this->getPNGMXDocumentExtractor( $img->getRepo() );
			$mxDocument = $mxDocumentExtractor->extractMXDocument( $img );
			$imageMapGenerator = new ImageMapGenerator();
			$imageMapName = "drawio-map-$id";
			$imageMap = $imageMapGenerator->generateImageMap( $mxDocument, $imageMapName );

			// Add usemap if an image map is generated
			$imgAttribs['usemap'] = "#$imageMapName";
		}

		/* Generate image HTML */
		if ( $opt_type === 'svg' ) {
			$img_html = Html::element( 'object', $imgAttribs );
		} elseif ( $opt_type === 'png' ) {
			$imgTag = Html::element( 'img', $imgAttribs );
			if ( $imageMap ) {
				// Don't wrap in file description link
				$img_html = $imgTag . $imageMap;
			} else {
				// Wrap in file description link
				$img_html = Html::rawElement( 'a', [
					'id' => "drawio-img-href-$id",
					'href' => $img_desc_url
				], $imgTag );
			}
		}

		// The image/object element must always be present in the DOM so the
		// editor can fill it in right after the first save, without requiring a
		// page reload. It stays hidden (display:none, see $img_style) until it
		// has content.
		$imgContainer = Html::rawElement( 'div',
			[ 'class' => "drawio-img-container drawio-align-$alignment" ],
			$img_html
		);

		/* output image and optionally a placeholder if the image does not exist yet */
		$placeholderClass = 'DrawioEditorInfoBox' . ( $sketch ? ' DrawioEditorInfoBox--sketch' : '' );
		if ( !$img && !$noApproved ) {
			// show placeholder next to the (still hidden) image element
			$output .= Html::rawElement( 'div', [
				'id' => "drawio-placeholder-$id",
				'class' => $placeholderClass
			], Html::element( 'b', [], $dispname ) );
			$output .= $imgContainer;
		} elseif ( $img && $displayImage === false ) {
			// show placeholder with failure message next to the hidden image element
			$output .= Html::rawElement( 'div', [
				'id' => "drawio-placeholder-$id",
				'class' => $placeholderClass
			], Html::element( 'b', [], Message::newFromKey(
				'drawioeditor-diagram-load-failed', $dispname
			)->text() ) );
			$output .= $imgContainer;
		} else {
			$output .= $imgContainer;
		}

		$output .= Html::closeElement( 'div' );

		/* editor and overlay divs, iframe is added by javascript on demand */
		$output .= Html::openElement( 'div', [
			'id' => "drawio-iframe-box-$id",
			'style' => 'display:none;'
		] );
		$output .= Html::element( 'div', [
			'id' => "drawio-iframe-overlay-$id",
			'class' => 'DrawioEditorOverlay',
			'style' => 'display:none;'
		] );
		$output .= Html::closeElement( 'div' );

		/* output end */
		$output .= Html::closeElement( 'div' );

		/*
		 * link the image to the ParserOutput, so that the mediawiki knows that
		 * it is used by the hosting page (through the DrawioEditor extension).
		 * Note: This only works if the page is edited after the image has been
		 * created (i.e. saved in the DrawioEditor for the first time).
		 */
		if ( $img ) {
			$parser->getOutput()->addImage( $img->getTitle()->getDBkey(), $img->getTimestamp(), $img->getSha1() );
		}

		$parser->getOutput()->addModules( [ 'ext.drawioeditor' ] );
		$parser->getOutput()->addModuleStyles( [ 'ext.drawioeditor.styles' ] );

		return [ $output, 'isHTML' => true, 'noparse' => true ];
	}

	/**
	 * @param FileRepo $repo
	 * @return IMXDocumentExtractor
	 */
	private function getPNGMXDocumentExtractor( $repo ) {
		$backend = $repo->getBackend();
		return new PNG( $backend );
	}

	/**
	 * @param string $msg
	 * @return array
	 */
	private function errorMessage( $msg ) {
		$output = Html::openElement( 'div', [
			'class' => 'DrawioEditorInfoBox',
			'style' => 'border-color:red;'
		] );
		$output .= Html::rawElement( 'p',
			[ 'style' => 'color: red;' ],
			'DrawioEditor Usage Error:<br/>' . htmlspecialchars( $msg )
		);
		$output .= Html::closeElement( 'div' );

		return [ $output, 'isHTML' => true, 'noparse' => true ];
	}

	/**
	 * @param File|null $img
	 * @param Parser $parser
	 * @return bool
	 */
	private function isReadOnly( $img, $parser ) {
		$user = RequestContext::getMain()->getUser();
		$permissionManager = $this->services->getPermissionManager();
		$pageRef = $parser->getPage();
		$title = Title::castFromPageReference( $pageRef );
		if ( !$title ) {
			return true;
		}

		$isProtected = $this->services->getRestrictionStore()->isProtected( $title, 'edit' );
		$uploadsEnabled = $this->config->get( 'EnableUploads' );
		$canUpload = $permissionManager->userCan( 'upload', $user, $title );
		$canReupload = $permissionManager->userCan( 'reupload', $user, $title );

		return !$uploadsEnabled || !$canUpload || !$canReupload || $isProtected;
	}

	/**
	 * Check if a given file type is permitted.
	 *
	 * @param string $extension File type, e.g. 'svg', 'png'
	 * @return bool
	 */
	protected function isAllowedFileType( string $extension ): bool {
		$allowed = $this->config->get( 'FileExtensions' );
		return in_array( strtolower( $extension ), $allowed, true );
	}

}
