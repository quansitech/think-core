<?php
/**
 * think-core 安全修复回归：默认禁用 PDO 多语句、fetchSql 清 bind、bind 占位符校验、parseColumn、think_filter、qs_config 过滤
 *
 * 运行：php tests/security/run.php   （需要 PHP >= 7.4 + 真实 MySQL，连接走 TC_TEST_DB_* 环境变量）
 * 这是独立于 phpunit 的轻量断言脚本，避免 think-core 作为包没有自己的 vendor 依赖。
 */

require __DIR__ . '/bootstrap.php';

$failures = 0;
$skipped  = 0;

function ok($cond, $label) {
    global $failures;
    if ($cond) { echo "  [PASS] {$label}\n"; }
    else       { echo "  [FAIL] {$label}\n"; $failures++; }
}
function skip($label) {
    global $skipped;
    echo "  [SKIP] {$label}\n"; $skipped++;
}
function throws($fn, $needle = '') {
    try { $fn(); return null; }
    catch (\Throwable $e) {
        if ($needle === '' || strpos($e->getMessage(), $needle) !== false) return $e;
        return new \RuntimeException("wrong message: " . $e->getMessage());
    }
}

echo "\n== 1. Driver / Lite 默认关闭多语句（运行时注入，仅 MySQL 驱动）==\n";
function optionsOf($obj) {
    $p = new ReflectionProperty($obj, 'options'); $p->setAccessible(true);
    return $p->getValue($obj);
}
$mysql = new \Think\Db\Driver\Mysql(array('type' => 'mysql', 'params' => array()));
ok(optionsOf($mysql)[PDO::MYSQL_ATTR_MULTI_STATEMENTS] === false, 'Mysql 驱动构造后 MYSQL_ATTR_MULTI_STATEMENTS = false');
$mysqlTrue = new \Think\Db\Driver\Mysql(array('type' => 'mysql', 'params' => array(PDO::MYSQL_ATTR_MULTI_STATEMENTS => true)));
ok(optionsOf($mysqlTrue)[PDO::MYSQL_ATTR_MULTI_STATEMENTS] === true, 'Mysql 驱动用户显式 true 覆盖默认 false');
$sqlite = new \Think\Db\Driver\Sqlite(array('type' => 'sqlite', 'params' => array()));
ok(!array_key_exists(PDO::MYSQL_ATTR_MULTI_STATEMENTS, optionsOf($sqlite)), 'Sqlite 驱动不注入 MySQL 专有属性（非 MySQL 驱动不受影响）');
$baseDefaults = (new ReflectionClass('Think\\Db\\Driver'))->getDefaultProperties();
ok(!isset($baseDefaults['options'][PDO::MYSQL_ATTR_MULTI_STATEMENTS]), 'Driver 抽象基类属性默认值不再引用 pdo_mysql 常量');

// Lite
$liteOptions = function ($params) {
    $lite = new \Think\Db\Lite(array('params' => $params));
    return optionsOf($lite);
};
ok($liteOptions(array())[PDO::MYSQL_ATTR_MULTI_STATEMENTS] === false, 'Lite 构造后 MYSQL_ATTR_MULTI_STATEMENTS = false');
ok($liteOptions(array(PDO::MYSQL_ATTR_MULTI_STATEMENTS => true))[PDO::MYSQL_ATTR_MULTI_STATEMENTS] === true, 'Lite 用户显式 true 覆盖默认 false');
$liteDefaults = (new ReflectionClass('Think\\Db\\Lite'))->getDefaultProperties();
ok(!isset($liteDefaults['options'][PDO::MYSQL_ATTR_MULTI_STATEMENTS]), 'Lite 属性默认值不再引用 pdo_mysql 常量');

// 无 pdo_mysql 扩展时的行为：用子进程跑 php -n（只加载 pdo + pdo_sqlite），断言实例化不 fatal
$probe = __DIR__ . '/probe_no_pdo_mysql.php';
$cmd = escapeshellarg(PHP_BINARY) . ' -n -d extension=pdo -d extension=pdo_sqlite -d extension=mbstring -d display_errors=1 ' . escapeshellarg($probe) . ' 2>&1';
$out = (string)shell_exec($cmd);
$okNoPdoMysql = strpos($out, 'ALL_INSTANTIATED_OK') !== false;
ok($okNoPdoMysql, '无 pdo_mysql 扩展时 Mysql/Sqlite/Lite 实例化不 fatal（子进程 php -n）' . ($okNoPdoMysql ? '' : "\n      " . str_replace("\n", "\n      ", trim(substr($out, -400)))));

