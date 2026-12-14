<?php

use GuzzleHttp\Client;

/**
 * Statistics over time, recorded by cron tasks (see cron.php): the war report of every hex
 * (enlistments and casualties) and the number of players in the game. Stored next to the war
 * log in its database.
 */

/**
 * Samples closer together than this are skipped, in seconds; the cron job runs every 15.
 * @var int
 */
const STATS_INTERVAL = 5 * 60;

/**
 * Hours of statistics that stand for the whole current war in /api/stats (?hours=war).
 * @var int
 */
const STATS_WHOLE_WAR = 0;

/**
 * Most samples per series in /api/stats; longer spans keep the last sample of each stretch of
 * time, so a week or a whole war stays small.
 * @var int
 */
const STATS_MAX_POINTS = 300;

/**
 * The spans /api/stats answers, as ?hours= gives them, with their hours: the spans the charts
 * offer (.app/src/stores/stats.js). Any other value gets the default.
 * @var array<string, int>
 */
const STATS_SPANS = [
  'war' => STATS_WHOLE_WAR,
  '168' => 168,
  '24'  => 24,
  '8'   => 8,
  '4'   => 4
];

/**
 * The span of /api/stats without a valid ?hours=, a key of STATS_SPANS.
 * @var string
 */
const STATS_DEFAULT_SPAN = '24';

/**
 * How long an answer of /api/stats is reused, in seconds, so many requests in a short time cost
 * one set of database queries. The samples it is made of are minutes apart.
 * @var int
 */
const STATS_CACHE_SECONDS = 30;

/**
 * The hours of a span as ?hours= gives it.
 *
 * @param  mixed $span The ?hours= value, which may be anything.
 * @return int Hours for stats_summary(): one of STATS_SPANS, the default for anything else.
 */
function stats_span_hours( mixed $span ) : int
{
  $key = is_string( $span ) && isset( STATS_SPANS[ $span ] ) ? $span : STATS_DEFAULT_SPAN;
  return STATS_SPANS[ $key ];
}

/**
 * stats_summary(), reused for STATS_CACHE_SECONDS. Never throws.
 *
 * @param  string $shard Shard name, a live shard.
 * @param  int    $hours Hours, one of STATS_SPANS.
 * @return array<string, mixed> As stats_summary(); [] without data, which is not cached.
 */
function stats_summary_cached( string $shard, int $hours ) : array
{
  $cache = new Cache( 'stats' );
  $key = "stats-{$shard}-{$hours}";
  try
  {
    $stats = $cache->get( $key );
    if ( is_array( $stats ) && $stats )
    {
      return $stats;
    }
  }
  catch ( Throwable $e )
  {
    error_log( 'Reading cached statistics failed: ' . $e->getMessage() );
  }

  $stats = stats_summary( $shard, $hours );
  if ( $stats )
  {
    try
    {
      $cache->save( $key, $stats, STATS_CACHE_SECONDS );
    }
    catch ( Throwable $e )
    {
      error_log( 'Caching statistics failed: ' . $e->getMessage() );
    }
  }
  return $stats;
}

/**
 * Steam's count of players in the game right now (all shards together; Steam knows no teams).
 * @var string
 */
const STATS_STEAM_PLAYERS = 'https://api.steampowered.com/ISteamUserStats/GetNumberOfCurrentPlayers/v1/?appid=505460';

/**
 * Whether a sample taken at a time is due again.
 *
 * @param  int $last Time of the last sample in ms, 0 for never.
 * @return bool True when STATS_INTERVAL has passed.
 */
function stats_due( int $last ) : bool
{
  return (int) round( microtime( true ) * 1000 ) - $last >= STATS_INTERVAL * 1000;
}

/**
 * Cron task: sample the war report of every hex of every live shard, every STATS_INTERVAL.
 *
 * @param  FoxholeApi $api API client.
 * @param  string     $via How the run was started, for the log: cli or url.
 * @return array<string, mixed> Per shard the number of hexes sampled, or { skipped: reason }.
 */
