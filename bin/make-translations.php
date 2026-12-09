<?php
/**
 * Builds the translation files from languages/support-captain.pot and the dictionaries in
 * languages/source/<locale>.php:
 *
 *   languages/support-captain-<locale>.po        (for translators and tools)
 *   languages/support-captain-<locale>.mo        (classic gettext, WordPress < 6.5 and fallbacks)
 *   languages/support-captain-<locale>.l10n.php  (fast PHP format, WordPress 6.5+)
 *   languages/support-captain-<locale>-<md5>.json (script translations of assets/js/*.js)
 *
 * A locale "<base>_formal" merges languages/source/<base>_formal.php over <base>.php.
 * Regional variants are derived (see $derived): de_AT from de_DE, de_CH from de_DE_formal and
 * de_CH_informal from de_DE, both Swiss ones with "ss" instead of "ß".
 * Run after bin/make-pot.php. Fails on missing translations or keys the POT no longer has,
 * so a changed English string cannot slip through without a translation.
 *
 * Usage: php bin/make-translations.php [--allow-missing]
 *
 * @package SupportCaptain
 */

// phpcs:disable -- build script, not plugin code.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root          = dirname( __DIR__ );
$domain        = 'support-captain';
$pot_file      = $root . '/languages/' . $domain . '.pot';
$allow_missing = in_array( '--allow-missing', $argv, true );
$plural_forms  = 'nplurals=2; plural=(n != 1);';

if ( ! is_readable( $pot_file ) ) {
	fwrite( STDERR, "Run bin/make-pot.php first.\n" );
	exit( 1 );
}

$entries = parse_pot( (string) file_get_contents( $pot_file ) );
$sources = glob( $root . '/languages/source/*.php' ) ?: array();
$failed  = false;
$derived = array(
	'de_AT'          => array( 'de_DE', false ),
	'de_CH'          => array( 'de_DE_formal', true ),
	'de_CH_informal' => array( 'de_DE', true ),
);
$built   = array();

