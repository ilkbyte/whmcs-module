<?php
/**
 * php tests/run.php
 * Sahte WHMCS + apidocs.ilkbyte.com 2.0'a göre yazılmış sahte API. Gerçek sisteme istek gitmez.
 */

namespace WHMCS\Database {
    class Capsule
    {
        public static $db = [];

        public static function table($t)
        {
            return new Query($t);
        }

        public static function schema()
        {
            return new Schema();
        }
    }

    class Schema
    {
        public function hasTable($t)
        {
            return isset(Capsule::$db[$t]);
        }

        public function create($t, $fn)
        {
            Capsule::$db[$t] = [];
        }
    }

    class Query
    {
        private $t;
        private $w = [];

        public function __construct($t)
        {
            $this->t = $t;
        }

        public function where($k, $v)
        {
            $this->w[$k] = $v;
            return $this;
        }

        private function keys()
        {
            $keys = [];
            foreach (isset(Capsule::$db[$this->t]) ? Capsule::$db[$this->t] : [] as $i => $row) {
                foreach ($this->w as $k => $v) {
                    if ($row[$k] != $v) {
                        continue 2;
                    }
                }
                $keys[] = $i;
            }
            return $keys;
        }

        public function get()
        {
            return array_map(function ($i) {
                return (object) Capsule::$db[$this->t][$i];
            }, $this->keys());
        }

        public function first()
        {
            $rows = $this->get();
            return $rows ? $rows[0] : null;
        }

        public function value($col)
        {
            $row = $this->first();
            return $row ? $row->$col : null;
        }

        public function insert(array $row)
        {
            Capsule::$db[$this->t][] = $row;
        }

        public function update(array $data)
        {
            foreach ($this->keys() as $i) {
                Capsule::$db[$this->t][$i] = $data + Capsule::$db[$this->t][$i];
            }
        }

        public function delete()
        {
            foreach ($this->keys() as $i) {
                unset(Capsule::$db[$this->t][$i]);
            }
        }
    }
}

namespace {
    use WHMCS\Database\Capsule;

    define('WHMCS', true);
    error_reporting(E_ALL);
    set_error_handler(function ($no, $msg, $file, $line) {
        throw new ErrorException($msg, 0, $no, $file, $line);
    });

    $GLOBALS['logs'] = [];
    $GLOBALS['updates'] = [];
    function logActivity($m)
    {
        $GLOBALS['logs'][] = $m;
    }
    function logModuleCall($module, $action, $request, $response, $processed = '', $replace = [])
    {
        // WHMCS'in replaceVars davranışı.
        $GLOBALS['logs'][] = str_replace($replace, '***', $action . ' ' . json_encode($request) . ' ' . $response);
    }
    function localAPI($cmd, $data)
    {
        if ($cmd === 'DecryptPassword') {
            return ['result' => 'success', 'password' => $data['password2']];
        }
        $GLOBALS['updates'][] = $data;
        return ['result' => 'success'];
    }

    require __DIR__ . '/../modules/servers/ilkbyte/ilkbyte.php';
    require __DIR__ . '/../modules/addons/ilkbyte_addon/ilkbyte_addon.php';

    class Fake
    {
        public $calls = [];
        public $servers = [];
        public $networks = [];
        public $fail = [];      // yol parçası => hata metni
        public $timeoutCreate = false;
        public $rateLimit = 0;