echo "\n== 2. think_filter ==\n";
foreach (array('EXP', 'BIND', ' bind ', "\tOR\n", 'NOT  BETWEEN', 'NOT	IN') as $evil) {
    $v = $evil; think_filter($v);
    ok($v !== $evil, "think_filter 拦下: " . json_encode($evil));
}
foreach (array('exp_field', 'binding_name', 'order_desc') as $legit) {
    $v = $legit; think_filter($v);
    ok($v === $legit, "think_filter 放行: {$legit}");
}
$arr = array('a'); think_filter($arr); ok(is_array($arr), 'think_filter 非字符串不炸');

echo "\n== 3. parseColumn 拒绝反引号逃逸 ==\n";
$mysql = new \Think\Db\Driver\Mysql(array('type' => 'mysql', 'host' => '127.0.0.1', 'user' => '', 'pwd' => '', 'database' => ''));
$pc = new ReflectionMethod($mysql, 'parseColumn'); $pc->setAccessible(true);
foreach (array('a`) WHERE 1=1; DROP TABLE x -- ', 'a`b', 'a`.`b`c', "a'\n", 'a;b') as $bad) {
    $col = $bad;
    ok(throws(function () use ($pc, $mysql, &$col) { $pc->invokeArgs($mysql, array(&$col)); }) !== null, "parseColumn 拒绝: " . json_encode($bad));
}
foreach (array('name', 'user.name', '`name`', 'a.b') as $good) {
    $col = $good;
    $r = throws(function () use ($pc, $mysql, &$col) { $pc->invokeArgs($mysql, array(&$col)); });
    ok($r === null && $col === '`' . trim(explode('.', $good)[0], '`') . '`.`' . trim(explode('.', $good)[1] ?? '', '`') . '`' || ($r === null && $col === '`' . trim($good, '`') . '`'),
       "parseColumn 放行: {$good} => {$col}");
}

echo "\n== 4. bind 占位符名校验 ==\n";
$pw = new ReflectionMethod($mysql, 'parseWhereItem'); $pw->setAccessible(true);
$bad = throws(function () use ($pw, $mysql) {
    $pw->invokeArgs($mysql, array('id', array('bind', 'x OR 1=1 -- ')));
});
ok($bad !== null, "bind 占位符名非法被拒: x OR 1=1");
$bad2 = throws(function () use ($pw, $mysql) {
    $pw->invokeArgs($mysql, array('id', array('bind', 'a.b')));
});
ok($bad2 !== null, 'bind 占位符名含 . 被拒');
$good = throws(function () use ($pw, $mysql) {
    $pw->invokeArgs($mysql, array('id', array('bind', 'user_id')));
});
ok($good === null, 'bind 占位符名 user_id 放行');

echo "\n== 5. qs_config 过滤（filterSiteConfig）==\n";
require_once LIB_PATH . 'Qscmf/Helper/function.php';
C('DB_HOST', 'configured-in-config.php');
C('SITE_CONFIG_ALLOW_OVERRIDE', null);
$out = filterSiteConfig(array(
    'WEB_SITE_TITLE'    => 'x',
    'DB_HOST'           => 'evil',
    ' db_name '         => 'evil',
    'LOGIN_ERROR_TIMES' => '3',
    'SNIPPET'           => '<?php evil()',
    'SNIPPET2'          => '<% evil %>',
    'HTML'              => '<p>ok</p>',
));
ok(isset($out['WEB_SITE_TITLE']) && isset($out['LOGIN_ERROR_TIMES']) && isset($out['HTML']), '业务键放行');
ok(!isset($out['DB_HOST']) && !isset($out[' db_name ']), 'config.php 已定义键（含大小写/空白变体）被拒');
ok(!isset($out['SNIPPET']) && !isset($out['SNIPPET2']), '含 <? / <% 的值被拒');
C('SITE_CONFIG_ALLOW_OVERRIDE', array('data_cache_time'));
$out2 = filterSiteConfig(array('DB_HOST' => 'x', 'DATA_CACHE_TIME' => '99', 'URL_MODEL' => '2'));
ok(!isset($out2['DB_HOST']), 'SITE_CONFIG_ALLOW_OVERRIDE 不能放开硬禁组（DB_HOST）');
ok(isset($out2['DATA_CACHE_TIME']) && !isset($out2['URL_MODEL']), 'SITE_CONFIG_ALLOW_OVERRIDE 只放开指定键（convention 已定义、非硬禁组）');
C('SITE_CONFIG_ALLOW_OVERRIDE', null);
ok(filterSiteConfig(null) === array() && filterSiteConfig('x') === array(), '非数组输入返回空数组');

