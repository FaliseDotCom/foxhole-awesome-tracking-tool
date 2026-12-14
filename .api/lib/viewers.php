<?php

/**
 * Viewers of F.A.T.T.: while a map is open and visible, its requests for map data carry a random
 * id (X-Fatt-Viewer), one per browser while it is in use (.app/src/lib/viewer-id.js). The server
 * keeps only when it last saw each id, counts the ids seen in the last VIEWERS_ACTIVE_MINUTES,
 * and forgets older ones when the cron job samples the count (stats.php). Each address adds at
 * most VIEWERS_PER_SOURCE viewers, so made-up ids cannot inflate the count.
 */

/**
 * The viewer id header as PHP names it in $_SERVER (X-Fatt-Viewer).
 * @var string
 */
const VIEWERS_HEADER = 'HTTP_X_FATT_VIEWER';

/**
 * A viewer counts as watching when its map asked for data in this many minutes.
 * @var int
 */
const VIEWERS_ACTIVE_MINUTES = 5;

/**
 * Most viewers one address adds in VIEWERS_ACTIVE_MINUTES. Each browser is one viewer; this
 * leaves room for a household or a clan behind one address, and stops a script from adding
 * thousands of made-up ids.
 * @var int
 */
const VIEWERS_PER_SOURCE = 10;

/**
 * File with the random key for viewers_source(), made on first use. In the data folder, which
 * is never served.
 * @var string
 */
const VIEWERS_KEY_FILE = DATA_DIR . 'viewer-key.txt';

/**
 * Note that the viewer of this request is watching. Requests without a valid id are not
 * counted, nor new ids from an address that already added VIEWERS_PER_SOURCE viewers. Never
 * throws: a failing count must not break the map.
 *
 * @return void
 */
function viewers_seen() : void
{
  $id = (string) ( $_SERVER[ VIEWERS_HEADER ] ?? '' );
  if ( !preg_match( '/^[0-9a-f]{16,64}$/', $id ) )
  {
    return;
  }

  try
  {
    $now = (int) round( microtime( true ) * 1000 );
    warlog_store()?->seeViewer( $id, $now, viewers_source(), viewers_active_since( $now ), VIEWERS_PER_SOURCE );
  }
  catch ( Throwable $e )
  {
    error_log( 'Viewer not counted: ' . $e->getMessage() );
  }
}

/**
 * Where the viewer of this request comes from: a keyed hash of their address, so the database
 * never holds the address itself and the hash cannot be turned back into it by trying every
 * address.
 *
 * @return string 32 hex characters, or '' without an address.
 */
function viewers_source() : string
{
  $ip = client_ip();
  return $ip === '' ? '' : substr( hash_hmac( 'sha256', $ip, viewers_key() ), 0, 32 );
}

/**
 * The key for viewers_source(), made at random on first use.
 *
 * @return string The key; a fixed one when the file cannot be written, which still hides the
 *                address from anyone without the code.
 */
function viewers_key() : string
{
  $key = is_readable( VIEWERS_KEY_FILE ) ? trim( (string) file_get_contents( VIEWERS_KEY_FILE ) ) : '';
  if ( $key !== '' )
  {
    return $key;
  }

  $key = bin2hex( random_bytes( 32 ) );
  // x: only the first request writes the file; one that loses the race reads the winner's key
  $file = @fopen( VIEWERS_KEY_FILE, 'x' );
  if ( !$file )
  {
    $saved = is_readable( VIEWERS_KEY_FILE ) ? trim( (string) file_get_contents( VIEWERS_KEY_FILE ) ) : '';
    return $saved ?: 'fatt-viewers';
  }
  fwrite( $file, $key );
  fclose( $file );
  return $key;
}

/**
 * From when a viewer seen counts as watching now.
 *
 * @param  int $now The moment in ms.
 * @return int Time in ms.
 */
function viewers_active_since( int $now ) : int
{
  return $now - VIEWERS_ACTIVE_MINUTES * 60 * 1000;
}
