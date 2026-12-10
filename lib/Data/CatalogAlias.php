<?php

namespace SatApi\Data;

use SatApi\Config;

/**
 * 卫星信息 / 转发器 的指示符（alias / mirror）映射。
 *
 * 要解决的问题
 * ------------
 * TLE 指示符解决的是"轨道信息只认数字 NORAD"的问题：把一颗星的两行元素再发
 * 一份，只换编号。但下游软件拿到的往往不止轨道——它还会去 /v1/satellites 查
 * 这颗星的名称、状态、发射日期，去 /v1/transmitters 查它的频率和工作模式。
 * 只镜像了轨道，另外两边仍然查不到，等于只修了三分之一。
 *
 * 所以这里用同一套做法补上另外两份目录：
 *
 *     data/satellite-alias.txt    卫星信息镜像
 *     data/transmitter-alias.txt  转发器镜像
 *
 * 都是人手写、`php index.php alias --target=...` 编译成 JSON、请求路径只读产物。
 * 编译时检查"目标编号是否已经是一颗真实卫星"，冲突停下来问人（或要求 `!` /
 * --overwrite），绝不悄悄吞掉真记录。
 *
 * 与 TLE 的差别
 * -------------
 * TLE 镜像在 `Prepared::build()` 里并进快照，因为快照是"编译一次、服务多次"。
 * 这两份目录没有中间快照：`Catalog::serve()` 每次请求都从数据集里取数组，所以
 * 镜像在**请求路径**上应用。映射表很小（上限 1000 条），代价可以忽略；好处是
 * 改完产物下一次请求就生效，不需要重建任何缓存。
 *
 * 转发器有两种粒度
 * ----------------
 *   [名字,编号] = 目标号     整颗星的转发器一起镜像（声明一次）
 *   @uuid = 目标号           只镜像这一条转发器（例外，按字面执行）
 *
 * 整颗星的目标号如果是真实卫星，和 TLE 一样算冲突；单条 uuid 不算——"这条转发器
 * 实际属于另一颗星"正是它存在的理由。
 */
final class CatalogAlias
{
    /** 一张映射表的合理上限；超过基本可以肯定是误把别的文件指过来了。 */
    const MAX_ENTRIES = 1000;

    /** 短名 → 数据集。两份目录各有自己的文本与产物。 */
    const DATASETS = array(
        'satellites'   => 'satnogs_satellites',
        'transmitters' => 'satnogs_transmitters',
    );

    /** 数据集 → 短名（请求路径按数据集 id 找映射表）。 */
    const SHORT = array(
        'satnogs_satellites'   => 'satellites',
        'satnogs_transmitters' => 'transmitters',
    );

    /** @var array<string,array<int,array>> 已读的条目，按 target 分开 */
    private static $loaded = array();

    /** @var array<string,string> target => 条目是从哪个文件读的 */
    private static $loadedFrom = array();

    /** @var array<string,int|false> target => 读到条目时产物的 mtime */
    private static $loadedStamp = array();

    /** @var array<string,int> 最近一次 apply() 的计数，给测试和排查用 */
    private static $stats = array();

    /* ------------------------------------------------------------------ 路径 */

    public static function enabled()
    {
        return (bool) Config::get('catalog_alias.enabled', true);
    }

    public static function targetForDataset($datasetId)
    {
        $datasetId = (string) $datasetId;

        return isset(self::SHORT[$datasetId]) ? self::SHORT[$datasetId] : null;
    }

    public static function sourceFile($target)
    {
        return self::resolve((string) Config::get('catalog_alias.' . $target . '.source', 'data/' . $target . '-alias.txt'));
    }

    public static function compiledFile($target)
    {
        return self::resolve((string) Config::get('catalog_alias.' . $target . '.compiled', 'data/' . $target . '-alias.json'));
    }

    /**
     * 配置里写的是相对站点根的路径；环境变量覆盖常常给绝对路径，那种情况不能再拼
     * 一次 root（与 TleAlias::resolve 同一个理由）。
     */
    private static function resolve($path)
    {
        $path = (string) $path;
        if ($path === '') {
            return '';
        }
        if ($path[0] === '/' || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1) {
            return $path;
        }

        return Config::path($path);
    }

