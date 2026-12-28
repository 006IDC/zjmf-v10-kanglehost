<?php
namespace server\kanglehost\lib;
final class KanglehostOrderUi
{
    private static function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
    const UNITS = ['web_quota'=>'MB','db_quota'=>'MB','traffic'=>'GB','domain_limit'=>'个','subdir_limit'=>'个','bandwidth_limit'=>'KB/s','max_connect'=>'个'];
    public static function purchase(array $model)
    {
        $p=$model['product']; $c=$model['config'];
        $h='<div class="kh-order" data-product-id="'.(int)$p['id'].'"><style>.kh-order{max-width:960px;margin:24px auto;padding:24px;color:#27364b;font-size:14px;line-height:1.6}.kh-order *{box-sizing:border-box}.kh-order h2{font-size:24px}.kh-order .kh-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px}.kh-order section{border:1px solid #e1e6ee;border-radius:8px;padding:20px}.kh-order label{display:block;margin:14px 0}.kh-order input,.kh-order select{display:block;margin-top:7px;min-height:38px;padding:8px;width:100%;border:1px solid #ccd5e1;border-radius:4px}.kh-order small{color:#778399}.kh-order button{padding:10px 18px;margin:12px 8px 0 0;border:1px solid #2766d9;border-radius:4px;background:#fff;color:#2766d9;cursor:pointer}.kh-order [data-buy]{background:#2766d9;color:white}.kh-order button:disabled{opacity:.45;cursor:default}.kh-order [data-error]{color:#bc3434;min-height:24px}.kh-order [data-price]{font-size:25px;color:#2766d9;margin:20px 0}@media(max-width:700px){.kh-order{padding:12px;margin:10px}.kh-order .kh-grid{grid-template-columns:1fr}}</style><h2>'.self::e($p['name']).'</h2><div class="kh-grid"><section><h3>选择配置</h3><label>付款周期<select data-cycle>';
        foreach($model['cycles'] as $cy) $h.='<option value="'.self::e($cy['code']).'">'.self::e($cy['name']).'</option>';
        $h.='</select></label>';
        foreach(PurchaseConfig::FIELDS as $key=>$label) {
            $rule=$c['option_limits'][$key]??[]; $unit=self::UNITS[$key];
            if ((int)$c['open_type']!==1 && !empty($rule['enabled'])) {
                $h.='<label>'.self::e($label).'（'.$unit.'）<input type="number" data-field="'.$key.'" min="'.self::e($rule['min']).'" max="'.self::e($rule['max']).'" step="'.self::e($rule['step']).'" value="'.self::e($rule['min']).'"><small>可选 '.self::e($rule['min']).'–'.self::e($rule['max']).' '.$unit.'，每次增加 '.self::e($rule['step']).' '.$unit.'</small></label>';
            } else {
                $value=(int)$c[$key]; $display=$value<0||($value===0&&in_array($key,['traffic','subdir_limit','bandwidth_limit','max_connect'],true))?'不限':$value.' '.$unit;
                $h.='<p>'.self::e($label).'：'.self::e($display).'</p>';
            }
        }
        $h.='</section><section><h3>订单摘要</h3><div data-summary></div><div data-price aria-live="polite">正在计算价格…</div><div data-error role="alert"></div><button type="button" data-add disabled>加入购物车</button><button type="button" data-buy disabled>立即购买</button></section></div></div>';
        return $h.self::script();
    }
    private static function script()
    {
        return <<<'HTML'
<script>(function(){
var r=document.querySelector('.kh-order:not([data-bound])');if(!r||r.dataset.bound)return;r.dataset.bound='1';
var cycle=r.querySelector('[data-cycle]'),price=r.querySelector('[data-price]'),error=r.querySelector('[data-error]'),summary=r.querySelector('[data-summary]'),buttons=r.querySelectorAll('button'),revision=0,valid='',busy=false;
function options(){var result={cycle:cycle.value,kanglehost:{}};r.querySelectorAll('[data-field]').forEach(function(input){result.kanglehost[input.dataset.field]=input.value});return result}
function disabled(value){buttons.forEach(function(b){b.disabled=value})}
function failure(e){return e&&e.data&&e.data.msg||e&&e.response&&e.response.data&&e.response.data.msg||e&&e.message||'请求失败，请重试'}
function validPrice(v){
 return (typeof v==='number'||typeof v==='string')&&/^[0-9]+(?:\.[0-9]{1,2})?$/.test(String(v))&&Number.isSafeInteger(Math.round(Number(v)*100))
}
function quote(){var rev=++revision,config=options();valid='';disabled(true);summary.textContent='';price.textContent='正在计算价格…';error.textContent='';if(!cycle.value){price.textContent='暂未开放购买';return}for(var input of r.querySelectorAll('[data-field]'))if(!input.checkValidity()){price.textContent='请检查所选配置';return}
Axios.post('/product/'+r.dataset.productId+'/config_option',{config_options:config,qty:1,customfield:{},self_defined_field:{}}).then(function(res){
 if(rev!==revision)return;
 var body=res.data;
 if(!body||body.status!==200||!body.data)throw Error(body&&body.msg||'报价失败');
 var data=body.data,total=data.price_total===undefined?data.price:data.price_total;
 if(!validPrice(data.price)||!validPrice(total))throw Error('报价数据不完整，请重新选择配置');
 var common={};try{common=JSON.parse(localStorage.getItem('common_set_before')||'{}')}catch(e){}
 price.textContent=(common.currency_prefix||'')+Number(total).toFixed(2)+' / '+data.billing_cycle;
 summary.textContent=data.description||'';summary.style.whiteSpace='pre-line';valid=JSON.stringify(config);disabled(false)
}).catch(function(e){if(rev!==revision)return;valid='';disabled(true);price.textContent='暂时无法报价';error.textContent=failure(e)})}
function order(immediate){if(busy||valid!==JSON.stringify(options()))return;var data={product_id:Number(r.dataset.productId),config_options:options(),qty:1,customfield:{},self_defined_field:{}};if(immediate){if(window.parent!==window&&new URLSearchParams(location.search).get('sixcart_embed')==='1'){window.parent.postMessage({type:'iframeBuy',params:data},location.origin);return}try{var saved=JSON.stringify(data);sessionStorage.setItem('product_information',saved);if(sessionStorage.getItem('product_information')!==saved)throw Error('checkout storage unavailable')}catch(e){error.textContent='浏览器未能保存购买记录，请允许本站存储后重试';return}location.href='/cart/settlement.htm?id='+data.product_id;return}busy=true;disabled(true);Axios.post('/cart',data).then(function(res){if(!res.data||res.data.status!==200)throw Error(res.data&&res.data.msg||'加入购物车失败');error.textContent='已加入购物车';return Axios.get('/cart').then(function(x){var n=(x.data&&x.data.data&&x.data.data.list||[]).length;localStorage.setItem('cartNum','cartNum-'+n)})}).catch(function(e){error.textContent=failure(e)}).finally(function(){busy=false;disabled(valid!==JSON.stringify(options()))})}
r.addEventListener('input',quote);r.querySelector('[data-add]').onclick=function(){order(false)};r.querySelector('[data-buy]').onclick=function(){order(true)};quote();
})();</script>
HTML;
    }
    public static function adminOptions(array $config)
    {
        $h='<h4>客户可选资源</h4><p class="kanglehost-note">基础套餐包含下方最小值；超出部分按每步单价计费。最小值必须等于上方基础规格。不限资源不可开启选配。宿主机产品ID模式采用宿主机固定套餐。</p><div class="kh-options-admin" style="display:grid;gap:16px">';
        $cycles=PurchaseConfig::CYCLES+['onetime'=>['一次性',0]];
        foreach(PurchaseConfig::FIELDS as $key=>$label) {
            $f=$config['option_limits'][$key]??[];
            $h.='<fieldset style="border:1px solid #ddd;padding:15px"><legend>'.self::e($label).'（'.self::UNITS[$key].'）</legend><label>开放选配 <select data-option="'.$key.'" data-rule="enabled"><option value="0">关闭</option><option value="1"'.(!empty($f['enabled'])?' selected':'').'>开启</option></select></label><div class="kanglehost-grid">';
            foreach(['min'=>'最小值（基础规格）','max'=>'最大值','step'=>'每步数量'] as $field=>$title) $h.='<div class="kanglehost-field"><label>'.$title.'</label><input data-option="'.$key.'" data-rule="'.$field.'" type="number" min="0" step="1" value="'.self::e($f[$field]??($field==='step'?1:$config[$key])).'"></div>';
            foreach($cycles as $code=>$meta) $h.='<div class="kanglehost-field"><label>'.$meta[0].'每步单价</label><input data-option="'.$key.'" data-price-cycle="'.$code.'" type="number" min="0" step="0.01" value="'.self::e($f['unit_prices'][$code]??0).'"></div>';
            $h.='</div></fieldset>';
        }
        return $h.'</div>';
    }
}
