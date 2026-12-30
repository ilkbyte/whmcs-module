<?php
/**
 * İlkbyte sunucu (provisioning) modülü.
 * Ürün ayarları: configoption1 paket, 2 imaj, 3 kullanıcı adı, 4 otomatik kart ödemesi,
 * 5 snapshot izni, 6 snapshot sınırı, 7 askıya alma yöntemi.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/Api.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/client.php';

use WHMCS\Database\Capsule;

function ilkbyte_MetaData()
{
    return ['DisplayName' => 'İlkbyte', 'APIVersion' => '1.1', 'RequiresServer' => true];
}

function ilkbyte_ConfigOptions()
{
    return [
        'Paket' => ['Type' => 'text', 'Size' => '10', 'Loader' => 'ilkbyte_LoadPackages', 'SimpleMode' => true],
        'İmaj' => ['Type' => 'text', 'Size' => '10', 'Loader' => 'ilkbyte_LoadImages', 'SimpleMode' => true,
            'Description' => 'Müşteri seçsin isterseniz "Image" adlı yapılandırılabilir seçenek ekleyin.'],
        'Kullanıcı adı' => ['Type' => 'text', 'Size' => '16', 'Default' => 'root', 'SimpleMode' => true],
        'Karttan otomatik ödeme' => ['Type' => 'yesno', 'Description' => 'Bakiye yetmezse İlkbyte kayıtlı kartınızdan çeksin'],
        'Snapshot izni' => ['Type' => 'yesno', 'Description' => 'Müşteri snapshot alıp geri dönebilsin', 'SimpleMode' => true],
        'Snapshot sınırı' => ['Type' => 'text', 'Size' => '3', 'Default' => '2', 'SimpleMode' => true],
        'Askıya alma' => ['Type' => 'dropdown', 'Options' => ['destroy' => 'Zorla kapat', 'shutdown' => 'Normal kapatma isteği'], 'Default' => 'destroy'],
    ];
}

function ilkbyte_api(array $params)
{
    return new IlkbyteApi(
        trim($params['serverusername']),
        trim(html_entity_decode($params['serverpassword'], ENT_QUOTES, 'UTF-8')),
        // Testler sahte ağ katmanı verir.
        isset($GLOBALS['ilkbyte_transport']) ? $GLOBALS['ilkbyte_transport'] : null
    );
}

function ilkbyte_LoadPackages(array $params)
{
    $config = ilkbyte_api($params)->get('/v2/server/create');
    $out = [];
    foreach ($config['package'] as $p) {
        $out[$p['code']] = $p['name'] . ' - ' . $p['features'] . ' (' . $p['price'] . ')';
    }
    return $out;
}

function ilkbyte_LoadImages(array $params)
{
    $config = ilkbyte_api($params)->get('/v2/server/create');
    $out = [];
    foreach ($config['operating_system'] as $os) {
        $out['os:' . $os['code']] = $os['name'] . ' ' . $os['version'];
    }
    foreach ($config['application'] as $app) {
        $out['app:' . $app['code']] = 'Uygulama: ' . $app['name'] . ' (' . $app['system'] . ')';
    }
    return $out;
}

/** Her WHMCS müşterisine ayrı özel ağ: aksi halde hepsi hesabın ilk ağında birbirini görür. */
function ilkbyte_network(IlkbyteApi $api, $userId)
{
    $name = 'whmcs-u' . (int) $userId;
    // Hiç ağ yokken data boş ya da null olabilir; hata durumunda get() zaten fırlatır.
    $list = $api->get('/v2/network/list') ?: [];
    foreach ($list as $network) {
        if ($network['name'] === $name) {
            return (int) $network['id'];
        }
    }
    $created = $api->get('/v2/network/create', ['name' => $name, 'description' => 'WHMCS müşteri #' . (int) $userId]);
    if (empty($created['id'])) {
        throw new IlkbyteException('Müşteri ağı oluşturulamadı.');
    }
    return (int) $created['id'];
}

