<?php
namespace Think\Session\Driver;

/**
 * Redis 方式 Session 驱动（ext-redis）
 *
 * 启用方式（在应用 config.php 中，与既有 SESSION_TYPE/SESSION_OPTIONS 约定一致）：
 *   'SESSION_OPTIONS' => array('type' => 'redis'),
 * 或直接：
 *   'SESSION_TYPE' => 'redis',
 * 连接配置（二选一，SESSION_REDIS 数组优先，缺项回落到平铺键）：
 *   'SESSION_REDIS' => array(
 *       'host'     => 'redis',      // 默认 127.0.0.1
 *       'port'     => 6379,         // 默认 6379
 *       'password' => '',           // 默认 ''（不认证）；亦可用 'auth' 键
 *       'user'     => '',           // 可选，Redis ACL 用户名
 *       'db'       => 0,            // 默认 0；亦可用 'database'/'database_index' 键
 *       'prefix'   => 'sess:',      // 默认 'sess:'
 *       'timeout'  => 2,            // 连接超时（秒），默认 2
 *       'ttl'      => 0,            // 会话 TTL（秒），0/未设时取 SESSION_EXPIRE，
 *                                   //   再取 session.gc_maxlifetime，再取 1440
 *   ),
 * 平铺键等价写法：SESSION_REDIS_HOST / SESSION_REDIS_PORT /
 *   SESSION_REDIS_PASSWORD（或 SESSION_REDIS_AUTH）/ SESSION_REDIS_DB /
 *   SESSION_REDIS_PREFIX / SESSION_REDIS_TIMEOUT / SESSION_REDIS_TTL。
 *
 * 数据格式：原样保存 PHP session 引擎传入的序列化字符串（取决于
 * session.serialize_handler，PHP 默认 php），与原生 files 驱动逐字节兼容；
 * 同一 session id 在两种驱动下可互读。
 * Cookie 名与生命周期仍由 session() 的既有逻辑（SESSION_OPTIONS 的
 * name/expire 等）决定，不受本驱动影响。
 * 过期语义：每次 write 以 SETEX 按 TTL 刷新过期时间；到期键由 Redis 自身
 * 淘汰，gc() 为 no-op 返回 true（与 Memcache 驱动一致）。
 * 失败语义：ext-redis 不可用或连不上 Redis 时 open() 返回 false 并写
 * error_log，session_start 明确失败；不静默回落到 files，避免多机数据分叉。
 * 运维监控：运行期 read()/write() 失败（返回空串/false）同样写 error_log
 * （[ThinkSessionRedis] read failed / write failed），启用清单须对这两类
 * 日志告警；read 失败后同请求 write() 跳过写入时另记
 * [ThinkSessionRedis] write skipped after read failure, existing session data preserved
 * （返回 true、既有会话保留），该日志行一并纳入告警；配置 ACL 用户名走
 * auth(array(user, password))，需 phpredis >= 5.3.0，低版本 open() 失败（fail-loud）。
 * 并发语义：本驱动不加会话锁（不做 flock），同一 session id 的并发请求读到同一
 * 快照，后写者以整份数据覆盖先写者（last-write-wins）。仓内 Memcache/Db 自定义
 * 驱动同样无会话锁；与原生 files 驱动的 flock 语义不同，启用时须知同 session
 * 高频并发写会互相覆盖。read() 运行期失败时 write() 跳过写入并返回 true，
 * 避免空负载覆盖已有会话。
 */
class Redis {
    protected $lifeTime    = 1440;
    protected $sessionName = '';
    protected $handle      = null;
    protected $prefix      = 'sess:';
    protected $config      = array();
    protected $readFailed  = false;

    /**
     * 打开Session
     * @access public
     * @param string $savePath
     * @param mixed $sessName
     */
    public function open($savePath, $sessName) {
        $this->sessionName = $sessName;
        $this->resolveConfig();
        $this->lifeTime = $this->resolveTtl();
        $this->readFailed = false;
        return $this->ensureHandle();
    }

    /**
     * 关闭Session
     * @access public
     */
    public function close() {
        if ($this->handle) {
            try {
                $this->handle->close();
            } catch (\Throwable $e) {
                // 关闭失败不影响已写入数据，仅记录
                error_log('[ThinkSessionRedis] close failed: ' . $e->getMessage());
            }
            $this->handle = null;
        }
        return true;
    }

    /**
     * 读取Session
     * @access public
     * @param string $sessID
     */
    public function read($sessID) {
        if (!$this->ensureHandle()) {
            $this->readFailed = true;
            return '';
        }
        try {
            $data = $this->handle->get($this->prefix . $sessID);
        } catch (\Throwable $e) {
            $this->readFailed = true;
            error_log('[ThinkSessionRedis] read failed: ' . $e->getMessage());
            return '';
        }
        $this->readFailed = false;
        return false === $data || null === $data ? '' : (string)$data;
    }

