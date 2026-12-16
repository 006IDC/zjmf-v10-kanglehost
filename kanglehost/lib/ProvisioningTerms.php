<?php
namespace server\kanglehost\lib;

/** 订单快照、EasyPanel 开通参数和实开资源核对共用同一套字段与单位。 */
final class ProvisioningTerms
{
    // EasyPanel takes KB/s on add_vh and reports bytes/s on getvh.
    const BYTES_PER_KB = 1024;
    const PROVISION_FIELDS = [
        'web_quota'=>'web_quota', 'db_quota'=>'db_quota', 'traffic'=>'flow_limit',
        'domain_limit'=>'domain', 'subdir_limit'=>'max_subdir',
        'bandwidth_limit'=>'speed_limit', 'max_connect'=>'max_connect',
    ];

    public static function purchaseSnapshot($record)
    {
        $snapshot = json_decode((string)($record['config_options'] ?? ''), true);
        if (!is_array($snapshot) || !in_array($snapshot['open_type'] ?? null, [0, 1, 2, '0', '1', '2'], true)) return null;
        if ((int)$snapshot['open_type'] === 1 && PurchaseConfig::remotePlanId($snapshot['remote_product_id'] ?? null) === null) return null;
        if (!in_array($snapshot['product_type'] ?? null, [0, 1, '0', '1'], true)) return null;
        if ((int)$snapshot['product_type'] === 1 && ((int)($snapshot['web_quota'] ?? 0) !== 0 || (int)($snapshot['db_quota'] ?? 0) !== 0)) return null;
        foreach (self::PROVISION_FIELDS as $key => $remote) {
            $value = $snapshot[$key] ?? null;
            if (!self::isProtocolInteger($value) || (int)$value < ($key === 'domain_limit' ? -1 : 0)) return null;
        }
        if (self::soldFeatures($snapshot)) {
            foreach (self::FEATURE_FIELDS as $key => $field) {
                if (!self::validPurchasedFeature($key, $snapshot[$key] ?? null)) return null;
            }
        }
        return $snapshot;
    }

    public static function isProtocolInteger($value)
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+$/D', $value));
    }

    const FEATURE_FIELDS = [
        'default_dir'=>['subdir', '默认绑定目录'], 'bind_subdir'=>['subdir_flag', '绑定子目录'],
        'ftp_enable'=>['ftp', 'FTP 功能'], 'ssl'=>['port', '允许 HTTPS 端口'],
        'rewrite'=>['htaccess', '伪静态'], 'ssi'=>['ssi', 'SSI'],
        'log_separate'=>['log_file', '日志独立'], 'log_analysis'=>['log_handle', '日志分析'],
    ];

    public static function soldFeatures($config)
    {
        // Historical fixed plans displayed these switches in the actual order description.
        return (int)($config['open_type'] ?? 0) !== 1 || ($config['buyer_terms_version'] ?? null) !== 1;
    }

    public static function validPurchasedFeature($key, $value)
    {
        if ($key === 'default_dir') return is_string($value) && trim($value) !== '';
        return in_array($value, [0, 1, '0', '1'], true);
    }

    public static function observedFeature($key, $info)
    {
        $field = self::FEATURE_FIELDS[$key][0];
        if (!array_key_exists($field, $info)) return null;
        $value = $info[$field];
        if ($key === 'default_dir') return is_string($value) && trim($value) !== '' ? $value : null;
        if ($key === 'ssl') {
            if (!is_string($value) || trim($value) === '') return null;
            $secure = 0;
            foreach (explode(',', $value) as $port) {
                if (!preg_match('/^([0-9]{1,5})(s?)$/iD', trim($port), $match) || (int)$match[1] < 1 || (int)$match[1] > 65535) return null;
                if ($match[2] !== '') $secure = 1;
            }
            return $secure;
        }
        if ($key === 'rewrite' || $key === 'log_separate') {
            if ($value === '' || $value === null) return 0;
            return $value === ($key === 'rewrite' ? '.htaccess' : 'logs/access.log') ? 1 : null;
        }
        return in_array($value, [0, 1, '0', '1'], true) ? (int)$value : null;
    }

    public static function provisionIssue($config, $info)
    {
        $missing = [];
        $different = [];
        if ((int)$config['open_type'] === 1) {
            $actual = PurchaseConfig::remotePlanId($info['product_id'] ?? null);
            if ($actual === null) $missing[] = '套餐编号';
            elseif ($actual !== PurchaseConfig::remotePlanId($config['remote_product_id'] ?? null)) $different[] = '套餐编号';
        }
        if (!in_array($info['cdn'] ?? null, [0, 1, '0', '1'], true)) $missing[] = '服务类型';
        elseif ((int)$info['cdn'] !== (int)$config['product_type']) $different[] = '服务类型';
        foreach (self::PROVISION_FIELDS as $key => $remote) {
            $actual = $info[$remote] ?? null;
            if (!self::isProtocolInteger($actual)) {
                $missing[] = PurchaseConfig::FIELDS[$key];
                continue;
            }
            $expected = (int)$config[$key];
            if ($key === 'bandwidth_limit') $expected *= self::BYTES_PER_KB;
            if ((int)$actual !== $expected) $different[] = PurchaseConfig::FIELDS[$key];
        }
        if (self::soldFeatures($config)) {
            foreach (self::FEATURE_FIELDS as $key => $field) {
                $actual = self::observedFeature($key, $info);
                if ($actual === null) $missing[] = $field[1];
                elseif ($actual !== ($key === 'default_dir' ? $config[$key] : (int)$config[$key])) $different[] = $field[1];
            }
        }
        $issues = [];
        if ($different) $issues[] = '宿主机与购买记录不符：'.implode('、', $different);
        if ($missing) $issues[] = '宿主机尚未返回可核对的信息：'.implode('、', $missing);
        return implode('。', $issues);
    }

    public static function request($config, $username, $password)
    {
        $base = [
            'init' => 1,
            'name' => $username,
            'passwd' => $password,
        ];

        if ((int)$config['open_type'] === 1) {
            $base['product_id'] = $config['remote_product_id'];
            return $base;
        }

        return array_merge($base, [
            'web_quota' => (int)$config['web_quota'],
            'db_quota' => (int)$config['db_quota'],
            'cdn' => (int)$config['product_type'],
            'module' => 'php',
            'db_type' => 'mysql',
            'moduleversion' => (string)($config['php_version'] ?? ''),
            'flow_limit' => (int)$config['traffic'],
            'domain' => (int)$config['domain_limit'],
            'max_subdir' => (int)$config['subdir_limit'],
            'subdir_flag' => (int)$config['bind_subdir'],
            'subdir' => $config['default_dir'],
            'speed_limit' => (int)$config['bandwidth_limit'],
            'ftp' => (int)$config['ftp_enable'],
            'max_connect' => (int)$config['max_connect'],
            'access' => (int)$config['custom_control'],
            'log_file' => (int)$config['log_separate'],
            'log_handle' => (int)$config['log_analysis'],
            'ssi' => (int)$config['ssi'],
            'htaccess' => (int)$config['rewrite'],
            'port' => !empty($config['ssl']) ? '80,443s' : '80',
        ]);
    }
}