    /* -------------------------------------------------------------- 读产物 */

    /** 忘掉已读的条目（测试，以及同一个进程里重新编译之后）。 */
    public static function reset()
    {
        self::$loaded = array();
        self::$loadedFrom = array();
        self::$loadedStamp = array();
    }

    public static function stats()
    {
        return self::$stats;
    }

    /**
     * 编译产物里的条目。
     *
     * 缺文件不是错误：第一次部署、或运维删掉产物时，站点照常服务、只是不做镜像。
     * 告诉运维"产物不存在"是 CLI 的职责，不是请求路径的。
     *
     * @return array<int,array>
     */
    public static function entries($target, $file = null)
    {
        $target = (string) $target;
        $file = $file === null ? self::compiledFile($target) : (string) $file;
        $stamp = is_file($file) ? (int) @filemtime($file) : false;
        // fpm 的 worker 是常驻的：只按路径 memo 会让"改完下一次请求就生效"变成
        // "等 worker 退休"。mtime 是这里最便宜的失效信号。
        if (isset(self::$loaded[$target]) && isset(self::$loadedFrom[$target])
            && self::$loadedFrom[$target] === $file && self::$loadedStamp[$target] === $stamp) {
            return self::$loaded[$target];
        }
        self::$loadedFrom[$target] = $file;
        self::$loadedStamp[$target] = $stamp;
        self::$loaded[$target] = array();

        if (!is_file($file)) {
            return self::$loaded[$target];
        }
        $payload = json_decode((string) @file_get_contents($file), true);
        if (!is_array($payload) || !isset($payload['items']) || !is_array($payload['items'])) {
            return self::$loaded[$target];
        }

        $items = array();
        foreach ($payload['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $targetNorad = self::normaliseTarget(isset($item['target']) ? $item['target'] : '');
            if ($targetNorad === '') {
                continue;
            }
            $kind = isset($item['kind']) ? (string) $item['kind'] : 'satellite';
            $items[] = array(
                'kind'         => $kind === 'uuid' ? 'uuid' : 'satellite',
                'uuid'         => isset($item['uuid']) ? (string) $item['uuid'] : '',
                'norad'        => isset($item['norad']) ? (string) $item['norad'] : '',
                'sat_id'       => isset($item['sat_id']) ? (string) $item['sat_id'] : '',
                'name'         => isset($item['name']) ? (string) $item['name'] : '',
                'source_norad' => isset($item['source_norad']) ? (string) $item['source_norad'] : '',
                'target'       => $targetNorad,
                'overwrite'    => !empty($item['overwrite']),
                'line'         => isset($item['line']) ? (int) $item['line'] : 0,
            );
        }

        self::$loaded[$target] = $items;

        return self::$loaded[$target];
    }

    /* ---------------------------------------------------------------- 解析 */

    /**
     * 纯文本 → 条目 + 报告的问题。
     *
     * 接受的行（`#` 之后是注释，空行忽略，方括号只是装饰）：
     *
     *     [TRANSIT 5B-5,965] = 99001     名字 + 编号
     *     SCHX-0895-2361-9925-0309 = 99001   只有 sat_id
     *     TRANSIT 5B-5 = 99001           只有名字
     *     965 = 99001                    只有数字编号
     *     99001!                         目标号后面加 ! 表示允许覆盖真实记录
     *
     * 转发器文件额外接受：
     *
     *     @UzPz4gcsNBPKPKAFPmer7g = 99001    只镜像这一条转发器
     *
     * @return array{lines:int,items:array<int,array>,errors:string[],warnings:string[]}
     */
    public static function parse($text, $target)
    {
        $target = (string) $target;
        $report = array('lines' => 0, 'items' => array(), 'errors' => array(), 'warnings' => array());
        $seenSource = array();
        $seenTarget = array();

        foreach (preg_split('/\R/u', (string) $text) as $index => $raw) {
            $lineNo = $index + 1;
            $line = trim($raw);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $report['lines']++;
            // 行尾注释：只在空白 + # 之后才算，避免把名字里的 # 切掉。
            $line = trim((string) preg_replace('/\s+#.*$/', '', $line));
            $line = trim($line, " \t[]");
            if ($line === '') {
                continue;
            }

            if (preg_match('/\s*(?:-->|->|=>|=)\s*/', $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
                $report['errors'][] = 'line ' . $lineNo . ': missing "=" or "->"';
                continue;
            }
            $offset = (int) $m[0][1];
            $length = strlen($m[0][0]);
            $left = trim(substr($line, 0, $offset));
            $right = trim(substr($line, $offset + $length));

            // 右边 `[名字,99001]` 的形式：只取最后一项当目标号。
            $parts = array_values(array_filter(array_map('trim', explode(',', $right)), 'strlen'));
            $targetRaw = $parts === array() ? '' : (string) end($parts);
            $overwrite = false;
            if (substr($targetRaw, -1) === '!') {
                $overwrite = true;
                $targetRaw = rtrim(substr($targetRaw, 0, -1));
            }
            $targetNorad = self::normaliseTarget($targetRaw);
            if ($targetNorad === '') {
                $report['errors'][] = 'line ' . $lineNo . ': target "' . $targetRaw . '" is not a NORAD catalogue number (1-339999)';
                continue;
            }

            $left = trim($left, " \t[]");
            if ($left === '') {
                $report['errors'][] = 'line ' . $lineNo . ': nothing on the left of the arrow';
                continue;
            }

            // 单条转发器：@uuid。
            if ($left[0] === '@') {
                if ($target !== 'transmitters') {
                    $report['errors'][] = 'line ' . $lineNo . ': "@uuid" only makes sense in the transmitters file';
                    continue;
                }
                $uuid = trim(substr($left, 1));
                if ($uuid === '') {
                    $report['errors'][] = 'line ' . $lineNo . ': empty uuid after "@"';
                    continue;
                }
                $key = 'uuid:' . $uuid;
                if (isset($seenSource[$key])) {
                    $report['errors'][] = 'line ' . $lineNo . ': duplicate uuid "' . $uuid
                        . '" (already declared on line ' . $seenSource[$key] . ')';
                    continue;
                }
                $seenSource[$key] = $lineNo;
                $report['items'][] = array(
                    'kind'         => 'uuid',
                    'uuid'         => $uuid,
                    'norad'        => '',
                    'sat_id'       => '',
                    'name'         => '',
                    'source_norad' => '',
                    'target'       => $targetNorad,
                    'overwrite'    => $overwrite,
                    'line'         => $lineNo,
                );
                continue;
            }

            $name = '';
            $idRaw = '';
            $leftParts = array_values(array_filter(array_map('trim', explode(',', $left)), 'strlen'));
            if (count($leftParts) >= 2) {
                $name = $leftParts[0];
                $idRaw = $leftParts[1];
            } elseif (count($leftParts) === 1) {
                if (self::looksLikeSatId($leftParts[0])) {
                    $idRaw = $leftParts[0];
                } elseif (self::looksLikeNorad($leftParts[0])) {
                    $idRaw = $leftParts[0];
                } else {
                    $name = $leftParts[0];
                }
            }
            if ($name === '' && $idRaw === '') {
                $report['errors'][] = 'line ' . $lineNo . ': no satellite name or number on the left';
                continue;
            }

            $norad = '';
            $satId = '';
            if ($idRaw !== '') {
                if (self::looksLikeNorad($idRaw)) {
                    $norad = self::normaliseNorad($idRaw);
                    if ($norad === '') {
                        $report['errors'][] = 'line ' . $lineNo . ': "' . $idRaw . '" is not a catalogue number';
                        continue;
                    }
                } else {
                    $satId = self::normaliseSatId($idRaw);
                    if ($satId === '') {
                        $report['errors'][] = 'line ' . $lineNo . ': "' . $idRaw . '" is not a sat_id';
                        continue;
                    }
                }
            }

            $key = $norad !== '' ? 'norad:' . $norad : ($satId !== '' ? 'sat_id:' . $satId : 'name:' . self::nameKey($name));
            if (isset($seenSource[$key])) {
                $report['errors'][] = 'line ' . $lineNo . ': duplicate source "' . ($norad !== '' ? $norad : ($satId !== '' ? $satId : $name))
                    . '" (already declared on line ' . $seenSource[$key] . ')';
                continue;
            }
            $seenSource[$key] = $lineNo;

            if (isset($seenTarget[$targetNorad])) {
                $report['errors'][] = 'line ' . $lineNo . ': two satellites cannot both mirror to ' . $targetNorad
                    . ' (already used on line ' . $seenTarget[$targetNorad] . ')';
                continue;
            }
            $seenTarget[$targetNorad] = $lineNo;

            if ($norad !== '' && $norad === $targetNorad) {
                $report['warnings'][] = 'line ' . $lineNo . ': source and target are both ' . $targetNorad . ', ignored';
                continue;
            }

            $report['items'][] = array(
                'kind'         => 'satellite',
                'uuid'         => '',
                'norad'        => $norad,
                'sat_id'       => $satId,
                'name'         => $name,
                'source_norad' => '',
                'target'       => $targetNorad,
                'overwrite'    => $overwrite,
                'line'         => $lineNo,
            );
        }

        if (count($report['items']) > self::MAX_ENTRIES) {
            $report['errors'][] = count($report['items']) . ' entries exceed the ' . self::MAX_ENTRIES . ' limit; is this the right file?';
        }

        return $report;
    }

    /* ---------------------------------------------------------------- 编号 */

    /** 目标编号：只接受 1–339999（Alpha-5 的上界，0 不是合法编号）。 */
    private static function normaliseTarget($value)
    {
        $value = trim((string) preg_replace('/[^0-9]/', '', (string) $value));
        if ($value === '' || strlen($value) > 6) {
            return '';
        }
        $number = (int) $value;
        if ($number < 1 || $number > 339999) {
            return '';
        }

        return str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    private static function normaliseNorad($value)
    {
        return self::normaliseTarget($value);
    }

    private static function looksLikeNorad($value)
    {
        return preg_match('/^\d{1,6}$/', trim((string) $value)) === 1;
    }

    /** SatNOGS 的 sat_id 形如 `SCHX-0895-2361-9925-0309`：大写字母数字，带连字符。 */
    private static function looksLikeSatId($value)
    {
        return preg_match('/^[A-Z0-9]{2,12}(?:-[A-Z0-9]{2,12})+$/', strtoupper(trim((string) $value))) === 1;
    }

    private static function normaliseSatId($value)
    {
        $value = strtoupper((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) $value));

        return $value;
    }

    /** 名字比较用的大小写/空白归一，不做模糊匹配。 */
    private static function nameKey($name)
    {
        return strtoupper((string) preg_replace('/\s+/u', ' ', trim((string) $name)));
    }

    /* ---------------------------------------------------------------- 编译 */

    /**
     * 手写文本 → 校验过的 JSON 产物。
     *
     * @param string      $target       satellites | transmitters
     * @param array       $satellites   satnogs_satellites 的数据行（用于解析来源与查冲突）
     * @param array       $transmitters satnogs_transmitters 的数据行（转发器文件校验 uuid）
     * @param string|null $source
     * @param bool        $dryRun
     * @param bool|null   $overwrite
     * @param bool        $ask
     * @return array<string,mixed>
     */
    public static function compile($target, array $satellites, array $transmitters, $source = null, $dryRun = false, $overwrite = null, $ask = false)
    {
        $target = (string) $target;
        $source = $source === null ? self::sourceFile($target) : (string) $source;
        $report = array(
            'target'    => $target,
            'source'    => $source,
            'artifact'  => self::compiledFile($target),
            'lines'     => 0,
            'entries'   => 0,
            'conflicts' => array(),
            'errors'    => array(),
            'warnings'  => array(),
            'items'     => array(),
            'written'   => false,
        );

        if (!isset(self::DATASETS[$target])) {
            $report['errors'][] = 'unknown target "' . $target . '" (satellites|transmitters)';

            return $report;
        }

        $raw = @file_get_contents($source);
        if ($raw === false) {
            $report['errors'][] = 'cannot read ' . $source;

            return $report;
        }

        $parsed = self::parse($raw, $target);
        $report['lines'] = $parsed['lines'];
        $report['warnings'] = $parsed['warnings'];
        $report['errors'] = $parsed['errors'];
        $items = $parsed['items'];

        $satIndex = self::indexSatellites($satellites);
        $transIndex = self::indexTransmitters($transmitters);

        foreach ($items as $index => $item) {
            if ($item['kind'] === 'uuid') {
                if ($target !== 'transmitters') {
                    $report['errors'][] = 'line ' . $item['line'] . ': "@uuid" only makes sense in the transmitters file';
                    continue;
                }
                if ($transmitters !== array() && !isset($transIndex['byUuid'][$item['uuid']])) {
                    $report['errors'][] = 'line ' . $item['line'] . ': no transmitter with uuid "' . $item['uuid'] . '"';
                    continue;
                }
                continue;
            }

            $resolved = self::resolveSatellite($item, $satIndex);
            if ($resolved === null) {
                $label = $item['norad'] !== '' ? $item['norad'] : ($item['sat_id'] !== '' ? $item['sat_id'] : $item['name']);
                $report['errors'][] = 'line ' . $item['line'] . ': no satellite matches "' . $label . '"';
                continue;
            }
            $sourceNorad = self::normaliseNorad($resolved['norad_cat_id']);
            $items[$index]['source_norad'] = $sourceNorad;

            if ($target === 'transmitters') {
                $owned = isset($transIndex['byNorad'][$sourceNorad])
                    ? count($transIndex['byNorad'][$sourceNorad])
                    : 0;
                if ($owned === 0) {
                    $report['warnings'][] = 'line ' . $item['line'] . ': satellite ' . $resolved['norad_cat_id']
                        . ' has no transmitters in the current catalogue; this entry mirrors nothing';
                }
            }

            if ($overwrite !== null) {
                $items[$index]['overwrite'] = (bool) $overwrite;
            }

            $targetNorad = $item['target'];
            if (!isset($satIndex['byNorad'][$targetNorad])) {
                continue;
            }
            $owner = isset($satIndex['rows'][$satIndex['byNorad'][$targetNorad]]['name'])
                ? (string) $satIndex['rows'][$satIndex['byNorad'][$targetNorad]]['name']
                : $targetNorad;
            $allowed = !empty($items[$index]['overwrite']);
            if (!$allowed && $ask) {
                $allowed = self::ask('NORAD ' . $targetNorad . ' is already "' . $owner . '". Overwrite it? [y/N] ');
                $items[$index]['overwrite'] = $allowed;
            }
            if ($allowed) {
                $report['warnings'][] = 'line ' . $item['line'] . ': ' . $targetNorad . ' ("' . $owner . '") will be replaced by the mirror';
                continue;
            }
            // 未解决的冲突是错误，不是警告：写下去就等于悄悄吞掉一颗真卫星。
            $report['conflicts'][] = array('line' => $item['line'], 'target' => $targetNorad, 'owner' => $owner);
            $report['errors'][] = 'line ' . $item['line'] . ': ' . $targetNorad . ' is already "' . $owner
                . '" — add "!" to the target or pass --overwrite to replace it';
        }

        $report['entries'] = count($items);
        $report['items'] = $items;

        if ($dryRun || !empty($report['errors'])) {
            return $report;
        }

        $payload = array(
            'built_at' => time(),
            'dataset'  => self::DATASETS[$target],
            'source'   => $source,
            'items'    => array_values($items),
        );
        $report['written'] = self::write($target, $payload);

        return $report;
    }

    private static function write($target, array $payload)
    {
        $file = self::compiledFile($target);
        $parent = dirname($file);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            return false;
        }
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        // 原子写：请求路径只读这个文件，读到半个 JSON 会安静地变成"没有映射"。
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }
        self::reset();

        return true;
    }

