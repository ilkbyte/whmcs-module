<?php
/** Yönetici eklentisi: hesap özeti, tüm sunucular, DNS. Anahtarlar İlkbyte sunucu kaydından okunur. */

if (!defined('WHMCS')) {
    die('Access denied.');
}

$ilkbyteLib = __DIR__ . '/../../servers/ilkbyte/lib/';
require_once $ilkbyteLib . 'Api.php';
require_once $ilkbyteLib . 'Store.php';
require_once $ilkbyteLib . 'client.php';

use WHMCS\Database\Capsule;

function ilkbyte_addon_config()
{
    return [
        'name' => 'İlkbyte',
        'description' => 'İlkbyte hesap özeti, sunucu listesi ve DNS yönetimi.',
        'version' => '2.0',
        'author' => 'Ali Çömez',
        'fields' => [],
    ];
}

function ilkbyte_addon_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function ilkbyte_addon_server()
{
    // shortcut: ilk etkin İlkbyte sunucu kaydı; birden çok hesap gerekirse seçim kutusu ekle.
    $server = Capsule::table('tblservers')->where('type', 'ilkbyte')->where('disabled', 0)->first();
    if (!$server) {
        throw new IlkbyteException('Önce "System Settings > Servers" altında İlkbyte türünde bir sunucu ekleyin.');
    }
    return $server;
}

function ilkbyte_addon_api($server)
{
    $plain = localAPI('DecryptPassword', ['password2' => $server->password]);
    return new IlkbyteApi(
        trim($server->username),
        trim(html_entity_decode((string) $plain['password'], ENT_QUOTES, 'UTF-8')),
        isset($GLOBALS['ilkbyte_transport']) ? $GLOBALS['ilkbyte_transport'] : null
    );
}

/** Gizli alanlar dahil tek düğmeli/çok alanlı POST formu. */
function ilkbyte_addon_form($url, array $hidden, $fields, $button, $class = 'btn-default', $confirm = '')
{
    $html = '<form method="post" action="' . ilkbyte_addon_h($url) . '" style="display:inline-block;margin:2px">'
        . (function_exists('generate_token') ? generate_token() : '')
        . '<input type="hidden" name="ilk_csrf" value="' . ilkbyte_addon_h(ilkbyte_csrf()) . '">';
    foreach ($hidden as $k => $v) {
        $html .= '<input type="hidden" name="' . ilkbyte_addon_h($k) . '" value="' . ilkbyte_addon_h($v) . '">';
    }
    $onclick = $confirm !== '' ? ' onclick="return confirm(\'' . ilkbyte_addon_h($confirm) . '\')"' : '';
    return $html . $fields . ' <button class="btn btn-sm ' . $class . '"' . $onclick . '>' . ilkbyte_addon_h($button) . '</button></form>';
}

function ilkbyte_addon_field($name, $placeholder, $value = '')
{
    return '<input type="text" name="' . $name . '" class="form-control input-inline input-200" placeholder="'
        . ilkbyte_addon_h($placeholder) . '" aria-label="' . ilkbyte_addon_h($placeholder) . '" value="' . ilkbyte_addon_h($value) . '"> ';
}

function ilkbyte_addon_post(IlkbyteApi $api, array $post)
{
    $in = function ($key) use ($post) {
        return ilkbyte_input($post, $key);
    };
    $action = $in('ilk_action');

    if ($action === 'power') {
        $api->power($in('server'), $in('set'));
        return 'Komut gönderildi.';
    }

    $domain = strtolower($in('domain'));
    if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || strpos($domain, '.') === false) {
        throw new InvalidArgumentException('Geçersiz alan adı.');
    }
    if ($action === 'domain_create') {
        $api->get('/domain/create', ['domain' => $domain, 'server' => $in('server'), 'ipv6' => $in('ipv6') === '1' ? 'true' : 'false']);
        return 'Alan adı eklendi.';
    }

    $path = '/domain/manage/' . rawurlencode($domain) . '/';
    if ($action === 'push') {
        $api->get($path . 'push');
        return 'Değişiklikler DNS sunucularına gönderildi.';
    }
    if ($action === 'record_delete') {
        $api->get($path . 'delete', ['record_id' => (int) $in('record_id')]);
        return 'Kayıt silindi. "Sunucuya gönder" ile yayınlayın.';
    }

    if ($action !== 'record_add' && $action !== 'record_update') {
        throw new InvalidArgumentException('Geçersiz işlem.');
    }
    $type = $in('record_type');
    $content = $in('record_content');
    if (!in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS'], true) || $content === '') {
        throw new InvalidArgumentException('Kayıt tipi ve içerik zorunlu.');
    }
    if ($type === 'TXT') {
        $content = '"' . trim($content, '"') . '"';
    }
    $priority = $in('record_priority') !== '' ? (int) $in('record_priority') : ($type === 'MX' ? 10 : 0);
    $params = ['record_content' => $content, 'record_priority' => $priority];

    if ($action === 'record_update') {
        $api->get($path . 'update', ['record_id' => (int) $in('record_id')] + $params);
        return 'Kayıt güncellendi. "Sunucuya gönder" ile yayınlayın.';
    }
    if ($in('record_name') === '') {
        throw new InvalidArgumentException('Kayıt adı zorunlu.');
    }
    $api->get($path . 'add', ['record_name' => $in('record_name'), 'record_type' => $type] + $params);
    return 'Kayıt eklendi. "Sunucuya gönder" ile yayınlayın.';
}