// 硬禁组：不管项目有没有定义都禁止；SITE_CONFIG_ALLOW_OVERRIDE 不能放开
C('SITE_CONFIG_ALLOW_OVERRIDE', array('TMPL_PARSE_STRING', 'DB_HOST', 'AUTOLOAD_NAMESPACE', 'UPLOAD_TYPE_IMAGE'));
$outHard = filterSiteConfig(array(
    'TMPL_PARSE_STRING'   => array('__X__' => 'x'),
    'TMPL_CACHE_ON'       => '0',
    'TMPL_ANY_NEW_KEY'    => 'x',          // 项目未定义，但前缀命中
    'DB_HOST'             => 'x',
    'DB_ANY_NEW_KEY'      => 'x',
    'UPLOAD_TYPE_IMAGE'   => '/tmp',
    'UPLOAD_TYPE_ANY'     => 'x',
    'LOAD_EXT_CONFIG'     => '/tmp/x.php',
    'LOAD_EXT_ANY'        => 'x',
    'TAGLIB_PRE_LOAD'     => 'x',
    'TAGLIB_ANY'          => 'x',
    'AUTOLOAD_NAMESPACE'  => array('Think' => '/tmp/'),
    'DEFAULT_FILTER'      => 'evil',
    'VAR_FILTERS'         => 'evil',
    'WEB_SITE_TITLE'      => 'ok',           // 业务键：仍放行
    'UPLOAD_MAX_SIZE'     => '1',           // UPLOAD_ 前缀但不是 UPLOAD_TYPE_：放行（不是硬禁范围）
));
foreach (array('TMPL_PARSE_STRING','TMPL_CACHE_ON','TMPL_ANY_NEW_KEY','DB_HOST','DB_ANY_NEW_KEY','UPLOAD_TYPE_IMAGE','UPLOAD_TYPE_ANY','LOAD_EXT_CONFIG','LOAD_EXT_ANY','TAGLIB_PRE_LOAD','TAGLIB_ANY','AUTOLOAD_NAMESPACE','DEFAULT_FILTER','VAR_FILTERS') as $k) {
    ok(!isset($outHard[$k]), "硬禁组被拒（ALLOW_OVERRIDE 无效）: {$k}");
}
ok(isset($outHard['WEB_SITE_TITLE']) && isset($outHard['UPLOAD_MAX_SIZE']), '硬禁组之外的键放行: WEB_SITE_TITLE / UPLOAD_MAX_SIZE');
C('SITE_CONFIG_ALLOW_OVERRIDE', null);

// 值检查递归进数组
$outDeep = filterSiteConfig(array(
    'ARR_OK'   => array('a' => 'x', 'b' => array('c' => '<p>y</p>')),
    'ARR_BAD1' => array('a' => 'x', 'b' => array('c' => '<?php evil()')),
    'ARR_BAD2' => array('a' => array('b' => array('c' => '<% evil %>'))),
    'ARR_BAD_KEY_IS_VALUE' => array('<?php' => 'x'),
));
ok(isset($outDeep['ARR_OK']), '数组值全干净放行');
ok(!isset($outDeep['ARR_BAD1']) && !isset($outDeep['ARR_BAD2']), '数组值深层含 <? / <% 被拒');
ok(filterSiteConfigHasScriptTag(array('x' => array('y' => '<?'))) && !filterSiteConfigHasScriptTag(array('x' => array(1, 2.5, true, null))), 'filterSiteConfigHasScriptTag 递归判定正确');