function stats_reports_cron( FoxholeApi $api, string $via ) : array
{
  $store = warlog_store();
  if ( !$store )
  {
    return [ 'skipped' => 'no database' ];
  }

  $result = [];
  foreach ( $api->get_shards() as $shard )
  {
    if ( !stats_due( $store->getReportTime( $shard ) ) )
    {
      continue;
    }
    $api->set_shard( $shard );
    $war = (int) ( $api->get_war()[ 'warNumber' ] ?? 0 );
    $reports = $war ? $api->async_war_reports() : [];
    if ( $reports )
    {
      $store->saveReports( $shard, $war, (int) round( microtime( true ) * 1000 ), $reports );
    }
    $result[ $shard ] = count( $reports );
    log_line( CRON_LOG, "{$via}: {$shard}: war reports of " . count( $reports ) . ' hexes' );
  }
  return $result ?: [ 'skipped' => 'sampled less than ' . STATS_INTERVAL . 's ago' ];
}

/**
 * Statistics of a shard's current war for /api/stats: totals over time, casualties per hex in
 * the last hour and day, when each hex last changed, and players and viewers over time. Never
 * throws.
 *
 * @param  string $shard Shard name.
 * @param  int    $hours How far back the series go, 1 to 168, or STATS_WHOLE_WAR for since the
 *                       first sample of the war.
 * @return array<string, mixed> { war, now, from, series, hexes, changed, players, viewers,
 *                              watching }, or [] without data.
 */
function stats_summary( string $shard, int $hours ) : array
{
  try
  {
    $store = warlog_store();
    $status = $store ? $store->getStatus( $shard ) : [];
    if ( !$status )
    {
      return [];
    }

    $war = (int) $status[ 'war' ];
    $now = (int) round( microtime( true ) * 1000 );
    $from = $hours === STATS_WHOLE_WAR
      ? ( $store->getReportStart( $shard, $war ) ?: $now - 3600 * 1000 )
      : $now - min( 168, max( 1, $hours ) ) * 3600 * 1000;
    $latest = $store->getReportsAt( $shard, $war, $now );
    $hour_ago = $store->getReportsAt( $shard, $war, $now - 3600 * 1000 );
    $day_ago = $store->getReportsAt( $shard, $war, $now - 86400 * 1000 );

    // casualties per team since a moment; with less recorded, since recording started
    $since = fn( array $then, string $hex ) : array => [
      'wardens'   => max( 0, $latest[ $hex ][ 'wardens' ] - ( $then[ $hex ][ 'wardens' ] ?? $latest[ $hex ][ 'wardens' ] ) ),
      'colonials' => max( 0, $latest[ $hex ][ 'colonials' ] - ( $then[ $hex ][ 'colonials' ] ?? $latest[ $hex ][ 'colonials' ] ) ),
      'from'      => (int) ( $then[ $hex ][ 'time' ] ?? $latest[ $hex ][ 'time' ] )
    ];

    $hexes = [];
    foreach ( array_keys( $latest ) as $hex )
    {
      $hexes[ $hex ] = [ 'hour' => $since( $hour_ago, $hex ), 'day' => $since( $day_ago, $hex ) ];
    }

    return [
      'war'     => $war,
      'now'     => $now,
      // start of the series, the same for all of them
      'from'    => $from,
      // [ time, wardens casualties, colonials casualties, enlistments ], totals so far this war;
      // from an hour before the span, for casualties per hour from its start
      'series'  => stats_thin( $store->getReportSeries( $shard, $war, $from - 3600 * 1000 ), $from - 3600 * 1000, $now ),
      'hexes'   => $hexes,
      'changed' => $store->getLastChanges( $shard, $war ),
      // [ time, players in the game ]
      'players' => stats_thin( $store->getCountSeries( WarlogStore::PLAYERS, $from ), $from, $now ),
      // [ time, viewers of F.A.T.T. in the VIEWERS_ACTIVE_MINUTES before ]
      'viewers' => stats_thin( $store->getCountSeries( WarlogStore::VIEWERS, $from ), $from, $now ),
      // viewers of F.A.T.T. right now
      'watching' => $store->countViewers( viewers_active_since( $now ) )
    ];
  }
  catch ( Throwable $e )
  {
    error_log( 'Statistics unavailable: ' . $e->getMessage() );
    return [];
  }
}

