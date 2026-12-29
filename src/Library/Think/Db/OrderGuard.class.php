<?php
namespace Think\Db;

/**
 * SQL 排序/分组/HAVING 表达式安全校验
 *
 * 用于阻断把用户可控字符串直接传入 order()/group()/having() 造成的 SQL 注入
 * （堆叠语句、子查询、延时/报错函数等）。
 *
 * 校验不通过时抛出 \Think\Exception。
 * 如确需使用复杂表达式，可显式传入 SQLRaw（Db::Raw('...')）跳过校验，
 * 或在配置中关闭 SQL_ORDER_STRICT。
 */
class OrderGuard
{
    /**
     * 允许出现在表达式中的函数名（小写）
     * @var array
     */
    protected static $allowedFunctions = array(
        'abs', 'adddate', 'ascii', 'avg', 'bit_length', 'cast', 'ceil', 'char_length', 'coalesce',
        'concat', 'concat_ws', 'convert', 'convert_tz', 'conv', 'count', 'crc32',
        'curdate', 'curtime', 'current_date', 'current_time', 'current_timestamp',
        'date', 'date_add', 'date_format', 'date_sub', 'datediff', 'day',
        'dayofmonth', 'dayofweek', 'dayofyear', 'elt', 'extract', 'field',
        'find_in_set', 'floor', 'format', 'from_unixtime', 'greatest', 'group_concat',
        'hex', 'hour', 'if', 'ifnull', 'inet_aton', 'instr', 'isnull', 'json_contains',
        'json_extract', 'json_length', 'json_type', 'json_unquote', 'last_day', 'lcase',
        'least', 'left', 'length', 'locate', 'lower', 'lpad', 'ltrim', 'maketime', 'max',
        'md5', 'min', 'minute', 'mod', 'month', 'now', 'nullif', 'pow', 'power', 'quarter',
        'rand', 'regexp_instr', 'regexp_like', 'regexp_replace', 'regexp_substr', 'repeat',
        'replace', 'reverse', 'right', 'round', 'rpad', 'rtrim', 'sec_to_time', 'second',
        'sha1', 'sha2', 'sign', 'space', 'str_to_date', 'strcmp', 'subdate', 'substr',
        'substring', 'substring_index', 'sum', 'sysdate', 'time_to_sec', 'timediff',
        'timestampdiff', 'trim', 'ucase', 'unhex', 'unix_timestamp', 'upper',
        'utc_timestamp', 'week', 'weekday', 'weekofyear', 'year',
    );

    /**
     * SQL 关键字后允许直接跟括号（如 in (...)、and (...)）的词，不按函数名校验
     * @var array
     */
    protected static $allowedParenKeywords = array(
        'and', 'or', 'xor', 'not', 'in', 'between', 'like', 'regexp', 'rlike',
        'is', 'null', 'true', 'false', 'case', 'when', 'then', 'else', 'end',
        'as', 'distinct', 'binary', 'collate', 'interval', 'div', 'exists',
        'any', 'all', 'some', 'using',
        // cast/convert 的类型名（如 cast(a as decimal(10,2))）
        'decimal', 'numeric', 'char', 'varchar', 'nchar', 'nvarchar', 'float',
        'double', 'datetime', 'timestamp', 'time', 'int', 'integer', 'json',
    );

    /**
     * 出现即拒绝的关键字（大小写不敏感）
     * @var array
     */
    protected static $denyKeywords = array(
        'select', 'union', 'insert', 'update', 'delete', 'drop', 'alter', 'create',
        'truncate', 'rename', 'grant', 'revoke', 'into', 'outfile', 'dumpfile',
        'load_file', 'load', 'sleep', 'benchmark', 'get_lock', 'release_lock',
        'extractvalue', 'updatexml', 'procedure', 'call', 'exec', 'execute',
        'information_schema', 'performance_schema', 'mysql', 'sys', 'set', 'show',
        'declare', 'handler', 'lock', 'unlock', 'begin', 'commit', 'rollback',
        'prepare', 'deallocate', 'flush', 'kill', 'shutdown', 'explain',
        'limit', 'offset', 'table', 'values',
    );

