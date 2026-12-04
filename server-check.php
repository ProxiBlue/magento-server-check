<?php
/**
 * ProxiBlue server check: READ-ONLY inventory of a Magento 2 / Mage-OS / Adobe Commerce server, so a performance
 * review can compare the live server with the copy it measured. Source, and why it is safe to run:
 * https://github.com/ProxiBlue/magento-server-check
 *
 * Run from the Magento root, on each environment you want described (production, staging):
 *     php server-check.php > server-check.json
 * Adobe Commerce Cloud:  magento-cloud ssh -e production  then the same command in /app.
 *
 * What it does NOT do: change anything, call bin/magento, write files, contact anything but the shop's own
 * database, Redis and search server (to read their settings). The result is printed; nothing is sent anywhere.
 * Secrets are never output: passwords, keys, tokens, salts and credentials are replaced by "***".
 * Internal host names, user names and paths show only as "(set)". Integration settings are reported as
 * set / empty (+ sandbox|live hint and API host), never their values.
 */
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
ini_set('display_errors', 'stderr');

// ProxiBlue server check v1.0.1 (pb-perf server specs)
const SECRET_RX = '/pass|secret|token|(^|_)key$|api_?key|private|salt|crypt|credential|auth|signature|cert/i';
const INFRA_RX = '/^(host|server|username|user|dbname|path|socket|unix_socket|endpoint|url)$/i';  // internal infrastructure: shown only as "(set)" 
$root = getcwd();
$out = ['tool' => 'ProxiBlue server check 1.0.1', 'generated_utc' => gmdate('c'), 'notes' => []];

function sh(string $cmd): string { $r = @shell_exec($cmd . ' 2>/dev/null'); return trim((string)$r); }
function redact($v, string $k = '') {
    if (is_array($v)) { $o = []; foreach ($v as $kk => $vv) { $o[$kk] = redact($vv, (string)$kk); } return $o; }
    if ($k !== '' && preg_match(SECRET_RX, $k) && $v !== '' && $v !== null) { return '***'; }
    if ($k !== '' && preg_match(INFRA_RX, $k) && $v !== '' && $v !== null) { return '(set)'; }
    return $v;
}
function host_of($v): ?string { if (!is_string($v)) return null; $h = parse_url(trim($v), PHP_URL_HOST); return $h ?: null; }
function mb($bytes): ?float { return $bytes === null ? null : round($bytes / 1048576, 1); }

/* ---------------------------------------------------------------- platform */
$mem = @file_get_contents('/proc/meminfo') ?: '';
preg_match('/MemTotal:\s+(\d+)/', $mem, $mt);
$os = @parse_ini_file('/etc/os-release') ?: [];
$out['platform'] = [
    'os' => $os['PRETTY_NAME'] ?? php_uname('s') . ' ' . php_uname('r'),
    'kernel' => php_uname('r'), 'arch' => php_uname('m'),
    'cpu_cores' => (int)sh('nproc') ?: null,
    'cpu_model' => sh("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2") ?: null,
    'memory_mb' => isset($mt[1]) ? round($mt[1] / 1024) : null,
    'cgroup_cpu_limit' => sh('cat /sys/fs/cgroup/cpu.max') ?: null,
    'cgroup_memory_limit' => sh('cat /sys/fs/cgroup/memory.max') ?: null,
    'disk_app_free_mb' => mb(@disk_free_space($root)), 'disk_app_total_mb' => mb(@disk_total_space($root)),
    'adobe_cloud' => getenv('MAGENTO_CLOUD_ENVIRONMENT') !== false || getenv('PLATFORM_ENVIRONMENT') !== false,
    'cloud_environment' => getenv('MAGENTO_CLOUD_ENVIRONMENT') ?: getenv('PLATFORM_ENVIRONMENT') ?: null,
    'web_server' => sh('nginx -v 2>&1 | head -1') ?: sh('apache2 -v | head -1') ?: null,
];