        public function __invoke($url)
        {
            $path = parse_url($url, PHP_URL_PATH);
            parse_str(parse_url($url, PHP_URL_QUERY), $q);
            check($q['access'] === 'AKEY' && $q['secret'] === 'SKEY', 'kimlik bilgisi gönderilmeli');
            unset($q['access'], $q['secret']);
            $this->calls[] = [$path, $q];

            if ($this->rateLimit > 0) {
                $this->rateLimit--;
                return ['code' => 429, 'body' => '', 'retryAfter' => 1, 'error' => ''];
            }
            foreach ($this->fail as $part => $msg) {
                if (strpos($path, $part) !== false) {
                    return $this->reply(null, false, $msg);
                }
            }
            if ($path === '/v2/server/list/all' || $path === '/v2/server/list') {
                // Sayfalamayı sınamak için sayfa başına 2 sunucu.
                $pages = array_chunk($this->servers, 2) ?: [[]];
                return $this->reply(['pagination' => ['total_page' => count($pages)], 'server_list' => $pages[$q['p'] - 1]]);
            }
            if ($path === '/v2/network/list') {
                return $this->reply($this->networks);
            }
            if ($path === '/v2/network/create') {
                $n = ['id' => 40 + count($this->networks), 'name' => $q['name']];
                $this->networks[] = $n;
                return $this->reply($n);
            }
            if ($path === '/v2/server/create/config') {
                $this->servers[] = server($q['name']);
                if ($this->timeoutCreate) {
                    return ['code' => 0, 'body' => '', 'retryAfter' => 1, 'error' => 'timed out'];
                }
                return $this->reply(['server_info' => ['name' => $q['name'], 'ipv4' => '10.1.1.1'], 'password' => 'PLAINPW']);
            }
            if (preg_match('#^/v2/server/manage/([^/]+)/(.+)$#', $path, $m)) {
                if ($m[2] === 'show') {
                    return $this->reply(['status' => 'running', 'bandwidth_limit' => 1073741824000, 'bandwidth_usage' => 1073741824]);
                }
                if ($m[2] === 'ip/list') {
                    return $this->reply(['ipv4' => [['address' => '10.1.1.1', 'rdns' => 'old.example.com']], 'ipv6' => [], 'private_ip' => '10.0.0.5']);
                }
                if ($m[2] === 'snapshot') {
                    return $this->reply(['snapshots' => [['name' => 'first', 'date' => '2026-01-01']]]);
                }
                if ($m[2] === 'delete') {
                    foreach ($this->servers as &$s) {
                        if ($s['name'] === $m[1]) {
                            $s['service'] = 'cancel';
                        }
                    }
                }
                return $this->reply(null);
            }
            if ($path === '/account') {
                return $this->reply(['name' => '<b>Firma</b>', 'balance' => 10]);
            }
            if ($path === '/domain/list') {
                return $this->reply(['pagination' => ['total_page' => 1], 'domain_list' => [['domain' => 'test.com']]]);
            }
            if (substr($path, -5) === '/show') {
                return $this->reply(['Records' => [['Id' => 1, 'Name' => 'www', 'Type' => 'A', 'Ttl' => 10800, 'Prio' => 0, 'Content' => '"><script>']]]);
            }
            return $this->reply('');
        }

        private function reply($data, $ok = true, $error = null)
        {
            return ['code' => 200, 'retryAfter' => 1, 'error' => '', 'body' => json_encode(['status' => $ok, 'message' => '', 'error' => $error, 'data' => $data])];
        }

        public function called($part)
        {
            return array_values(array_filter($this->calls, function ($c) use ($part) {
                return strpos($c[0], $part) !== false;
            }));
        }
    }

    function server($name, $service = 'active')
    {
        return ['name' => $name, 'ipv4' => '10.1.1.1', 'service' => $service, 'status' => 'active', 'bandwidth_limit' => 2097152000, 'bandwidth_usage' => 1048576];
    }

    function check($cond, $what)
    {
        if (!$cond) {
            throw new Exception('BAŞARISIZ: ' . $what);
        }
        $GLOBALS['checks'] = (isset($GLOBALS['checks']) ? $GLOBALS['checks'] : 0) + 1;
    }

    function fresh()
    {
        Capsule::$db = ['tblhosting' => [
            ['id' => 1, 'userid' => 7, 'domainstatus' => 'Active', 'dedicatedip' => ''],
            ['id' => 2, 'userid' => 8, 'domainstatus' => 'Active', 'dedicatedip' => ''],
        ], 'tblservers' => [['id' => 3, 'type' => 'ilkbyte', 'disabled' => 0, 'username' => 'AKEY', 'password' => 'SKEY']]];
        $GLOBALS['updates'] = $GLOBALS['logs'] = [];
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        return $GLOBALS['ilkbyte_transport'] = new Fake();
    }