    /**
     * 允许的符号字符
     * @var string
     */
    protected static $allowedSymbols = '(),.+-*/%=<>!';

    /**
     * 校验 order 条件
     *
     * 支持 ThinkPHP order() 的两种参数形式：字符串（如 "sort asc,id desc"）与数组（如 ["id" => "desc"]）
     *
     * @param mixed $order
     * @return bool
     * @throws \Think\Exception
     */
    public static function checkOrder($order)
    {
        if (is_string($order)) {
            return self::checkExpression($order, 'ORDER BY');
        }

        if (is_array($order)) {
            foreach ($order as $key => $val) {
                if (is_numeric($key)) {
                    self::checkExpression($val, 'ORDER BY');
                } else {
                    self::checkExpression($key, 'ORDER BY');
                    if (!is_string($val) || !preg_match('/^\s*(asc|desc)\s*$/i', $val)) {
                        throw self::invalid('ORDER BY', is_scalar($val) ? (string)$val : gettype($val));
                    }
                }
            }
            return true;
        }

        if (empty($order)) {
            return true;
        }

        if (is_int($order)) {
            return true;
        }

        throw self::invalid('ORDER BY', gettype($order));
    }

    /**
     * 校验 group 条件
     * @param mixed $group
     * @return bool
     * @throws \Think\Exception
     */
    public static function checkGroup($group)
    {
        if (is_array($group)) {
            foreach ($group as $val) {
                self::checkExpression($val, 'GROUP BY');
            }
            return true;
        }

        if (empty($group) && $group !== '0') {
            return true;
        }

        return self::checkExpression($group, 'GROUP BY');
    }

    /**
     * 校验 having 条件
     * @param mixed $having
     * @return bool
     * @throws \Think\Exception
     */
    public static function checkHaving($having)
    {
        if (is_array($having)) {
            foreach ($having as $val) {
                self::checkExpression($val, 'HAVING');
            }
            return true;
        }

        if (empty($having) && $having !== '0') {
            return true;
        }

        return self::checkExpression($having, 'HAVING');
    }

    /**
     * 校验一条 SQL 表达式
     * @param mixed $expr
     * @param string $clause 子句名，仅用于报错信息
     * @return bool
     * @throws \Think\Exception
     */
    protected static function checkExpression($expr, $clause)
    {
        if ($expr === null || $expr === '') {
            return true;
        }

        if (!is_string($expr)) {
            throw self::invalid($clause, gettype($expr));
        }

        if (trim($expr) === '') {
            return true;
        }

        $tokens = self::tokenize($expr, $clause);
        $count  = count($tokens);
        $depth  = 0;
        $hasContent = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token['type'] === 'symbol') {
                if ($token['value'] === '(') {
                    $depth ++;
                } elseif ($token['value'] === ')') {
                    $depth --;
                    if ($depth < 0) {
                        throw self::invalid($clause, $expr);
                    }
                } elseif ($token['value'] === ',' && $depth === 0) {
                    // 顶层逗号分隔的每个排序/分组项都不能为空
                    if (!$hasContent) {
                        throw self::invalid($clause, $expr);
                    }
                    $hasContent = false;
                    continue;
                }
                $hasContent = true;
                continue;
            }

            if ($token['type'] === 'ident') {
                $word = strtolower($token['value']);
                $isCall = ($i + 1 < $count && $tokens[$i + 1]['type'] === 'symbol' && $tokens[$i + 1]['value'] === '(');

                // 裸标识符要防关键字注入；反引号标识符作为普通列名时放行（避免误伤 `lock` 之类的列名）
                if (!$token['quoted'] && in_array($word, self::$denyKeywords, true)) {
                    throw self::invalid($clause, $expr);
                }

                // 后跟括号：要么是白名单函数，要么是允许跟括号的 SQL 关键字
                if ($isCall && !in_array($word, self::$allowedFunctions, true) && !in_array($word, self::$allowedParenKeywords, true)) {
                    throw self::invalid($clause, $expr);
                }
            }