    /** 从终端读一行 y/N。不是终端时一律当"否"。 */
    private static function ask($prompt)
    {
        if (function_exists('posix_isatty') && defined('STDIN') && !@posix_isatty(STDIN)) {
            return false;
        }
        fwrite(STDOUT, $prompt);
        $answer = fgets(STDIN);

        return is_string($answer) && in_array(strtolower(trim($answer)), array('y', 'yes'), true);
    }

    /* ---------------------------------------------------------------- 索引 */

    /**
     * @param array $rows satnogs_satellites
     * @return array{rows:array,byNorad:array<string,int>,bySatId:array<string,int>,byName:array<string,int|false>}
     */
    private static function indexSatellites(array $rows)
    {
        $index = array('rows' => array_values($rows), 'byNorad' => array(), 'bySatId' => array(), 'byName' => array());
        foreach ($index['rows'] as $position => $row) {
            if (!is_array($row)) {
                continue;
            }
            $norad = isset($row['norad_cat_id']) ? self::normaliseNorad($row['norad_cat_id']) : '';
            if ($norad !== '') {
                $index['byNorad'][$norad] = $position;
            }
            $satId = isset($row['sat_id']) ? self::normaliseSatId($row['sat_id']) : '';
            if ($satId !== '' && !isset($index['bySatId'][$satId])) {
                $index['bySatId'][$satId] = $position;
            }
            $key = self::nameKey(isset($row['name']) ? $row['name'] : '');
            if ($key !== '') {
                // 同名两颗星时不能按名字猜：标记为歧义，宁可 unmatched。
                if (isset($index['byName'][$key]) && $index['byName'][$key] !== $position) {
                    $index['byName'][$key] = false;
                } else {
                    $index['byName'][$key] = $position;
                }
            }
        }

        return $index;
    }

