<?php
/**
 * Run under php -d pcre.jit=0 (see MaskPatternsTest): the time the text pipeline takes for texts made of one piece
 * repeated, the kind a pattern tried from every place in a run takes the square of the length for. Without the JIT,
 * because that is where such a pattern is slowest and the JIT is not everywhere. Prints JSON: piece => milliseconds,
 * and "pipeline" => true when the control text was masked.
 *
 * Usage: php mask-time-child.php
 *
 * @package WPCheckpoint
 */

require dirname( __DIR__, 2 ) . '/bootstrap.php';

use WPCheckpoint\Support\Redactor;
use WPCheckpoint\Support\TextMask;

$mask = TextMask::redact_only( new Redactor() );
// The piece, and how many bytes of it: each is long enough that the pattern it is for, tried from every place in the
// run, takes many seconds here.
$texts = array(
	'key'    => str_repeat( 'auth-', 2000 ),
	'name'   => str_repeat( 'a-', 64000 ),
	// The signs between the words of these two are not a key's characters: joined by "." or "-" the whole text is
	// one run for the pattern of a key and its value too, which comes first.
	'mail'   => str_repeat( 'aaaa%', 128000 ) . ' @x.org',
	'scheme' => str_repeat( 'a+', 256000 ) . ' ://x:y@',
	// Words that begin with a digit, each after a character that ends a scheme's run: what is passed over before
	// a scheme stays within the run, or each of them is a run's start that reads the rest.
	// (With a password in the URL: without an "@" in the text the redactor's pattern is not tried at all.)
	'digits' => str_repeat( '1_', 128000 ) . ' see http://u:p@h/',
	'dates'  => str_repeat( '2026_12_24_', 24000 ) . ' see http://u:p@h/',
	// One long word that is at no word's start for a scheme (after an underscore): passed over as one piece, or
	// letter by letter it reaches PCRE's limit and the whole text is replaced.
	// (Of a letter no key name begins with: the pattern of a key and its value has a limit of its own for those.)
	'word'   => '_' . str_repeat( 'x', 500000 ) . ' see http://u:p@h/',
);
$out   = array();
foreach ( $texts as $which => $text ) {
	$start         = microtime( true );
	$said          = $mask->clean( $text );
	$out[ $which ] = array(
		'ms'    => (int) round( 1000 * ( microtime( true ) - $start ) ),
		'bytes' => strlen( $text ),
		// None of them holds anything to mask: a text that comes back as another is one a pattern failed on.
		// (The two with a URL at their end come back with its password and host masked, and nothing else.)
		'same'  => str_replace( 'http://u:p@h/', 'http://u:[redacted]@{external-host}/', $text ) === $said,
	);
}
$out['pipeline'] = 'password=[redacted] a***@example.com [backup]' === $mask->clean( 'password=hunter2 alice@example.com site-20260918-100000-a1b2' );
$out['jit']      = (string) ini_get( 'pcre.jit' );
echo json_encode( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress here.
