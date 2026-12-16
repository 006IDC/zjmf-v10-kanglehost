<?php
namespace server\kanglehost\lib;

/** Single source for validated order resources and prices. Values are never clamped. */
final class PurchaseConfig
{
    const FIELDS = ['web_quota'=>'网页空间','db_quota'=>'数据库空间','traffic'=>'月流量','domain_limit'=>'域名绑定数','subdir_limit'=>'子目录数','bandwidth_limit'=>'带宽','max_connect'=>'连接数'];
    const CYCLES = ['monthly'=>['月付',2592000],'quarterly'=>['季付',7776000],'semiannually'=>['半年付',15552000],'annually'=>['年付',31536000],'biennially'=>['两年付',63072000],'triennially'=>['三年付',94608000]];
    public static function integer($value)
    {
        if (is_int($value)) return $value >= 0 && $value <= 2147483647 ? $value : null;
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value)) return null;
        return (int)$value <= 2147483647 ? (int)$value : null;
    }
    /** EasyPanel product_id is a positive decimal ID, independent of the host ID. */
    public static function remotePlanId($value)
    {
        if (!is_int($value) && !is_string($value)) return null;
        if (!preg_match('/^[0-9]+$/D', (string)$value)) return null;
        $id = ltrim((string)$value, '0');
        return $id === '' ? null : $id;
    }
    public static function cdnStorageOfferError(array $config)
    {
        if ((int)($config['product_type'] ?? 0) !== 1) return '';
        $rules = $config['option_limits'] ?? [];
        if (is_string($rules)) $rules = json_decode($rules, true) ?: [];
        if ((int)($config['web_quota'] ?? 0) !== 0 || (int)($config['db_quota'] ?? 0) !== 0
            || ((int)($config['open_type'] ?? 0) !== 1 && (!empty($rules['web_quota']['enabled']) || !empty($rules['db_quota']['enabled'])))) {
            return 'CDN 主机不提供网页或数据库空间，请将两项基础额度设为 0 并关闭相应选配';
        }
        return '';
    }
    public static function money($value)
    {
        if (!is_scalar($value) || is_bool($value) || !preg_match('/^[0-9]{1,8}(\.[0-9]{1,2})?$/D', (string)$value)) return null;
        return (int)round((float)$value * 100);
    }
    public static function quote(array $config, array $product, array $custom)
    {
        try {
            if (array_diff(array_keys($custom), ['cycle','kanglehost'])) throw new \InvalidArgumentException('存在不允许的购买参数');
            if ((int)($config['open_type'] ?? 0) !== 1 && (int)($config['product_type'] ?? 0) === 1) $config['bind_subdir'] = 1;
            $offerError = self::cdnStorageOfferError($config);
            if ($offerError !== '') throw new \InvalidArgumentException($offerError);
            $selected = $custom['kanglehost'] ?? [];
            if (!is_array($selected) || array_diff(array_keys($selected), array_keys(self::FIELDS))) throw new \InvalidArgumentException('资源选项格式错误');
            if ((int)$config['open_type'] === 1 && self::remotePlanId($config['remote_product_id'] ?? null) === null) {
                throw new \InvalidArgumentException('宿主机套餐 ID 必须是正整数，请先修复商品配置');
            }
            if ((int)$config['open_type'] === 1 && $selected) throw new \InvalidArgumentException('宿主机套餐模式不支持资源选配');
            if (!is_scalar($custom['cycle'] ?? 'monthly')) throw new \InvalidArgumentException('付款周期格式错误');
            $pay = $config['sale_pay_type'] ?? $product['pay_type'];
            $cycle = (string)($custom['cycle'] ?? ($pay === 'free' || $pay === 'onetime' ? $pay : 'monthly'));
            $cycles = $config['cycle_options'] ?? [];
            if (is_string($cycles)) $cycles = json_decode($cycles, true);
            $active = [];
            foreach ((array)$cycles as $item) if (!empty($item['enabled'])) $active[$item['code']] = $item;
            if ($pay === 'free' || $pay === 'onetime') {
                if ($cycle !== $pay) throw new \InvalidArgumentException('付款周期不可用');
                $price = $pay === 'free' ? 0 : self::money($product['price'] ?? 0);
                $meta = [$pay === 'free' ? '免费' : '一次性',0];
            } else {
                if (!isset(self::CYCLES[$cycle], $active[$cycle])) throw new \InvalidArgumentException('付款周期不可用');
                $price = self::money($active[$cycle]['price']);
                $meta = self::CYCLES[$cycle];
            }
            if ($price === null) throw new \InvalidArgumentException('套餐价格未正确配置');
            $rules = $config['option_limits'] ?? [];
            if (is_string($rules)) $rules = json_decode($rules, true);
            $basePrice=$price;$optionPrices=[];
            foreach ($selected as $key => $raw) {
                $rule = $rules[$key] ?? [];
                $label = self::FIELDS[$key];
                if (empty($rule['enabled'])) throw new \InvalidArgumentException($label.'未开放选配');
                $base = (int)$config[$key];
                $min = self::integer($rule['min'] ?? $base);
                $max = self::integer($rule['max'] ?? null);
                $step = self::integer($rule['step'] ?? null);
                // Zero means unlimited for these vendor fields; it cannot be priced as an empty baseline.
                if ($base < 0 || ($base === 0 && in_array($key,['traffic','subdir_limit','bandwidth_limit','max_connect'],true)) || $min !== $base || $max === null || $max < $base || !$step) throw new \InvalidArgumentException($label.'选配规则无效');
                $value = self::integer($raw);
                if ($value === null || $value < $min || $value > $max || ($value-$min)%$step !== 0) throw new \InvalidArgumentException($label.'不符合可选范围或步长');
                $unit = self::money($rule['unit_prices'][$cycle] ?? null);
                if ($pay !== 'free' && $unit === null) throw new \InvalidArgumentException($label.'缺少当前周期单价');
                $extra=$pay==='free'?0:intdiv($value-$min,$step)*$unit;
                $price += $extra;$optionPrices[$label]=$extra/100;
                $config[$key] = $value;
            }
            if ($price > 9999999999) throw new \InvalidArgumentException('总价超出允许范围');
            return ['status'=>200,'msg'=>'价格计算成功','data'=>['config'=>$config,'base_price'=>$basePrice/100,'option_prices'=>$optionPrices,'price'=>$price/100,'cycle'=>$cycle,'billing_cycle'=>$meta[0],'duration'=>$meta[1]]];
        } catch (\InvalidArgumentException $e) {
            return ['status'=>400,'msg'=>$e->getMessage()];
        }
    }
}