    /**
     * @param array $rows satnogs_transmitters
     * @return array{byUuid:array<string,int>,byNorad:array<string,array<int,int>>}
     */
    private static function indexTransmitters(array $rows)
    {
        $index = array('byUuid' => array(), 'byNorad' => array());
        foreach (array_values($rows) as $position => $row) {
            if (!is_array($row)) {
                continue;
            }
            if (isset($row['uuid'])) {
                $index['byUuid'][(string) $row['uuid']] = $position;
            }
            $norad = isset($row['norad_cat_id']) ? self::normaliseNorad($row['norad_cat_id']) : '';
            if ($norad !== '') {
                $index['byNorad'][$norad][] = $position;
            }
        }

        return $index;
    }

    /**
     * @param array $item
     * @param array $index
     * @return array|null 命中的卫星行
     */
    private static function resolveSatellite(array $item, array $index)
    {
        if ($item['norad'] !== '' && isset($index['byNorad'][$item['norad']])) {
            return $index['rows'][$index['byNorad'][$item['norad']]];
        }
        if ($item['sat_id'] !== '' && isset($index['bySatId'][$item['sat_id']])) {
            return $index['rows'][$index['bySatId'][$item['sat_id']]];
        }
        if ($item['name'] !== '') {
            $key = self::nameKey($item['name']);
            if (isset($index['byName'][$key]) && $index['byName'][$key] !== false) {
                return $index['rows'][$index['byName'][$key]];
            }
        }

        return null;
    }