function ilkbyte_addon_output($vars)
{
    $base = $vars['modulelink'];
    $tab = isset($_GET['tab']) && in_array($_GET['tab'], ['account', 'servers', 'dns'], true) ? $_GET['tab'] : 'account';

    echo '<ul class="nav nav-tabs" style="margin-bottom:15px">';
    foreach (['account' => 'Hesap', 'servers' => 'Sunucular', 'dns' => 'DNS'] as $key => $label) {
        echo '<li' . ($key === $tab ? ' class="active"' : '') . '><a href="' . ilkbyte_addon_h("$base&tab=$key") . '">' . $label . '</a></li>';
    }
    echo '</ul>';

    try {
        $server = ilkbyte_addon_server();
        $api = ilkbyte_addon_api($server);

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ilk_action'])) {
            try {
                if (!ilkbyte_csrf_ok($_POST)) {
                    throw new InvalidArgumentException('Oturum doğrulanamadı.');
                }
                echo '<div class="alert alert-success">' . ilkbyte_addon_h(ilkbyte_addon_post($api, $_POST)) . '</div>';
            } catch (InvalidArgumentException $e) {
                echo '<div class="alert alert-danger">' . ilkbyte_addon_h($e->getMessage()) . '</div>';
            } catch (IlkbyteException $e) {
                echo '<div class="alert alert-danger">' . ilkbyte_addon_h($e->getMessage()) . '</div>';
            }
        }

        if ($tab === 'account') {
            ilkbyte_addon_account($api);
        } elseif ($tab === 'servers') {
            ilkbyte_addon_servers($api, $server, $base);
        } else {
            ilkbyte_addon_dns($api, $base);
        }
    } catch (Exception $e) {
        echo '<div class="alert alert-danger">' . ilkbyte_addon_h($e->getMessage()) . '</div>';
    }
}

function ilkbyte_addon_account(IlkbyteApi $api)
{
    $a = $api->get('/account');
    echo '<table class="table table-bordered" style="max-width:500px">';
    foreach (['name' => 'Hesap', 'group' => 'Grup', 'balance' => 'Bakiye', 'created_at' => 'Açılış'] as $key => $label) {
        echo '<tr><th>' . $label . '</th><td>' . ilkbyte_addon_h(isset($a[$key]) ? $a[$key] : '-') . '</td></tr>';
    }
    echo '</table>';
}

function ilkbyte_addon_servers(IlkbyteApi $api, $server, $base)
{
    echo '<table class="table table-striped"><tr><th>Sunucu</th><th>IP</th><th>Sistem</th><th>Trafik (GB)</th><th>Durum</th><th>WHMCS hizmeti</th><th>Güç</th></tr>';
    foreach ($api->pages('/v2/server/list/all', 'server_list') as $s) {
        if (IlkbyteApi::isCancelled($s)) {
            continue;
        }
        $link = '-';
        $row = IlkbyteStore::byName($server->id, $s['name']);
        if ($row) {
            $userId = Capsule::table('tblhosting')->where('id', $row->serviceid)->value('userid');
            $link = '<a href="clientsservices.php?userid=' . (int) $userId . '&amp;id=' . (int) $row->serviceid . '">#' . (int) $row->serviceid . '</a>';
        }
        $power = '';
        foreach (['start' => 'Başlat', 'reboot' => 'Yeniden', 'shutdown' => 'Kapat'] as $set => $label) {
            $power .= ilkbyte_addon_form("$base&tab=servers", ['ilk_action' => 'power', 'server' => $s['name'], 'set' => $set], '', $label, 'btn-default', $label . ': emin misiniz?');
        }
        echo '<tr><td>' . ilkbyte_addon_h($s['name']) . '</td><td>' . ilkbyte_addon_h(isset($s['ipv4']) ? $s['ipv4'] : '') . '</td><td>'
            . ilkbyte_addon_h(isset($s['osapp']) ? $s['osapp'] : '') . '</td><td>'
            . number_format($s['bandwidth_usage'] / 1073741824, 2) . ' / ' . number_format($s['bandwidth_limit'] / 1073741824) . '</td><td>'
            . ilkbyte_addon_h(isset($s['status']) ? $s['status'] : '') . '</td><td>' . $link . '</td><td>' . $power . '</td></tr>';
    }
    echo '</table>';
}

