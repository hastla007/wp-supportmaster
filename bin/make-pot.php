<?php
/**
 * Creates languages/support-captain.pot from PHP (tokenizer), JavaScript and block.json.
 *
 *   php bin/make-pot.php
 *
 * A small dependency-free stand-in for `wp i18n make-pot`: same keywords, translator comments
 * ("translators:"), contexts and plurals; only literal strings with the text domain
 * support-captain are taken.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

// phpcs:disable -- build tool.

const DOMAIN = 'support-captain';
$root        = dirname( __DIR__ );

/** function => [argument roles] (s = singular, p = plural, c = context, d = domain, n = number). */
$keywords = array(
	'__'              => array( 's', 'd' ),
	'_e'              => array( 's', 'd' ),
	'esc_html__'      => array( 's', 'd' ),
	'esc_html_e'      => array( 's', 'd' ),
	'esc_attr__'      => array( 's', 'd' ),
	'esc_attr_e'      => array( 's', 'd' ),
	'_x'              => array( 's', 'c', 'd' ),
	'_ex'             => array( 's', 'c', 'd' ),
	'esc_html_x'      => array( 's', 'c', 'd' ),
	'esc_attr_x'      => array( 's', 'c', 'd' ),
	'_n'              => array( 's', 'p', 'n', 'd' ),
	'_nx'             => array( 's', 'p', 'n', 'c', 'd' ),
	'_n_noop'         => array( 's', 'p', 'd' ),
	'_nx_noop'        => array( 's', 'p', 'c', 'd' ),
);

/** @var array<string,array{s:string,p:?string,c:?string,refs:string[],comments:string[]}> $entries */
$entries = array();
$add     = static function ( string $s, ?string $p, ?string $c, string $ref, string $comment ) use ( &$entries ): void {
	$key = ( null !== $c ? $c . "\x04" : '' ) . $s;
	if ( ! isset( $entries[ $key ] ) ) {
		$entries[ $key ] = array( 's' => $s, 'p' => $p, 'c' => $c, 'refs' => array(), 'comments' => array() );
	}
	$entries[ $key ]['refs'][] = $ref;
	if ( '' !== $comment && ! in_array( $comment, $entries[ $key ]['comments'], true ) ) {
		$entries[ $key ]['comments'][] = $comment;
	}
	if ( null !== $p ) {
		$entries[ $key ]['p'] = $p;
	}
};

$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
$php   = array();
$js    = array();
$json  = array();
foreach ( $files as $file ) {
	$path = substr( (string) $file, strlen( $root ) + 1 );
	if ( preg_match( '#^(vendor|node_modules|tests|bin|languages|\.[^/]+)/#', $path ) ) {
		continue;
	}
	if ( str_ends_with( $path, '.php' ) ) {
		$php[] = $path;
	} elseif ( str_ends_with( $path, '.js' ) ) {
		$js[] = $path;
	} elseif ( str_ends_with( $path, 'block.json' ) ) {
		$json[] = $path;
	}
}
sort( $php );
sort( $js );
sort( $json );

