<?php

namespace WPCheckpoint\Tests\Unit\Support;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The plugin sends requests to the site it runs on and to no other host. Every place in what it ships that can send
 * something off the server it runs on (an HTTP request, a socket, mail) is listed in SENDERS with where its address
 * comes from and what starts it; a place that is not listed, a count that changed and a listing nothing answers to
 * all fail. A literal URL in what ships names a host of HOSTS, with why it is there.
 *
 * Not seen: a request made by a function called through a variable whose name is built at run time, a URL handed to
 * a stream function (fopen(), file_get_contents(), copy()), and what WordPress itself sends.
 */
final class OwnRequestsTest extends TestCase {

	/**
	 * Functions and classes that send something off the server.
	 *
	 * @var string[]
	 */
	const NAMES = array(
		'wp_remote_get',
		'wp_remote_post',
		'wp_remote_head',
		'wp_remote_request',
		'wp_safe_remote_get',
		'wp_safe_remote_post',
		'wp_safe_remote_head',
		'wp_safe_remote_request',
		'wp_remote_fopen',
		'download_url',
		'fetch_feed',
		'wp_oembed_get',
		'_wp_http_get_object',
		'WP_Http',
		'curl_init',
		'curl_multi_init',
		'fsockopen',
		'pfsockopen',
		'stream_socket_client',
		'socket_create',
		'wp_mail',
		'mail',
	);

	/**
	 * Each place that sends: file => list of array( name, times, where the address comes from, what starts it ).
	 *
	 * @var array<string, array<int, array{0: string, 1: int, 2: string, 3: string}>>
	 */
	const SENDERS = array(
		'src/Support/Environment.php' => array(
			array( 'wp_remote_post', 1, 'rest_url() of the plugin\'s own probe route', 'the Tools tab opened with no result kept, and its Re-check button' ),
		),
		'src/Support/Protection.php'  => array(
			array( 'wp_remote_get', 1, 'the URL of the storage directory under this site\'s own content or uploads URL (url_for())', 'the Tools tab\'s button that verifies the directory protection' ),
		),
		'src/Jobs/Loopback.php'       => array(
			array( 'wp_remote_post', 1, 'rest_url() of the job\'s own tick route', 'a job that has not ended, to go on after the page that started it is closed' ),
		),
		'src/Jobs/SwapStep.php'       => array(
			array( 'wp_remote_get', 1, 'the home and site addresses of this site as they were before the swap (addresses())', 'a restore, when it checks the site it has just swapped in' ),
		),
	);

	/**
	 * Hosts a literal URL in what ships may name, and why.
	 *
	 * @var array<string, string>
	 */
	const HOSTS = array(
		'www.gnu.org'      => 'the licence, in the plugin header',
		'wpcheckpoint.com' => 'the plugin\'s own site, in the plugin header',
		'json-schema.org'  => 'the name of the schema dialect in a REST schema; an identifier, not requested',
		'old.example'      => 'an example in a docblock',
		'shop.example.com' => 'an example in a docblock',
	);

	/**
	 * The repository's root.
	 */
	private static function root(): string {
		return dirname( __DIR__, 3 );
	}