    /* ---------------------------------------------------------------- 镜像 */

    /**
     * 把映射应用到请求路径上的数据行。
     *
     * 在 `Catalog::serve()` 取到数据集之后、任何过滤/分页之前调用：镜像出来的行
     * 必须和真实行一样参与 norad/sat_id/uuid 过滤、搜索和分页，否则"按目标号查"
     * 这条最主要的使用方式就不成立。
     *
     * @param string $datasetId
     * @param array  $rows
     * @return array
     */
    public static function apply($datasetId, array $rows)
    {
        self::$stats = array(
            'alias_mirrored'    => 0,
            'alias_overwritten' => 0,
            'alias_conflict'    => 0,
            'alias_unmatched'   => 0,
        );
        $target = self::targetForDataset($datasetId);
        if ($target === null || !self::enabled() || $rows === array()) {
            return $rows;
        }
        $entries = self::entries($target);
        if ($entries === array()) {
            return $rows;
        }

        return $target === 'satellites'
            ? self::applySatellites($rows, $entries)
            : self::applyTransmitters($rows, $entries);
    }

    /**
     * @param array $rows
     * @param array $entries
     * @return array
     */
    private static function applySatellites(array $rows, array $entries)
    {
        $index = self::indexSatellites($rows);

        foreach ($entries as $entry) {
            if ($entry['kind'] !== 'satellite') {
                continue;
            }
            $resolved = self::resolveSatellite($entry, $index);
            if ($resolved === null) {
                self::$stats['alias_unmatched']++;
                continue;
            }

            $targetNorad = $entry['target'];
            $occupied = isset($index['byNorad'][$targetNorad]);
            if ($occupied && empty($entry['overwrite'])) {
                // 目录变了（目标号被真的发射上去了），编译时问过的答案已经过期。
                // 请求路径不能因此失败：跳过并计数。
                self::$stats['alias_conflict']++;
                continue;
            }

            $mirror = $resolved;
            $mirror['norad_cat_id'] = (int) $targetNorad;
            // 留痕：能分辨哪一条是镜像，且不影响任何字段的读取。
            $mirror['alias_of'] = (string) $resolved['norad_cat_id'];

            if ($occupied) {
                $rows[$index['byNorad'][$targetNorad]] = $mirror;
                self::$stats['alias_overwritten']++;
            } else {
                $rows[] = $mirror;
                $index['byNorad'][$targetNorad] = count($rows) - 1;
                self::$stats['alias_mirrored']++;
            }
        }

        return $rows;
    }