// PHP.
foreach ( $php as $path ) {
	$tokens  = token_get_all( (string) file_get_contents( $root . '/' . $path ) );
	$count   = count( $tokens );
	$comment = array( 'text' => '', 'line' => -10 );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) && preg_match( '/translators:\s*(.+?)\s*(\*\/)?$/s', $t[1], $m ) ) {
			$comment = array( 'text' => 'translators: ' . trim( preg_replace( '/\s*\n\s*\*?\s*/', ' ', $m[1] ) ), 'line' => $t[2] + substr_count( $t[1], "\n" ) );
			continue;
		}
		if ( ! is_array( $t ) || T_STRING !== $t[0] || ! isset( $keywords[ $t[1] ] ) ) {
			continue;
		}
		// Next meaningful token must be "(".
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( '(' !== ( $tokens[ $j ] ?? null ) ) {
			continue;
		}
		$prev = $i - 1;
		while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_WHITESPACE === $tokens[ $prev ][0] ) {
			--$prev;
		}
		if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
			continue;
		}
		// Collect arguments.
		$args  = array( array() );
		$depth = 0;
		for ( $k = $j + 1; $k < $count; $k++ ) {
			$tk = $tokens[ $k ];
			if ( in_array( $tk, array( '(', '[', '{' ), true ) ) {
				++$depth;
			} elseif ( in_array( $tk, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $tk && 0 === $depth ) {
				$args[] = array();
				continue;
			}
			if ( is_array( $tk ) && in_array( $tk[0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
				continue;
			}
			$args[ count( $args ) - 1 ][] = $tk;
		}
		$literal = static function ( array $parts ): ?string {
			$out = '';
			foreach ( $parts as $part ) {
				if ( '.' === $part ) {
					continue;
				}
				if ( ! is_array( $part ) || T_CONSTANT_ENCAPSED_STRING !== $part[0] ) {
					return null;
				}
				$out .= eval( 'return ' . $part[1] . ';' );
			}
			return '' === $out && array() === $parts ? null : $out;
		};
		$roles  = $keywords[ $t[1] ];
		$values = array();
		foreach ( $roles as $n => $role ) {
			$values[ $role ] = isset( $args[ $n ] ) ? $literal( $args[ $n ] ) : null;
		}
		if ( DOMAIN !== ( $values['d'] ?? null ) || null === $values['s'] || '' === $values['s'] ) {
			continue;
		}
		$line = $t[2];
		$add( $values['s'], $values['p'] ?? null, $values['c'] ?? null, $path . ':' . $line, ( $line - $comment['line'] ) <= 2 ? $comment['text'] : '' );
	}
}

// JavaScript (wp.i18n).
foreach ( $js as $path ) {
	$src = (string) file_get_contents( $root . '/' . $path );
	$str = "'((?:[^'\\\\]|\\\\.)*)'";
	if ( preg_match_all( "/\\b__\\(\\s*$str\\s*,\\s*'" . DOMAIN . "'\\s*\\)/", $src, $all, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $all[1] as $match ) {
			$line = substr_count( substr( $src, 0, $match[1] ), "\n" ) + 1;
			$add( stripcslashes( $match[0] ), null, null, $path . ':' . $line, '' );
		}
	}
}

// block.json.
foreach ( $json as $path ) {
	$data = json_decode( (string) file_get_contents( $root . '/' . $path ), true );
	if ( ! is_array( $data ) || DOMAIN !== ( $data['textdomain'] ?? '' ) ) {
		continue;
	}
	foreach ( array( 'title' => 'block title', 'description' => 'block description' ) as $field => $context ) {
		if ( ! empty( $data[ $field ] ) ) {
			$add( (string) $data[ $field ], null, $context, $path, '' );
		}
	}
	foreach ( (array) ( $data['keywords'] ?? array() ) as $keyword ) {
		$add( (string) $keyword, null, 'block keyword', $path, '' );
	}
}

// Plugin header.
$header = (string) file_get_contents( $root . '/support-captain.php' );
foreach ( array( 'Plugin Name', 'Description' ) as $field ) {
	if ( preg_match( '/^\s*\*\s*' . $field . ':\s*(.+)$/m', $header, $m ) ) {
		$add( trim( $m[1] ), null, null, 'support-captain.php', $field . ' of the plugin' );
	}
}

$esc = static fn( string $s ): string => '"' . str_replace( array( '\\', '"', "\n", "\t" ), array( '\\\\', '\\"', '\\n', '\\t' ), $s ) . '"';
$out = "# Copyright (C) Captain Suite\n# This file is distributed under the GPL-2.0-or-later.\nmsgid \"\"\nmsgstr \"\"\n"
	. "\"Project-Id-Version: Support Captain\\n\"\n\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n"
	. "\"X-Domain: support-captain\\n\"\n\"X-Generator: bin/make-pot.php\\n\"\n";
foreach ( $entries as $e ) {
	$out .= "\n";
	foreach ( $e['comments'] as $c ) {
		$out .= '#. ' . $c . "\n";
	}
	$out .= '#: ' . implode( ' ', array_slice( array_unique( $e['refs'] ), 0, 6 ) ) . "\n";
	if ( preg_match( '/%(\d+\$)?[sd]/', $e['s'] ) ) {
		$out .= "#, php-format\n";
	}
	if ( null !== $e['c'] ) {
		$out .= 'msgctxt ' . $esc( $e['c'] ) . "\n";
	}
	$out .= 'msgid ' . $esc( $e['s'] ) . "\n";
	if ( null !== $e['p'] ) {
		$out .= 'msgid_plural ' . $esc( $e['p'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n";
	} else {
		$out .= "msgstr \"\"\n";
	}
}
@mkdir( $root . '/languages' );
file_put_contents( $root . '/languages/support-captain.pot', $out );
fwrite( STDOUT, count( $entries ) . " strings written to languages/support-captain.pot\n" );
