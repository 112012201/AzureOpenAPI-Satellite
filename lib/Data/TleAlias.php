<?php

namespace SatApi\Data;

use SatApi\Config;
use SatApi\Tle\Omm;
use SatApi\Tle\Parser;

/**
 * TLE 指示符（alias / mirror）映射。
 *
 * 要解决的问题
 * ------------
 * 有些卫星在上游目录里没有"正常的"数字 NORAD，或者编号形式（Alpha-5、临时编号）
 * 只有本服务认得；而下游的追踪软件只接受数字 NORAD，查不到就当作不存在。
 * 于是一个明显的做法是：**在保留原记录的前提下，把这颗卫星再发一份，只把编号换成
 * 对方要的那个数字**，这样对方就能用 98205 找到实际叫 A1101 的那颗星。
 *
 * 形如：
 *
 *     [UNNE-1B,A1101U] --> [UNNE-1B,98205]
 *
 * 的写法表示"UNNE-1B（编号 A1101）镜像到 98205"。`A1101U` 是 TLE 第 1 行的前 7 个
 * 字符——编号 A1101 加分类 U，所以末尾那个字母在解析时会被去掉。
 *
 * 两个文件，为什么
 * ----------------
 * `data/tle-alias.txt` 是**人手写**的：一行一条，允许注释和空行，写错的行旁边就能改；
 * `data/tle-alias.json` 是 `php index.php alias` 编译出来的**产物**：管线只读它。
 * 分开的收益是编译时能把冲突（目标编号已被真实卫星占用）停下来问人，而请求路径
 * 永远只读一个已经校验过的数组，不需要解析文本，也不需要问任何人。
 *
 * 不留痕与留痕
 * ------------
 * 镜像记录除编号外与真实记录逐字节一致：名字、两行元素、OMM 原值都不动，TLE 文本
 * 也不加任何标记（TLE 是定宽格式，多一个字就换一个含义）。结构化格式里带
 * `alias_of` / `ALIAS_OF`，标明它镜像自哪个编号——那是给人排查用的，不影响读取。
 * CSV 不加列（定列格式，多一列整个表就变了），XML 用属性而不是新元素。
 */
final class TleAlias
{
    /** 一张映射表的合理上限；超过基本可以肯定是误把别的文件指过来了。 */
    const MAX_ENTRIES = 1000;

    /** @var array<int,array>|null 已解析的条目 */
    private static $loaded = null;

    /** @var string|null 上面那份条目是从哪个文件读的 */
    private static $loadedFrom = null;

    /* ------------------------------------------------------------------ 路径 */

    public static function sourceFile()
    {
        return self::resolve((string) Config::get('tle_alias.source', 'data/tle-alias.txt'));
    }

    public static function compiledFile()
    {
        return self::resolve((string) Config::get('tle_alias.compiled', 'data/tle-alias.json'));
    }

    /**
     * 配置里写的是相对站点根的路径；环境变量覆盖常常给绝对路径（`/tmp/x.json`），
     * 那种情况下不能再拼一次 root —— `Config::path()` 会把 `/tmp` 变成 `<root>/tmp`，
     * 于是"文件不存在"，而且报错信息看起来像是运维写错了路径。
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

    public static function enabled()
    {
        return (bool) Config::get('tle_alias.enabled', true);
    }

    /**
     * 映射文件的内容指纹。
     *
     * 必须参与 prepared 快照的 key：快照原本只由各上游源的 `stored_at` 推导，而
     * 改映射文件不改变任何上游源，于是"改了文件却还是旧数据"。把指纹并进 key，
     * 改文件就等于换 key，下一次请求自然重建。
     */
    public static function fingerprint($file = null)
    {
        $file = $file === null ? self::compiledFile() : (string) $file;
        if (!is_file($file)) {
            return '';
        }
        $hash = @hash_file('sha1', $file);
        if (is_string($hash) && $hash !== '') {
            return $hash;
        }
        $mtime = @filemtime($file);

        return $mtime === false ? '' : 'mtime:' . $mtime;
    }