// P2 回归：SITE_CONFIG_ALLOW_OVERRIDE 自己硬禁，二次调用不能绕过
C('SITE_CONFIG_ALLOW_OVERRIDE', null);
$p2pass1 = filterSiteConfig(array('SITE_CONFIG_ALLOW_OVERRIDE' => array('URL_MODEL'), 'URL_MODEL' => '2'));
ok(!isset($p2pass1['SITE_CONFIG_ALLOW_OVERRIDE']), 'P2: qs_config 写 SITE_CONFIG_ALLOW_OVERRIDE 本身被拒');
C($p2pass1);
ok(C('SITE_CONFIG_ALLOW_OVERRIDE') !== array('URL_MODEL'), 'P2: 第 1 次调用后 C(SITE_CONFIG_ALLOW_OVERRIDE) 未被 qs_config 值污染（实际=' . var_export(C('SITE_CONFIG_ALLOW_OVERRIDE'), true) . '）');
$p2pass2 = filterSiteConfig(array('URL_MODEL' => '2'));
ok(!isset($p2pass2['URL_MODEL']), 'P2: 第 2 次调用 URL_MODEL（convention 已定义）仍被拒');
C('SITE_CONFIG_ALLOW_OVERRIDE', null);

echo "\n== 5b. ContentReplaceBehavior 触发处拒绝脚本标签 ==\n";
$behavior = new \Behavior\ContentReplaceBehavior();
C('TMPL_PARSE_STRING', array(
    '__GOOD__'  => '/static/x.js',
    '__PHP__'   => '<?php system($_GET[0]);',
    '__ASP__'   => '<% eval(request("x")) %>',
    '__HTML__'  => '<b>ok</b>',
    '__ARR__'   => array('a' => 'x'),          // P3: 非字符串值
    '__NUM__'   => 123,
));
$html = '<a href="__GOOD__">__PHP__|__ASP__|__HTML__|__ARR__|__NUM__|__ROOT__</a>';
$warnings = array(); set_error_handler(function ($no, $str) use (&$warnings) { $warnings[] = $str; return true; });
$behavior->run($html);
restore_error_handler();
ok(strpos($html, '/static/x.js') !== false, '正常替换值生效: __GOOD__');
ok(strpos($html, '<?php') === false && strpos($html, '<%') === false, '含 <? / <% 的替换值不被写入输出');
ok(strpos($html, '__PHP__|__ASP__') !== false, '被拒的占位符原样保留（不替换，不报错）');
ok(strpos($html, '<b>ok</b>') !== false, '普通 HTML 替换值正常生效');
ok(strpos($html, '__ARR__|__NUM__') !== false, 'P3: 非字符串值的占位符原样保留，不被转成 Array');
ok(empty($warnings), 'P3: 无 Array to string conversion Warning' . ($warnings ? ' (' . $warnings[0] . ')' : ''));
ok(strpos($html, '__ROOT__') === false, '__ROOT__ 系统替换不受影响');
C('TMPL_PARSE_STRING', null);

