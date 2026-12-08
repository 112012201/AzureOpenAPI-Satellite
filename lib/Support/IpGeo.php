<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * Offline IP → 归属地 + 运营商, from an ip2region v2 database (IPv4 and IPv6).
 *
 * WHY A LOCAL FILE
 *
 * The connection strip shows the visitor which address they arrived on and what the
 * network behind it is. Doing that with a third-party lookup service would mean
 * handing a visitor's address to someone else on every page view, which is the
 * opposite of what a panel about its own connection should do -- so the table ships
 * with the deployment and the lookup never leaves the host.
 *
 * WHY NO LIBRARY
 *
 * ip2region's xdb format is small enough to read directly: a 256-byte header, a
 * two-byte-prefix vector index at offset 256, and a segment index of fixed-size
 * records that are binary-searched. The official bindings are wrappers around
 * exactly these three steps. The record size depends on the address family --
 *
 *   startIp (4 or 16 bytes, as stored)
 *   endIp   (4 or 16, same width)
 *   uint16 LE dataLength
 *   uint32 LE dataOffset
 *
 * giving 14 bytes for IPv4 and 38 for IPv6. Both families are read here because
 * this host genuinely serves over both: measured from a mainland mobile network the
 * visitor address arrives as IPv6, and an IPv4-only table answered "unknown" for the
 * very people the strip exists for.
 *
 * Field order was read off real rows rather than assumed: 223.5.5.5 answers
 * "中国|浙江省|杭州市|阿里|CN" and 202.108.22.5 "中国|北京市|北京市|联通|CN", so the
 * fourth column is the operator and the fifth is the ISO country code. Foreign rows
 * are less tidy -- 8.8.8.8 is "United States|Louisiana|Monroe|Level 3 Parent, LLC|US"
 * -- so the summary drops a column that merely repeats another instead of trusting
 * the positions blindly.
 *
 * A missing or unreadable database is not an error: the panel simply has no geo line
 * to show. Every method returns null rather than throwing, because this runs inside
 * the shell of every page and a lookup must never be able to break one.
 */
final class IpGeo
{
    const HEADER_SIZE = 256;
    const VECTOR_SIZE = 8;

    /** @var array<string, resource|null> family => open handle */
    private static $handles = array();

    /**
     * Is a database present for at least one family?
     */
    public static function available()
    {
        return self::handle(4) !== null || self::handle(16) !== null;
    }

    /**
     * @param string $ip IPv4 or IPv6, as text
     * @return array<string,string>|null {country,province,city,isp,code,summary}
     */
    public static function lookup($ip)
    {
        $packed = @inet_pton(trim((string) $ip));
        if ($packed === false) {
            return null;
        }
        $width = strlen($packed);
        if ($width !== 4 && $width !== 16) {
            return null;
        }

        $handle = self::handle($width);
        if ($handle === null) {
            return null;
        }

        $segmentSize = 2 * $width + 6;
        $prefix = (ord($packed[0]) * 256) + ord($packed[1]);

        $pair = self::read($handle, self::HEADER_SIZE + $prefix * self::VECTOR_SIZE, self::VECTOR_SIZE);
        if ($pair === null) {
            return null;
        }
        $vector = unpack('Vstart/Vend', $pair);
        $start = $vector['start'];
        $end = $vector['end'];
        if ($start <= 0 || $end <= $start) {
            return null;
        }

        $low = 0;
        // The block holds exactly (end - start) / size records, at indices 0..n-1.
        // The reference binding uses n as the upper bound, which reads one record
        // past the block before the comparison moves it back.
        $high = intdiv($end - $start, $segmentSize) - 1;
        while ($low <= $high) {
            $mid = ($low + $high) >> 1;
            $record = self::read($handle, $start + $mid * $segmentSize, $segmentSize);
            if ($record === null) {
                return null;
            }
            $recordStart = substr($record, 0, $width);
            $recordEnd = substr($record, $width, $width);
            $tail = 2 * $width;

            $before = strcmp($packed, $recordStart);
            $after = strcmp($packed, $recordEnd);
            if ($before < 0) {
                $high = $mid - 1;
            } elseif ($after > 0) {
                $low = $mid + 1;
            } else {
                $length = unpack('v', substr($record, $tail, 2))[1];
                if ($length <= 0) {
                    return null;
                }
                $offset = unpack('V', substr($record, $tail + 2, 4))[1];

                return self::parse(self::read($handle, $offset, $length));
            }
        }

        return null;
    }

    /**
     * @param string|null $raw "国家|省|市|运营商|国家代码", with "0" for a blank field
     * @return array<string,string>|null
     */
    private static function parse($raw)
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $parts = explode('|', $raw);
        if (count($parts) < 5) {
            return null;
        }

        $clean = static function ($value) {
            $value = trim((string) $value);

            return ($value === '' || $value === '0') ? '' : $value;
        };

        $fields = array(
            'country'  => $clean($parts[0]),
            'province' => $clean($parts[1]),
            'city'     => $clean($parts[2]),
            'isp'      => $clean($parts[3]),
            'code'     => $clean($parts[4]),
        );

        /*
         * "中国 浙江省 杭州市 · 阿里", "United States Louisiana Monroe · Level 3 Parent, LLC".
         *
         * A column that repeats the one before it is dropped (municipalities come
         * back as province == city, and several overseas rows repeat the operator),
         * and the ISO code is only used when no operator was given.
         */
        $place = array();
        foreach (array('country', 'province', 'city') as $key) {
            if ($fields[$key] !== '' && !in_array($fields[$key], $place, true)) {
                $place[] = $fields[$key];
            }
        }
        $summary = implode(' ', $place);
        $tail = $fields['isp'] !== '' && $fields['isp'] !== $fields['city'] ? $fields['isp'] : $fields['code'];
        if ($tail !== '' && $tail !== $fields['city']) {
            $summary = $summary === '' ? $tail : $summary . ' · ' . $tail;
        }
        $fields['summary'] = $summary;

        return $fields;
    }

    /**
     * Read `$length` bytes at `$offset`.
     *
     * @param resource $handle
     * @return string|null
     */
    private static function read($handle, $offset, $length)
    {
        if ($length <= 0 || fseek($handle, (int) $offset) !== 0) {
            return null;
        }
        $bytes = fread($handle, (int) $length);

        return (is_string($bytes) && strlen($bytes) === (int) $length) ? $bytes : null;
    }

    /**
     * @param int $width 4 for IPv4, 16 for IPv6
     * @return resource|null
     */
    private static function handle($width)
    {
        $family = $width === 16 ? 'v6' : 'v4';
        if (array_key_exists($family, self::$handles)) {
            return self::$handles[$family];
        }

        $configured = trim((string) Config::get($family === 'v6' ? 'geo.path_v6' : 'geo.path', ''));
        $path = $configured !== ''
            ? $configured
            : Config::path($family === 'v6' ? 'data/ip2region_v6.xdb' : 'data/ip2region_v4.xdb');

        $handle = null;
        if (is_file($path) && is_readable($path)) {
            $opened = @fopen($path, 'rb');
            if ($opened !== false) {
                $handle = $opened;
            }
        }
        self::$handles[$family] = $handle;

        return $handle;
    }
}
