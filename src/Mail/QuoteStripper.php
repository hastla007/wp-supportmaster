<?php
/**
 * Removes quoted earlier messages and signatures from e-mail replies.
 *
 * Cuts at the first of: the reply marker of our own mails ("##- … -##"), a quote header such as
 * "On … wrote:" / "Am … schrieb …:", an "Original Message" separator, an Outlook header block
 * ("From: … / Sent: …"), the signature separator "-- ". Lines starting with ">" are dropped.
 * When nothing would remain, the full text is kept.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

final class QuoteStripper {

	/** Placeholder for the start of an HTML quote (see MimeParser::html_to_text()). */
	public const HTML_QUOTE = '##-sc-quote-##';

	/** Language independent part of the reply marker in outgoing mails. */
	private const MARKER_RE = '/^.*##-.*-##.*$/';

	/** Lines that start a quoted earlier message. */
	private const HEADER_RES = array(
		'/^\s*On\s.{1,250}\swrote:\s*$/i',                      // English (Gmail, Apple Mail, Thunderbird).
		'/^\s*Am\s.{1,250}\sschrieb\s?.{0,250}:\s*$/i',         // German.
		'/^\s*Le\s.{1,250}\sa\s[ée]crit\s?:\s*$/iu',           // French.
		'/^\s*El\s.{1,250}\sescribi[óo]:\s*$/iu',              // Spanish.
		'/^\s*Il giorno\s.{1,250}\sha scritto:\s*$/i',          // Italian.
		'/^\s*Op\s.{1,250}\sschreef\s.{0,250}:\s*$/i',          // Dutch.
		'/^\s*-{2,}\s*(Original Message|Ursprüngliche Nachricht|Originalnachricht|Message d\'origine|Forwarded message|Weitergeleitete Nachricht)\s*-{2,}\s*$/iu',
		'/^\s*_{20,}\s*$/',                                     // Outlook separator line.
	);

	/** First lines of an Outlook style header block. */
	private const OUTLOOK_FROM = '/^\s*\**(From|Von|De|Van|Da)\s?:\**\s.+$/iu';
	private const OUTLOOK_NEXT = '/^\s*\**(Sent|Gesendet|Date|Datum|Envoyé|Enviado|Verzonden|Inviato|To|An|Subject|Betreff)\s?:\**\s.*$/iu';

	public static function strip( string $text ): string {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$lines = explode( "\n", $text );
		$count = count( $lines );
		$cut   = $count;
		for ( $i = 0; $i < $count; $i++ ) {
			$line = $lines[ $i ];
			if ( str_contains( $line, self::HTML_QUOTE ) || preg_match( self::MARKER_RE, $line ) ) {
				$cut = $i;
				break;
			}
			if ( '-- ' === $line || ( '--' === rtrim( $line ) && $i > 0 && $i >= $count - 12 ) ) {
				$cut = $i;
				break;
			}
			foreach ( self::HEADER_RES as $re ) {
				if ( preg_match( $re, $line ) ) {
					$cut = $i;
					break 2;
				}
			}
			// "On Mon, 9 Dec 2026 at 10:00, Jane Doe <" + "jane@example.com> wrote:" (wrapped by the client).
			if ( $i + 1 < $count && preg_match( '/^\s*(On|Am)\s.{1,200}$/i', $line ) && preg_match( '/(wrote|schrieb\s?.{0,120}):\s*$/i', $lines[ $i + 1 ] ) && strlen( $line . $lines[ $i + 1 ] ) < 300 ) {
				$cut = $i;
				break;
			}
			if ( preg_match( self::OUTLOOK_FROM, $line ) && $i + 1 < $count && preg_match( self::OUTLOOK_NEXT, $lines[ $i + 1 ] ) ) {
				$cut = $i;
				break;
			}
		}
		$kept   = array_filter(
			array_slice( $lines, 0, $cut ),
			static fn( string $line ): bool => ! str_starts_with( ltrim( $line ), '>' )
		);
		$result = trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $kept ) ) );
		return '' !== $result ? $result : self::clean( $text );
	}

	/** Removes only our markers (for new tickets, where the full text matters). */
	public static function clean( string $text ): string {
		$lines = array_filter(
			explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $text ) ),
			static fn( string $line ): bool => ! str_contains( $line, self::HTML_QUOTE ) && ! preg_match( self::MARKER_RE, $line )
		);
		return trim( implode( "\n", $lines ) );
	}
}