    /* -------------------------------------------------------------- 读产物 */

    /** 忘掉已读的条目（测试，以及同一个进程里重新编译之后）。 */
    public static function reset()
    {
        self::$loaded = null;
        self::$loadedFrom = null;
    }

    /**
     * 编译产物里的条目。
     *
     * 缺文件不是错误：第一次部署、或者运维删掉产物时，站点应当照常服务、只是不做
     * 镜像，而不是 500。CLI 才是负责告诉运维"产物不存在"的地方。
     *
     * @return array<int,array{id:string,norad:string,name:string,target:string,overwrite:bool,line:int}>
     */
    public static function entries($file = null)
    {
        $file = $file === null ? self::compiledFile() : (string) $file;
        if (self::$loaded !== null && self::$loadedFrom === $file) {
            return self::$loaded;
        }
        self::$loadedFrom = $file;
        self::$loaded = array();

        if (!is_file($file)) {
            return self::$loaded;
        }
        $payload = json_decode((string) @file_get_contents($file), true);
        if (!is_array($payload) || !isset($payload['items']) || !is_array($payload['items'])) {
            return self::$loaded;
        }

        $items = array();
        foreach ($payload['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $target = self::normaliseTarget(isset($item['target']) ? $item['target'] : '');
            if ($target === '') {
                continue;
            }
            $norad = isset($item['norad']) ? Parser::normalizeNorad($item['norad']) : '';
            $items[] = array(
                'id'        => isset($item['id']) ? (string) $item['id'] : '',
                'norad'     => (string) $norad,
                'name'      => isset($item['name']) ? (string) $item['name'] : '',
                'target'    => $target,
                'overwrite' => !empty($item['overwrite']),
                'line'      => isset($item['line']) ? (int) $item['line'] : 0,
            );
        }

        self::$loaded = $items;

        return self::$loaded;
    }

    /* ---------------------------------------------------------------- 解析 */

    /**
     * 纯文本 → 条目 + 报告的问题。
     *
     * 接受的行（`#` 之后是注释，空行忽略，方括号只是装饰）：
     *
     *     UNNE-1B,A1101U = 98205
     *     [UNNE-1B,A1101U] --> [UNNE-1B,98205]
     *     A1101 = 98205
     *     UNNE-1B = 98205
     *     98205!          ← 目标号后面加 ! 表示允许覆盖已存在的真实记录
     *
     * 左边一列逗号分隔时是「名字,编号」；只给一项时，看着像编号就当编号，否则当名字。
     *
     * @return array{lines:int,items:array<int,array>,errors:string[],warnings:string[]}
     */
    public static function parse($text)
    {
        $report = array('lines' => 0, 'items' => array(), 'errors' => array(), 'warnings' => array());
        $seenId = array();
        $seenTarget = array();

        foreach (preg_split('/\R/u', (string) $text) as $index => $raw) {
            $lineNo = $index + 1;
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if ($line[0] === '#') {
                continue;
            }
            $report['lines']++;
            // 行尾注释：只在空白 + # 之后才算，避免把卫星名里的 # 也切掉。
            $line = (string) preg_replace('/\s+#.*$/', '', $line);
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

            // 右边 `[名字,98205]` 的形式：只取最后一项当目标号。
            $parts = array_values(array_filter(array_map('trim', explode(',', $right)), 'strlen'));
            $targetRaw = $parts === array() ? '' : (string) end($parts);
            $overwrite = false;
            if (substr($targetRaw, -1) === '!') {
                $overwrite = true;
                $targetRaw = rtrim(substr($targetRaw, 0, -1));
            }
            $target = self::normaliseTarget($targetRaw);
            if ($target === '') {
                $report['errors'][] = 'line ' . $lineNo . ': target "' . $targetRaw . '" is not a NORAD catalogue number (1-339999)';
                continue;
            }

            $name = '';
            $idRaw = '';
            $leftParts = array_values(array_filter(array_map('trim', explode(',', $left)), 'strlen'));
            if (count($leftParts) >= 2) {
                $name = $leftParts[0];
                $idRaw = $leftParts[1];
            } elseif (count($leftParts) === 1) {
                if (self::looksLikeId($leftParts[0])) {
                    $idRaw = $leftParts[0];
                } else {
                    $name = $leftParts[0];
                }
            }
            if ($name === '' && $idRaw === '') {
                $report['errors'][] = 'line ' . $lineNo . ': no satellite name or catalogue number on the left';
                continue;
            }

            $norad = '';
            if ($idRaw !== '') {
                $norad = Parser::normalizeNorad(self::stripClassification($idRaw));
                if ($norad === '') {
                    $report['errors'][] = 'line ' . $lineNo . ': "' . $idRaw . '" is not a catalogue number';
                    continue;
                }
            }

            $id = $norad !== '' ? $norad : self::nameKey($name);
            if (isset($seenId[$id])) {
                $report['errors'][] = 'line ' . $lineNo . ': duplicate source "' . ($norad !== '' ? $norad : $name)
                    . '" (already declared on line ' . $seenId[$id] . ')';
                continue;
            }
            $seenId[$id] = $lineNo;

            if (isset($seenTarget[$target])) {
                $report['errors'][] = 'line ' . $lineNo . ': two satellites cannot both mirror to ' . $target
                    . ' (already used on line ' . $seenTarget[$target] . ')';
                continue;
            }
            $seenTarget[$target] = $lineNo;

            if ($norad !== '' && $norad === $target) {
                $report['warnings'][] = 'line ' . $lineNo . ': source and target are both ' . $target . ', ignored';
                continue;
            }

            $report['items'][] = array(
                'id'        => $norad !== '' ? $norad : self::nameKey($name),
                'norad'     => $norad,
                'name'      => $name,
                'target'    => $target,
                'overwrite' => $overwrite,
                'line'      => $lineNo,
            );
        }

        if (count($report['items']) > self::MAX_ENTRIES) {
            $report['errors'][] = count($report['items']) . ' entries exceed the ' . self::MAX_ENTRIES . ' limit; is this the right file?';
        }

        return $report;
    }

    /**
     * `A1101U` → `A1101`：TLE 第 1 行前 7 个字符里的最后一个字母是分类（U/C/S），
     * 不是编号的一部分。数字编号后面跟一个字母同理。
     */
    private static function stripClassification($id)
    {
        $id = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $id));
        if (preg_match('/^([A-HJ-NP-Z]\d{4}|\d{1,5})[A-Z]$/', $id, $m) === 1) {
            return $m[1];
        }