/* ---------------------------------------------------------------- php */
$ini = [];
foreach (['memory_limit', 'max_execution_time', 'realpath_cache_size', 'realpath_cache_ttl', 'opcache.enable', 'opcache.enable_cli',
          'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.validate_timestamps',
          'opcache.revalidate_freq', 'opcache.jit', 'opcache.jit_buffer_size', 'opcache.preload', 'session.save_handler',
          'zend.assertions', 'pcre.jit', 'max_input_vars', 'post_max_size', 'upload_max_filesize', 'opcache.save_comments',
          'xdebug.mode', 'pcov.enabled'] as $k) { $ini[$k] = ini_get($k); }
$fpmBin = sh('ls /usr/sbin/php-fpm* 2>/dev/null | head -1');
$fpmIni = $fpmBin ? sh(escapeshellcmd($fpmBin) . " -i | grep -E '^(PHP Version|memory_limit|opcache\\.(enable|memory_consumption|max_accelerated_files|validate_timestamps|jit|save_comments|interned_strings_buffer)|realpath_cache_size|xdebug\\.mode|pcov\\.enabled) '") : '';
$pool = sh("cat /etc/php/*/fpm/pool.d/*.conf /usr/local/etc/php-fpm.d/*.conf 2>/dev/null | grep -E '^\\s*pm(\\.|\\s*=)' ");
$out['php'] = [
    'version' => PHP_VERSION, 'cli_ini' => $ini, 'fpm_ini' => $fpmIni ?: 'not readable from this shell',
    'fpm_pool' => $pool ?: 'not readable from this shell (Adobe Cloud: ask Adobe or check .magento.app.yaml / support)',
    'extensions' => array_values(array_map('strtolower', get_loaded_extensions())),
    'debug_extensions_loaded' => array_values(array_intersect(array_map('strtolower', get_loaded_extensions()), ['xdebug', 'pcov', 'xhprof', 'tideways', 'blackfire', 'spx'])),
];

/* ---------------------------------------------------------------- magento files */
$env = @include $root . '/app/etc/env.php';
$cfg = @include $root . '/app/etc/config.php';
if (!is_array($env)) { $out['notes'][] = 'app/etc/env.php not readable: run from the Magento root'; $env = []; }
$lock = json_decode((string)@file_get_contents($root . '/composer.lock'), true) ?: [];
$pk = [];
foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) { $pk[$p['name']] = $p['version']; }
$edition = null;
foreach (['magento/product-enterprise-edition', 'magento/product-community-edition', 'mage-os/product-community-edition'] as $e) { if (isset($pk[$e])) { $edition = $e; break; } }
$modules = $cfg['modules'] ?? [];
$coreVendors = '/^(magento|mage-os|laminas|symfony|monolog|psr|composer|guzzlehttp|colinmollenhour|phpunit|sebastian|doctrine|webonyx|elasticsearch|opensearch-project|league|ramsey|brick|pelago|tedivm|wikimedia|web-token|paragonie|phpseclib|ezyang|nikic|justinrainbow|php-amqplib|squizlabs|phpstan|friendsofphp)\//';
$third = [];
foreach ($pk as $n => $v) { if (!preg_match($coreVendors, $n)) { $third[$n] = $v; } }
ksort($third);
$appCode = is_dir("$root/app/code") ? array_values(array_diff(scandir("$root/app/code"), ['.', '..', 'Magento'])) : [];
$out['magento'] = [
    'edition' => $edition, 'version' => $edition ? $pk[$edition] : null,
    'mode' => $env['MAGE_MODE'] ?? 'default (not set)',
    'modules_enabled' => count(array_filter($modules)), 'modules_disabled' => count($modules) - count(array_filter($modules)),
    'app_code_vendors' => $appCode, 'third_party_packages' => $third,
    'cache_types_disabled' => array_keys(array_filter($env['cache_types'] ?? [], fn($x) => !$x)),
    'cache_backends' => redact($env['cache'] ?? []), 'session' => redact($env['session'] ?? []),
    'queue' => redact($env['queue'] ?? []), 'cron_consumers_runner' => $env['cron_consumers_runner'] ?? null,
    'checkout_async' => $env['checkout']['async'] ?? null, 'db_logger' => $env['db_logger'] ?? null,
    'lazy_object_loading_disabled' => $env['lazy_object_loading_disabled'] ?? null,
    'lock_provider' => redact($env['lock'] ?? []), 'http_cache_hosts' => isset($env['http_cache_hosts']) ? count($env['http_cache_hosts']) . ' host(s)' : null,
    'directories' => $env['directories'] ?? null,
    'cloud_files_present' => array_values(array_filter(['.magento.app.yaml', '.magento.env.yaml', '.magento/services.yaml', '.magento/routes.yaml'], fn($f) => file_exists("$root/$f"))),
];
foreach (['.magento/services.yaml', '.magento.app.yaml', '.magento.env.yaml'] as $f) {
    if (file_exists("$root/$f")) { $out['adobe_cloud_files'][$f] = preg_replace('/^(\s*[\w.-]*(pass|secret|token|key)[\w.-]*\s*:\s*).+$/mi', '$1***', (string)file_get_contents("$root/$f")); }
}

