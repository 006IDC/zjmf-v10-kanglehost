<?php
namespace server\kanglehost\lib;

class KanglehostApi
{
    protected $server = [];

    public function __construct($server, $config = [])
    {
        $this->server = $server ?: [];
    }

    public function ping()
    {
        return $this->request('info');
    }

    public function create($params)
    {
        return $this->request('add_vh', $params);
    }

    public function update($params)
    {
        return $this->request('add_vh', array_merge(['init' => 1, 'edit' => 1], $params));
    }

    public function suspend($params)
    {
        return $this->request('update_vh', array_merge(['status' => 1], $params));
    }

    public function unsuspend($params)
    {
        return $this->request('update_vh', array_merge(['status' => 0], $params));
    }

    public function delete($params)
    {
        return $this->request('del_vh', $params);
    }

    public function info($params)
    {
        return $this->request('getvh', $params);
    }

    /** Called only to reconcile an uncertain add on this same server. Never return the directory. */
    public function confirmsAbsent($name)
    {
        if (!is_string($name) || !preg_match('/^[0-9a-z_]{2,16}$/D', $name)) return false;
        $result = $this->request('list_vhost');
        if (($result['status'] ?? 0) !== 200 || !is_string($result['names_json'] ?? null)) return false;
        $names = json_decode($result['names_json']);
        // Some EasyPanel versions produce "null" when enumeration failed or yielded no rows.
        if (!is_array($names) || !$names) return false;
        foreach ($names as $candidate) {
            if (!is_string($candidate) || !preg_match('/^[0-9a-z_]{2,16}$/D', $candidate) || $candidate === $name) return false;
        }
        return true;
    }

    public function resetPassword($params)
    {
        return $this->request('change_password', $params);
    }

    public function provisioningEndpointId()
    {
        $base = $this->baseUrl();
        if (!$this->validBaseUrl($base)) return '';
        $endpoint = preg_match('#/api/index\.php$#i', $base) ? $base : $base . '/api/index.php';
        return hash('sha256', $endpoint);
    }

    /** Accept DNS names only. A panel URL, IP or numeric domain quota is never an alias. */
    private static function dnsName($value)
    {
        if (!is_string($value)) return '';
        $value = strtolower(trim($value));
        if (substr($value, -1) === '.') $value = substr($value, 0, -1);
        return strlen($value) <= 253 && preg_match('/\.[a-z][a-z0-9-]*$/D', $value)
            && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $value : '';
    }

    /** Only query the account already confirmed by getvh. Null means no reliable result. */
    public function boundDomains($name)
    {
        if (!is_string($name) || $name === '') return null;
        $reply = $this->request('info_vh', ['name'=>$name]);
        return ($reply['owner'] ?? null) === $name ? $reply['bindings'] : null;
    }

