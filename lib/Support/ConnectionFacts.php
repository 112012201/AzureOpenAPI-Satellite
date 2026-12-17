<?php

namespace SatApi\Support;

use SatApi\Http\Request;

/**
 * The facts behind the connection strip: where the visitor is, which of the three
 * addresses they are on, and what the TLS terminator agreed with its peer.
 *
 * THREE THINGS THIS FILE EXISTS TO KEEP APART
 *
 *   1. The visitor's address and the socket peer are not the same thing on an
 *      edge-terminated address. `Request::ip()` returns the forwarded client
 *      address; `REMOTE_ADDR` is whoever actually opened the TCP connection to
 *      this host -- which is the CDN's backhaul, not the visitor. Both are shown,
 *      labelled, because a panel that printed one and called it "the node" would
 *      be guessing.
 *
 *   2. TLS values from `fastcgi_param SSL_*` describe the leg nginx terminated.
 *      On the direct address that is the browser's own connection. On EdgeOne and
 *      AnyCDN it is the edge→origin leg, and the browser's own negotiation is
 *      invisible from here -- reporting the origin leg as if it were the browser's
 *      would be the one thing this panel must not do.
 *
 *   3. The zone comes from the hostname, never from a header. Neither CDN signs
 *      its hop, so a header claiming to be one would be an assertion, not a fact.
 */
final class ConnectionFacts
{
    /** Zone names are the operator's: DIR, EdgeOne, AnyCDN. */
    const ZONE_A = 'A';
    const ZONE_B = 'B';
    const ZONE_C = 'C';
    const ZONE_D = 'D';

    /**
     * @return array<string,mixed>
     */
    public static function describe(Request $request)
    {
        $zone = self::zone($request);

        /*
         * REALIP_PEER is nginx's $realip_remote_addr: the address that opened the
         * TCP connection BEFORE the real_ip module rewrote $remote_addr from
         * EO-Connecting-IP. With EdgeOne in front, $remote_addr is the visitor and
         * REALIP_PEER is the edge node's egress -- which is the only way this host
         * can say anything true about "the node". On the direct address the two are
         * the same address, so the peer row is not rendered at all (see the shell).
         */
        $peerIp = trim((string) $request->server('REALIP_PEER', ''));
        if ($peerIp === '') {
            $peerIp = trim((string) $request->server('REMOTE_ADDR', ''));
        }

        $tlsProtocol = trim((string) $request->server('SSL_PROTOCOL', ''));
        $tlsCipher   = trim((string) $request->server('SSL_CIPHER', ''));
        $tlsCurve    = trim((string) $request->server('SSL_CURVE', ''));

        return array(
            'zone'   => $zone,
            'client' => self::endpoint((string) $request->ip()),
            'peer'   => self::endpoint($peerIp),
            'tls'    => array(
                'protocol'   => self::prettyProtocol($tlsProtocol),
                'cipher'     => $tlsCipher,
                'curve'      => $tlsCurve,
                'http'       => self::prettyHttp((string) $request->server('SERVER_PROTOCOL', '')),
                // True when the values above belong to the edge→origin leg.
                'origin_leg' => $zone['code'] !== self::ZONE_A,
                'known'      => $tlsProtocol !== '' || $tlsCipher !== '',
            ),
        );
    }

    /**
     * Which allocation zone answered, from the hostname alone.
     *
     * @return array<string,string>
     */
    public static function zone(Request $request)
    {
        $entry = Endpoint::current($request);
        $cdn = strtolower(trim((string) (isset($entry['cdn']) ? $entry['cdn'] : '')));

        if ($cdn === 'edgeone') {
            return array('code' => self::ZONE_B, 'id' => 'edgeone', 'name' => 'EdgeOne');
        }
        if ($cdn === 'scdn') {
            return array('code' => self::ZONE_C, 'id' => 'scdn', 'name' => 'AnyCDN');
        }
        if ($cdn === 'tencent') {
            return array('code' => self::ZONE_D, 'id' => 'tencent', 'name' => 'Tencent CDN');
        }

        return array('code' => self::ZONE_A, 'id' => 'origin', 'name' => 'DIR');
    }

    /**
     * @param string $ip
     * @return array<string,mixed>
     */
    private static function endpoint($ip)
    {
        $ip = trim((string) $ip);
        // A non-address here is not worth a lookup, and "0.0.0.0" is Request's
        // fallback rather than a real peer.
        $valid = $ip !== '' && $ip !== '0.0.0.0' && filter_var($ip, FILTER_VALIDATE_IP) !== false;
        $geo = $valid ? IpGeo::lookup($ip) : null;

        return array(
            'ip'      => $ip,
            'valid'   => $valid,
            'geo'     => $geo,
            'summary' => is_array($geo) && isset($geo['summary']) ? (string) $geo['summary'] : '',
        );
    }

    /**
     * "TLSV1.3" -> "TLS 1.3". nginx returns the OpenSSL name, uppercased.
     */
    private static function prettyProtocol($value)
    {
        $value = strtoupper(trim((string) $value));
        if (preg_match('/^TLSV?([0-9]+\.[0-9]+)$/', $value, $m)) {
            return 'TLS ' . $m[1];
        }

        return $value;
    }

    /**
     * "HTTP/2.0" -> "h2", "HTTP/3.0" -> "h3", "HTTP/1.1" -> "h1".
     *
     * nginx speaks HTTP/3 over QUIC, so the transport is implied by the version:
     * anything above HTTP/1.1 is TLS-or-QUIC and nothing here can tell them apart
     * from the server side alone.
     */
    private static function prettyHttp($value)
    {
        $value = strtoupper(trim((string) $value));
        if (strpos($value, 'HTTP/3') === 0) {
            return 'h3';
        }
        if (strpos($value, 'HTTP/2') === 0) {
            return 'h2';
        }
        if (strpos($value, 'HTTP/1') === 0) {
            return 'h1';
        }

        return '';
    }

    /**
     * The four labels the panel needs, translated once so the template and the
     * client script cannot drift apart.
     *
     * @return array<string,string>
     */
    public static function transportLabels()
    {
        return array(
            'quic' => 'QUIC',
            'tls'  => 'TLS',
        );
    }
}