foreach ( array_merge( $sources, array_keys( $derived ) ) as $source ) {
	if ( isset( $derived[ $source ] ) ) {
		$locale = $source;
		list( $from, $swiss ) = $derived[ $locale ];
		if ( ! isset( $built[ $from ] ) ) {
			continue;
		}
		$dict = $built[ $from ];
		if ( $swiss ) {
			array_walk_recursive( $dict, static function ( &$text ) {
				$text = str_replace( 'ß', 'ss', $text );
			} );
		}
	} else {
		$locale = basename( $source, '.php' );
		$dict   = require $source;
	}

	if ( str_ends_with( $locale, '_formal' ) ) {
		$base = $root . '/languages/source/' . substr( $locale, 0, -7 ) . '.php';
		if ( ! is_readable( $base ) ) {
			fwrite( STDERR, "$locale: base dictionary missing.\n" );
			$failed = true;
			continue;
		}
		$overrides = $dict;
		$dict      = array_merge( require $base, $overrides );
		check_unknown( $locale . ' (overrides)', $overrides, $entries, $failed );
	}

	$missing = array_diff_key( $entries, $dict );
	check_unknown( $locale, $dict, $entries, $failed );
	foreach ( array_keys( $missing ) as $key ) {
		fwrite( STDERR, "$locale: missing translation: " . printable( $key ) . "\n" );
	}
	if ( $missing && ! $allow_missing ) {
		$failed = true;
	}

	$built[ $locale ] = $dict;

	$translations = array();
	foreach ( $entries as $key => $entry ) {
		if ( ! isset( $dict[ $key ] ) ) {
			continue;
		}
		$value = $dict[ $key ];
		if ( null !== $entry['plural'] ) {
			if ( ! is_array( $value ) || 2 !== count( $value ) ) {
				fwrite( STDERR, "$locale: plural needs two forms: " . printable( $key ) . "\n" );
				$failed = true;
				continue;
			}
			$value = array_values( $value );
		} elseif ( ! is_string( $value ) ) {
			fwrite( STDERR, "$locale: expected a string: " . printable( $key ) . "\n" );
			$failed = true;
			continue;
		}
		if ( ! same_placeholders( $entry, $value ) ) {
			fwrite( STDERR, "$locale: placeholders differ: " . printable( $key ) . "\n" );
			$failed = true;
		}
		$translations[ $key ] = $value;
	}

	if ( $failed ) {
		continue;
	}

	$base_name = $root . '/languages/' . $domain . '-' . $locale;
	file_put_contents( $base_name . '.po', build_po( $entries, $translations, $locale, $plural_forms ) );
	file_put_contents( $base_name . '.mo', build_mo( $entries, $translations, $locale, $plural_forms ) );
	file_put_contents( $base_name . '.l10n.php', build_l10n_php( $translations, $locale, $plural_forms ) );

	$json_count = 0;
	foreach ( scripts_with_strings( $entries ) as $script => $keys ) {
		$messages = array( '' => array( 'domain' => 'messages', 'lang' => $locale, 'plural-forms' => $plural_forms ) );
		foreach ( $keys as $key ) {
			if ( isset( $translations[ $key ] ) ) {
				$messages[ $key ] = (array) $translations[ $key ];
			}
		}
		$json = array(
			'generator'                 => 'bin/make-translations.php',
			'source'                    => $script,
			'domain'                    => 'messages',
			'locale_data'               => array( 'messages' => $messages ),
		);
		file_put_contents(
			$base_name . '-' . md5( $script ) . '.json',
			json_encode( $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n"
		);
		++$json_count;
	}

	printf( "%s: %d of %d strings, %d script file(s).\n", $locale, count( $translations ), count( $entries ), $json_count );
}

exit( $failed ? 1 : 0 );

/**
 * Reports dictionary keys that are not in the POT.
 */
function check_unknown( string $label, array $dict, array $entries, bool &$failed ): void {
	foreach ( array_keys( array_diff_key( $dict, $entries ) ) as $key ) {
		fwrite( STDERR, "$label: not in the POT (changed or removed string?): " . printable( (string) $key ) . "\n" );
		$failed = true;
	}
}

function printable( string $key ): string {
	return str_replace( array( "\x04", "\n" ), array( ' | ', '\n' ), $key );
}

/**
 * The printf placeholders must be the same set in source and translation.
 *
 * @param string|string[] $value
 */
function same_placeholders( array $entry, $value ): bool {
	$pattern = '/%(?:\d+\$)?[sdfu]/';
	$values  = (array) $value;
	preg_match_all( $pattern, $entry['msgid'], $m );
	$expected = $m[0];
	sort( $expected );
	foreach ( $values as $i => $text ) {
		preg_match_all( $pattern, $text, $m );
		$found = $m[0];
		sort( $found );
		// The singular form may drop a number ("one ticket"), the plural form may not.
		if ( $found !== $expected && ! ( 0 === $i && count( $values ) > 1 && ! array_diff( $found, $expected ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Minimal POT parser for the format bin/make-pot.php writes.
 *
 * @return array<string, array{msgid:string, plural:?string, context:?string, refs:string[], comments:string[]}>
 */
function parse_pot( string $pot ): array {
	$entries = array();
	foreach ( preg_split( "/\n\s*\n/", $pot ) as $block ) {
		$entry = array( 'msgid' => null, 'plural' => null, 'context' => null, 'refs' => array(), 'comments' => array() );
		$field = null;
		foreach ( explode( "\n", trim( $block ) ) as $line ) {
			if ( str_starts_with( $line, '#: ' ) ) {
				$entry['refs'] = array_merge( $entry['refs'], preg_split( '/\s+/', substr( $line, 3 ) ) );
			} elseif ( str_starts_with( $line, '#. ' ) ) {
				$entry['comments'][] = substr( $line, 3 );
			} elseif ( preg_match( '/^(msgctxt|msgid_plural|msgid)\s+(".*")$/', $line, $m ) ) {
				$field           = array( 'msgctxt' => 'context', 'msgid_plural' => 'plural', 'msgid' => 'msgid' )[ $m[1] ];
				$entry[ $field ] = po_unquote( $m[2] );
			} elseif ( null !== $field && str_starts_with( $line, '"' ) ) {
				$entry[ $field ] .= po_unquote( $line );
			} elseif ( str_starts_with( $line, 'msgstr' ) ) {
				$field = null;
			}
		}
		if ( null === $entry['msgid'] || '' === $entry['msgid'] ) {
			continue;
		}
		$key             = ( null !== $entry['context'] ? $entry['context'] . "\x04" : '' ) . $entry['msgid'];
		$entries[ $key ] = $entry;
	}
	return $entries;
}

function po_unquote( string $quoted ): string {
	return stripcslashes( substr( $quoted, 1, -1 ) );
}

function po_quote( string $text ): string {
	$escaped = addcslashes( $text, "\\\"\t\r" );
	$escaped = str_replace( "\n", '\n', $escaped );
	if ( ! str_contains( $text, "\n" ) ) {
		return '"' . $escaped . '"';
	}
	// Multi-line strings: one source line per PO line, like gettext writes them.
	$parts = explode( '\n', $escaped );
	$last  = array_pop( $parts );
	$lines = array( '""' );
	foreach ( $parts as $part ) {
		$lines[] = '"' . $part . '\n"';
	}
	if ( '' !== $last ) {
		$lines[] = '"' . $last . '"';
	}
	return implode( "\n", $lines );
}

/**
 * @return array<string, string[]> script path => keys used in it.
 */
function scripts_with_strings( array $entries ): array {
	$scripts = array();
	foreach ( $entries as $key => $entry ) {
		foreach ( $entry['refs'] as $ref ) {
			$file = preg_replace( '/:\d+$/', '', $ref );
			if ( str_ends_with( $file, '.js' ) ) {
				$scripts[ $file ][ $key ] = $key;
			}
		}
	}
	return array_map( 'array_values', $scripts );
}

function build_po( array $entries, array $translations, string $locale, string $plural_forms ): string {
	$out  = "# German translation of Support Captain.\n";
	$out .= "# This file is distributed under the GPL-2.0-or-later.\n";
	$out .= "msgid \"\"\nmsgstr \"\"\n";
	foreach ( array(
		'Project-Id-Version: Support Captain',
		'Language: ' . $locale,
		'MIME-Version: 1.0',
		'Content-Type: text/plain; charset=UTF-8',
		'Content-Transfer-Encoding: 8bit',
		'Plural-Forms: ' . $plural_forms,
		'X-Domain: support-captain',
		'X-Generator: bin/make-translations.php',
	) as $header ) {
		$out .= '"' . $header . '\n"' . "\n";
	}
	foreach ( $entries as $key => $entry ) {
		$out .= "\n";
		foreach ( $entry['comments'] as $comment ) {
			$out .= '#. ' . $comment . "\n";
		}
		if ( $entry['refs'] ) {
			$out .= '#: ' . implode( ' ', $entry['refs'] ) . "\n";
		}
		if ( null !== $entry['context'] ) {
			$out .= 'msgctxt ' . po_quote( $entry['context'] ) . "\n";
		}
		$out  .= 'msgid ' . po_quote( $entry['msgid'] ) . "\n";
		$value = $translations[ $key ] ?? null;
		if ( null !== $entry['plural'] ) {
			$out .= 'msgid_plural ' . po_quote( $entry['plural'] ) . "\n";
			$out .= 'msgstr[0] ' . po_quote( $value[0] ?? '' ) . "\n";
			$out .= 'msgstr[1] ' . po_quote( $value[1] ?? '' ) . "\n";
		} else {
			$out .= 'msgstr ' . po_quote( $value ?? '' ) . "\n";
		}
	}
	return $out;
}

/**
 * GNU MO file, little endian, without hash table (allowed by the format).
 */
function build_mo( array $entries, array $translations, string $locale, string $plural_forms ): string {
	$strings = array(
		'' => "Project-Id-Version: Support Captain\nLanguage: $locale\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\nPlural-Forms: $plural_forms\n",
	);
	foreach ( $translations as $key => $value ) {
		$entry_key = $key;
		if ( is_array( $value ) ) {
			// Original "singular\0plural"; the POT has the plural, find it by key.
			$entry_key = $key . "\0" . $entries[ $key ]['plural'];
			$value     = implode( "\0", $value );
		}
		$strings[ $entry_key ] = $value;
	}
	ksort( $strings, SORT_STRING );

	$count       = count( $strings );
	$orig_table  = 28;
	$trans_table = $orig_table + $count * 8;
	$data_start  = $trans_table + $count * 8;
	$orig_index  = '';
	$trans_index = '';
	$data        = '';

	foreach ( array_keys( $strings ) as $original ) {
		$original    = (string) $original;
		$orig_index .= pack( 'VV', strlen( $original ), $data_start + strlen( $data ) );
		$data       .= $original . "\0";
	}
	foreach ( $strings as $translation ) {
		$trans_index .= pack( 'VV', strlen( $translation ), $data_start + strlen( $data ) );
		$data        .= $translation . "\0";
	}

	return pack( 'V7', 0x950412de, 0, $count, $orig_table, $trans_table, 0, $data_start ) . $orig_index . $trans_index . $data;
}

/**
 * The PHP translation format of WordPress 6.5+ (WP_Translation_File_PHP).
 */
function build_l10n_php( array $translations, string $locale, string $plural_forms ): string {
	$messages = array();
	foreach ( $translations as $key => $value ) {
		$messages[ $key ] = is_array( $value ) ? implode( "\0", $value ) : $value;
	}
	$data = array(
		'domain'       => 'support-captain',
		'plural-forms' => $plural_forms,
		'language'     => $locale,
		'messages'     => $messages,
	);
	return "<?php\n// Generated by bin/make-translations.php from languages/source/. Do not edit.\nreturn " . var_export( $data, true ) . ";\n";
}