function ilkbyte_addon_dns(IlkbyteApi $api, $base)
{
    $url = "$base&tab=dns";
    $domain = isset($_GET['domain']) && is_string($_GET['domain']) ? strtolower(trim($_GET['domain'])) : '';
    $types = function ($selected) {
        $html = '<select name="record_type" class="form-control input-inline" aria-label="Tip">';
        foreach (['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS'] as $t) {
            $html .= '<option' . ($t === $selected ? ' selected' : '') . '>' . $t . '</option>';
        }
        return $html . '</select> ';
    };

    if ($domain === '') {
        $options = '';
        foreach ($api->pages('/v2/server/list', 'server_list') as $s) {
            $options .= '<option>' . ilkbyte_addon_h($s['name']) . '</option>';
        }
        echo ilkbyte_addon_form($url, ['ilk_action' => 'domain_create'],
            ilkbyte_addon_field('domain', 'ornek.com') . '<select name="server" class="form-control input-inline" aria-label="Sunucu">' . $options
            . '</select> <label><input type="checkbox" name="ipv6" value="1"> IPv6</label>', 'Alan adı ekle', 'btn-primary');
        echo '<table class="table table-striped"><tr><th>Alan adı</th></tr>';
        foreach ($api->pages('/domain/list', 'domain_list') as $d) {
            echo '<tr><td><a href="' . ilkbyte_addon_h($url . '&domain=' . rawurlencode($d['domain'])) . '">' . ilkbyte_addon_h($d['domain']) . '</a></td></tr>';
        }
        echo '</table>';
        return;
    }

    $url .= '&domain=' . rawurlencode($domain);
    $data = $api->get('/domain/manage/' . rawurlencode($domain) . '/show');
    echo '<h3>' . ilkbyte_addon_h($domain) . '</h3>';
    echo ilkbyte_addon_form($url, ['ilk_action' => 'push', 'domain' => $domain], '', 'Sunucuya gönder', 'btn-success');
    echo '<table class="table table-striped"><tr><th>Ad</th><th>Tip</th><th>TTL</th><th>İçerik / öncelik</th><th></th></tr>';
    foreach (isset($data['Records']) ? $data['Records'] : [] as $r) {
        $keys = ['ilk_action' => 'record_update', 'domain' => $domain, 'record_id' => $r['Id'], 'record_type' => $r['Type']];
        echo '<tr><td>' . ilkbyte_addon_h($r['Name']) . '</td><td>' . ilkbyte_addon_h($r['Type']) . '</td><td>' . ilkbyte_addon_h($r['Ttl']) . '</td><td>'
            . ilkbyte_addon_form($url, $keys, ilkbyte_addon_field('record_content', 'İçerik', $r['Content']) . ilkbyte_addon_field('record_priority', 'Öncelik', $r['Prio']), 'Güncelle')
            . '</td><td>' . ilkbyte_addon_form($url, ['ilk_action' => 'record_delete', 'domain' => $domain, 'record_id' => $r['Id']], '', 'Sil', 'btn-danger', 'Kayıt silinsin mi?')
            . '</td></tr>';
    }
    echo '</table><h4>Yeni kayıt</h4>';
    echo ilkbyte_addon_form($url, ['ilk_action' => 'record_add', 'domain' => $domain],
        ilkbyte_addon_field('record_name', 'Ad (www)') . $types('A') . ilkbyte_addon_field('record_content', 'İçerik') . ilkbyte_addon_field('record_priority', 'Öncelik (MX)'), 'Ekle', 'btn-primary');
}
