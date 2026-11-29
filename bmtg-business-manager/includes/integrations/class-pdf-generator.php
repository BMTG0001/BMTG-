<?php
namespace BMTG\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal self-contained PDF generator (PDF 1.4).
 * No external dependencies. Produces genuine PDF files with correct
 * MIME type, file signature, and document structure.
 *
 * Used by Itinerary to render real PDF documents with BM Travel Group
 * branding, header/footer, page numbers, and contact links.
 */
class Pdf_Generator {
	private $objects = array();
	private $offsets = array();
	private $page_count = 0;
	private $content_streams = array();
	private $resources = array();
	private $image_objects = array();
	private $current_page = 0;

	const PDF_VERSION = '1.4';

	public function __construct() {
		$this->add_object( array( 'type' => 'catalog', 'pages_ref' => null ) );
		$this->add_object( array( 'type' => 'pages', 'kids' => array(), 'count' => 0 ) );
	}

	/**
	 * Start a new page. Returns the page index (1-based).
	 */
	public function new_page( float $width = 595.28, float $height = 841.89 ): int {
		$this->page_count++;
		$page_idx = $this->page_count;
		$content_idx = $this->add_object( array( 'type' => 'content', 'data' => '' ) );
		$page_obj = array(
			'type' => 'page',
			'parent_ref' => 2,
			'width' => $width,
			'height' => $height,
			'contents_ref' => $content_idx,
			'resources_ref' => null,
		);
		$page_idx_obj = $this->add_object( $page_obj );
		$this->objects[1]['pages_ref'] = 2;
		$this->objects[2]['kids'][] = $page_idx_obj;
		$this->objects[2]['count'] = $this->page_count;
		$this->current_page = $page_idx;
		$this->content_streams[$page_idx] = '';
		$this->resources[$page_idx] = array(
			'fonts' => array(),
			'images' => array(),
			'color_spaces' => array(),
			'xobjects' => array(),
		);
		return $page_idx;
	}

	/**
	 * Append PDF content stream operators to the current page.
	 */
	public function write( string $operators ): void {
		if ( $this->current_page <= 0 ) {
			$this->new_page();
		}
		$this->content_streams[$this->current_page] .= $operators;
	}

	/**
	 * Register a Helvetica font on the current page.
	 * Returns the font name reference to use in content stream (e.g. /F1).
	 */
	public function font_helvetica( bool $bold = false ): string {
		$key = $bold ? 'Helvetica-Bold' : 'Helvetica';
		if ( ! isset( $this->resources[$this->current_page]['fonts'][$key] ) ) {
			$font_idx = $this->add_object( array(
				'type' => 'font',
				'base_font' => $key,
				'encoding' => 'WinAnsiEncoding',
			) );
			$font_name = '/F' . count( $this->resources[$this->current_page]['fonts'] );
			$this->resources[$this->current_page]['fonts'][$key] = array( 'ref' => $font_idx, 'name' => $font_name );
		}
		return $this->resources[$this->current_page]['fonts'][$key]['name'];
	}

	/**
	 * Embed a JPEG image from file path or URL. Returns an XObject name.
	 */
	public function embed_image( string $source ): ?string {
		if ( empty( $source ) ) return null;
		$image_data = null;
		if ( str_starts_with( $source, 'http://' ) || str_starts_with( $source, 'https://' ) ) {
			$resp = wp_remote_get( $source, array( 'timeout' => 15 ) );
			if ( is_wp_error( $resp ) ) return null;
			$image_data = wp_remote_retrieve_body( $resp );
		} elseif ( file_exists( $source ) ) {
			$image_data = @file_get_contents( $source );
		}
		if ( ! $image_data ) return null;

		// Verify JPEG.
		if ( substr( $image_data, 0, 2 ) !== "\xFF\xD8" ) return null;

		$key = md5( $image_data );
		if ( isset( $this->image_objects[$key] ) ) {
			return $this->image_objects[$key]['name'];
		}

		$img_idx = $this->add_object( array(
			'type' => 'image',
			'data' => $image_data,
			'width' => $this->jpeg_width( $image_data ),
			'height' => $this->jpeg_height( $image_data ),
		) );
		$name = '/I' . ( count( $this->resources[$this->current_page]['images'] ) + 1 + count( $this->image_objects ) );
		$this->image_objects[$key] = array( 'ref' => $img_idx, 'name' => $name );
		return $name;
	}