    /**
     * 写入Session
     * @access public
     * @param string $sessID
     * @param String $sessData
     */
    public function write($sessID, $sessData) {
        if ($this->readFailed) {
            error_log('[ThinkSessionRedis] write skipped after read failure, existing session data preserved');
            return true;
        }
        if (!$this->ensureHandle()) {
            return false;
        }
        try {
            return (bool)$this->handle->setex($this->prefix . $sessID, $this->lifeTime, (string)$sessData);
        } catch (\Throwable $e) {
            error_log('[ThinkSessionRedis] write failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 删除Session
     * @access public
     * @param string $sessID
     */
    public function destroy($sessID) {
        if (!$this->ensureHandle()) {
            return false;
        }
        try {
            $this->handle->del($this->prefix . $sessID);
            $this->readFailed = false;
            return true;
        } catch (\Throwable $e) {
            error_log('[ThinkSessionRedis] destroy failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Session 垃圾回收（Redis 按 TTL 自动淘汰，此处为 no-op）
     * @access public
     * @param string $sessMaxLifeTime
     */
    public function gc($sessMaxLifeTime) {
        return true;
    }

    /**
     * 创建底层客户端对象（子类可覆写以注入 fake，便于测试）
     * @return mixed
     */
    protected function createClient() {
        if (!extension_loaded('redis') && !class_exists('Redis')) {
            error_log('[ThinkSessionRedis] ext-redis is not available, cannot start redis session');
            return null;
        }
        return new \Redis;
    }

    protected function ensureHandle() {
        if ($this->handle) {
            return true;
        }
        if (empty($this->config)) {
            $this->resolveConfig();
            $this->lifeTime = $this->resolveTtl();
        }
        $cfg = $this->config;
        try {
            $this->handle = $this->createClient();
            if (!$this->handle) {
                return false;
            }
            $ok = $this->handle->connect($cfg['host'], $cfg['port'], $cfg['timeout']);
            if (!$ok) {
                error_log('[ThinkSessionRedis] connect failed: ' . $cfg['host'] . ':' . $cfg['port']);
                $this->handle = null;
                return false;
            }
            if ('' !== (string)$cfg['password'] || '' !== (string)$cfg['user']) {
                $auth = '' !== (string)$cfg['user']
                    ? array($cfg['user'], $cfg['password'])
                    : $cfg['password'];
                $this->handle->auth($auth);
            }
            if (!$this->handle->select($cfg['db'])) {
                error_log('[ThinkSessionRedis] select db failed: ' . $cfg['host'] . ':' . $cfg['port'] . ' db=' . $cfg['db']);
                $this->handle = null;
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[ThinkSessionRedis] connect failed: ' . $cfg['host'] . ':' . $cfg['port'] . ' - ' . $e->getMessage());
            $this->handle = null;
            return false;
        }
    }

    protected function resolveConfig() {
        $nested = C('SESSION_REDIS');
        if (!is_array($nested)) {
            $nested = array();
        }
        $get = function ($keys, $flatKey, $default) use ($nested) {
            foreach ((array)$keys as $k) {
                if (isset($nested[$k]) && '' !== $nested[$k] && null !== $nested[$k]) {
                    return $nested[$k];
                }
            }
            $flat = C($flatKey);
            if (null !== $flat && '' !== $flat) {
                return $flat;
            }
            return $default;
        };
        $this->config = array(
            'host'     => $get(array('host'), 'SESSION_REDIS_HOST', '127.0.0.1'),
            'port'     => (int)$get(array('port'), 'SESSION_REDIS_PORT', 6379),
            'password' => (string)$get(array('password', 'auth'), 'SESSION_REDIS_PASSWORD', C('SESSION_REDIS_AUTH', null, '')),
            'user'     => (string)$get(array('user', 'username'), 'SESSION_REDIS_USER', ''),
            'db'       => (int)$get(array('db', 'database', 'database_index'), 'SESSION_REDIS_DB', 0),
            'prefix'   => (string)$get(array('prefix'), 'SESSION_REDIS_PREFIX', 'sess:'),
            'timeout'  => (float)$get(array('timeout'), 'SESSION_REDIS_TIMEOUT', 2),
            'ttl'      => (int)$get(array('ttl', 'expire'), 'SESSION_REDIS_TTL', 0),
        );
        $this->prefix = $this->config['prefix'];
    }

    protected function resolveTtl() {
        if (!empty($this->config) && !empty($this->config['ttl'])) {
            $ttl = (int)$this->config['ttl'];
        } elseif (C('SESSION_EXPIRE')) {
            $ttl = (int)C('SESSION_EXPIRE');
        } else {
            $ttl = (int)ini_get('session.gc_maxlifetime');
        }
        return $ttl > 0 ? $ttl : 1440;
    }
}