echo "\n== 6. fetchSql 后 bind 不串用 + 真实 MySQL 多语句 ==\n";
$host = getenv('TC_TEST_DB_HOST');
if (!$host) {
    skip('未设置 TC_TEST_DB_HOST，跳过真实 MySQL 用例');
} else {
    $cfg = array(
        'db_type'     => 'mysql',
        'db_host'     => $host,
        'db_port'     => getenv('TC_TEST_DB_PORT') ?: 3306,
        'db_name'     => getenv('TC_TEST_DB_NAME'),
        'db_user'     => getenv('TC_TEST_DB_USER'),
        'db_pwd'      => getenv('TC_TEST_DB_PWD'),
        'db_charset'  => 'utf8mb4',
        'db_prefix'   => getenv('TC_TEST_DB_PREFIX') ?: 'tc_test_',
        'db_params'   => array(),
        'db_debug'    => true,     // 让 SQL 错误以异常抛出，便于断言
    );
    $db = \Think\Db::getInstance($cfg);
    $pdo = $db->connect();   // 触发真实连接

    // 多语句被拒（PDO 预处理阶段 MySQL 报 1064）
    $e = throws(function () use ($db) { $db->query('SELECT 1; SELECT SLEEP(0)'); });
    $msg = $e ? $e->getMessage() : '';
    ok($e !== null && (strpos($msg, '1064') !== false || stripos($msg, 'syntax') !== false),
       '多条 SQL 被拒: ' . ($e ? get_class($e) . ' ' . strtok($msg, "\n") : '未抛异常'));
    ok($db->query('SELECT 1') !== false, '单条 SQL 正常');

    // execute() 同样被拒
    $e2 = throws(function () use ($db) { $db->execute('SELECT 1; SELECT 2'); });
    ok($e2 !== null && strpos($e2->getMessage(), '1064') !== false, 'execute() 多条 SQL 被拒');

    // 显式 true 放行
    $cfgTrue = $cfg; $cfgTrue['db_params'] = array(PDO::MYSQL_ATTR_MULTI_STATEMENTS => true);
    $dbTrue = \Think\Db::getInstance($cfgTrue);
    $pdoTrue = $dbTrue->connect();
    $e3 = throws(function () use ($dbTrue) { $dbTrue->query('SELECT 1; SELECT 2'); });
    ok($e3 === null, '显式 MYSQL_ATTR_MULTI_STATEMENTS=true 时多条 SQL 放行' . ($e3 ? ' (' . strtok($e3->getMessage(), "\n") . ')' : ''));

    // fetchSql 后 bind 不串用（直接操作 Driver 的 $bind，不依赖 Model）
    $rp = new ReflectionProperty($db, 'bind'); $rp->setAccessible(true);
    // 先给 driver 塞一个待绑定的参数
    $rp->setValue($db, array(':name' => 'alice'));
    $built = $db->query('SELECT :name AS v', true);   // fetchSql：只拼 SQL 不执行
    ok(is_string($built) && strpos($built, 'SELECT') === 0, 'fetchSql 返回拼好的 SQL: ' . $built);
    ok(empty($rp->getValue($db)), 'fetchSql 之后 bind 已清空（修复点）');
    // 修复前：上一次的 :name 会残留，这里 prepare 后 bindValue(':name') 对一条没有 :name 占位符的 SQL 报错
    $e4 = throws(function () use ($db) { $db->query('SELECT 7 AS v'); });
    ok($e4 === null, 'fetchSql 之后再执行无参数查询，不受残留 bind 影响' . ($e4 ? ' (' . strtok($e4->getMessage(), "\n") . ')' : ''));
    // 接着执行一条带参数的查询，参数应正确绑定（走 Driver 自己的 bind 数组）
    $rp->setValue($db, array(':x' => 7));
    $r2 = $db->query('SELECT :x AS v');
    ok(isset($r2[0]['v']) && (int)$r2[0]['v'] === 7, '带参数查询参数正确: ' . json_encode($r2));
    ok(empty($rp->getValue($db)), '正常执行后 bind 也被清空（框架原有行为）');
    // execute() 的 fetchSql 同样清 bind
    $rp->setValue($db, array(':name' => 'bob'));
    $built2 = $db->execute('UPDATE t SET a=:name', true);
    ok(is_string($built2) && empty($rp->getValue($db)), 'execute() fetchSql 之后 bind 也已清空');
}

echo "\n== 7. OrderGuard 来自 base，orderRaw 只出现一次 ==\n";
$src = file_get_contents(LIB_PATH . 'Think/Model.class.php');
ok(substr_count($src, 'function orderRaw') === 1, 'Model::orderRaw 只定义一次');
ok(!function_exists('assertSafeSqlClause') && strpos(file_get_contents(LIB_PATH . 'Think/Db/Driver.class.php'), 'assertSafeSqlClause') === false,
   'assertSafeSqlClause 已不存在');
ok(class_exists('Think\Db\OrderGuard'), 'OrderGuard 存在（来自 base）');

echo "\n----------------------------------------\n";
echo "失败: {$failures}  跳过: {$skipped}\n";
exit($failures > 0 ? 1 : 0);
