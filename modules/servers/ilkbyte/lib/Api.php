<?php

/** API'nin reddettiği ya da ulaşılamayan istekler. Mesaj yöneticiye gösterilir, müşteriye değil. */
class IlkbyteException extends RuntimeException
{
}

/** İlkbyte API 2.0 istemcisi: https://apidocs.ilkbyte.com/docs/2.0/overview */
class IlkbyteApi
{
    const BASE = 'https://api.ilkbyte.com';

    private $access;
    private $secret;
    private $transport;

    /** @param callable|null $transport fn(string $url): array{code:int, body:string, retryAfter:int, error:string} */
    public function __construct($access, $secret, $transport = null)
    {
        if ($access === '' || $secret === '') {
            throw new IlkbyteException('İlkbyte API anahtarları eksik (WHMCS sunucu kaydında Username = Access Key, Password = Secret Key).');
        }
        $this->access = $access;
        $this->secret = $secret;
        $this->transport = $transport ?: [$this, 'curl'];
    }

    /** Başarılı yanıtın "data" alanını döner, aksi halde IlkbyteException fırlatır. */
    public function get($path, array $params = [])
    {
        // API anahtarları sorgu dizesinde istiyor; bu yüzden URL hiçbir yerde loglanmaz.
        $query = http_build_query(['access' => $this->access, 'secret' => $this->secret] + $params, '', '&', PHP_QUERY_RFC3986);
        $url = self::BASE . $path . '?' . $query;

        for ($try = 0; ; $try++) {
            $res = call_user_func($this->transport, $url);
            // 429: istek işlenmedi, aynısını tekrar göndermek güvenli.
            if ($res['code'] !== 429 || $try >= 2 || $res['retryAfter'] > 5) {
                break;
            }
            sleep(max(1, $res['retryAfter']));
        }

        $this->log($path, $params, $res);

        if ($res['error'] !== '') {
            throw new IlkbyteException('İlkbyte bağlantı hatası: ' . $this->scrub($res['error']));
        }
        if ($res['code'] === 429) {
            throw new IlkbyteException('İlkbyte istek limiti aşıldı, biraz sonra tekrar deneyin.');
        }
        $json = json_decode($res['body'], true);
        if (!is_array($json) || empty($json['status']) || $res['code'] >= 400) {
            $msg = '';
            if (is_array($json)) {
                $msg = !empty($json['error']) ? $json['error'] : (isset($json['message']) ? $json['message'] : '');
            }
            if (!is_string($msg) || $msg === '') {
                $msg = 'HTTP ' . $res['code'];
            }
            throw new IlkbyteException('İlkbyte: ' . $this->scrub($msg));
        }

        return isset($json['data']) ? $json['data'] : null;
    }

    /** Sayfalı bir listenin tamamı. */
    public function pages($path, $key)
    {
        $rows = [];
        $page = 1;
        do {
            $data = $this->get($path, ['p' => $page]);
            if (!isset($data[$key]) || !is_array($data[$key])) {
                // Eksik listeyi "boş" saymak ikinci bir sunucu açtırabilir.
                throw new IlkbyteException('İlkbyte beklenmeyen yanıt: ' . $path);
            }
            $rows = array_merge($rows, $data[$key]);
            $total = isset($data['pagination']['total_page']) ? (int) $data['pagination']['total_page'] : 1;
        } while (++$page <= $total);

        return $rows;
    }

    /** İptal edilmemiş sunucu satırı; yoksa null. */
    public function findServer($name)
    {
        foreach ($this->pages('/v2/server/list/all', 'server_list') as $server) {
            if ($server['name'] === $name && !self::isCancelled($server)) {
                return $server;
            }
        }
        return null;
    }

    public static function isCancelled(array $server)
    {
        return isset($server['service']) && strtolower((string) $server['service']) === 'cancel';
    }

    public function server($name, $action, array $params = [])
    {
        return $this->get('/v2/server/manage/' . rawurlencode($name) . '/' . $action, $params);
    }

    public function power($name, $set)
    {
        if (!in_array($set, ['start', 'shutdown', 'reboot', 'destroy'], true)) {
            throw new InvalidArgumentException('Geçersiz güç işlemi.');
        }
        return $this->server($name, 'power', ['set' => $set]);
    }

    public function delete($name)
    {
        // Onay metni dökümandaki ile birebir aynı olmalı.
        return $this->server($name, 'delete', [
            'text' => "Silme işlemi yapacağım $name isimli sunucunun silinmesinden kaynaklı tüm sorumluluk şahsıma aittir.",
        ]);
    }

    private function curl($url)
    {
        $retryAfter = 1;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = (int) trim(substr($line, 12));
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $res = [
            'code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => (string) $body,
            'retryAfter' => $retryAfter,
            'error' => $body === false ? curl_error($ch) : '',
        ];
        curl_close($ch);
        return $res;
    }

    private function scrub($text)
    {
        return str_replace([$this->access, $this->secret], '***', $text);
    }

    private function log($path, array $params, array $res)
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        foreach (['password', 'repassword'] as $k) {
            if (isset($params[$k])) {
                $params[$k] = '***';
            }
        }
        $body = preg_replace('/("password"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/', '$1"***"', $res['body']);
        logModuleCall('ilkbyte', $path, $params, $res['error'] !== '' ? $res['error'] : $body, '', [$this->access, $this->secret]);
    }
}