function ilkbyte_CreateAccount(array $params)
{
    try {
        $api = ilkbyte_api($params);
        $serviceId = (int) $params['serviceid'];
        $row = IlkbyteStore::get($serviceId);
        $name = null;

        if ($row) {
            $mine = null;
            $cancelled = false;
            foreach ($api->pages('/v2/server/list/all', 'server_list') as $server) {
                if ($server['name'] !== $row->name) {
                    continue;
                }
                if (IlkbyteApi::isCancelled($server)) {
                    $cancelled = true;
                } else {
                    $mine = $server;
                }
            }
            if ($mine) {
                // Önceki deneme sunucuyu açmış (ya da zaten açık): ikincisini açma.
                localAPI('UpdateClientProduct', ['serviceid' => $serviceId, 'domain' => $row->name]
                    + (empty($mine['ipv4']) ? [] : ['dedicatedip' => $mine['ipv4']]));
                return 'success';
            }
            $name = $cancelled ? null : $row->name;
        }

        $image = $params['configoption2'];
        if (!empty($params['configoptions']['Image'])) {
            $image = $params['configoptions']['Image'];
        }
        if (!preg_match('/^(os|app):(\d+)$/', (string) $image, $m)) {
            return 'Ürün ayarında imaj seçilmemiş ya da geçersiz (os:ID veya app:ID).';
        }
        $package = (int) $params['configoption1'];
        if ($package < 1) {
            return 'Ürün ayarında paket seçilmemiş.';
        }

        $username = trim($params['configoption3']) ?: 'root';
        $password = html_entity_decode((string) $params['password'], ENT_QUOTES, 'UTF-8');
        if (strlen($password) < 8) {
            $password = 'Ib1-' . bin2hex(random_bytes(10));
        }

        $networkId = ilkbyte_network($api, $params['userid']);
        // 3-16 alfanümerik; rastgele ek, başka bir sunucuyla çakışmayı önler.
        $name = $name ?: substr('w' . $serviceId . 'x' . bin2hex(random_bytes(3)), 0, 16);
        // İstekten ÖNCE kaydet: yanıt kaybolursa tekrar denemede sunucuyu buluruz.
        IlkbyteStore::save($serviceId, $params['serverid'], $name);

        $data = $api->get('/v2/server/create/config', [
            'name' => $name,
            'network_id' => $networkId,
            'os_id' => $m[1] === 'os' ? (int) $m[2] : 0,
            'app_id' => $m[1] === 'app' ? (int) $m[2] : 0,
            'package_id' => $package,
            'username' => $username,
            'password' => base64_encode($password),
            'use_public_ip' => 'true',
            'auto_payment' => $params['configoption4'] === 'on' ? 'true' : 'false',
        ]);

        $update = ['serviceid' => $serviceId, 'domain' => $name, 'serviceusername' => $username, 'servicepassword' => $password];
        if (!empty($data['server_info']['ipv4'])) {
            $update['dedicatedip'] = $data['server_info']['ipv4'];
        }
        localAPI('UpdateClientProduct', $update);
        return 'success';
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

/** Eşlenmiş sunucu adıyla bir işlem çalıştırır, WHMCS'in beklediği metni döner. */
function ilkbyte_with_server(array $params, callable $fn)
{
    try {
        $row = IlkbyteStore::get($params['serviceid']);
        if (!$row) {
            return 'Bu hizmete bağlı İlkbyte sunucusu yok.';
        }
        $fn(ilkbyte_api($params), $row->name);
        return 'success';
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

/** Komut hata verse de sunucu zaten istenen durumdaysa başarılı say. */
function ilkbyte_ensure_power(array $params, $set, $wantRunning)
{
    return ilkbyte_with_server($params, function (IlkbyteApi $api, $name) use ($set, $wantRunning) {
        try {
            $api->power($name, $set);
        } catch (IlkbyteException $e) {
            $show = $api->server($name, 'show');
            if (empty($show['status']) || ($show['status'] === 'running') !== $wantRunning) {
                throw $e;
            }
        }
    });
}

function ilkbyte_SuspendAccount(array $params)
{
    return ilkbyte_ensure_power($params, $params['configoption7'] === 'shutdown' ? 'shutdown' : 'destroy', false);
}

function ilkbyte_UnsuspendAccount(array $params)
{
    return ilkbyte_ensure_power($params, 'start', true);
}

function ilkbyte_TerminateAccount(array $params)
{
    return ilkbyte_with_server($params, function (IlkbyteApi $api, $name) use ($params) {
        $matches = array_filter($api->pages('/v2/server/list/all', 'server_list'), function ($s) use ($name) {
            return $s['name'] === $name;
        });
        // Listede hiç yoksa silinmiş sayma: faturalanmaya devam eden bir sunucu unutulabilir.
        if (!$matches) {
            throw new IlkbyteException("\"$name\" İlkbyte listesinde yok. Panelden kontrol edin; silinmişse hizmetteki sunucu adı alanını boşaltın.");
        }
        foreach ($matches as $s) {
            if (!IlkbyteApi::isCancelled($s)) {
                $api->delete($name);
                break;
            }
        }
        IlkbyteStore::delete($params['serviceid']);
    });
}

function ilkbyte_ChangePackage(array $params)
{
    return 'İlkbyte API paket değişikliğini desteklemiyor; sunucu değişmedi.';
}

function ilkbyte_TestConnection(array $params)
{
    try {
        ilkbyte_api($params)->get('/account');
        return ['success' => true, 'error' => ''];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function ilkbyte_AdminCustomButtonArray()
{
    return ['Başlat' => 'start', 'Kapat' => 'shutdown', 'Yeniden başlat' => 'reboot', 'Fişi çek' => 'destroy'];
}

function ilkbyte_power_button(array $params, $set)
{
    return ilkbyte_with_server($params, function (IlkbyteApi $api, $name) use ($set) {
        $api->power($name, $set);
    });
}

function ilkbyte_start(array $params)
{
    return ilkbyte_power_button($params, 'start');
}

function ilkbyte_shutdown(array $params)
{
    return ilkbyte_power_button($params, 'shutdown');
}

function ilkbyte_reboot(array $params)
{
    return ilkbyte_power_button($params, 'reboot');
}

function ilkbyte_destroy(array $params)
{
    return ilkbyte_power_button($params, 'destroy');
}

/** Yönetici mevcut bir İlkbyte sunucusunu hizmete elle bağlayabilir. */
function ilkbyte_AdminServicesTabFields(array $params)
{
    $row = IlkbyteStore::get($params['serviceid']);
    $value = htmlspecialchars($row ? $row->name : '', ENT_QUOTES, 'UTF-8');
    return ['İlkbyte sunucu adı' => '<input type="text" name="ilkbyte_server_name" class="form-control input-300" value="' . $value . '">'];
}

function ilkbyte_AdminServicesTabFieldsSave(array $params)
{
    if (!isset($_POST['ilkbyte_server_name'])) {
        return;
    }
    $name = ilkbyte_input($_POST, 'ilkbyte_server_name');
    $serviceId = (int) $params['serviceid'];
    $row = IlkbyteStore::get($serviceId);
    if ($name === ($row ? $row->name : '')) {
        return;
    }
    if ($name === '') {
        IlkbyteStore::delete($serviceId);
        return;
    }
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) || !ilkbyte_api($params)->findServer($name)) {
            throw new IlkbyteException('sunucu İlkbyte hesabında bulunamadı');
        }
        if (IlkbyteStore::byName($params['serverid'], $name)) {
            throw new IlkbyteException('sunucu başka bir hizmete bağlı');
        }
        IlkbyteStore::save($serviceId, $params['serverid'], $name);
        localAPI('UpdateClientProduct', ['serviceid' => $serviceId, 'domain' => $name]);
    } catch (Exception $e) {
        logActivity("İlkbyte: hizmet #$serviceId için \"$name\" bağlanamadı: " . $e->getMessage());
    }
}

/** Günlük cron: trafik kullanımını (MB) ve eksik IP adreslerini işler. */
function ilkbyte_UsageUpdate(array $params)
{
    try {
        $rows = IlkbyteStore::forServer($params['serverid']);
        if (!count($rows)) {
            return 'success';
        }
        $servers = [];
        foreach (ilkbyte_api($params)->pages('/v2/server/list/all', 'server_list') as $s) {
            if (!IlkbyteApi::isCancelled($s)) {
                $servers[$s['name']] = $s;
            }
        }
        foreach ($rows as $row) {
            if (!isset($servers[$row->name])) {
                continue;
            }
            $s = $servers[$row->name];
            $update = [
                'bwusage' => round($s['bandwidth_usage'] / 1048576),
                'bwlimit' => round($s['bandwidth_limit'] / 1048576),
                'lastupdate' => date('Y-m-d H:i:s'),
            ];
            if (!empty($s['ipv4'])) {
                $update['dedicatedip'] = $s['ipv4'];
            }
            Capsule::table('tblhosting')->where('id', $row->serviceid)->update($update);
        }
        return 'success';
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

function ilkbyte_ClientArea(array $params)
{
    $serviceId = (int) $params['serviceid'];
    $vars = ['state' => 'ok', 'serviceid' => $serviceId, 'flash' => null, 'error' => null];
    $view = function (array $vars) {
        return ['tabOverviewModuleOutputTemplate' => 'templates/overview.tpl', 'templateVariables' => $vars];
    };

    $row = IlkbyteStore::get($serviceId);
    // Askıdaki/iptal edilmiş hizmette ne bilgi ne işlem.
    if (Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus') !== 'Active') {
        return $view(['state' => 'inactive'] + $vars);
    }
    if (!$row) {
        return $view(['state' => 'pending'] + $vars);
    }

    try {
        $api = ilkbyte_api($params);

        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ilk_action'])) {
            $flash = ilkbyte_client_post($api, $row->name, $params, $_POST);
            $_SESSION['ilkbyte_flash'][$serviceId] = $flash;
            // Sayfa yenilenince komut tekrar gitmesin.
            if (!headers_sent()) {
                header('Location: clientarea.php?action=productdetails&id=' . $serviceId);
                exit;
            }
        }
        if (isset($_SESSION['ilkbyte_flash'][$serviceId])) {
            $vars['flash'] = $_SESSION['ilkbyte_flash'][$serviceId];
            unset($_SESSION['ilkbyte_flash'][$serviceId]);
        }

        $show = $api->server($row->name, 'show');
        $ips = $api->server($row->name, 'ip/list');
        $limit = (float) (isset($show['bandwidth_limit']) ? $show['bandwidth_limit'] : 0);
        $used = (float) (isset($show['bandwidth_usage']) ? $show['bandwidth_usage'] : 0);

        $vars += [
            'name' => $row->name,
            'status' => isset($show['status']) ? $show['status'] : '',
            'ips' => array_merge(isset($ips['ipv4']) ? $ips['ipv4'] : [], isset($ips['ipv6']) ? $ips['ipv6'] : []),
            'private_ip' => isset($ips['private_ip']) ? $ips['private_ip'] : '',
            'used_gb' => number_format($used / 1073741824, 2),
            'limit_gb' => number_format($limit / 1073741824, 0),
            'percent' => $limit > 0 ? min(100, (int) round($used / $limit * 100)) : 0,
            'snapshots_enabled' => $params['configoption5'] === 'on',
            'snapshots' => [],
            'csrf' => ilkbyte_csrf(),
        ];
        if ($vars['snapshots_enabled']) {
            try {
                $vars['snapshots'] = ilkbyte_snapshots($api, $row->name);
            } catch (IlkbyteException $e) {
                $vars['error'] = 'Snapshot listesi şu anda alınamıyor.';
            }
        }
        return $view($vars);
    } catch (Exception $e) {
        // Ayrıntı modül logunda; bayi hataları (ör. bakiye) müşteriye gösterilmez.
        return $view(['state' => 'error'] + $vars);
    }
}

/** CSRF ve hız kontrolü; müşteriye gösterilecek sonucu döner. */
function ilkbyte_client_post(IlkbyteApi $api, $name, array $params, array $post)
{
    $serviceId = (int) $params['serviceid'];
    if (!ilkbyte_csrf_ok($post)) {
        return ['ok' => false, 'text' => 'Oturum doğrulanamadı, tekrar deneyin.'];
    }
    // Tüm müşteriler aynı API limitini paylaşıyor.
    $last = isset($_SESSION['ilkbyte_last'][$serviceId]) ? $_SESSION['ilkbyte_last'][$serviceId] : 0;
    if (time() - $last < 3) {
        return ['ok' => false, 'text' => 'Çok hızlı işlem yapıyorsunuz, birkaç saniye bekleyin.'];
    }
    $_SESSION['ilkbyte_last'][$serviceId] = time();

    try {
        $text = ilkbyte_client_action($api, $name, $params, $post);
        logActivity("İlkbyte müşteri işlemi: hizmet #$serviceId, " . ilkbyte_input($post, 'ilk_action'));
        return ['ok' => true, 'text' => $text];
    } catch (InvalidArgumentException $e) {
        return ['ok' => false, 'text' => $e->getMessage()];
    } catch (IlkbyteException $e) {
        logActivity("İlkbyte müşteri işlemi başarısız: hizmet #$serviceId: " . $e->getMessage());
        return ['ok' => false, 'text' => 'İşlem şu anda yapılamadı. Sorun sürerse destek talebi açın.'];
    }
}
