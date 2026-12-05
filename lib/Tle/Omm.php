<?php

namespace SatApi\Tle;

/**
 * OMM (Orbit Mean-elements Message) — 读、写、以及和 TLE 两行元素互转。
 *
 * 为什么要有这个类
 * ----------------
 * 上游的"轨道信息"其实有两种载体：TLE 两行文本，和 CCSDS 的 OMM（同样的平均根数，
 * 但是有字段名、有单位、有精度）。OMM 的精度更高：十进制小数位不受 TLE 定宽格式的
 * 限制（TLE 的偏心率只有 7 位、平运动只有 8 位小数），而且上游（CelesTrak、SpaceTrack）
 * 本来就以 OMM 形态提供数据 —— 先转成 TLE 再让人读走，等于先把精度砍掉再给出去。
 *
 * 但"客户端只会读 TLE"这件事是真的：几十年的追踪软件只认两行文本。所以策略是
 * **入口收 OMM、出口按客户端要的格式给**：
 *
 *   上游 OMM ──(toTle)──► 内部记录（line1/line2 + omm 原样保留）
 *                          ├─ OIF=tle  → 两行文本
 *                          ├─ OIF=kvn  → OMM KVN
 *                          └─ OIF=omm  → OMM JSON
 *
 * 内部记录仍然是 TLE 形态，因为整条管线（合并、去重、校验和、补 NORAD）都是按两行
 * 文本建立的；为了 OMM 重写整条管线不是这次的目标，且 OMM→TLE 是无损可用的一步。
 * 真正损失的是 OMM→TLE→OMM 的往返：TLE 的字段宽度会截断小数。所以记录里**同时**
 * 保留原始 OMM 数组（`omm` 键），输出 OMM 时优先用它，没有再退回由 TLE 反推。
 */
final class Omm
{
    /** OMM 版本，CCSDS 3.0 的 KVN 头里要写。 */
    const VERSION = '2.0';

    /**
     * Alpha-5：TLE 的卫星编号字段只有 5 个字符，编号到 100000 就写不下了。
     * 标准做法（CelesTrak / Space-Track 都用它）是把首位换成一个字母：
     *   A0000 = 100000 … H9999 = 179999，跳过 I 和 O（和 0/1 太像），Z9999 = 339999。
     *
     * 不用 AutoTLE 那种"重映射到 70000..89999"的方案：那里是真实卫星的编号段，
     * 借用会和真实记录撞号，而且是按列表顺序分配、换一次顺序就换一次号。
     * 原始 NORAD 编号始终保留在 OMM/JSON/KVN/CSV/XML 里，只有 TLE 的 5 字符字段
     * 需要编码，这正是 Alpha-5 存在的理由。
     */
    private static $alpha5 = array(
        'A' => 10, 'B' => 11, 'C' => 12, 'D' => 13, 'E' => 14, 'F' => 15, 'G' => 16, 'H' => 17,
        'J' => 18, 'K' => 19, 'L' => 20, 'M' => 21, 'N' => 22, 'P' => 23, 'Q' => 24, 'R' => 25,
        'S' => 26, 'T' => 27, 'U' => 28, 'V' => 29, 'W' => 30, 'X' => 31, 'Y' => 32, 'Z' => 33,
    );