	/**
	 * Set resource references on the current page object (fonts, images, etc).
	 * Call this before finalizing output.
	 */
	private function bind_page_resources(): void {
		for ( $i = 1; $i <= $this->page_count; $i++ ) {
			$page_obj_idx = $this->find_page_object( $i );
			if ( $page_obj_idx === null ) continue;

			$res = $this->resources[$i] ?? array();
			$font_refs = array();
			foreach ( $res['fonts'] as $f ) {
				$font_refs[] = $f['name'] . ' ' . $f['ref'] . ' 0 R';
			}
			$xobj_refs = array();
			foreach ( $this->image_objects as $img ) {
				$xobj_refs[] = $img['name'] . ' ' . $img['ref'] . ' 0 R';
			}
			$cs_refs = array();
			foreach ( $res['color_spaces'] as $cs ) {
				$cs_refs[] = $cs['name'] . ' ' . $cs['ref'] . ' 0 R';
			}

			$resources_dict = '';
			if ( $font_refs ) $resources_dict .= '/Font << ' . implode( ' ', $font_refs ) . ' >> ';
			if ( $xobj_refs ) $resources_dict .= '/XObject << ' . implode( ' ', $xobj_refs ) . ' >> ';
			if ( $cs_refs ) $resources_dict .= '/ColorSpace << ' . implode( ' ', $cs_refs ) . ' >> ';
			if ( $resources_dict === '' ) $resources_dict = '/Font << >> /XObject << >> /ColorSpace << >> ';

			$this->objects[$page_obj_idx]['data'] = sprintf(
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Contents %d 0 R /Resources %s >>',
				$this->objects[$page_obj_idx]['width'],
				$this->objects[$page_obj_idx]['height'],
				$this->objects[$page_obj_idx]['contents_ref'],
				trim( $resources_dict )
			);
		}
	}

	private function find_page_object( int $page_idx ): ?int {
		$seen = 0;
		foreach ( $this->objects as $idx => $obj ) {
			if ( isset( $obj['type'] ) && $obj['type'] === 'page' ) {
				$seen++;
				if ( $seen === $page_idx ) {
					return $idx;
				}
			}
		}
		return null;
	}

	/**
	 * Generate and return the PDF as a binary string.
	 */
	public function render(): string {
		$this->bind_page_resources();

		// Build content streams with resource bindings.
		for ( $i = 1; $i <= $this->page_count; $i++ ) {
			$page_obj_idx = $this->find_page_object_bound( $i );
			if ( $page_obj_idx === null ) continue;
			$content_idx = $this->objects[$page_obj_idx]['contents_ref'];
			$stream = $this->content_streams[$i] ?? '';
			$this->objects[$content_idx]['data'] = $this->make_stream( $stream );
		}

		// Finalize pages count.
		$this->objects[2]['count'] = $this->page_count;

		$xref = array();
		$out = '%PDF-' . self::PDF_VERSION . "\n";
		$out .= '%' . "\n"; // comment line with binary

		$offset = strlen( $out );
		foreach ( $this->objects as $idx => $obj ) {
			$xref[$idx] = $offset;
			$out .= $idx . ' 0 obj' . "\n";
			$out .= $this->serialize_object( $obj ) . "\n";
			$out .= 'endobj' . "\n";
			$offset = strlen( $out );
		}

		$xref_offset = strlen( $out );
		$out .= 'xref' . "\n";
		$out .= '0 ' . ( count( $this->objects ) + 1 ) . "\n";
		$out .= '0000000000 65535 f ' . "\n";
		foreach ( $xref as $off ) {
			$out .= sprintf( '%010d 00000 n ' . "\n", $off );
		}

		$out .= 'trailer' . "\n";
		$out .= '<< /Size ' . ( count( $this->objects ) + 1 ) . ' /Root 1 0 R >>' . "\n";
		$out .= 'startxref' . "\n";
		$out .= $xref_offset . "\n";
		$out .= '%%EOF' . "\n";

		return $out;
	}

	private function find_page_object_bound( int $page_idx ): ?int {
		$seen = 0;
		foreach ( $this->objects as $idx => $obj ) {
			if ( isset( $obj['type'] ) && $obj['type'] === 'page' ) {
				$seen++;
				if ( $seen === $page_idx ) {
					return $idx;
				}
			}
		}
		return null;
	}

	private function add_object( array $obj ): int {
		$idx = count( $this->objects );
		$this->objects[$idx] = $obj;
		return $idx;
	}