    function params(array $over = [])
    {
        return $over + [
            'serviceid' => 1, 'userid' => 7, 'serverid' => 3, 'serverusername' => 'AKEY', 'serverpassword' => 'SKEY',
            'password' => 'Pa&amp;ss word1', 'configoption1' => '5', 'configoption2' => 'os:1', 'configoption3' => 'root',
            'configoption4' => '', 'configoption5' => 'on', 'configoption6' => '2', 'configoption7' => 'destroy', 'configoptions' => [],
        ];
    }

    /** CSRF'li ve hız sınırı sıfırlanmış müşteri isteği. */
    function client(array $post, array $p = [])
    {
        $_SESSION['ilkbyte_last'] = [];
        $p = params($p);
        return ilkbyte_client_post(ilkbyte_api($p), IlkbyteStore::get($p['serviceid'])->name, $p, $post + ['ilk_csrf' => ilkbyte_csrf()]);
    }

    echo "testler\n"; // headers_sent() true olsun: ClientArea yönlendirip exit etmesin.

    // --- Kurulum ---
    $f = fresh();
    check(ilkbyte_CreateAccount(params()) === 'success', 'kurulum');
    $create = $f->called('/create/config')[0][1];
    check(preg_match('/^[A-Za-z0-9]{3,16}$/', $create['name']) === 1, 'ad 3-16 alfanümerik');
    check(base64_decode($create['password']) === 'Pa&ss word1', 'parola decode + base64');
    check($create['os_id'] === '1' && $create['app_id'] === '0' && $create['network_id'] === '40', 'imaj ve ağ');
    check($f->networks[0]['name'] === 'whmcs-u7', 'müşteri ağı');
    check(IlkbyteStore::get(1)->name === $create['name'], 'eşleme');
    check(strpos(implode("\n", $GLOBALS['logs']), 'SKEY') === false, 'secret loglanmamalı');
    check(strpos(implode("\n", $GLOBALS['logs']), $create['password']) === false && strpos(implode("\n", $GLOBALS['logs']), 'PLAINPW') === false, 'parola loglanmamalı');

    check(ilkbyte_CreateAccount(params()) === 'success' && count($f->called('/create/config')) === 1, 'tekrar çağrı ikinci sunucu açmaz');
    check(ilkbyte_CreateAccount(params(['serviceid' => 2, 'userid' => 7, 'configoptions' => ['Image' => 'app:2']])) === 'success', 'ikinci hizmet');
    check(count($f->networks) === 1 && $f->called('/create/config')[1][1]['app_id'] === '2', 'aynı müşteri aynı ağ, seçilen imaj');

    $f = fresh();
    $f->timeoutCreate = true;
    check(ilkbyte_CreateAccount(params()) !== 'success', 'zaman aşımı hata döner');
    $f->timeoutCreate = false;
    $f->servers = array_merge([server('a1'), server('a2')], $f->servers); // bizimki 2. sayfada
    check(ilkbyte_CreateAccount(params()) === 'success' && count($f->called('/create/config')) === 1, 'zaman aşımı sonrası sunucu sahiplenilir');

    $f = fresh();
    $f->fail = ['/network/create' => 'limit'];
    check(ilkbyte_CreateAccount(params()) !== 'success' && !$f->called('/create/config'), 'ağ açılamazsa kurulum yok');
    $f = fresh();
    $f->fail = ['/server/list/all' => 'x'];
    IlkbyteStore::save(1, 3, 'w1abc');
    check(ilkbyte_CreateAccount(params()) !== 'success' && !$f->called('/create/config'), 'liste alınamazsa kurulum yok');
    $f = fresh();
    check(ilkbyte_CreateAccount(params(['configoption2' => 'x'])) !== 'success' && !$f->calls, 'geçersiz imaj');

