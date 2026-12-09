<?php
/**
 * Small MIME parser for incoming support mails (RFC 5322, 2045–2047, 2231).
 *
 * Turns a raw message into plain text, decoded headers and attachments. The text prefers the
 * text/plain part; without one the HTML part becomes text. Charsets and transfer encodings
 * (quoted-printable, base64) are decoded to UTF-8. No extension besides mbstring/iconv is needed.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

use SupportCaptain\Import\TicketImporter;

final class MimeParser {

	/** Nesting limit for multipart bodies (protects against crafted mails). */
	private const MAX_DEPTH = 8;

	/**
	 * Parses a raw message.
	 *
	 * @return array{headers:array<string,string[]>,from_email:string,from_name:string,subject:string,message_id:string,in_reply_to:string[],references:string[],text:string,html:bool,attachments:array<int,array{name:string,mime:string,content:string}>,content_type:string}
	 */
	public static function parse( string $raw ): array {
		$raw             = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		[ $head, $body ] = self::split( $raw );
		$headers         = self::headers( $head );
		$state           = array(
			'plain'       => null,
			'html'        => null,
			'attachments' => array(),
		);
		$content_type    = self::header_params( $headers['content-type'][0] ?? 'text/plain' );
		self::walk( $headers, $body, $state, 0 );

		$from = self::address( self::decode_header( $headers['from'][0] ?? '' ) );
		$text = $state['plain'];
		$html = false;
		if ( null === $text && null !== $state['html'] ) {
			$text = self::html_to_text( $state['html'] );
			$html = true;
		}

		return array(
			'headers'      => $headers,
			'from_email'   => $from['email'],
			'from_name'    => $from['name'],
			'subject'      => trim( self::decode_header( $headers['subject'][0] ?? '' ) ),
			'message_id'   => self::ids( $headers['message-id'][0] ?? '' )[0] ?? '',
			'in_reply_to'  => self::ids( $headers['in-reply-to'][0] ?? '' ),
			'references'   => self::ids( $headers['references'][0] ?? '' ),
			'text'         => trim( (string) $text ),
			'html'         => $html,
			'attachments'  => $state['attachments'],
			'content_type' => $content_type['value'],
		);
	}

	/** First header value (decoded), '' if missing. */
	public static function header( array $mail, string $name ): string {
		return self::decode_header( (string) ( $mail['headers'][ strtolower( $name ) ][0] ?? '' ) );
	}

	/**
	 * Splits header block and body.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function split( string $raw ): array {
		$pos = strpos( $raw, "\n\n" );
		if ( false === $pos ) {
			// Headers only, or a body without headers.
			return str_contains( $raw, ':' ) && ! str_contains( trim( $raw ), "\n\n" ) ? array( $raw, '' ) : array( '', $raw );
		}
		return array( substr( $raw, 0, $pos ), substr( $raw, $pos + 2 ) );
	}

	/**
	 * Unfolds and collects headers: lower-case name => list of raw values.
	 *
	 * @return array<string,string[]>
	 */
	private static function headers( string $head ): array {
		$head = (string) preg_replace( "/\n[ \t]+/", ' ', $head );
		$out  = array();
		foreach ( explode( "\n", $head ) as $line ) {
			$pos = strpos( $line, ':' );
			if ( false === $pos || 0 === $pos ) {
				continue;
			}
			$name           = strtolower( trim( substr( $line, 0, $pos ) ) );
			$out[ $name ][] = trim( substr( $line, $pos + 1 ) );
		}
		return $out;
	}

	/**
	 * Walks a MIME entity and collects text and attachments.
	 *
	 * @param array<string,string[]> $headers
	 * @param array<string,mixed>    $state
	 */
	private static function walk( array $headers, string $body, array &$state, int $depth ): void {
		$type        = self::header_params( $headers['content-type'][0] ?? 'text/plain' );
		$disposition = self::header_params( $headers['content-disposition'][0] ?? '' );
		$mime        = strtolower( $type['value'] );
		if ( '' === $mime || ! str_contains( $mime, '/' ) ) {
			$mime = 'text/plain';
		}

		if ( str_starts_with( $mime, 'multipart/' ) ) {
			$boundary = (string) ( $type['params']['boundary'] ?? '' );
			if ( '' === $boundary || $depth >= self::MAX_DEPTH ) {
				return;
			}
			foreach ( self::multipart( $body, $boundary ) as $part ) {
				[ $part_head, $part_body ] = self::split( $part );
				self::walk( self::headers( $part_head ), $part_body, $state, $depth + 1 );
			}
			return;
		}

		$encoding      = strtolower( trim( (string) ( $headers['content-transfer-encoding'][0] ?? '' ) ) );
		$content       = self::decode_body( $body, $encoding );
		$filename      = self::filename( $type, $disposition );
		$is_attachment = 'attachment' === strtolower( $disposition['value'] )
			|| ( '' !== $filename && ! str_starts_with( $mime, 'text/' ) );

		// Embedded images of HTML mails (signature logos): skipped, the text carries the message.
		if ( 'inline' === strtolower( $disposition['value'] ) && isset( $headers['content-id'] ) && ! str_starts_with( $mime, 'text/' ) ) {
			return;
		}

		if ( ! $is_attachment && ( 'text/plain' === $mime || 'text/html' === $mime ) ) {
			$text = self::to_utf8( $content, (string) ( $type['params']['charset'] ?? '' ) );
			$key  = 'text/plain' === $mime ? 'plain' : 'html';
			// The first part of each kind wins; later text parts (e.g. forwarded notes) are appended.
			$state[ $key ] = null === $state[ $key ] ? $text : $state[ $key ] . "\n\n" . $text;
			return;
		}

		if ( '' === $filename ) {
			$filename = 'message/rfc822' === $mime ? 'message.eml' : 'attachment';
		}
		$state['attachments'][] = array(
			'name'    => $filename,
			'mime'    => $mime,
			'content' => $content,
		);
	}

	/**
	 * Parts of a multipart body.
	 *
	 * @return string[]
	 */
	private static function multipart( string $body, string $boundary ): array {
		$parts = array();
		$lines = explode( "\n", $body );
		$open  = "--$boundary";
		$close = "--$boundary--";
		$cur   = null;
		foreach ( $lines as $line ) {
			$trim = rtrim( $line, " \t" );
			if ( $trim === $close ) {
				if ( null !== $cur ) {
					$parts[] = implode( "\n", $cur );
				}
				$cur = null;
				break;
			}
			if ( $trim === $open ) {
				if ( null !== $cur ) {
					$parts[] = implode( "\n", $cur );
				}
				$cur = array();
				continue;
			}
			if ( null !== $cur ) {
				$cur[] = $line;
			}
		}
		if ( null !== $cur && array() !== $cur ) {
			$parts[] = implode( "\n", $cur ); // Missing closing boundary: keep what we have.
		}
		return $parts;
	}

	private static function decode_body( string $body, string $encoding ): string {
		return match ( $encoding ) {
			'base64'           => (string) base64_decode( (string) preg_replace( '/[^A-Za-z0-9+\/=]/', '', $body ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MIME transfer encoding.
			'quoted-printable' => quoted_printable_decode( (string) preg_replace( "/=\n/", '', $body ) ),
			default            => $body,
		};
	}

	/**
	 * Value and parameters of a structured header (Content-Type, Content-Disposition), with
	 * RFC 2231 continuations and charsets (`filename*0*=utf-8''...`).
	 *
	 * @return array{value:string,params:array<string,string>}
	 */
	public static function header_params( string $value ): array {
		$parts  = self::split_params( $value );
		$main   = strtolower( trim( (string) array_shift( $parts ) ) );
		$params = array();
		$ext    = array();
		foreach ( $parts as $part ) {
			$eq = strpos( $part, '=' );
			if ( false === $eq ) {
				continue;
			}
			$name = strtolower( trim( substr( $part, 0, $eq ) ) );
			$val  = trim( substr( $part, $eq + 1 ) );
			if ( strlen( $val ) >= 2 && '"' === $val[0] && '"' === substr( $val, -1 ) ) {
				$val = (string) preg_replace( '/\\\\(.)/s', '$1', substr( $val, 1, -1 ) );
			}
			if ( preg_match( '/^([a-z0-9_.-]+)\*(\d+)?(\*)?$/', $name, $m ) ) {
				$ext[ $m[1] ][ (int) ( $m[2] ?? 0 ) ] = array( $val, isset( $m[3] ) || ( ! isset( $m[2] ) || '' === $m[2] ) );
				continue;
			}
			$params[ $name ] = $val;
		}
		foreach ( $ext as $name => $chunks ) {
			ksort( $chunks );
			$charset = '';
			$joined  = '';
			foreach ( $chunks as $i => [ $chunk, $encoded ] ) {
				if ( $encoded ) {
					if ( 0 === $i && preg_match( "/^([^']*)'[^']*'(.*)$/s", $chunk, $m ) ) {
						$charset = $m[1];
						$chunk   = $m[2];
					}
					$chunk = rawurldecode( $chunk );
				}
				$joined .= $chunk;
			}
			$params[ $name ] = self::to_utf8( $joined, $charset );
		}
		return array(
			'value'  => $main,
			'params' => $params,
		);
	}

	/**
	 * Splits a header at semicolons outside quotes.
	 *
	 * @return string[]
	 */
	private static function split_params( string $value ): array {
		$out   = array();
		$cur   = '';
		$quote = false;
		$len   = strlen( $value );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $value[ $i ];
			if ( '\\' === $c && $quote && $i + 1 < $len ) {
				$cur .= $c . $value[ ++$i ];
				continue;
			}
			if ( '"' === $c ) {
				$quote = ! $quote;
			} elseif ( ';' === $c && ! $quote ) {
				$out[] = $cur;
				$cur   = '';
				continue;
			}
			$cur .= $c;
		}
		$out[] = $cur;
		return $out;
	}

	/**
	 * @param array{value:string,params:array<string,string>} $type
	 * @param array{value:string,params:array<string,string>} $disposition
	 */
	private static function filename( array $type, array $disposition ): string {
		$name = (string) ( $disposition['params']['filename'] ?? $type['params']['name'] ?? '' );
		$name = self::decode_header( $name );
		return trim( str_replace( array( '/', '\\', "\0" ), '_', $name ) );
	}

	/** Decodes RFC 2047 encoded words to UTF-8. */
	public static function decode_header( string $value ): string {
		if ( '' === $value || ! str_contains( $value, '=?' ) ) {
			return self::to_utf8( $value, '' );
		}
		// Whitespace between two encoded words is not part of the text (RFC 2047, 6.2).
		$value   = (string) preg_replace( '/(\?=)\s+(=\?)/', '$1$2', $value );
		$decoded = (string) preg_replace_callback(
			'/=\?([^?]+)\?([QqBb])\?([^?]*)\?=/',
			static function ( array $m ): string {
				$charset = (string) preg_replace( '/\*.*$/', '', $m[1] ); // RFC 2231 language suffix.
				if ( 'B' === strtoupper( $m[2] ) ) {
					$bytes = (string) base64_decode( $m[3] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- RFC 2047 encoded word.
				} else {
					$bytes = quoted_printable_decode( str_replace( '_', ' ', $m[3] ) );
				}
				return self::to_utf8( $bytes, $charset );
			},
			$value
		);
		return self::to_utf8( $decoded, 'UTF-8' );
	}

	/** Converts text of a given charset to valid UTF-8 (unknown charsets: Windows-1252 guess). */
	public static function to_utf8( string $text, string $charset ): string {
		$charset = strtoupper( trim( $charset, " \t\"'" ) );
		$aliases = array(
			''               => '',
			'UTF8'           => 'UTF-8',
			'LATIN1'         => 'ISO-8859-1',
			'ASCII'          => 'UTF-8',
			'US-ASCII'       => 'UTF-8',
			'CP1252'         => 'Windows-1252',
			'WINDOWS-1252'   => 'Windows-1252',
			'KS_C_5601-1987' => 'CP949',
		);
		$charset = $aliases[ $charset ] ?? $charset;
		if ( '' === $charset || 'UTF-8' === $charset ) {
			if ( mb_check_encoding( $text, 'UTF-8' ) ) {
				return $text;
			}
			$charset = 'Windows-1252';
		}
		// ISO-8859-1 is mostly mislabelled Windows-1252 (smart quotes, euro sign).
		if ( 'ISO-8859-1' === $charset ) {
			$charset = 'Windows-1252';
		}
		$converted = false;
		if ( in_array( strtolower( $charset ), array_map( 'strtolower', mb_list_encodings() ), true ) ) {
			try {
				$converted = mb_convert_encoding( $text, 'UTF-8', $charset );
			} catch ( \ValueError ) {
				$converted = false;
			}
		}
		if ( false === $converted && function_exists( 'iconv' ) ) {
			$converted = @iconv( $charset, 'UTF-8//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unknown charsets in foreign mails.
		}
		if ( ! is_string( $converted ) ) {
			$converted = $text;
		}
		return mb_scrub( $converted, 'UTF-8' );
	}

	/**
	 * E-mail address and display name from an address header.
	 *
	 * @return array{email:string,name:string}
	 */
	public static function address( string $value ): array {
		$value = trim( $value );
		$email = '';
		$name  = '';
		if ( preg_match( '/^(.*)<([^<>]+)>\s*$/s', $value, $m ) ) {
			$email = trim( $m[2] );
			$name  = trim( $m[1] );
		} elseif ( preg_match( '/([^\s<>"(),;:]+@[^\s<>"(),;:]+)/', $value, $m ) ) {
			$email = $m[1];
			if ( preg_match( '/\(([^)]*)\)/', $value, $c ) ) {
				$name = trim( $c[1] );
			}
		}
		$name = trim( $name, " \t\"'" );
		return array(
			'email' => strtolower( $email ),
			'name'  => str_replace( array( '\\"', "\n" ), array( '"', ' ' ), $name ),
		);
	}

	/**
	 * Message IDs (`<...>`) of a header such as References.
	 *
	 * @return string[] Without angle brackets.
	 */
	public static function ids( string $value ): array {
		preg_match_all( '/<([^<>\s]+)>/', $value, $m );
		$ids = $m[1];
		if ( array() === $ids && '' !== trim( $value ) && ! str_contains( $value, ' ' ) ) {
			$ids = array( trim( $value ) );
		}
		return array_values( array_unique( array_slice( $ids, -50 ) ) );
	}

	/** Plain text from an HTML mail; style and head blocks and quoted blockquotes are dropped. */
	public static function html_to_text( string $html ): string {
		$html = (string) preg_replace( '#<(head|style|script|title)\b[^>]*>.*?</\1>#is', '', $html );
		// Quotes of earlier mails (Gmail, Apple Mail, Thunderbird) as a marker for the quote stripper.
		$html = (string) preg_replace( '#<(div|blockquote)\b[^>]*class="[^"]*(gmail_quote|moz-cite-prefix)[^"]*"[^>]*>#i', "\n" . QuoteStripper::HTML_QUOTE . "\n$0", $html, 1 );
		$html = (string) preg_replace( '#<blockquote\b[^>]*type="cite"[^>]*>#i', "\n" . QuoteStripper::HTML_QUOTE . "\n$0", $html, 1 );
		$html = (string) preg_replace( '#</?(tr|table|ul|ol)\b[^>]*>#i', "\n", $html );
		return TicketImporter::html_to_text( $html );
	}
}