	/**
	 * The files the plugin ships that hold code or markup: path from the root => contents.
	 *
	 * @return array<string, string>
	 */
	private static function shipped(): array {
		$found = array();
		foreach ( array( 'wp-checkpoint.php', 'uninstall.php' ) as $entry ) {
			$found[ $entry ] = (string) file_get_contents( self::root() . '/' . $entry );
		}
		foreach ( array( 'src', 'assets', 'restore' ) as $dir ) {
			if ( ! is_dir( self::root() . '/' . $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( ! in_array( $file->getExtension(), array( 'php', 'js', 'css', 'html' ), true ) ) {
					continue;
				}
				$found[ str_replace( '\\', '/', substr( $file->getPathname(), strlen( self::root() ) + 1 ) ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * How often PHP code names each sender: a call, a `new`, or the name alone in a string (a callback). Comments,
	 * methods and declarations of that name are not counted.
	 *
	 * @param string $php PHP source.
	 * @return array<string, int>
	 */
	private static function senders( string $php ): array {
		$found  = array();
		$tokens = array();
		foreach ( token_get_all( $php ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}
		$named = defined( 'T_NAME_FULLY_QUALIFIED' ) ? array( T_STRING, constant( 'T_NAME_FULLY_QUALIFIED' ) ) : array( T_STRING );
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			$name = null;
			if ( in_array( $token[0], $named, true ) ) {
				$before = $tokens[ $i - 1 ] ?? null;
				if ( is_array( $before ) && in_array( $before[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST ), true ) ) {
					continue;
				}
				$name = ltrim( $token[1], '\\' );
			} elseif ( T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
				$name = ltrim( substr( $token[1], 1, -1 ), '\\' );
			}
			foreach ( self::NAMES as $sender ) {
				if ( null !== $name && 0 === strcasecmp( $sender, $name ) ) {
					$found[ $sender ] = ( $found[ $sender ] ?? 0 ) + 1;
				}
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * The hosts of the literal URLs in a text.
	 *
	 * @param string $text Any text.
	 * @return string[]
	 */
	private static function hosts( string $text ): array {
		preg_match_all( '#\bhttps?://([A-Za-z0-9.-]*[A-Za-z0-9])#', $text, $matches );
		$hosts = array_values( array_unique( array_map( 'strtolower', $matches[1] ) ) );
		sort( $hosts );
		return $hosts;
	}

	public function test_the_scan_sees_each_way_of_sending_and_not_what_only_looks_like_one(): void {
		foreach ( self::NAMES as $name ) {
			if ( 'WP_Http' === $name ) {
				continue;
			}
			$this->assertSame( array( $name => 1 ), self::senders( "<?php {$name}( \$url );" ), "{$name} called" );
			$this->assertSame( array( $name => 1 ), self::senders( "<?php \\{$name}( \$url );" ), "{$name} called from the root namespace" );
			$this->assertSame( array( $name => 1 ), self::senders( "<?php array_map( '{$name}', \$urls );" ), "{$name} as a callback" );
		}
		$this->assertSame( array( 'WP_Http' => 1 ), self::senders( '<?php $http = new WP_Http();' ) );
		$this->assertSame( array( 'WP_Http' => 1 ), self::senders( '<?php $http = new \WP_Http();' ) );
		$this->assertSame( array( 'wp_remote_get' => 2 ), self::senders( '<?php wp_remote_get( $a ); WP_REMOTE_GET( $b );' ) );
		$this->assertSame(
			array(),
			self::senders( '<?php // wp_remote_get( $url )' . "\n" . '/** mail() */ $this->mail( $x ); Mailer::mail( $x ); function mail() {} $said = "wp_remote_get is not called"; $key = \'email\';' )
		);
		$this->assertSame( array( 'a.example', 'b.example.com' ), self::hosts( 'see https://b.example.com/x and http://a.example. Also HTTPS://A.example/' ) );
		$this->assertSame( array(), self::hosts( 'rest_url( $route ) and "//protocol-relative" and https:// alone' ) );
	}

	public function test_every_place_that_sends_is_listed_with_where_to_and_what_starts_it(): void {
		$found = array();
		$seen  = 0;
		foreach ( self::shipped() as $path => $contents ) {
			if ( 'php' !== pathinfo( $path, PATHINFO_EXTENSION ) ) {
				continue;
			}
			++$seen;
			$senders = self::senders( $contents );
			if ( array() !== $senders ) {
				$found[ $path ] = $senders;
			}
		}
		$this->assertGreaterThan( 100, $seen, 'the scan read the plugin\'s sources' );
		$listed = array();
		foreach ( self::SENDERS as $path => $places ) {
			foreach ( $places as $place ) {
				$this->assertNotSame( '', trim( $place[2] ), "{$path}: where {$place[0]} sends to" );
				$this->assertNotSame( '', trim( $place[3] ), "{$path}: what starts {$place[0]}" );
				$listed[ $path ][ $place[0] ] = $place[1];
			}
			ksort( $listed[ $path ] );
		}
		ksort( $listed );
		$this->assertSame(
			$listed,
			$found,
			'Every request the plugin sends goes to the site itself and is started by its user or by a job that has not ended: list a new one in SENDERS with both, or do not send it.'
		);
	}

	public function test_a_literal_url_in_what_ships_names_a_listed_host(): void {
		$found = array();
		foreach ( self::shipped() as $path => $contents ) {
			foreach ( self::hosts( $contents ) as $host ) {
				$found[ $host ][] = $path;
			}
		}
		// The control: the scan reads the URLs that are there.
		$this->assertArrayHasKey( 'wpcheckpoint.com', $found );
		$this->assertSame( array( 'wp-checkpoint.php' ), $found['wpcheckpoint.com'] );
		$unlisted = array_diff_key( $found, self::HOSTS );
		$this->assertSame( array(), $unlisted, 'A URL of another host in what the plugin ships: list the host in HOSTS with why it is there (never to be requested without the user turning that on).' );
		$this->assertSame( array(), array_keys( array_diff_key( self::HOSTS, $found ) ), 'Listed hosts no shipped file names any more.' );
	}
}