    // --- Askı / iptal ---
    $f = fresh();
    IlkbyteStore::save(1, 3, 'srv1');
    $f->servers = [server('srv1')];
    check(ilkbyte_SuspendAccount(params()) === 'success' && $f->called('/power')[0][1]['set'] === 'destroy', 'askı');
    $f->fail = ['/power' => 'already'];
    check(ilkbyte_UnsuspendAccount(params()) === 'success', 'zaten çalışıyorsa açma başarılı');
    check(ilkbyte_SuspendAccount(params()) !== 'success', 'hâlâ çalışıyorsa askı başarısız');
    $f->fail = [];
    check(ilkbyte_TerminateAccount(params()) === 'success', 'silme');
    check($f->called('/delete')[0][1]['text'] === 'Silme işlemi yapacağım srv1 isimli sunucunun silinmesinden kaynaklı tüm sorumluluk şahsıma aittir.', 'onay metni');
    check(IlkbyteStore::get(1) === null && ilkbyte_TerminateAccount(params()) !== 'success', 'eşleme silindi');
    IlkbyteStore::save(1, 3, 'kayip');
    check(ilkbyte_TerminateAccount(params()) !== 'success' && IlkbyteStore::get(1) !== null, 'listede olmayan sunucu sessizce unutulmaz');
    check(ilkbyte_ChangePackage(params()) !== 'success', 'paket değişikliği reddedilir');

    // --- Yönetici bağlama ---
    $f = fresh();
    $f->servers = [server('eski-sunucu')];
    $_POST = ['ilkbyte_server_name' => 'eski-sunucu'];
    ilkbyte_AdminServicesTabFieldsSave(params());
    check(IlkbyteStore::get(1)->name === 'eski-sunucu', 'elle bağlama');
    ilkbyte_AdminServicesTabFieldsSave(params(['serviceid' => 2]));
    check(IlkbyteStore::get(2) === null, 'aynı sunucu iki hizmete bağlanamaz');

    // --- Kullanım ve yükleyiciler ---
    check(ilkbyte_UsageUpdate(params()) === 'success' && Capsule::$db['tblhosting'][0]['bwlimit'] == 2000 && Capsule::$db['tblhosting'][0]['dedicatedip'] === '10.1.1.1', 'trafik MB');

    // --- Müşteri işlemleri ---
    $f = fresh();
    IlkbyteStore::save(1, 3, 'srv1');
    check(client(['ilk_action' => 'power', 'set' => 'reboot', 'server' => 'baskasi'])['ok'], 'güç');
    check($f->called('/power')[0][0] === '/v2/server/manage/srv1/power', 'istekteki sunucu adı yok sayılır');
    check(!client(['ilk_action' => 'power', 'set' => 'delete'])['ok'], 'geçersiz güç');
    check(!client(['ilk_action' => 'delete'])['ok'] && !$f->called('/delete'), 'müşteri silemez');
    check(!ilkbyte_client_post(ilkbyte_api(params()), 'srv1', params(), ['ilk_action' => 'power', 'set' => 'start', 'ilk_csrf' => 'x'])['ok'], 'CSRF');
    $_SESSION['ilkbyte_last'] = [1 => time()];
    check(!ilkbyte_client_post(ilkbyte_api(params()), 'srv1', params(), ['ilk_action' => 'power', 'set' => 'start', 'ilk_csrf' => ilkbyte_csrf()])['ok'], 'hız sınırı');

    check(!client(['ilk_action' => 'rdns', 'ip' => '9.9.9.9', 'rdns' => 'a.example.com'])['ok'] && !$f->called('/ip/rdns'), 'yabancı IP');
    check(!client(['ilk_action' => 'rdns', 'ip' => '10.1.1.1', 'rdns' => 'bad host'])['ok'], 'geçersiz rdns');
    check(client(['ilk_action' => 'rdns', 'ip' => '10.1.1.1', 'rdns' => 'new.example.com'])['ok'], 'rdns güncelle');
    check($f->called('/ip/rdns')[0][1] === ['ip' => '10.1.1.1', 'rdns' => 'old.example.com', 'new_rdns' => 'new.example.com', 'opt' => 'update'], 'rdns parametreleri');