        return $id;
    }

    private static function looksLikeId($value)
    {
        return self::stripClassification($value) !== ''
            && Parser::normalizeNorad(self::stripClassification($value)) !== '';
    }

    /** 目标编号：只接受 1–339999（Alpha-5 的上界，且 0 不是合法编号）。 */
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

    /** 名字比较用的大小写/空白归一，不做模糊匹配。 */
    private static function nameKey($name)
    {
        $name = strtoupper((string) preg_replace('/\s+/u', ' ', trim((string) $name)));

        return $name;
    }

    /* ---------------------------------------------------------------- 编译 */

    /**
     * 手写文本 → 校验过的 JSON 产物。
     *
     * @param string|null          $source    覆盖源文件（测试）
     * @param bool                 $dryRun    只校验，不写文件
     * @param bool|null            $overwrite null = 按条目自己的 `!`，true/false = 全部当作允许/不允许
     * @param bool                 $ask       遇到冲突时逐条询问（仅 CLI，且仅当 stdin 是终端）
     * @param array<string,string> $catalog   当前目录里真实存在的编号 => 名字
     * @return array<string,mixed> 报告
     */
    public static function compile($source = null, $dryRun = false, $overwrite = null, $ask = false, array $catalog = array())
    {
        $source = $source === null ? self::sourceFile() : (string) $source;
        $report = array(
            'source'    => $source,
            'target'    => self::compiledFile(),
            'lines'     => 0,
            'entries'   => 0,
            'conflicts' => array(),
            'errors'    => array(),
            'warnings'  => array(),
            'items'     => array(),
            'written'   => false,
        );

        $raw = @file_get_contents($source);
        if ($raw === false) {
            $report['errors'][] = 'cannot read ' . $source;

            return $report;
        }

        $parsed = self::parse($raw);
        $report['lines'] = $parsed['lines'];
        $report['warnings'] = $parsed['warnings'];
        $report['errors'] = $parsed['errors'];
        $items = $parsed['items'];

        foreach ($items as $index => $item) {
            $target = $item['target'];
            if ($overwrite !== null) {
                $items[$index]['overwrite'] = (bool) $overwrite;
            }
            if (!isset($catalog[$target])) {
                continue;
            }
            $owner = (string) $catalog[$target];
            $allowed = !empty($items[$index]['overwrite']);
            if (!$allowed && $ask) {
                $allowed = self::ask('NORAD ' . $target . ' is already "' . $owner . '". Overwrite it? [y/N] ');
                $items[$index]['overwrite'] = $allowed;
            }
            if ($allowed) {
                $report['warnings'][] = 'line ' . $item['line'] . ': ' . $target . ' ("' . $owner . '") will be replaced by the mirror';
                continue;
            }
            // 未解决的冲突是一条错误，不是警告：写下去就等于悄悄吞掉一颗真卫星，
            // 而"悄悄"正是这份映射最容易出问题的地方。
            $report['conflicts'][] = array('line' => $item['line'], 'target' => $target, 'owner' => $owner);
            $report['errors'][] = 'line ' . $item['line'] . ': ' . $target . ' is already "' . $owner
                . '" — add "!" to the target or pass --overwrite to replace it';
        }

        $report['entries'] = count($items);
        $report['items'] = $items;

        if ($dryRun || !empty($report['errors'])) {
            return $report;
        }

        $payload = array(
            'built_at' => time(),
            'source'   => $source,
            'items'    => array_values($items),
        );
        $report['written'] = self::write($payload);

        return $report;
    }

    private static function write(array $payload)
    {
        $target = self::compiledFile();
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            return false;
        }
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        // 原子写：请求路径只 include 这个文件，读到半个 JSON 会安静地变成"没有映射"。
        $tmp = $target . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $target)) {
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

    /* ---------------------------------------------------------------- 镜像 */

    /**
     * 把映射应用到清理后的记录集。
     *
     * 在 `Prepared::build()` 的最后调用：此时上游数据已经清洗、去重、排序完毕，
     * 镜像只是"再放一份进同一个数组"。不在这里做的话，每个输出格式都要各写一遍
     * 替换逻辑，而且一定会漏掉一个（TLE、OMM、CSV、XML、KVN、JSON、单星查询）。
     *
     * @param array<string,array> $records norad => record
     * @param string|null         $file    覆盖产物路径（测试）
     * @return array{records:array<string,array>,stats:array<string,int>}
     */
    public static function mirror(array $records, $file = null)
    {
        $stats = array(
            'alias_mirrored'   => 0,
            'alias_conflict'   => 0,
            'alias_unmatched'  => 0,
            'alias_invalid'    => 0,
            'alias_overwritten' => 0,
        );
        $entries = self::entries($file);
        if ($entries === array() || $records === array()) {
            return array('records' => $records, 'stats' => $stats);
        }

        // 名字 → 编号，用于"编号没命中时按名字兜底"。只接受唯一命中：两个源出现
        // 同名卫星时按名字映射是错误的来源，宁可报 unmatched 也不要猜。
        $byName = array();
        $ambiguous = array();
        foreach ($records as $norad => $record) {
            $key = self::nameKey(isset($record['name']) ? $record['name'] : '');
            if ($key === '') {
                continue;
            }
            if (isset($byName[$key]) && $byName[$key] !== $norad) {
                $ambiguous[$key] = true;
                continue;
            }
            $byName[$key] = (string) $norad;
        }

        foreach ($entries as $entry) {
            $source = '';
            if ($entry['norad'] !== '' && isset($records[$entry['norad']])) {
                $source = $entry['norad'];
            } elseif ($entry['name'] !== '') {
                $key = self::nameKey($entry['name']);
                if (isset($byName[$key]) && !isset($ambiguous[$key])) {
                    $source = $byName[$key];
                }
            }
            if ($source === '') {
                $stats['alias_unmatched']++;
                continue;
            }

            $target = $entry['target'];
            $occupied = isset($records[$target]);
            if ($occupied && empty($entry['overwrite'])) {
                // 目录变了（比如 98205 被真的发射上去了），编译时问过的答案已经过期。
                // 请求路径不能因此失败：跳过这一条并计数，reload 报告里看得见。
                $stats['alias_conflict']++;
                continue;
            }

            $mirror = self::mirrorRecord($records[$source], $target, (string) $source);
            if ($mirror === null) {
                $stats['alias_invalid']++;
                continue;
            }
            if ($occupied) {
                $stats['alias_overwritten']++;
            }
            $records[$target] = $mirror;
            $stats['alias_mirrored']++;
        }

        // 插进来的编号要回到数字顺序里：下游按编号做 diff 和二分，顺序一变就误报。
        uksort($records, static function ($a, $b) {
            return ((int) $a) <=> ((int) $b);
        });

        return array('records' => $records, 'stats' => $stats);
    }

    /**
     * 复制一条记录并把编号换掉，其余字段原样保留。
     *
     * 两行元素里的编号字段（第 3–7 列）一起换，然后**重算校验和**：校验和覆盖整行，
     * 只换编号不重算，输出就是一条校验不过的 TLE，而很多客户端会因此直接丢掉它。
     *
     * @return array|null
     */
    private static function mirrorRecord(array $record, $target, $sourceNorad)
    {
        $line1 = isset($record['line1']) ? (string) $record['line1'] : '';
        $line2 = isset($record['line2']) ? (string) $record['line2'] : '';
        if (strlen($line1) < 7 || strlen($line2) < 7) {
            return null;
        }

        $field = Omm::encodeSatnum($target);
        $mirror = $record;
        $mirror['line1'] = self::rewriteLine($line1, $field);
        $mirror['line2'] = self::rewriteLine($line2, $field);
        $mirror['norad_id'] = (string) $target;
        // 留痕：结构化格式里能看见它镜像自哪个编号；TLE 两行里不参与。
        $mirror['alias_of'] = (string) $sourceNorad;

        if (isset($mirror['omm']) && is_array($mirror['omm']) && $mirror['omm'] !== array()) {
            // OMM 的编号是数字；别的字段一位都不动，否则就不再是"同一条元素集"了。
            $mirror['omm']['norad_cat_id'] = (int) $target;
            $mirror['omm']['alias_of'] = (string) $sourceNorad;
        }

        if (isset($mirror['checksum_expected'])) {
            unset($mirror['checksum_expected']);
        }
        $mirror['checksum_ok'] = Parser::checksumOk($mirror['line1']) && Parser::checksumOk($mirror['line2']);

        return $mirror;
    }

    /** 换掉第 3–7 列的编号并重算第 69 列的校验和。 */
    private static function rewriteLine($line, $satnum)
    {
        $body = substr(rtrim((string) $line, "\r\n"), 0, 68);
        $body = str_pad($body, 68, ' ');
        $body = substr_replace($body, $satnum, 2, 5);

        return $body . Omm::checksum($body);
    }
}