    /**
     * @param array $rows
     * @param array $entries
     * @return array
     */
    private static function applyTransmitters(array $rows, array $entries)
    {
        $index = self::indexTransmitters($rows);
        $seen = array();

        foreach ($entries as $entry) {
            $targetNorad = $entry['target'];

            if ($entry['kind'] === 'uuid') {
                if (!isset($index['byUuid'][$entry['uuid']])) {
                    self::$stats['alias_unmatched']++;
                    continue;
                }
                $row = $rows[$index['byUuid'][$entry['uuid']]];
                self::appendTransmitter($rows, $seen, $row, $targetNorad);
                continue;
            }

            $sourceNorad = self::normaliseNorad($entry['source_norad']);
            if ($sourceNorad === '') {
                self::$stats['alias_unmatched']++;
                continue;
            }
            $positions = isset($index['byNorad'][$sourceNorad]) ? $index['byNorad'][$sourceNorad] : array();
            if ($positions === array()) {
                self::$stats['alias_unmatched']++;
                continue;
            }

            // 整颗星镜像：目标号已有真实转发器时，和 TLE 一样算冲突；允许覆盖时只追加，
            // 不删除目标号原有的转发器（转发器不是"一条记录"，删不得）。
            $occupied = !empty($index['byNorad'][$targetNorad]);
            if ($occupied && empty($entry['overwrite'])) {
                self::$stats['alias_conflict']++;
                continue;
            }
            foreach ($positions as $position) {
                self::appendTransmitter($rows, $seen, $rows[$position], $targetNorad);
            }
        }

        return $rows;
    }

    /**
     * @param array  $rows
     * @param array  $seen
     * @param array  $row
     * @param string $targetNorad
     * @return void
     */
    private static function appendTransmitter(array &$rows, array &$seen, array $row, $targetNorad)
    {
        $uuid = isset($row['uuid']) ? (string) $row['uuid'] : '';
        $key = $uuid . '@' . $targetNorad;
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;

        $mirror = $row;
        $mirror['norad_cat_id'] = (int) $targetNorad;
        $mirror['alias_of'] = (string) (isset($row['norad_cat_id']) ? $row['norad_cat_id'] : '');
        $rows[] = $mirror;
        self::$stats['alias_mirrored']++;
    }
}
