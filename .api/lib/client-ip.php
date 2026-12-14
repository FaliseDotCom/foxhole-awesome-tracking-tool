<?php

/**
 * The address of the visitor behind a request. The site runs behind Cloudflare, which connects
 * from its own addresses and passes the visitor's address in CF-Connecting-IP. That header is
 * trusted only when the request comes from Cloudflare: anyone reaching the server directly
 * could otherwise send any address in it.
 */

/**
 * Cloudflare's addresses, from https://www.cloudflare.com/ips-v4 and /ips-v6 (checked
 * 2026-12-14). A missing range only means visitors through it are counted by Cloudflare's
 * address instead of their own.
 * @var array<int, string>
 */
const CLIENT_IP_CLOUDFLARE = [
  '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
  '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
  '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
  '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
  '2a06:98c0::/29', '2c0f:f248::/32'
];

/**
 * The visitor's address: CF-Connecting-IP when the request comes from Cloudflare, otherwise the
 * address that connected.
 *
 * @return string IP address, or '' when there is none.
 */
function client_ip() : string
{
  $remote = (string) ( $_SERVER[ 'REMOTE_ADDR' ] ?? '' );
  $forwarded = (string) ( $_SERVER[ 'HTTP_CF_CONNECTING_IP' ] ?? '' );
  if ( $forwarded !== '' && filter_var( $forwarded, FILTER_VALIDATE_IP ) && client_ip_in( $remote, CLIENT_IP_CLOUDFLARE ) )
  {
    return $forwarded;
  }
  return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
}

/**
 * Whether an address lies in one of a list of ranges.
 *
 * @param  string             $ip     IPv4 or IPv6 address.
 * @param  array<int, string> $ranges Ranges in CIDR notation, such as 104.16.0.0/13.
 * @return bool
 */
function client_ip_in( string $ip, array $ranges ) : bool
{
  $address = @inet_pton( $ip );
  if ( $address === false )
  {
    return false;
  }

  foreach ( $ranges as $range )
  {
    [ $network, $bits ] = explode( '/', $range, 2 );
    $start = @inet_pton( $network );
    // an IPv4 address never matches an IPv6 range, nor the other way round
    if ( $start === false || strlen( $start ) !== strlen( $address ) )
    {
      continue;
    }

    $bits = (int) $bits;
    $bytes = intdiv( $bits, 8 );
    if ( substr( $address, 0, $bytes ) !== substr( $start, 0, $bytes ) )
    {
      continue;
    }
    $rest = $bits % 8;
    $mask = $rest ? ( 0xff << ( 8 - $rest ) ) & 0xff : 0;
    if ( !$rest || ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $start[ $bytes ] ) & $mask ) )
    {
      return true;
    }
  }
  return false;
}