    /** NORAD 编号 → TLE 的 5 字符卫星编号字段。 */
    public static function encodeSatnum($norad)
    {
        $norad = (int) $norad;
        if ($norad <= 99999) {
            return str_pad((string) $norad, 5, ' ', STR_PAD_LEFT);
        }
        $prefix = intdiv($norad, 10000);
        $letter = array_search($prefix, self::$alpha5, true);
        if ($letter === false) {
            // 超出 Alpha-5 的 339999 上界：退回低 5 位并保持宽度，不制造更长的字段。
            return str_pad((string) ($norad % 100000), 5, '0', STR_PAD_LEFT);
        }

        return $letter . str_pad((string) ($norad % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** TLE 的 5 字符卫星编号字段 → NORAD 编号（数字字符串）。 */
    public static function decodeSatnum($field)
    {
        $field = trim((string) $field);
        if ($field === '') {
            return '';
        }
        $first = strtoupper($field[0]);
        if (isset(self::$alpha5[$first]) && strlen($field) === 5) {
            return (string) (self::$alpha5[$first] * 10000 + (int) substr($field, 1));
        }

        return (string) (int) $field;
    }

    /**
     * CelesTrak / SpaceTrack 的字段名是 UPPER_SNAKE，CCSDS JSON 是 lower_snake。
     * 这张表把两者统一到 CCSDS 的小写键名上。
     */
    private static $aliases = array(
        'OBJECT_NAME'          => 'object_name',
        'OBJECT_ID'            => 'object_id',
        'CENTER_NAME'          => 'center_name',
        'REF_FRAME'            => 'ref_frame',
        'TIME_SYSTEM'          => 'time_system',
        'MEAN_ELEMENT_THEORY'  => 'mean_element_theory',
        'EPOCH'                => 'epoch',
        'MEAN_MOTION'          => 'mean_motion',
        'ECCENTRICITY'         => 'eccentricity',
        'INCLINATION'          => 'inclination',
        'RA_OF_ASC_NODE'       => 'ra_of_asc_node',
        'ARG_OF_PERICENTER'    => 'arg_of_pericenter',
        'MEAN_ANOMALY'         => 'mean_anomaly',
        'EPHEMERIS_TYPE'       => 'ephemeris_type',
        'CLASSIFICATION_TYPE'  => 'classification_type',
        'NORAD_CAT_ID'         => 'norad_cat_id',
        'ELEMENT_SET_NO'       => 'element_set_no',
        'REV_AT_EPOCH'         => 'rev_at_epoch',
        'BSTAR'                => 'bstar',
        'MEAN_MOTION_DOT'      => 'mean_motion_dot',
        'MEAN_MOTION_DDOT'     => 'mean_motion_ddot',
        // 少数提供方用的别名
        'NORAD_ID'             => 'norad_cat_id',
        'SATNUM'               => 'norad_cat_id',
        'SEMIMAJOR_AXIS'       => 'semimajor_axis',
        'PERIOD'               => 'period',
        'APOAPSIS'             => 'apoapsis',
        'PERIAPSIS'            => 'periapsis',
    );

    /** KVN 输出顺序（CCSDS 建议的字段顺序）。 */
    private static $kvnOrder = array(
        'OBJECT_NAME', 'OBJECT_ID', 'CENTER_NAME', 'REF_FRAME', 'TIME_SYSTEM',
        'MEAN_ELEMENT_THEORY', 'EPOCH', 'SEMIMAJOR_AXIS', 'PERIOD',
        'APOAPSIS', 'PERIAPSIS', 'MEAN_MOTION', 'ECCENTRICITY', 'INCLINATION',
        'RA_OF_ASC_NODE', 'ARG_OF_PERICENTER', 'MEAN_ANOMALY', 'EPHEMERIS_TYPE',
        'CLASSIFICATION_TYPE', 'NORAD_CAT_ID', 'ELEMENT_SET_NO', 'REV_AT_EPOCH',
        'BSTAR', 'MEAN_MOTION_DOT', 'MEAN_MOTION_DDOT',
    );

    /* ------------------------------------------------------------------ 解析 */

    /**
     * CelesTrak 的 `FORMAT=omm`：一行表头 + 一行一条记录（CSV）。
     *
     * @param string $body
     * @param string $sourceId
     * @return array<string,array> norad => OMM 数组（已归一化为小写键）
     */
    public static function parseCsv($body, $sourceId = 'celestrak')
    {
        $out = array();
        if (!is_string($body) || trim($body) === '') {
            return $out;
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($body));
        if (!is_array($lines) || count($lines) < 2) {
            return $out;
        }
        $header = str_getcsv(array_shift($lines));
        if (!is_array($header) || !$header) {
            return $out;
        }
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            if (!is_array($cells) || count($cells) !== count($header)) {
                continue;
            }
            $row = array();
            foreach ($header as $i => $name) {
                $row[trim($name)] = $cells[$i];
            }
            $omm = self::normalize($row, $sourceId);
            if ($omm !== null) {
                $out[(string) $omm['norad_cat_id']] = $omm;
            }
        }

        return $out;
    }

    /**
     * JSON 形态：CelesTrak 的 `FORMAT=json`，或 SpaceTrack 的 GP 查询结果
     * （SpaceTrack 用 `data` 包一层）。
     *
     * @param string $body
     * @param string $sourceId
     * @return array<string,array>
     */
    public static function parseJson($body, $sourceId = 'celestrak')
    {
        $out = array();
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            return $out;
        }
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            $decoded = $decoded['data'];
        } elseif (isset($decoded['omm']) && is_array($decoded['omm'])) {
            // 单条包装：{"omm": {...}}
            $decoded = array($decoded['omm']);
        }
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $omm = self::normalize($row, $sourceId);
            if ($omm !== null) {
                $out[(string) $omm['norad_cat_id']] = $omm;
            }
        }