/* ---------------------------------------------------------------- database */
$dbc = $env['db']['connection']['default'] ?? null;
$rel = getenv('MAGENTO_CLOUD_RELATIONSHIPS') ? json_decode(base64_decode(getenv('MAGENTO_CLOUD_RELATIONSHIPS')), true) : null;
$out['services_from_cloud_relationships'] = $rel ? array_map(fn($l) => array_map(fn($x) => ['scheme' => $x['scheme'] ?? null, 'service' => $x['service'] ?? null, 'type' => $x['type'] ?? null], $l), $rel) : null;
$pdo = null;
if ($dbc) {
    try {
        $host = $dbc['host'] ?? 'localhost'; $port = null;
        if (str_contains($host, ':')) { [$host, $port] = explode(':', $host, 2); }
        $dsn = str_starts_with((string)$port, '/') ? "mysql:unix_socket=$port;dbname={$dbc['dbname']}" : "mysql:host=$host" . ($port ? ";port=$port" : '') . ";dbname={$dbc['dbname']}";
        $pdo = new PDO($dsn, $dbc['username'] ?? '', $dbc['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
    } catch (Throwable $e) { $out['notes'][] = 'database not reachable (' . get_class($e) . ' ' . $e->getCode() . ')'; }  // the message can name the DB user
}
$prefix = $dbc['table_prefix'] ?? ($env['db']['table_prefix'] ?? '');
$q = function (string $sql) use (&$pdo) { try { return $pdo ? $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) : []; } catch (Throwable $e) { return [['error' => $e->getMessage()]]; } };
$one = function (string $sql) use ($q) { $r = $q($sql); return $r ? array_values($r[0])[0] : null; };
if ($pdo) {
    $vars = [];
    foreach ($q("SHOW GLOBAL VARIABLES WHERE Variable_name IN ('version','version_comment','innodb_buffer_pool_size','innodb_buffer_pool_instances','innodb_log_file_size','innodb_flush_log_at_trx_commit','innodb_io_capacity','max_connections','thread_cache_size','table_open_cache','tmp_table_size','max_heap_table_size','sort_buffer_size','join_buffer_size','long_query_time','slow_query_log','query_cache_type','query_cache_size','optimizer_switch','sql_mode','character_set_server','collation_server','wait_timeout','max_allowed_packet','innodb_thread_concurrency','performance_schema','optimizer_use_condition_selectivity')") as $r) { $vars[$r['Variable_name']] = $r['Value']; }
    $t = fn($n) => "`{$prefix}{$n}`";
    $counts = [];
    foreach (['catalog_product_entity', 'catalog_category_entity', 'customer_entity', 'customer_group', 'store', 'store_website', 'sales_order', 'quote', 'url_rewrite', 'core_config_data', 'catalogrule', 'salesrule', 'cron_schedule', 'queue_message'] as $tb) {
        $counts[$tb] = $one("SELECT COUNT(*) FROM " . $t($tb));
    }
    $counts['configurables'] = $one("SELECT COUNT(*) FROM " . $t('catalog_product_entity') . " WHERE type_id='configurable'");
    $counts['quotes_active'] = $one("SELECT COUNT(*) FROM " . $t('quote') . " WHERE is_active=1");
    $mview = [];
    foreach ($q("SELECT view_id, mode, status, version_id FROM " . $t('mview_state')) as $r) {
        $cl = $prefix . $r['view_id'] . '_cl';
        $col = null;  // the changelog's entity column (entity_id on most views): distinct rows give the duplicate ratio (I02)
        foreach ($q("SHOW COLUMNS FROM `$cl`") as $c) { if (($c['Field'] ?? 'version_id') !== 'version_id') { $col = $c['Field']; break; } }
        $mview[$r['view_id']] = ['mode' => $r['mode'], 'status' => $r['status'], 'backlog' => $one("SELECT COUNT(*) FROM `$cl` WHERE version_id > " . (int)$r['version_id']),
            'distinct' => $col ? $one("SELECT COUNT(DISTINCT `$col`) FROM `$cl` WHERE version_id > " . (int)$r['version_id']) : null];
    }
    $sizes = $q("SELECT table_name AS t, ROUND((data_length+index_length)/1048576,1) AS mb, table_rows AS est_rows FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY (data_length+index_length) DESC LIMIT 25");
    $total = $one("SELECT ROUND(SUM(data_length+index_length)/1048576,1) FROM information_schema.tables WHERE table_schema=DATABASE()");
    $cron = $q("SELECT job_code, status, COUNT(*) n, MAX(executed_at) last_run FROM " . $t('cron_schedule') . " WHERE scheduled_at > NOW() - INTERVAL 1 DAY GROUP BY job_code, status ORDER BY n DESC LIMIT 60");
    $out['database'] = ['variables' => $vars, 'size_mb' => $total, 'largest_tables' => $sizes, 'counts' => $counts, 'indexers_mview' => $mview, 'cron_last_24h' => $cron];

    // Health read on production's own clock (a dump is judged against its dump date instead). Statuses: MysqlMq
    // QueueManagement 2 new, 3 in progress, 5 retry required.
    $pct = function (array $v, float $p) { if (!$v) return null; sort($v); return $v[(int)min(count($v) - 1, max(0, ceil($p * count($v)) - 1))]; };
    $durs = [];
    foreach ($q("SELECT job_code, TIMESTAMPDIFF(SECOND, executed_at, finished_at) s FROM " . $t('cron_schedule') . " WHERE status='success' AND finished_at IS NOT NULL AND executed_at IS NOT NULL AND executed_at > NOW() - INTERVAL 7 DAY ORDER BY schedule_id DESC LIMIT 50000") as $r) {
        if (isset($r['job_code'])) { $durs[$r['job_code']][] = (int)$r['s']; }
    }
    $cronStats = [];
    foreach ($durs as $job => $v) { $cronStats[$job] = ['n' => count($v), 'p50_s' => $pct($v, .5), 'p95_s' => $pct($v, .95), 'max_s' => max($v)]; }
    $out['database']['health'] = [
        'now' => $one("SELECT NOW()"),
        'indexer_state' => $q("SELECT indexer_id, status, updated FROM " . $t('indexer_state')),
        'cron_durations_7d' => $cronStats ?: new stdClass(),
        'cron_running_over_2h' => $q("SELECT job_code, executed_at FROM " . $t('cron_schedule') . " WHERE status='running' AND executed_at < NOW() - INTERVAL 2 HOUR ORDER BY executed_at LIMIT 50"),
        'queue_waiting_over_1h' => $q("SELECT q.name, s.status, COUNT(*) n, MIN(s.updated_at) oldest FROM " . $t('queue_message_status') . " s JOIN " . $t('queue') . " q ON q.id=s.queue_id WHERE s.status IN (2,3,5) AND s.updated_at < NOW() - INTERVAL 1 HOUR GROUP BY q.name, s.status ORDER BY n DESC LIMIT 40"),
        'sales_clean_quotes_last_success' => $one("SELECT MAX(executed_at) FROM " . $t('cron_schedule') . " WHERE job_code='sales_clean_quotes' AND status='success'"),
    ];

    /* ------------------------------------------------------------ config + integrations */
    $cfgRows = $q("SELECT scope, scope_id, path, value FROM " . $t('core_config_data'));
    $interesting = ['web/secure/base_url', 'web/unsecure/base_url', 'catalog/search/engine', 'catalog/search/opensearch_server_hostname', 'catalog/search/elasticsearch7_server_hostname',
        'system/full_page_cache/caching_application', 'system/full_page_cache/ttl', 'dev/js/enable_js_bundling', 'dev/js/merge_files', 'dev/css/merge_css_files', 'dev/js/minify_files',
        'dev/css/minify_files', 'dev/template/minify_html', 'dev/static/sign', 'catalog/frontend/flat_catalog_product', 'catalog/frontend/flat_catalog_category', 'persistent/options/enabled',
        'sales_email/general/async_sending', 'dev/grid/async_indexing', 'web/url/use_store', 'general/locale/code', 'currency/options/base', 'currency/options/allow', 'tax/calculation/based_on',
        'dev/debug/template_hints_storefront', 'dev/restrict/allow_ips', 'system/full_page_cache/varnish/grace_period', 'system/full_page_cache/fastly/fastly_advanced_configuration/soft_purge',
        'system/full_page_cache/fastly/fastly_advanced_configuration/stale_ttl', 'web/url/redirect_to_base', 'web/secure/base_static_url', 'web/unsecure/base_static_url',
        'web/secure/base_media_url', 'web/unsecure/base_media_url', 'design/theme/theme_id'];
    $plain = []; $integrations = [];
    foreach ($cfgRows as $r) {
        if (in_array($r['path'], $interesting, true)) {
            $plain[] = ['path' => $r['path'], 'scope' => $r['scope'], 'scope_id' => (int)$r['scope_id'], 'value' => preg_match(SECRET_RX, $r['path']) ? '***' : (str_contains($r['path'], 'hostname') ? '(set)' : $r['value'])];
        }
        $p = $r['path'];
        if (preg_match('#(url|endpoint|host|gateway|api|key|token|secret|password|account|merchant|sandbox|test_?mode|environment|mode|client_id|license|domain)#i', $p)
            && !preg_match('#^(web/|design/|catalog/seo|admin/|dev/|system/full_page|cms/|customer/address|general/|currency/|carriers/[a-z]+/(title|name|sort_order|showmethod)|crontab/|sitemap/|analytics/subscription)#', $p)) {
            $section = explode('/', $p)[0];
            $v = (string)$r['value'];
            $hint = null;
            if (preg_match('/sandbox|test|staging|dev\b|demo/i', $v) || preg_match('#(sandbox|test_?mode|debug)#i', $p) && $v === '1') { $hint = 'sandbox/test'; }
            elseif (preg_match('#(sandbox|test_?mode)#i', $p) && $v === '0') { $hint = 'live'; }
            $integrations[$section][] = ['path' => $p, 'scope' => $r['scope'] . ':' . $r['scope_id'], 'state' => $v === '' ? 'empty' : 'set',
                                         'host' => host_of($v), 'hint' => $hint];
        }
    }
    ksort($integrations);
    $out['config'] = $plain;
    $out['integrations_from_config'] = $integrations;
}

/* ---------------------------------------------------------------- redis / valkey */
function resp_info(string $host, int $port, ?string $pass, int $db = 0): ?string {
    $s = @fsockopen($host, $port, $en, $es, 3); if (!$s) return null; stream_set_timeout($s, 3);
    $send = function ($args) use ($s) { $c = '*' . count($args) . "\r\n"; foreach ($args as $a) { $c .= '$' . strlen($a) . "\r\n$a\r\n"; } fwrite($s, $c); };
    if ($pass) { $send(['AUTH', $pass]); fgets($s); }
    $send(['INFO']); $hdr = fgets($s); if (!$hdr || $hdr[0] !== '$') { fclose($s); return null; }
    $len = (int)substr($hdr, 1); $data = ''; while (strlen($data) < $len + 2 && !feof($s)) { $data .= fread($s, $len + 2 - strlen($data)); }
    fclose($s); return $data;
}
$redisTargets = [];
foreach (['cache_default' => $env['cache']['frontend']['default']['backend_options'] ?? null, 'page_cache' => $env['cache']['frontend']['page_cache']['backend_options'] ?? null,
          'session' => ($env['session']['save'] ?? '') === 'redis' ? ($env['session']['redis'] ?? null) : null] as $role => $o) {
    if (!$o) continue;
    $h = $o['server'] ?? $o['host'] ?? null; $p = (int)($o['port'] ?? 6379);
    if (!$h) continue;
    $info = resp_info($h, $p, $o['password'] ?? null);
    $pick = [];
    if ($info) { foreach (['redis_version', 'valkey_version', 'server_name', 'maxmemory_human', 'maxmemory_policy', 'used_memory_human', 'used_memory_peak_human', 'evicted_keys', 'connected_clients', 'role', 'io_threads_active'] as $k) { if (preg_match("/^$k:(.*)\$/m", $info, $m)) $pick[$k] = trim($m[1]); }
        preg_match_all('/^(db\d+):keys=(\d+)/m', $info, $mm, PREG_SET_ORDER); foreach ($mm as $x) { $pick['keyspace'][$x[1]] = (int)$x[2]; } }
    $redisTargets[$role] = ['database' => $o['database'] ?? $o['db'] ?? null, 'backend_hint' => $env['cache']['frontend'][$role === 'session' ? 'x' : ($role === 'page_cache' ? 'page_cache' : 'default')]['backend'] ?? null,
                            'same_server_as' => null, 'info' => $info ? $pick : 'not reachable from this shell'];
    $redisTargets[$role]['_server'] = "$h:$p";
}
$servers = [];
foreach ($redisTargets as $role => &$r) { $servers[$r['_server']][] = $role; }
unset($r);
foreach ($redisTargets as $role => &$r) { $r['shares_server_with'] = array_values(array_diff($servers[$r['_server']], [$role])); unset($r['_server'], $r['same_server_as']); }
unset($r);
$out['redis'] = $redisTargets;

/* ---------------------------------------------------------------- search */
$sh = null;
if ($pdo) { $sh = $one("SELECT value FROM " . "`{$prefix}core_config_data`" . " WHERE path IN ('catalog/search/opensearch_server_hostname','catalog/search/elasticsearch7_server_hostname','catalog/search/elasticsearch8_server_hostname') AND scope='default' LIMIT 1");
            $sp = $one("SELECT value FROM `{$prefix}core_config_data` WHERE path IN ('catalog/search/opensearch_server_port','catalog/search/elasticsearch7_server_port','catalog/search/elasticsearch8_server_port') AND scope='default' LIMIT 1") ?: '9200'; }
if ($sh && function_exists('curl_init')) {
    $get = function ($path) use ($sh, $sp) { $c = curl_init((str_starts_with($sh, 'http') ? $sh : "http://$sh") . ":$sp$path"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false]); $r = curl_exec($c); curl_close($c); return $r ? json_decode($r, true) : null; };
    $root_ = $get('/'); $health = $get('/_cluster/health'); $stats = $get('/_cluster/stats');
    $out['search'] = ['distribution' => $root_['version']['distribution'] ?? 'elasticsearch', 'version' => $root_['version']['number'] ?? null,
        'status' => $health['status'] ?? null, 'nodes' => $health['number_of_nodes'] ?? null, 'indices' => $stats['indices']['count'] ?? null,
        'docs' => $stats['indices']['docs']['count'] ?? null, 'store_mb' => isset($stats['indices']['store']['size_in_bytes']) ? mb($stats['indices']['store']['size_in_bytes']) : null,
        'heap_max_mb' => isset($stats['nodes']['jvm']['mem']['heap_max_in_bytes']) ? mb($stats['nodes']['jvm']['mem']['heap_max_in_bytes']) : null];
} else { $out['search'] = 'search host not configured in DB or not reachable from this shell'; }