/**
 * At most STATS_MAX_POINTS samples of a series: the time is cut into that many equal stretches
 * and the last sample of each is kept, so the newest sample always stays. Series that are short
 * enough are returned as they are.
 *
 * @param  array<int, array<int, int>> $series Samples [ time, ...values ], oldest first.
 * @param  int                         $from   Start of the span in ms.
 * @param  int                         $to     End of the span in ms.
 * @return array<int, array<int, int>> The kept samples, oldest first.
 */
function stats_thin( array $series, int $from, int $to ) : array
{
  $step = (int) ceil( max( 1, $to - $from ) / STATS_MAX_POINTS );
  if ( count( $series ) <= STATS_MAX_POINTS )
  {
    return $series;
  }

  $kept = [];
  foreach ( $series as $sample )
  {
    $kept[ intdiv( max( 0, $sample[ 0 ] - $from ), $step ) ] = $sample;
  }
  return array_values( $kept );
}

/**
 * The last sampled player count, for /api/players. When the cron job has not sampled for
 * twice STATS_INTERVAL, the request samples it itself. Never throws.
 *
 * @return array{time: int, count: int} Sample time in ms and players; 0 and 0 when unknown.
 */
function stats_players() : array
{
  try
  {
    $store = warlog_store();
    if ( !$store )
    {
      return [ 'time' => 0, 'count' => 0 ];
    }
    $players = $store->getCount( WarlogStore::PLAYERS );
    if ( (int) round( microtime( true ) * 1000 ) - $players[ 'time' ] > 2 * STATS_INTERVAL * 1000 )
    {
      stats_players_cron( 'request' );
      $players = $store->getCount( WarlogStore::PLAYERS );
    }
    return $players;
  }
  catch ( Throwable $e )
  {
    error_log( 'Player count unavailable: ' . $e->getMessage() );
    return [ 'time' => 0, 'count' => 0 ];
  }
}

/**
 * Cron task: sample the number of players in the game from Steam, every STATS_INTERVAL.
 *
 * @param  string $via How the run was started, for the log: cli or url.
 * @return array<string, mixed> { players } or { skipped: reason }.
 */
function stats_players_cron( string $via ) : array
{
  $store = warlog_store();
  if ( !$store )
  {
    return [ 'skipped' => 'no database' ];
  }
  if ( !stats_due( $store->getCount( WarlogStore::PLAYERS )[ 'time' ] ) )
  {
    return [ 'skipped' => 'sampled less than ' . STATS_INTERVAL . 's ago' ];
  }

  $response = ( new Client( [ 'timeout' => 5 ] ) )->get( STATS_STEAM_PLAYERS );
  $body = json_decode( (string) $response->getBody(), true );
  $count = (int) ( $body[ 'response' ][ 'player_count' ] ?? 0 );
  if ( !$count )
  {
    return [ 'skipped' => 'Steam sent no player count' ];
  }

  $store->saveCount( WarlogStore::PLAYERS, (int) round( microtime( true ) * 1000 ), $count );
  log_line( CRON_LOG, "{$via}: {$count} players" );
  return [ 'players' => $count ];
}

/**
 * Cron task: sample the viewers of F.A.T.T. (viewers.php), every STATS_INTERVAL, and forget the
 * viewers no longer watching.
 *
 * @param  string $via How the run was started, for the log: cli or url.
 * @return array<string, mixed> { viewers } or { skipped: reason }.
 */
function stats_viewers_cron( string $via ) : array
{
  $store = warlog_store();
  if ( !$store )
  {
    return [ 'skipped' => 'no database' ];
  }
  if ( !stats_due( $store->getCount( WarlogStore::VIEWERS )[ 'time' ] ) )
  {
    return [ 'skipped' => 'sampled less than ' . STATS_INTERVAL . 's ago' ];
  }

  $now = (int) round( microtime( true ) * 1000 );
  $since = viewers_active_since( $now );
  $count = $store->countViewers( $since );
  $store->forgetViewers( $since );
  $store->saveCount( WarlogStore::VIEWERS, $now, $count );
  log_line( CRON_LOG, "{$via}: {$count} viewers" );
  return [ 'viewers' => $count ];
}
