<?php
/**
 * think-core 安全修复回归测试 —— bootstrap
 *
 * 独立于任何宿主项目：只加载 think-core 自身源码，不依赖 composer、不跑 App。
 * 需要一台真实 MySQL 做多语句验证，连接信息走环境变量：
 *   TC_TEST_DB_HOST / TC_TEST_DB_PORT / TC_TEST_DB_NAME / TC_TEST_DB_USER / TC_TEST_DB_PWD
 * 缺 TC_TEST_DB_HOST 时跳过需要 DB 的用例（skip 不算通过，CI 里必须给齐）。
 */

$root = dirname(__DIR__, 2) . '/';

define('THINK_PATH', $root . 'src/');
define('CORE_PATH', THINK_PATH . 'Library/Think/');
define('LIB_PATH', THINK_PATH . 'Library/');
define('EXT', '.class.php');
define('IS_CGI', 0);
define('IS_WIN', 0);
define('IS_CLI', 1);
define('APP_DEBUG', true);
define('APP_MODE', 'common');
define('STORAGE_TYPE', 'File');
define('MODULE_NAME', 'Home');
define('NOW_TIME', time());
define('__ROOT__', '');
define('MEMORY_LIMIT_ON', function_exists('memory_get_usage'));
// ContentReplaceBehavior 用到的模板替换常量与函数
define('__APP__', '');
define('__MODULE__', '');
define('__ACTION__', '');
define('__SELF__', '');
define('__CONTROLLER__', '');
if (!function_exists('injecCdntUrl')) { function injecCdntUrl() { return ''; } }
$GLOBALS['_beginTime'] = microtime(true);
if (MEMORY_LIMIT_ON) $GLOBALS['_startUseMems'] = memory_get_usage();
// 运行时目录放系统临时目录，不污染仓库工作区
define('RUNTIME_PATH', rtrim(sys_get_temp_dir(), '/\\') . '/think-core-security-tests/');
define('LOG_PATH', RUNTIME_PATH);
define('TEMP_PATH', RUNTIME_PATH);
define('CACHE_PATH', RUNTIME_PATH);
define('DATA_PATH', RUNTIME_PATH);
define('CONF_PATH', RUNTIME_PATH);          // 没有应用 config.php，只用惯例配置

if (!is_dir(RUNTIME_PATH)) {
    mkdir(RUNTIME_PATH, 0777, true);
}

// 1) 公共函数（C / load_config / think_filter / E / L …）
require_once THINK_PATH . 'Common/functions.php';

// 2) 惯例配置进 C()
C(load_config(THINK_PATH . 'Conf/convention.php'));

// 3) 框架自动加载（Think\* / Qscmf\* 命名空间映射到 Library/）
spl_autoload_register(function ($class) {
    if (preg_match('/^(Think|Qscmf|Behavior|Common)\\\\/', $class)) {
        $file = LIB_PATH . str_replace('\\', '/', $class) . EXT;
        if (is_file($file)) {
            require $file;
        }
    }
});
if (!class_exists('Think\Storage')) {
    require CORE_PATH . 'Storage.class.php';
}
\Think\Storage::connect(STORAGE_TYPE);
