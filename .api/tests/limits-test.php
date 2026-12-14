<?php

/**
 * Tests the limits on what anonymous requests can cost or change: the visitor's address behind
 * Cloudflare, the most viewers one address adds, and the spans /api/stats answers. From the
 * repository root:
 *
 *   php .api/tests/limits-test.php
 *
 * Uses a database in the system's temporary folder, never the real one. Exits with 1 when a
 * check fails.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/client-ip.php';
require_once __DIR__ . '/../lib/warlog-store.php';
require_once __DIR__ . '/../lib/stats.php';

/**
 * Number of failed checks so far.
 * @var int
 */
$failed = 0;

/**
 * Report one check.
 *
 * @param  string $name     What is checked.
 * @param  mixed  $actual   The outcome.
 * @param  mixed  $expected The outcome it should be.
 * @return void
 */
function check( string $name, mixed $actual, mixed $expected ) : void
{
  global $failed;
  if ( $actual === $expected )
  {
    echo 'ok      ' . $name . PHP_EOL;
    return;
  }
  $failed++;
  echo 'FAILED  ' . $name . PHP_EOL;
  echo '  expected ' . json_encode( $expected ) . PHP_EOL;
  echo '  actual   ' . json_encode( $actual ) . PHP_EOL;
}

/**
 * The visitor's address for a request with these server values.
 *
 * @param  string $remote    REMOTE_ADDR.
 * @param  string $forwarded CF-Connecting-IP, '' for none.
 * @return string client_ip().
 */
function ip_for( string $remote, string $forwarded = '' ) : string
{
  $_SERVER[ 'REMOTE_ADDR' ] = $remote;
  unset( $_SERVER[ 'HTTP_CF_CONNECTING_IP' ] );
  if ( $forwarded !== '' )
  {
    $_SERVER[ 'HTTP_CF_CONNECTING_IP' ] = $forwarded;
  }
  return client_ip();
}

// ranges
check( 'IPv4 inside a /13', client_ip_in( '104.23.255.1', [ '104.16.0.0/13' ] ), true );
check( 'IPv4 just outside a /13', client_ip_in( '104.24.0.1', [ '104.16.0.0/13' ] ), false );
check( 'IPv4 inside a /20', client_ip_in( '173.245.63.255', [ '173.245.48.0/20' ] ), true );
check( 'IPv6 inside a /29', client_ip_in( '2a06:98c7:ffff::1', [ '2a06:98c0::/29' ] ), true );
check( 'IPv6 outside a /29', client_ip_in( '2a06:98c8::1', [ '2a06:98c0::/29' ] ), false );
check( 'IPv4 never matches an IPv6 range', client_ip_in( '104.16.0.1', [ '2400:cb00::/32' ] ), false );
check( 'not an address', client_ip_in( 'nonsense', CLIENT_IP_CLOUDFLARE ), false );

// the visitor's address
check( 'Cloudflare passes the visitor on', ip_for( '162.158.1.1', '203.0.113.7' ), '203.0.113.7' );
check( 'Cloudflare over IPv6', ip_for( '2606:4700::1', '2001:db8::7' ), '2001:db8::7' );
check( 'the header is ignored from anyone else', ip_for( '198.51.100.9', '203.0.113.7' ), '198.51.100.9' );
check( 'an invalid header is ignored', ip_for( '162.158.1.1', 'nonsense' ), '162.158.1.1' );
check( 'without the header', ip_for( '198.51.100.9' ), '198.51.100.9' );
check( 'without any address', ip_for( '' ), '' );

// viewers per source
$file = sys_get_temp_dir() . '/fatt-limits-test-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$store = new WarlogStore( $file );
$now = 10_000_000;
$since = $now - 5 * 60 * 1000;
for ( $i = 0; $i < 15; $i++ )
{
  $store->seeViewer( sprintf( 'a%015x', $i ), $now, 'source-a', $since, 10 );
}
check( 'one source adds at most 10 viewers', $store->countViewers( $since ), 10 );

$store->seeViewer( 'b000000000000001', $now, 'source-b', $since, 10 );
check( 'another source still adds viewers', $store->countViewers( $since ), 11 );

// a known viewer is kept up to date though its source is full
$later = $now + 4 * 60 * 1000;
$store->seeViewer( sprintf( 'a%015x', 0 ), $later, 'source-a', $later - 5 * 60 * 1000, 10 );
check( 'a known viewer stays counted', $store->countViewers( $now + 1 ), 1 );

// once the old viewers of a source no longer count, it adds new ones again
$much_later = $now + 6 * 60 * 1000;
$store->seeViewer( 'a00000000000000f', $much_later, 'source-a', $much_later - 5 * 60 * 1000, 10 );
check( 'a source adds viewers again after the window', $store->countViewers( $much_later ), 1 );

unset( $store );
@unlink( $file );

// spans of /api/stats
check( 'the whole war', stats_span_hours( 'war' ), STATS_WHOLE_WAR );
check( 'a span the charts offer', stats_span_hours( '168' ), 168 );
check( 'another number gives the default', stats_span_hours( '100000' ), 24 );
check( 'an array gives the default', stats_span_hours( [ '4' ] ), 24 );
check( 'no value gives the default', stats_span_hours( null ), 24 );

echo PHP_EOL . $failed . ' failed' . PHP_EOL;
exit( $failed ? 1 : 0 );