    protected function request($action, $params = [])
    {
        $base = $this->baseUrl();
        if (!$this->validBaseUrl($base)) {
            return ['status' => 400, 'msg' => '接口地址无效，请使用不含用户信息、查询参数和片段的 HTTPS 面板地址'];
        }
        $securityCode = $this->securityCode();
        if ($securityCode === '') {
            return ['status' => 400, 'msg' => 'Kangle安全码为空，请在接口的Access Hash/安全码字段填写'];
        }

        $nonce = random_int(100000, 999999);
        $query = array_merge(['c' => 'whm', 'a' => $action], $params, [
            'r' => $nonce,
            's' => md5($action . $securityCode . $nonce),
            'json' => 1,
        ]);
        $endpoint = preg_match('#/api/index\\.php$#i', rtrim($base, '/'))
            ? rtrim($base, '/')
            : rtrim($base, '/') . '/api/index.php';
        // EasyPanel consumes both GET and POST through $_REQUEST. POST keeps
        // passwords and signatures out of proxy/access logs by default.
        $content='';$tooLarge=false;
        $ch = curl_init($endpoint);
        if (!$ch || !curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function($ch,$chunk) use (&$content,&$tooLarge) {
                if (strlen($content)+strlen($chunk)>262144) { $tooLarge=true;return 0; }
                $content.=$chunk;return strlen($chunk);
            },
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $action === 'info_vh' ? 3 : 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ])) {
            if ($ch && PHP_VERSION_ID < 80000) curl_close($ch);
            return ['status'=>400, 'msg'=>'无法初始化安全连接，请检查 cURL 配置'];
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($ch);
        if ($tooLarge) return ['status'=>400,'msg'=>'Kangle接口响应超过允许大小','uncertain'=>true];
        if ($errno) return ['status'=>400, 'msg'=>'Kangle接口连接失败，请检查地址、证书与网络', 'uncertain'=>true];
        if ($httpCode < 200 || $httpCode >= 300) return ['status'=>400, 'msg'=>'Kangle接口HTTP状态码异常: '.$httpCode, 'uncertain'=>true];
        return $this->interpretResponse($action, json_decode($content, true, 16));
    }

    protected function interpretResponse($action, $data)
    {
        if (!is_array($data)) {
            return ['status' => 400, 'msg' => 'Kangle接口返回格式异常', 'uncertain' => true];
        }
        $code=$data['result'] ?? null;
        if ((!is_int($code) && !is_string($code)) || !preg_match('/^[1-5][0-9]{2}(?: [^\r\n]*)?$/D',(string)$code) || ((int)$code===200 && !in_array($code,[200,'200'],true))) return ['status'=>400,'msg'=>'Kangle接口返回状态格式异常','uncertain'=>true];
        $resultCode = (int)$code;
        if ($resultCode !== 200) {
            return ['status'=>400, 'msg'=>'Kangle接口拒绝操作（返回码 '.$resultCode.'）', 'remote_code'=>$resultCode,
                'lookup_empty'=>$action === 'getvh' && ($code === 500 || $code === '500') && count($data) === 1];
        }
        if ($action === 'info_vh') {
            $names = $data['name'] ?? null;
            $owner = is_array($names) && count($names) === 1 ? ($names[0][0] ?? null) : null;
            if (!is_array($data['host'] ?? null)) return ['status'=>400];
            $bindings = [];
            foreach ($data['host'] as $row) {
                // WHM emits one host element containing lines of "domain" or "domain|directory".
                if (!is_array($row) || !is_string($row[0] ?? null)) continue;
                foreach (explode("\n", $row[0]) as $line) {
                    $host = self::dnsName(explode('|', $line, 2)[0]);
                    if ($host !== '') $bindings[$host] = $host;
                }
            }
            return ['status'=>200, 'owner'=>$owner, 'bindings'=>array_values($bindings)];
        }
        if ($action === 'list_vhost') return ['status'=>200,'names_json'=>$data['vh'] ?? null];
        return ['status' => 200, 'msg' => '操作成功', 'data' => $this->safeData($data)];
    }

    /** Never expose or persist remote credentials/raw response fields. */
    protected function safeData($data)
    {
        if (!is_array($data)) return [];
        $allowed = ['rootinfo','result','name','id','vhost_id','vserverid','product_id','web_quota','db_quota','flow_limit','domain','max_subdir','speed_limit','max_connect','status','easypanel_version','version','subdir','subdir_flag','ftp','port','htaccess','ssi','log_file','log_handle','module','moduleversion','cdn','data','vhost','host','account'];
        $data = array_intersect_key($data, array_flip($allowed));
        foreach ($data as $key => $value) {
            // Keep only native feature markers. Arbitrary provider file paths never enter V10.
            if ($value === null && in_array($key, ['log_file','htaccess'], true)) continue;
            if ($key === 'log_file' && !in_array($value, ['', 'logs/access.log'], true)) unset($data[$key]);
            elseif ($key === 'htaccess' && !in_array($value, ['', '.htaccess'], true)) unset($data[$key]);
            elseif ($key === 'port' && (!is_string($value) || strlen($value) > 128 || !preg_match('/^[0-9sS, ]*$/D', $value))) unset($data[$key]);
            elseif (is_array($value)) $data[$key] = $this->safeData($value);
            elseif (in_array($key,['rootinfo','data','vhost','host','account'],true) || !is_scalar($value) || strlen((string)$value)>2048) unset($data[$key]);
        }
        return $data;
    }

    public static function validBaseUrl($url)
    {
        if (!is_string($url) || stripos($url, 'https://') !== 0 ||
            preg_match('/[\x00-\x20\x7f<>"\'\\\\]/', $url)) return false;
        $parts = parse_url($url);
        return is_array($parts) && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] > 0)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    public function panelBaseUrl()
    {
        $url = $this->baseUrl();
        if (!self::validBaseUrl($url)) return '';
        return preg_replace('#/api/index\.php$#i', '', $url);
    }

    protected function securityCode()
    {
        return trim((string)(
            ($this->server['hash'] ?? '')
            ?: ($this->server['accesshash'] ?? '')
            ?: ($this->server['password'] ?? '')
        ));
    }

    protected function baseUrl()
    {
        $url = trim((string)($this->server['url'] ?? ''));
        $fallback = $url === '';
        if ($fallback) {
            $url = trim((string)(($this->server['hostname'] ?? '') ?: ($this->server['ip_address'] ?? '')));
        }
        if ($url === '') return '';
        if (strpos($url, '://') === false) $url = 'https://' . $url;
        if (!self::validBaseUrl($url)) return '';
        $url = rtrim($url, '/');
        if ($fallback && !empty($this->server['port']) && parse_url($url, PHP_URL_PORT) === null) {
            $port = (string)$this->server['port'];
            if (!preg_match('/^[1-9][0-9]{0,4}$/D', $port) || (int)$port > 65535) return '';
            $url = preg_replace('#^(https://[^/]+)#i', '$1:' . $port, $url);
        }
        return $url;
    }
}