        return $out;
    }

    /**
     * 把一行原始字段归一化成 CCSDS 小写键名，并做类型转换与必填检查。
     *
     * @param array  $row
     * @param string $sourceId
     * @return array|null null 表示缺关键字段
     */
    public static function normalize(array $row, $sourceId = 'unknown')
    {
        $norm = array();
        foreach ($row as $key => $value) {
            $lower = isset(self::$aliases[$key]) ? self::$aliases[$key] : strtolower((string) $key);
            $norm[$lower] = is_string($value) ? trim($value) : $value;
        }
        // 数值字段统一成数字（上游有时给字符串）
        $floats = array('mean_motion', 'eccentricity', 'inclination', 'ra_of_asc_node',
            'arg_of_pericenter', 'mean_anomaly', 'bstar', 'mean_motion_dot', 'mean_motion_ddot');
        foreach ($floats as $field) {
            if (isset($norm[$field]) && $norm[$field] !== '' && is_numeric($norm[$field])) {
                $norm[$field] = (float) $norm[$field];
            }
        }
        foreach (array('norad_cat_id', 'element_set_no', 'rev_at_epoch', 'ephemeris_type') as $field) {
            if (isset($norm[$field]) && $norm[$field] !== '' && is_numeric($norm[$field])) {
                $norm[$field] = (int) $norm[$field];
            }
        }
        if (!isset($norm['norad_cat_id']) || (string) $norm['norad_cat_id'] === '' || !is_numeric($norm['norad_cat_id'])) {
            return null;
        }
        if (!isset($norm['mean_motion']) || !is_numeric($norm['mean_motion']) || (float) $norm['mean_motion'] <= 0) {
            return null;
        }
        foreach (array('eccentricity', 'inclination', 'ra_of_asc_node', 'arg_of_pericenter', 'mean_anomaly') as $field) {
            if (!isset($norm[$field]) || !is_numeric($norm[$field])) {
                return null;
            }
        }
        $norm['source'] = (string) $sourceId;
        // 缺省值：CCSDS 的固定项，不给就是这几个
        $defaults = array(
            'center_name'         => 'EARTH',
            'ref_frame'           => 'TEME',
            'time_system'         => 'UTC',
            'mean_element_theory' => 'SGP4',
            'classification_type' => 'U',
            'ephemeris_type'      => 0,
            'element_set_no'      => 0,
            'rev_at_epoch'        => 0,
        );
        foreach ($defaults as $field => $value) {
            if (!isset($norm[$field]) || $norm[$field] === '') {
                $norm[$field] = $value;
            }
        }
        if (!isset($norm['object_name']) || $norm['object_name'] === '') {
            $norm['object_name'] = 'NORAD ' . $norm['norad_cat_id'];
        }
        // epoch：统一成 ISO-8601 UTC（不带 Z，和 TLE 的说明一致）
        if (isset($norm['epoch'])) {
            $norm['epoch'] = self::isoEpoch((string) $norm['epoch']);
        }

        return $norm;
    }

    /** 把上游各种 epoch 写法收敛到 `YYYY-MM-DDTHH:MM:SS.ffffff`。 */
    public static function isoEpoch($value)
    {
        $value = trim($value);
        if ($value === '') {
            return $value;
        }
        // ISO 已经是目标形态，只是可能带 Z / 空格分隔 / 微秒位数不定
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.(\d+))?/', $value, $m)) {
            $micros = isset($m[3]) && $m[3] !== '' ? substr(str_pad($m[3], 6, '0'), 0, 6) : '000000';

            return $m[1] . 'T' . $m[2] . '.' . $micros;
        }
        // 其它写法（时间戳、RFC 2822）交给 strtotime，秒级即可
        $ts = strtotime($value);
        if ($ts === false) {
            return $value;
        }

        return gmdate('Y-m-d\TH:i:s', $ts) . '.000000';
    }

    /* ------------------------------------------------------- OMM → 内部记录 */

    /**
     * OMM → 站内记录（带 line1/line2，同时保留 OMM 原件）。
     *
     * 保留 `omm` 是刻意的：客户要 OMM 时直接回它，避免 TLE 定宽格式那次截断。
     *
     * @param array $omm 已归一化
     * @return array|null
     */
    public static function toRecord(array $omm)
    {
        $lines = self::toTle($omm);
        if ($lines === null) {
            return null;
        }
        $epochUnix = strtotime((string) $omm['epoch']);
        $record = array(
            'norad_id'     => (string) $omm['norad_cat_id'],
            'name'         => (string) $omm['object_name'],
            'line1'        => $lines[0],
            'line2'        => $lines[1],
            'epoch_iso'    => (string) $omm['epoch'],
            'epoch_unix'   => $epochUnix === false ? 0 : $epochUnix,
            'source'       => isset($omm['source']) ? (string) $omm['source'] : 'unknown',
            'checksum_ok'  => true,
            'omm'          => $omm,
        );

        return $record;
    }

    /**
     * OMM → TLE 两行（带校验和）。
     *
     * 映射关系就是 TLE 的定义本身：两行文本是同样的平均根数换一种写法。字段宽度
     * （倾角 4 位小数、偏心率 7 位、平运动 8 位）是 TLE 格式的固有限制，转换在这里
     * 发生，原始 OMM 仍然留在记录里。
     *
     * @param array $omm
     * @return array{0:string,1:string}|null
     */
    public static function toTle(array $omm)
    {
        $norad = (int) $omm['norad_cat_id'];
        $epoch = self::tleEpoch((string) $omm['epoch']);
        if ($epoch === null) {
            return null;
        }
        $intl = self::intlDesignator(isset($omm['object_id']) ? (string) $omm['object_id'] : '');
        $class = isset($omm['classification_type']) && $omm['classification_type'] !== ''
            ? substr((string) $omm['classification_type'], 0, 1) : 'U';

        $satnum = self::encodeSatnum($norad);
        $line1 = '1 ' . $satnum . $class . ' '
            . str_pad($intl, 8, ' ')
            . ' ' . $epoch
            . ' ' . self::ndot(isset($omm['mean_motion_dot']) ? (float) $omm['mean_motion_dot'] : 0.0)
            . ' ' . self::expo(isset($omm['mean_motion_ddot']) ? (float) $omm['mean_motion_ddot'] : 0.0)
            . ' ' . self::expo(isset($omm['bstar']) ? (float) $omm['bstar'] : 0.0)
            . ' ' . (isset($omm['ephemeris_type']) ? (int) $omm['ephemeris_type'] : 0)
            . ' ' . str_pad((string) (isset($omm['element_set_no']) ? (int) $omm['element_set_no'] : 0), 4, ' ', STR_PAD_LEFT);
        $line1 = self::withChecksum($line1);

        $line2 = '2 ' . $satnum
            . ' ' . sprintf('%8.4f', (float) $omm['inclination'])
            . ' ' . sprintf('%8.4f', (float) $omm['ra_of_asc_node'])
            . ' ' . str_pad((string) (int) round(((float) $omm['eccentricity']) * 10000000), 7, '0', STR_PAD_LEFT)
            . ' ' . sprintf('%8.4f', (float) $omm['arg_of_pericenter'])
            . ' ' . sprintf('%8.4f', (float) $omm['mean_anomaly'])
            . ' ' . sprintf('%11.8f', (float) $omm['mean_motion'])
            . str_pad((string) (isset($omm['rev_at_epoch']) ? (int) $omm['rev_at_epoch'] : 0), 5, ' ', STR_PAD_LEFT);
        $line2 = self::withChecksum($line2);

        return array($line1, $line2);
    }

    /* ------------------------------------------------------- 内部记录 → OMM */

    /**
     * 站内记录 → OMM。优先用记录里保留的原始 OMM；没有就用 TLE 两行反推。
     *
     * @param array $record
     * @return array|null
     */
    public static function fromRecord(array $record)
    {
        if (isset($record['omm']) && is_array($record['omm']) && $record['omm'] !== array()) {
            $omm = $record['omm'];
            // 记录里的元数据更新更快（名字可能被清洗过），以记录为准
            $omm['object_name'] = (string) $record['name'];
            $omm['epoch'] = (string) $record['epoch_iso'];
            // 镜像记录：注明它镜像自哪个编号。CCSDS 没有这个字段，但少了它，运维看到
            // 两条同名不同号的记录时无从判断哪条是真的。
            if (isset($record['alias_of']) && (string) $record['alias_of'] !== '') {
                $omm['alias_of'] = (string) $record['alias_of'];
            }

            return $omm;
        }
        $line1 = isset($record['line1']) ? (string) $record['line1'] : '';
        $line2 = isset($record['line2']) ? (string) $record['line2'] : '';
        if (strlen($line1) < 60 || strlen($line2) < 63) {
            return null;
        }
        $epoch = self::epochFromTle(substr($line1, 18, 14));
        if ($epoch === null) {
            return null;
        }
        $omm = array(
            'object_name'         => (string) $record['name'],
            'object_id'           => self::intlFromTle(substr($line1, 9, 8)),
            'center_name'         => 'EARTH',
            'ref_frame'           => 'TEME',
            'time_system'         => 'UTC',
            'mean_element_theory' => 'SGP4',
            'epoch'               => $epoch,
            'mean_motion'         => (float) trim(substr($line2, 52, 11)),
            'eccentricity'        => (float) ('0.' . trim(substr($line2, 26, 7))),
            'inclination'         => (float) trim(substr($line2, 8, 8)),
            'ra_of_asc_node'      => (float) trim(substr($line2, 17, 8)),
            'arg_of_pericenter'   => (float) trim(substr($line2, 34, 8)),
            'mean_anomaly'        => (float) trim(substr($line2, 43, 8)),
            'ephemeris_type'      => (int) trim(substr($line1, 62, 1)),
            'classification_type' => trim(substr($line1, 7, 1)),
            'norad_cat_id'        => (int) self::decodeSatnum(substr($line1, 2, 5)),
            'element_set_no'      => (int) trim(substr($line1, 64, 4)),
            'rev_at_epoch'        => (int) trim(substr($line2, 63, 5)),
            'bstar'               => self::fromExpo(substr($line1, 53, 8)),
            'mean_motion_dot'     => (float) trim(substr($line1, 33, 10)),
            'mean_motion_ddot'    => self::fromExpo(substr($line1, 44, 8)),
        );

        if (isset($record['alias_of']) && (string) $record['alias_of'] !== '') {
            $omm['alias_of'] = (string) $record['alias_of'];
        }

        return $omm;
    }

    /**
     * 站内记录 → OMM JSON（CCSDS 小写键、数字类型）。
     *
     * @param array<int,array> $records
     * @return array<int,array>
     */
    public static function toJson(array $records)
    {
        $out = array();
        foreach ($records as $record) {
            $omm = self::fromRecord($record);
            if ($omm === null) {
                continue;
            }
            unset($omm['source']);
            $out[] = $omm;
        }

        return $out;
    }

    /**
     * 站内记录 → OMM KVN 文本（CCSDS 规定的 `KEY = VALUE` 行）。
     *
     * 一条记录一个块，块之间空行；缺的字段不写（不编造 0）。
     *
     * @param array<int,array> $records
     * @param array<int,string> $header 前置注释行（可以放来源说明）
     * @return string
     */
    public static function toKvn(array $records, array $header = array())
    {
        $blocks = array();
        foreach ($records as $record) {
            $omm = self::fromRecord($record);
            if ($omm === null) {
                continue;
            }
            $lines = array('CCSDS_OMM_VERS = ' . self::VERSION);
            foreach (self::$kvnOrder as $field) {
                $key = isset(self::$aliases[$field]) ? self::$aliases[$field] : strtolower($field);
                if (!isset($omm[$key]) || $omm[$key] === '') {
                    continue;
                }
                $value = $omm[$key];
                if (is_float($value)) {
                    $value = self::formatFloat($value);
                }
                $lines[] = $field . ' = ' . $value;
            }
            // 镜像记录：CCSDS 没有这个键，但 KVN 是自描述的，多一个键不会改变其它
            // 字段的位置（这和 TLE 的定宽格式相反，所以那里不加）。
            if (isset($omm['alias_of']) && (string) $omm['alias_of'] !== '') {
                $lines[] = 'ALIAS_OF = ' . $omm['alias_of'];
            }
            $blocks[] = implode("\n", $lines);
        }

        $prefix = '';
        foreach ($header as $line) {
            $prefix .= '# ' . $line . "\n";
        }

        return $prefix . implode("\n\n", $blocks) . ($blocks ? "\n" : '');
    }

    /**
     * CCSDS KVN 文本 → OMM 记录。一条记录以 `CCSDS_OMM_VERS` 开头，块之间可以没有空行。
     *
     * @param string $body
     * @param string $sourceId
     * @return array<string,array>
     */
    public static function parseKvn($body, $sourceId = 'unknown')
    {
        $out = array();
        if (!is_string($body) || trim($body) === '') {
            return $out;
        }
        $blocks = array();
        $current = array();
        foreach (preg_split('/
||
/', $body) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (stripos($line, 'CCSDS_OMM_VERS') === 0) {
                if ($current !== array()) {
                    $blocks[] = $current;
                }
                $current = array();
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $current[trim(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
        }
        if ($current !== array()) {
            $blocks[] = $current;
        }
        foreach ($blocks as $block) {
            $omm = self::normalize($block, $sourceId);
            if ($omm !== null) {
                $out[(string) $omm['norad_cat_id']] = $omm;
            }
        }

        return $out;
    }

    /**
     * CCSDS OMM XML → OMM 记录。元素名按 OMM 关键字（大小写不敏感）匹配，
     * 不依赖具体的嵌套层级 —— 上游的 header/metadata 结构变过好几次。
     *
     * @param string $body
     * @param string $sourceId
     * @return array<string,array>
     */
    public static function parseXml($body, $sourceId = 'unknown')
    {
        $out = array();
        if (!is_string($body) || trim($body) === '' || !function_exists('simplexml_load_string')) {
            return $out;
        }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            return $out;
        }
        $segments = $xml->xpath('//*[local-name()="segment"]');
        if ($segments === false || $segments === array()) {
            $segments = array($xml);
        }
        foreach ($segments as $segment) {
            $row = array();
            $nodes = $segment->xpath('.//*');
            if (!is_array($nodes)) {
                continue;
            }
            foreach ($nodes as $node) {
                $name = strtoupper($node->getName());
                if (isset(self::$aliases[$name]) || in_array($name, array('CCSDS_OMM_VERS'), true)) {
                    $row[$name] = trim((string) $node);
                }
            }
            $omm = self::normalize($row, $sourceId);
            if ($omm !== null) {
                $out[(string) $omm['norad_cat_id']] = $omm;
            }
        }

        return $out;
    }

    /**
     * 记录 → OMM CSV（表头 + 每行一条，列序和 CelesTrak 的 `FORMAT=omm` 一致）。
     *
     * @param array<int,array> $records
     * @return string
     */
    public static function toCsv(array $records)
    {
        $columns = array(
            'OBJECT_NAME', 'OBJECT_ID', 'EPOCH', 'MEAN_MOTION', 'ECCENTRICITY', 'INCLINATION',
            'RA_OF_ASC_NODE', 'ARG_OF_PERICENTER', 'MEAN_ANOMALY', 'EPHEMERIS_TYPE',
            'CLASSIFICATION_TYPE', 'NORAD_CAT_ID', 'ELEMENT_SET_NO', 'REV_AT_EPOCH',
            'BSTAR', 'MEAN_MOTION_DOT', 'MEAN_MOTION_DDOT',
        );
        $lines = array(implode(',', $columns));
        foreach ($records as $record) {
            $omm = self::fromRecord($record);
            if ($omm === null) {
                continue;
            }
            $cells = array();
            foreach ($columns as $column) {
                $key = isset(self::$aliases[$column]) ? self::$aliases[$column] : strtolower($column);
                $value = isset($omm[$key]) ? $omm[$key] : '';
                if (is_float($value)) {
                    $value = self::formatFloat($value);
                }
                $text = (string) $value;
                $cells[] = (strpos($text, ',') !== false || strpos($text, '"') !== false)
                    ? '"' . str_replace('"', '""', $text) . '"'
                    : $text;
            }
            $lines[] = implode(',', $cells);
        }

        return implode("
", $lines) . "
";
    }

    /**
     * 记录 → CCSDS OMM XML（`<ndm>` 下每条一个 `<omm>`）。
     *
     * 只写有值的字段：编造一个 0 比缺字段更糟，读的人分不清"没有"和"确实是 0"。
     *
     * @param array<int,array> $records
     * @return string
     */
    public static function toXml(array $records)
    {
        $doc = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><ndm/>');
        foreach ($records as $record) {
            $omm = self::fromRecord($record);
            if ($omm === null) {
                continue;
            }
            $ommNode = $doc->addChild('omm');
            $ommNode->addAttribute('id', 'CCSDS_OMM_VERS');
            $ommNode->addAttribute('version', self::VERSION);
            // 属性而不是新元素：CCSDS 的元素顺序是有约束的，插一个元素会让严格校验器
            // 直接判整份文档不合法；属性则被忽略而不影响读取。
            if (isset($omm['alias_of']) && (string) $omm['alias_of'] !== '') {
                $ommNode->addAttribute('aliasOf', (string) $omm['alias_of']);
            }
            $body = $ommNode->addChild('body');
            $segment = $body->addChild('segment');
            $metadata = $segment->addChild('metadata');
            foreach (array('OBJECT_NAME', 'OBJECT_ID', 'CENTER_NAME', 'REF_FRAME', 'TIME_SYSTEM', 'MEAN_ELEMENT_THEORY') as $field) {
                $key = self::$aliases[$field];
                if (isset($omm[$key]) && $omm[$key] !== '') {
                    $metadata->addChild($field, htmlspecialchars((string) $omm[$key], ENT_XML1));
                }
            }
            $data = $segment->addChild('data');
            $mean = $data->addChild('meanElements');
            foreach (array('EPOCH', 'MEAN_MOTION', 'ECCENTRICITY', 'INCLINATION', 'RA_OF_ASC_NODE', 'ARG_OF_PERICENTER', 'MEAN_ANOMALY') as $field) {
                $key = self::$aliases[$field];
                if (!isset($omm[$key]) || $omm[$key] === '') {
                    continue;
                }
                $value = is_float($omm[$key]) ? self::formatFloat($omm[$key]) : (string) $omm[$key];
                $mean->addChild($field, htmlspecialchars($value, ENT_XML1));
            }
            $tleParams = $data->addChild('tleParameters');
            foreach (array('EPHEMERIS_TYPE', 'CLASSIFICATION_TYPE', 'NORAD_CAT_ID', 'ELEMENT_SET_NO', 'REV_AT_EPOCH', 'BSTAR', 'MEAN_MOTION_DOT', 'MEAN_MOTION_DDOT') as $field) {
                $key = self::$aliases[$field];
                if (!isset($omm[$key]) || $omm[$key] === '') {
                    continue;
                }
                $value = is_float($omm[$key]) ? self::formatFloat($omm[$key]) : (string) $omm[$key];
                $tleParams->addChild($field, htmlspecialchars($value, ENT_XML1));
            }
        }

        return $doc->asXML();
    }

    /* ---------------------------------------------------------------- 小工具 */

    /** 数字的不科学计数写法：短、稳定、不丢有效位。 */
    public static function formatFloat($value)
    {
        $value = (float) $value;
        if ($value === 0.0) {
            return '0';
        }
        $abs = abs($value);
        if ($abs >= 1e-4 && $abs < 1e7) {
            $text = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

            return $text === '' || $text === '-' ? '0' : $text;
        }

        return strtoupper(sprintf('%.6E', $value));
    }

    /** TLE 校验和：所有数字相加，'-' 记 1，mod 10。 */
    public static function checksum($line)
    {
        $sum = 0;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c >= '0' && $c <= '9') {
                $sum += (int) $c;
            } elseif ($c === '-') {
                $sum += 1;
            }
        }

        return $sum % 10;
    }

    private static function withChecksum($line)
    {
        $line = substr($line, 0, 68);
        $line = str_pad($line, 68, ' ');

        return $line . self::checksum($line);
    }

    /** 平运动一阶导：`±.NNNNNNNN`（10 位，无指数）。 */
    private static function ndot($value)
    {
        // 定宽 10：符号 + '.' + 8 位数字。直接取 sprintf 的小数部分，
        // 不要 ltrim/补位 —— 那会随数值大小产生 9 位或 10 位两种长度。
        $sign = $value < 0 ? '-' : ' ';
        $digits = substr(sprintf('%.8F', abs($value)), 2);

        return $sign . '.' . $digits;
    }

    /** 指数写法 `±NNNNN±E`（8 位）：用于 BSTAR 与平运动二阶导。 */
    private static function expo($value)
    {
        $value = (float) $value;
        if ($value === 0.0) {
            return ' 00000+0';
        }
        $sign = $value < 0 ? '-' : ' ';
        $abs = abs($value);
        $exp = (int) floor(log10($abs)) + 1;
        $mant = (int) round($abs / pow(10, $exp) * 100000);
        if ($mant >= 100000) {
            $mant = (int) round($mant / 10);
            $exp++;
        }

        $expDigit = abs($exp);
        if ($expDigit > 9) {
            return ' 00000+0';
        }

        return $sign . str_pad((string) $mant, 5, '0', STR_PAD_LEFT)
            . ($exp < 0 ? '-' : '+') . $expDigit;
    }

    /** 解析 TLE 的指数写法（` 47751-4` → 0.000047751）。 */
    public static function fromExpo($field)
    {
        $field = trim((string) $field);
        if ($field === '' || !preg_match('/^([+-]?)(\d+)([+-])(\d)$/', $field, $m)) {
            return 0.0;
        }
        // 指数带自己的符号：`85947-4` 是 0.85947e-4，不是 e+4。
        // 早期版本只取了位数、丢掉符号，把 0.000085947 读成了 8594.7。
        $exponent = (int) $m[4];
        if ($m[3] === '-') {
            $exponent = -$exponent;
        }
        $value = (float) ('0.' . $m[2]) * pow(10, $exponent);

        return $m[1] === '-' ? -$value : $value;
    }

    /**
     * ISO → TLE 的 `YYDDD.DDDDDDDD`。
     *
     * @return string|null
     */
    public static function tleEpoch($iso)
    {
        $iso = trim((string) $iso);
        // ISO 直接解析，**保留小数秒**：CelesTrak 的 epoch 精确到微秒，先交给
        // strtotime 再取 H:i:s 会把它抹成整秒，TLE 的 epoch 字段就会偏 0.5 秒左右
        // ——实测 0.77918981 vs 0.77919669，这种偏差会被下游的 SGP4 当成不同时刻。
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.(\d+))?/', $iso, $m)) {
            $year = (int) $m[1];
            $dayOfYear = (int) gmdate('z', gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], $year)) + 1;
            $seconds = (int) $m[4] * 3600 + (int) $m[5] * 60 + (int) $m[6];
            if (isset($m[7]) && $m[7] !== '') {
                $seconds += (float) ('0.' . $m[7]);
            }

            return sprintf('%02d%03d.%08d', $year % 100, $dayOfYear, (int) round(($seconds / 86400) * 100000000));
        }
        $ts = strtotime($iso);
        if ($ts === false) {
            return null;
        }

        return sprintf(
            '%02d%03d.%08d',
            (int) gmdate('Y', $ts) % 100,
            (int) gmdate('z', $ts) + 1,
            (int) round((((int) gmdate('H', $ts) * 3600 + (int) gmdate('i', $ts) * 60 + (int) gmdate('s', $ts)) / 86400) * 100000000)
        );
    }

    /** TLE 的 `YYDDD.DDDDDDDD` → ISO。 */
    public static function epochFromTle($field)
    {
        $field = trim((string) $field);
        if (!preg_match('/^(\d{2})(\d{3})\.(\d+)$/', $field, $m)) {
            return null;
        }
        $year = 2000 + (int) $m[1];
        if ($year > 2056) {
            $year -= 100;
        }
        $day = (int) $m[2];
        $frac = (float) ('0.' . $m[3]);
        // 先在**微秒**上取整再拆成秒和微秒。先取整秒再算余数会得到负数
        // （实测出现过 `2026-11-15T13:06:42.-01248`）。
        $totalMicros = (int) round($frac * 86400 * 1000000);
        $seconds = intdiv($totalMicros, 1000000);
        $micros = $totalMicros % 1000000;
        $ts = gmmktime(0, 0, 0, 1, 1, $year) + ($day - 1) * 86400 + $seconds;

        return gmdate('Y-m-d\TH:i:s', $ts) . sprintf('.%06d', $micros);
    }

    /** `2003-048A` → TLE 的国际编号 `03048A  `（8 位）。 */
    private static function intlDesignator($objectId)
    {
        if (!preg_match('/^(\d{4})-(\d{3})([A-Z]{1,3})$/', strtoupper(trim($objectId)), $m)) {
            return '';
        }

        return substr($m[1], 2) . $m[2] . $m[3];
    }

    /** TLE 的 8 位国际编号 → `2003-048A`。 */
    private static function intlFromTle($field)
    {
        $field = trim((string) $field);
        if (!preg_match('/^(\d{2})(\d{3})([A-Z]+)$/', $field, $m)) {
            return '';
        }

        return '20' . $m[1] . '-' . $m[2] . $m[3];
    }
}
