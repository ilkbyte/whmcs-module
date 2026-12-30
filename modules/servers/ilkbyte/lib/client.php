<?php

/** Client area işlemleri. $name yalnız eşleme tablosundan gelir, asla istekten değil. */

function ilkbyte_csrf()
{
    if (empty($_SESSION['ilkbyte_csrf'])) {
        $_SESSION['ilkbyte_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['ilkbyte_csrf'];
}

function ilkbyte_csrf_ok(array $post)
{
    return isset($post['ilk_csrf']) && is_string($post['ilk_csrf']) && hash_equals(ilkbyte_csrf(), $post['ilk_csrf']);
}

/** WHMCS istek verisini HTML-encode eder; geri çeviriyoruz. */
function ilkbyte_input(array $post, $key)
{
    return isset($post[$key]) && is_string($post[$key]) ? trim(html_entity_decode($post[$key], ENT_QUOTES, 'UTF-8')) : '';
}

function ilkbyte_snapshots(IlkbyteApi $api, $name)
{
    $data = $api->server($name, 'snapshot');
    if (!isset($data['snapshots']) || !is_array($data['snapshots'])) {
        throw new IlkbyteException('İlkbyte beklenmeyen snapshot yanıtı.');
    }
    return $data['snapshots'];
}

/**
 * @return string Başarı mesajı.
 * @throws InvalidArgumentException müşteriye gösterilecek doğrulama hatası
 * @throws IlkbyteException API hatası
 */
function ilkbyte_client_action(IlkbyteApi $api, $name, array $params, array $post)
{
    $action = ilkbyte_input($post, 'ilk_action');

    switch ($action) {
        case 'power':
            $api->power($name, ilkbyte_input($post, 'set'));
            return 'Komut gönderildi. Durumun güncellenmesi biraz sürebilir.';

        case 'rdns':
            return ilkbyte_rdns($api, $name, ilkbyte_input($post, 'ip'), strtolower(ilkbyte_input($post, 'rdns')));

        case 'snapshot_create':
        case 'snapshot_revert':
        case 'snapshot_delete':
            if ($params['configoption5'] !== 'on') {
                throw new InvalidArgumentException('Bu hizmette snapshot kapalı.');
            }
            $snap = ilkbyte_input($post, 'snapshot');
            if (!preg_match('/^[A-Za-z0-9]{1,32}$/', $snap)) {
                throw new InvalidArgumentException('Snapshot adı yalnız harf ve rakam olabilir (en fazla 32).');
            }
            $list = ilkbyte_snapshots($api, $name);
            $exists = in_array($snap, array_column($list, 'name'), true);
            if ($action === 'snapshot_create') {
                $limit = max(1, (int) $params['configoption6']);
                if ($exists) {
                    throw new InvalidArgumentException('Bu adda bir snapshot zaten var.');
                }
                if (count($list) >= $limit) {
                    throw new InvalidArgumentException("En fazla $limit snapshot alabilirsiniz.");
                }
                $api->server($name, 'snapshot/create', ['name' => $snap]);
                return 'Snapshot oluşturma başladı; bitince listede görünür.';
            }
            if (!$exists) {
                throw new InvalidArgumentException('Snapshot bulunamadı.');
            }
            if ($action === 'snapshot_revert') {
                if (ilkbyte_input($post, 'confirm') !== '1') {
                    throw new InvalidArgumentException('Geri dönmek için onay kutusunu işaretleyin.');
                }
                $api->server($name, 'snapshot/revert', ['name' => $snap]);
                return 'Snapshot yükleme başladı.';
            }
            $api->server($name, 'snapshot/delete', ['name' => $snap]);
            return 'Snapshot silme başladı.';

        case 'rescue':
        case 'rescue_password':
            $password = isset($post['password']) ? html_entity_decode((string) $post['password'], ENT_QUOTES, 'UTF-8') : '';
            $repeat = isset($post['repassword']) ? html_entity_decode((string) $post['repassword'], ENT_QUOTES, 'UTF-8') : '';
            if (strlen($password) < 8 || $password !== $repeat) {
                throw new InvalidArgumentException('Parolalar aynı ve en az 8 karakter olmalı.');
            }
            if ($action === 'rescue') {
                $api->server($name, 'rescue', ['opt' => 'rescue', 'password' => $password]);
                return 'Kurtarma modu başlatılıyor.';
            }
            $api->server($name, 'rescue', ['opt' => 'rescue-root-password', 'password' => $password, 'repassword' => $repeat]);
            // Panelde eski parola görünmesin.
            localAPI('UpdateClientProduct', ['serviceid' => $params['serviceid'], 'servicepassword' => $password]);
            return 'Root parolası sıfırlama başlatıldı.';

        case 'rescue_exit':
            $api->server($name, 'rescue', ['opt' => 'rescue-exit']);
            return 'Kurtarma modundan çıkılıyor.';
    }

    throw new InvalidArgumentException('Geçersiz işlem.');
}

function ilkbyte_rdns(IlkbyteApi $api, $name, $ip, $rdns)
{
    $data = $api->server($name, 'ip/list');
    $current = null;
    foreach (['ipv4', 'ipv6'] as $family) {
        foreach (isset($data[$family]) ? $data[$family] : [] as $row) {
            if ($row['address'] === $ip) {
                $current = isset($row['rdns']) ? (string) $row['rdns'] : '';
            }
        }
    }
    // IP bu sunucuya ait değilse dokunma.
    if ($current === null) {
        throw new InvalidArgumentException('Bu IP adresi sunucunuza ait değil.');
    }
    if ($rdns !== '' && (strpos($rdns, '.') === false || !filter_var($rdns, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        throw new InvalidArgumentException('Geçerli bir alan adı girin (örnek: mail.ornek.com).');
    }
    if ($rdns === $current) {
        return 'Değişiklik yok.';
    }
    if ($rdns === '') {
        $api->server($name, 'ip/rdns', ['ip' => $ip, 'rdns' => $current, 'opt' => 'delete']);
    } elseif ($current === '') {
        $api->server($name, 'ip/rdns', ['ip' => $ip, 'rdns' => $rdns, 'opt' => 'create']);
    } else {
        $api->server($name, 'ip/rdns', ['ip' => $ip, 'rdns' => $current, 'new_rdns' => $rdns, 'opt' => 'update']);
    }
    return 'rDNS kaydı güncellendi.';
}
