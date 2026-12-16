<?php
namespace server\kanglehost\lib;

/** 只接受目标账号的已知状态。调用方决定如何处理不可确认的结果。 */
final class EasyPanelState
{
    private static function extractInfo($data)
    {
        if (!is_array($data)) {
            return [];
        }
        foreach (['rootinfo', 'data', 'result', 'vhost', 'host', 'account'] as $key) {
            if (!empty($data[$key]) && is_array($data[$key])) {
                return self::extractInfo($data[$key]);
            }
        }
        return $data;
    }

    public static function account($data, $name)
    {
        $info = self::extractInfo($data);
        if ($name === '' || ($info['name'] ?? null) !== $name) return null;
        if (!in_array($info['status'] ?? null, [0,1,2,3,'0','1','2','3'], true)) return null;
        return $info;
    }

    public static function label($status)
    {
        $statuses = [
            0 => ['name' => '运行中', 'class' => ''],
            1 => ['name' => '暂停中', 'class' => 'kh-status-muted'],
            2 => ['name' => '流量超限', 'class' => 'kh-status-warning'],
            3 => ['name' => '数据库空间超限', 'class' => 'kh-status-warning'],
        ];
        return $statuses[$status] ?? ['name' => '状态异常', 'class' => 'kh-status-error'];
    }
}