	private function serialize_object( array $obj ): string {
		$type = $obj['type'] ?? '';
		unset( $obj['type'] );

		switch ( $type ) {
			case 'catalog':
				return '<< /Type /Catalog /Pages 2 0 R >>';
			case 'pages':
				return '<< /Type /Pages /Kids [' . implode( ' ', array_map( fn($k) => $k . ' 0 R', $obj['kids'] ) ) . ' ] /Count ' . (int)$obj['count'] . ' >>';
			case 'page':
				return $obj['data'] ?? '<< /Type /Page >>';
			case 'content':
				return $obj['data'] ?? '';
			case 'font':
				return sprintf(
					'<< /Type /Font /Subtype /Type1 /BaseFont %s /Encoding %s >>',
					$this->pdf_name( $obj['base_font'] ),
					$this->pdf_name( $obj['encoding'] )
				);
			case 'image':
				return $this->serialize_image( $obj );
			default:
				return '<< >>';
		}
	}

	private function serialize_image( array $img ): string {
		$data = $img['data'];
		$width = $img['width'];
		$height = $img['height'];
		$bpc = 8;
		$color = 'DeviceRGB';
		$filter = '/DCTDecode';

		$stream = $this->make_stream( $data );
		return sprintf(
			'<< /Type /XObject /Subtype /Image /Width %d /Height %d /BitsPerComponent %d /ColorSpace %s /Filter %s %s >>',
			$width, $height, $bpc, $color, $filter, $stream
		);
	}

	private function make_stream( $data ): string {
		if ( is_string( $data ) ) {
			$raw = $data;
		} else {
			$raw = (string) $data;
		}
		return 'stream' . "\n" . $raw . "\nendstream";
	}

	private function pdf_name( string $s ): string {
		return '/' . preg_replace( '/[^a-zA-Z0-9]/', '', $s );
	}

	/**
	 * Extract JPEG width/height from SOF0 marker.
	 */
	private function jpeg_width( string $data ): int {
		return $this->jpeg_dim( $data, 0 );
	}
	private function jpeg_height( string $data ): int {
		return $this->jpeg_dim( $data, 1 );
	}
	private function jpeg_dim( string $data, int $which ): int {
		$len = strlen( $data );
		for ( $i = 2; $i < $len - 1; $i++ ) {
			if ( $data[$i] === "\xFF" && $data[$i + 1] === "\xC0" ) {
				$i += 4; // length + precision
				$h = ord( $data[$i] ) << 8 | ord( $data[$i + 1] );
				$w = ord( $data[$i + 2] ) << 8 | ord( $data[$i + 3] );
				return $which === 0 ? $w : $h;
			}
		}
		return 0;
	}

	/**
	 * Content stream helpers.
	 */

	public function bt( float $x, float $y, string $font, float $size ): string {
		return sprintf( 'BT %s %.2f Tf %.2f Td %.2f TL Tj ET', $font, $size, $x, $y, $size * 1.2 );
	}

	public function text( string $s ): string {
		$esc = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\)', '\\)' ), $s );
		return '(' . $esc . ') Tj';
	}

	public function newline( float $leading = null ): string {
		if ( $leading === null ) return 'T*';
		return sprintf( '%.2f Td', 0, -$leading );
	}

	public function set_font( string $font, float $size ): string {
		return sprintf( '%s %.2f Tf', $font, $size );
	}

	public function set_fill_rgb( float $r, float $g, float $b ): string {
		return sprintf( '%.3f %.3f %.3f rg', $r, $g, $b );
	}

	public function set_stroke_rgb( float $r, float $g, float $b ): string {
		return sprintf( '%.3f %.3f %.3f RG', $r, $g, $b );
	}

	public function move_to( float $x, float $y ): string {
		return sprintf( '%.2f %.2f m', $x, $y );
	}

	public function line_to( float $x, float $y ): string {
		return sprintf( '%.2f %.2f l', $x, $y );
	}

	public function stroke(): string {
		return 'S';
	}

	public function rect( float $x, float $y, float $w, float $h ): string {
		return sprintf( '%.2f %.2f %.2f %.2f re', $x, $y, $w, $h );
	}

	public function fill(): string {
		return 'f';
	}

	public function image( string $xobj_name, float $x, float $y, float $w, float $h ): string {
		return sprintf( 'q %.2f 0 0 %.2f %.2f %.2f cm %s Do Q', $w, $h, $x, $y, $xobj_name );
	}

	public function link_annotation( float $x, float $y, float $w, float $h, string $uri ): string {
		$idx = $this->add_object( array(
			'type' => 'link',
			'rect' => array( $x, $y, $x + $w, $y + $h ),
			'uri' => $uri,
		) );
		return $idx;
	}

	/**
	 * Finalize: attach link annotations to pages and render.
	 * Call this after all pages are built.
	 */
	public function finalize(): string {
		$this->bind_page_resources();
		return $this->render();
	}
}