    check(client(['ilk_action' => 'snapshot_create', 'snapshot' => 'yeni1'])['ok'], 'snapshot al');
    check(!client(['ilk_action' => 'snapshot_create', 'snapshot' => 'yeni2'], ['configoption6' => '1'])['ok'], 'snapshot sınırı');
    check(!client(['ilk_action' => 'snapshot_create', 'snapshot' => 'a'], ['configoption5' => ''])['ok'], 'snapshot kapalı');
    check(!client(['ilk_action' => 'snapshot_revert', 'snapshot' => 'first'])['ok'] && !$f->called('/revert'), 'onaysız geri dönüş yok');
    check(client(['ilk_action' => 'snapshot_revert', 'snapshot' => 'first', 'confirm' => '1'])['ok'], 'geri dönüş');
    check(!client(['ilk_action' => 'snapshot_delete', 'snapshot' => 'yok'])['ok'], 'olmayan snapshot');

    check(!client(['ilk_action' => 'rescue', 'password' => 'kisa', 'repassword' => 'kisa'])['ok'], 'kısa parola');
    check(client(['ilk_action' => 'rescue_password', 'password' => 'Uzun&amp;parola', 'repassword' => 'Uzun&amp;parola'])['ok'], 'root parolası');
    check($f->called('/rescue')[0][1]['password'] === 'Uzun&parola' && end($GLOBALS['updates'])['servicepassword'] === 'Uzun&parola', 'parola decode ve kayıt');
    check(strpos(implode("\n", $GLOBALS['logs']), 'Uzun&parola') === false, 'rescue parolası loglanmamalı');
    $f->fail = ['/power' => 'Bakiyeniz yetersiz'];
    $r = client(['ilk_action' => 'power', 'set' => 'start']);
    check(!$r['ok'] && strpos($r['text'], 'Bakiye') === false, 'bayi hatası müşteriye gösterilmez');

    // --- ClientArea ---
    $f = fresh();
    check(ilkbyte_ClientArea(params())['templateVariables']['state'] === 'pending', 'sunucu yok');
    IlkbyteStore::save(1, 3, 'srv1');
    $view = ilkbyte_ClientArea(params())['templateVariables'];
    check($view['state'] === 'ok' && $view['limit_gb'] === '1,000' && count($view['snapshots']) === 1, 'görünüm');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['ilk_action' => 'power', 'set' => 'start', 'ilk_csrf' => ilkbyte_csrf()];
    check(ilkbyte_ClientArea(params())['templateVariables']['flash']['ok'], 'POST işlenir');
    Capsule::$db['tblhosting'][0]['domainstatus'] = 'Suspended';
    $before = count($f->calls);
    check(ilkbyte_ClientArea(params())['templateVariables']['state'] === 'inactive' && count($f->calls) === $before, 'askıda işlem yok');

    // --- API ---
    $f = fresh();
    $f->rateLimit = 1;
    ilkbyte_api(params())->get('/account');
    check(count($f->calls) === 2, '429 sonrası tekrar');

    // --- Yönetici eklentisi ---
    $f = fresh();
    $f->servers = [server('srv1')];
    foreach (['account' => '&lt;b&gt;Firma', 'servers' => 'srv1', 'dns' => 'test.com'] as $tab => $expect) {
        $_GET = ['tab' => $tab];
        ob_start();
        ilkbyte_addon_output(['modulelink' => 'addonmodules.php?module=ilkbyte_addon']);
        check(strpos(ob_get_clean(), $expect) !== false, "eklenti $tab");
    }
    $_GET = ['tab' => 'dns', 'domain' => 'test.com'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['ilk_action' => 'record_add', 'domain' => 'test.com', 'record_name' => '@', 'record_type' => 'TXT', 'record_content' => 'v=spf1 -all', 'ilk_csrf' => ilkbyte_csrf()];
    ob_start();
    ilkbyte_addon_output(['modulelink' => 'x']);
    $html = ob_get_clean();
    check($f->called('/add')[0][1]['record_content'] === '"v=spf1 -all"', 'TXT tırnak');
    check(strpos($html, '"><script>') === false, 'DNS içeriği escape');
    $_POST['ilk_csrf'] = 'x';
    ob_start();
    ilkbyte_addon_output(['modulelink' => 'x']);
    ob_end_clean();
    check(count($f->called('/add')) === 1, 'eklenti CSRF');

    echo 'TAMAM: ' . $GLOBALS['checks'] . " kontrol\n";
}