/* ---------------------------------------------------------------- cdn / page cache */
$out['cdn'] = [
    'fastly_module' => $pk['fastly/magento2'] ?? null,
    'varnish_hosts_configured' => isset($env['http_cache_hosts']),
    'note' => 'Fastly service settings live in Adobe\'s Fastly account; export VCL snippets from Admin > Stores > Configuration > Advanced > System > Full Page Cache > Fastly Configuration.',
];

/* ---------------------------------------------------------------- outbound hosts referenced by custom/third-party code (hints for the service list) */
$hosts = [];
$inst = json_decode((string)@file_get_contents("$root/vendor/composer/installed.json"), true) ?: [];
$magentoPkgs = [];
foreach (($inst['packages'] ?? $inst) as $p) { if (isset($third[$p['name'] ?? '']) && str_starts_with((string)($p['type'] ?? ''), 'magento2-')) { $magentoPkgs[] = $p['name']; } }
$scan = array_merge(array_map(fn($v) => "$root/app/code/$v", $appCode), array_map(fn($n) => "$root/vendor/$n", $magentoPkgs));
foreach ($scan as $dir) {
    if (!is_dir($dir)) continue;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!preg_match('/\.(php|xml|js)$/', $f->getFilename()) || preg_match('#/(Test|tests?)/#', $f->getPathname()) || $f->getSize() > 400000) continue;
        if (preg_match_all('#https?://([a-z0-9.-]+\.[a-z]{2,})#i', (string)file_get_contents($f->getPathname()), $m)) {
            foreach ($m[1] as $h) {
                $h = strtolower($h);
                if (preg_match('/(magento\.com|adobe\.com|w3\.org|example\.(com|org)|schema\.org|github\.com|php\.net|apache\.org|opensource\.org|mozilla\.org|xmlsoap\.org|localhost)$/', $h)) continue;
                $owner = str_starts_with($f->getPathname(), "$root/vendor/") ? implode('/', array_slice(explode('/', substr($f->getPathname(), strlen("$root/vendor/"))), 0, 2)) : 'app/code/' . explode('/', substr($f->getPathname(), strlen("$root/app/code/")))[0];
                $hosts[$h][$owner] = true;
            }
        }
    }
}
ksort($hosts);
$out['outbound_hosts_in_code'] = array_map(fn($o) => array_keys($o), $hosts);

/* ---------------------------------------------------------------- crontab */
// Cron lines can carry credentials in their arguments: anything that looks like a secret is replaced by ***.
function redact_cron(string $line): string {
    $line = preg_replace('/((?:pass|secret|token|key|auth|pwd)[\w.-]*\s*[=:]\s*)("[^"]*"|\'[^\']*\'|\S+)/i', '$1***', $line);
    $line = preg_replace('#(://[^:/\s]+:)[^@\s]+@#', '$1***@', $line);          // user:password@ in URLs
    return preg_replace('/\b(?=[A-Za-z_+=-]*\d)(?=[0-9_+=-]*[A-Za-z])[A-Za-z0-9_+=-]{20,}\b/', '***', $line);  // long random-looking strings (letters and digits mixed)
}
$ct = sh('crontab -l');
$out['crontab'] = $ct !== '' ? implode("\n", array_map('redact_cron', explode("\n", $ct))) : 'not readable (Adobe Cloud: crons are defined in .magento.app.yaml)';

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