            $hasContent = true;
        }

        if ($depth !== 0 || !$hasContent) {
            throw self::invalid($clause, $expr);
        }

        return true;
    }

    /**
     * 把表达式切分成 token，遇到可疑字符直接拒绝
     * @param string $expr
     * @param string $clause
     * @return array
     * @throws \Think\Exception
     */
    protected static function tokenize($expr, $clause)
    {
        $tokens = array();
        $len    = strlen($expr);
        $i      = 0;

        while ($i < $len) {
            $ch = $expr[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $i ++;
                continue;
            }

            // 单引号/双引号字符串：只允许通过重复引号转义，不允许反斜杠
            if ($ch === "'" || $ch === '"') {
                $quote  = $ch;
                $closed = false;
                $i ++;
                while ($i < $len) {
                    $c = $expr[$i];
                    if ($c === '\\') {
                        throw self::invalid($clause, $expr);
                    }
                    if ($c === $quote) {
                        if ($i + 1 < $len && $expr[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        $i ++;
                        $closed = true;
                        break;
                    }
                    $i ++;
                }
                if (!$closed) {
                    throw self::invalid($clause, $expr);
                }
                $tokens[] = array('type' => 'string', 'value' => '');
                continue;
            }

            // 反引号标识符
            if ($ch === '`') {
                $closed = false;
                $value  = '';
                $i ++;
                while ($i < $len) {
                    $c = $expr[$i];
                    if ($c === '\\') {
                        throw self::invalid($clause, $expr);
                    }
                    if ($c === '`') {
                        if ($i + 1 < $len && $expr[$i + 1] === '`') {
                            $value .= '`';
                            $i += 2;
                            continue;
                        }
                        $i ++;
                        $closed = true;
                        break;
                    }
                    $value .= $c;
                    $i ++;
                }
                if (!$closed) {
                    throw self::invalid($clause, $expr);
                }
                // 保留名称用于后续白名单/函数名校验（MySQL 允许用反引号写内置函数名，如 `sleep`(1)）
                $tokens[] = array('type' => 'ident', 'value' => $value, 'quoted' => true);
                continue;
            }

            // 标识符 / 关键字
            if (preg_match('/[A-Za-z_\x80-\xFF]/', $ch)) {
                $start = $i;
                $i ++;
                while ($i < $len && preg_match('/[0-9A-Za-z_$\x80-\xFF]/', $expr[$i])) {
                    $i ++;
                }
                $tokens[] = array(
                    'type'   => 'ident',
                    'value'  => substr($expr, $start, $i - $start),
                    'quoted' => false,
                );
                continue;
            }

            // 数字
            if ($ch >= '0' && $ch <= '9') {
                $start = $i;
                $i ++;
                while ($i < $len && (($expr[$i] >= '0' && $expr[$i] <= '9') || $expr[$i] === '.')) {
                    $i ++;
                }
                $tokens[] = array('type' => 'number', 'value' => substr($expr, $start, $i - $start));
                continue;
            }

            // 白名单符号
            if (strpos(self::$allowedSymbols, $ch) !== false) {
                $next = $i + 1 < $len ? $expr[$i + 1] : '';
                // 注释符直接拒绝
                if (($ch === '-' && $next === '-') || ($ch === '/' && $next === '*') || ($ch === '*' && $next === '/')) {
                    throw self::invalid($clause, $expr);
                }
                $tokens[] = array('type' => 'symbol', 'value' => $ch);
                $i ++;
                continue;
            }

            // 其余字符（; @ : # & | \ 等）一律拒绝
            throw self::invalid($clause, $expr);
        }

        return $tokens;
    }

    /**
     * 构造校验失败异常
     * @param string $clause
     * @param mixed $expr
     * @return \Think\Exception
     */
    protected static function invalid($clause, $expr)
    {
        if (is_string($expr) && $expr !== '') {
            $preview = strlen($expr) > 80 ? substr($expr, 0, 80) . '...' : $expr;
        } else {
            $preview = is_scalar($expr) ? (string)$expr : gettype($expr);
        }

        return new \Think\Exception($clause . ' 表达式包含不安全的字符或结构：' . $preview);
    }
}
