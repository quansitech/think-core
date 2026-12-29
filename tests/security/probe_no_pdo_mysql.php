<?php
/**
 * 子进程探针：在未加载 pdo_mysql 扩展的 PHP 下实例化 DB 驱动，断言不 fatal。
 *
 * 由 run.php 用 `php -n -d extension=pdo -d extension=pdo_sqlite -d extension=mbstring` 调起，
 * 不读 php.ini，确保 pdo_mysql 一定没加载。输出 ALL_INSTANTIATED_OK 即通过。
 *
 * 回归 P1：$options 属性默认值直接引用 PDO::MYSQL_ATTR_MULTI_STATEMENTS 时，PHP 8 在实例化时
 * 求值属性默认值会抛 Error: Undefined constant，所有 DB 驱动（含 Sqlite/Pgsql）实例化失败。
 */
require __DIR__ . '/bootstrap.php';

if (extension_loaded('pdo_mysql')) {
    echo "SKIP_PROBE: pdo_mysql is loaded, this probe must run without it\n";
    exit(2);
}

$failed = false;
foreach (array('Think\Db\Driver\Mysql', 'Think\Db\Driver\Sqlite', 'Think\Db\Driver\Pgsql', 'Think\Db\Lite') as $cls) {
    try {
        new $cls(array('type' => 'sqlite', 'params' => array()));
        echo "  [OK] new {$cls}\n";
    } catch (\Throwable $e) {
        echo "  [FATAL] new {$cls} -> " . get_class($e) . ': ' . $e->getMessage() . "\n";
        $failed = true;
    }
}
echo $failed ? "PROBE_FAILED\n" : "ALL_INSTANTIATED_OK\n";
exit($failed ? 1 : 0);
