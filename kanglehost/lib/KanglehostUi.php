<?php
namespace server\kanglehost\lib;
final class KanglehostUi
{
    /** Use the host snapshot supplied by V10. Only the native components quote and submit orders. */
    public static function billing($host)
    {
        $id = (int)($host['id'] ?? 0);
        $product = (int)($host['product_id'] ?? 0);
        $type = (string)($host['billing_cycle'] ?? '');
        $recurring = in_array($type, ['recurring_prepayment', 'recurring_postpaid'], true);
        $eligible = $recurring && $id > 0 && $product > 0 && empty($host['renew_forbidden']) && empty($host['change_billing_cycle_id'])
            && in_array($host['status'] ?? '', ['Active','Suspended'], true);
        $due = (int)($host['due_time'] ?? 0);
        $started = (int)($host['active_time'] ?? 0);
        $cycle = ['free'=>'免费','onetime'=>'一次性'][$type] ?? ($host['billing_cycle_name'] ?? '');
        $fields = [
            '开通时间' => $started > 0 ? date('Y-m-d H:i:s', $started) : '—',
            '到期时间' => $due > 0 ? date('Y-m-d H:i:s', $due) : (in_array($type, ['free','onetime'], true) ? '长期有效' : '—'),
            '计费周期' => $cycle ?: '—',
        ];
        if ($recurring) {
            $amount = $host['renew_amount'] ?? null;
            $fields['续费金额'] = is_numeric($amount)
                ? configuration('currency_prefix').number_format((float)$amount, 2, '.', '').configuration('currency_suffix')
                : '—';
        }
        $escape = static function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $html = '<section class="kh-billing"><h3 class="kh-detail-section-title">服务与费用</h3><dl>';
        foreach ($fields as $key => $text) {
            $html .= '<div><dt>'.$key.'</dt><dd>'.$escape($text).'</dd></div>';
        }
        $html .= '</dl>'.self::upgrade($host).self::unsubscribe($host);
        if (!$eligible) return $html.'</section>';
        $html .= '<div class="kh-bill-mount" data-id="'.$id.'" data-product="'.$product.'" data-due="'.$due
            .'" data-name="'.$escape($host['name'] ?? '').'"></div></section>';
        return $html.<<<'HTML'
<script>
(function () {
    const slot = document.querySelector('.kh-bill-mount:not([data-bound])');
    if (!slot) return;
    slot.dataset.bound = '1';
    if (typeof Vue === 'undefined' || typeof renewDialog === 'undefined' ||
        typeof payDialog === 'undefined' || typeof havePlugin !== 'function' || !havePlugin('IdcsmartRenew')) {
        slot.textContent = '在线续费暂不可用，请联系服务商。';
        return;
    }

    const id = Number(slot.dataset.id);
    const props = {id, productId:Number(slot.dataset.product), instanceName:slot.dataset.name,
        currentDueTime:Number(slot.dataset.due)};
    const refresh = () => window.location.reload();
    new Vue({
        data: () => ({auto:null, failed:false}),
        mounted() { this.readAuto(); },
        methods: {
            async readAuto() {
                this.auto = null;
                this.failed = false;
                if (typeof autoRenew === 'undefined') return;
                try {
                    const result = await Axios.get('/host/' + id + '/renew/auto');
                    const data = result.data;
                    if (!data || data.status !== 200 || !data.data || ![0,1,'0','1'].includes(data.data.status)) {
                        throw new Error('自动续费状态不可用');
                    }
                    this.auto = Number(data.data.status);
                } catch (_) { this.failed = true; }
            }
        },
        render(h) {
            const actions = [h('button', {attrs:{type:'button'}, class:'kh-renew-button',
                on:{click:()=>{
                    const quote = this.$refs.quote;
                    // V10's default theme expects two labels normally supplied by cloud modules.
                    if (quote.lang && !quote.lang.common_cloud_label11) {
                        quote.lang = Object.assign({}, quote.lang, {common_cloud_label11:'合计'});
                    }
                    quote.showRenew(false);
                    if ('renewTitle' in quote && !quote.renewTitle) quote.renewTitle = '续费';
                }}}, '续费')];
            if (this.auto !== null) {
                actions.push(h('span', {class:'kh-auto'}, ['自动续费',
                    h(autoRenew, {props:{id,isAutoRenew:this.auto}, on:{update:this.readAuto}})]));
            } else if (this.failed) {
                actions.push(h('button', {attrs:{type:'button'}, class:'kh-auto-retry',
                    on:{click:this.readAuto}}, '重新读取自动续费状态'));
            }
            return h('div', {class:'kh-billing-actions'}, actions.concat([
                h(renewDialog, {ref:'quote', props, on:{
                    'renew-pay':orderId=>this.$refs.payment.showPayDialog(orderId),
                    'renew-success':refresh
                }}),
                h(payDialog, {ref:'payment', on:{payok:refresh}})
            ]));
        }
    }).$mount(slot);
})();
</script>
HTML;
    }

    /** V10 owns the quote, order, payment and settlement for a product change. */
    public static function upgrade($host)
    {
        $id = (int)($host['id'] ?? 0);
        if ($id <= 0 || (int)($host['product_id'] ?? 0) <= 0 || ($host['status'] ?? '') !== 'Active' || ($host['billing_cycle'] ?? '') !== 'recurring_prepayment'
            || (int)($host['due_time'] ?? 0) <= time() || !empty($host['change_billing_cycle_id'])) return '';
        $escape = static function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
        $currencyPrefix=$escape(configuration('currency_prefix'));
        $currencySuffix=$escape(configuration('currency_suffix'));
        return '<style>.kh-upgrade{display:inline-block;margin:12px 14px 12px 0}.kh-upgrade dialog{box-sizing:border-box;width:460px;max-width:calc(100vw - 24px);padding:24px;border:1px solid #dbe2ec;border-radius:10px;color:#172b4d;box-shadow:0 16px 48px #152a4c30}.kh-upgrade dialog::backdrop{background:#0f1e3680}.kh-upgrade dialog label,.kh-upgrade dialog p{display:block;margin:12px 0}.kh-upgrade dialog select{display:block;width:100%;margin-top:8px;padding:8px}.kh-upgrade [data-spec]{padding-left:22px}.kh-upgrade [data-message]{display:block;font-size:12px}</style><div class="kh-upgrade" data-id="'.$id.'" data-prefix="'.$currencyPrefix.'" data-suffix="'.$currencySuffix.'"><button type="button" class="kh-renew-button" data-open>升降配</button><span data-message role="status"></span><dialog aria-label="升降配"><h3>升降配</h3><label>目标套餐 <select data-target></select></label><p data-quote role="status">请选择目标套餐查看报价。</p><ul data-spec></ul><p>降配不自动退差价，退款请联系服务商审核。缩容会直接降低空间额度，系统不检查已用空间。请先备份并确认用量不超过新额度，以免无法写入文件。</p><button type="button" data-cancel>取消</button><button type="button" data-submit disabled>确认下单</button></dialog><div data-payment></div></div>'.<<<'HTML'
<script>(function(){
var root=document.querySelector('.kh-upgrade:not([data-bound])');if(!root)return;root.dataset.bound='1';
var id=Number(root.dataset.id),select=root.querySelector('[data-target]'),quote=root.querySelector('[data-quote]'),spec=root.querySelector('[data-spec]'),message=root.querySelector('[data-message]'),submit=root.querySelector('[data-submit]'),dialog=root.querySelector('dialog'),price=null,busy=false,payment=null,orderStarted=false,quoteRevision=0;
function error(e){var data=e&&e.response&&e.response.data||e&&e.data;return data&&data.msg||e&&e.message||'请求失败'}
function accepted(response){var data=response&&response.data;if(!data||data.status!==200)throw Error(data&&data.msg||'请求失败');return data.data||{}}
function readAmount(value){
 if(typeof value!=='string'&&typeof value!=='number')return NaN;
 const text=String(value);
 if(!/^-?[0-9]+(?:\.[0-9]{1,2})?$/.test(text))return NaN;
 const n=Number(text);
 return Number.isSafeInteger(Math.round(n*100))?n:NaN
}
function money(n){return root.dataset.prefix+n.toFixed(2)+root.dataset.suffix}
function pending(text){message.textContent=text;quote.textContent=text}
function show(){if(dialog.showModal)dialog.showModal();else dialog.setAttribute('open','')}
function close(){if(dialog.close)dialog.close();else dialog.removeAttribute('open')}
function load(){if(busy||orderStarted){if(orderStarted)message.textContent='请先核对刚提交的变配订单，勿重复下单。';return}busy=true;message.textContent='正在读取可选套餐…';Axios.get('/host/'+id+'/product_upgrade').then(accepted).then(function(data){
  select.replaceChildren();var list=Array.isArray(data.list)?data.list:[];
  list.forEach(function(item){var option=document.createElement('option');option.value=String(item.id);option.textContent=item.name||('套餐 '+item.id);select.appendChild(option)});
  if(!list.length){message.textContent='当前没有可升降配套餐。';return}
  message.textContent='';show();return change();
}).catch(function(e){message.textContent=error(e)}).finally(function(){busy=false})}
function change(){var revision=++quoteRevision;price=null;submit.disabled=true;spec.replaceChildren();quote.textContent='正在计算报价…';var target=Number(select.value);
 if(!Number.isSafeInteger(target)||target<=0){quote.textContent='请选择目标套餐。';return Promise.resolve()}
 return Axios.post('/host/'+id+'/product_upgrade/price',{product_id:target}).then(accepted).then(function(data){
  if(revision!==quoteRevision||Number(select.value)!==target)return;
  var difference=readAmount(data.price_difference??data.amount),renew=readAmount(data.renew_price);
  if(!Number.isFinite(difference)||difference<0||!Number.isFinite(renew)||renew<0)throw Error('报价数据不完整');
  price={target:target,difference:difference};
  (Array.isArray(data.preview)?data.preview:[]).forEach(function(item){if(!item||!item.name)return;var li=document.createElement('li');li.textContent=String(item.name)+'：'+String(item.value??'');spec.appendChild(li)});
  quote.textContent='本次补差价 '+money(difference)+'，变配后续费价 '+money(renew)+'。请在下单前确认目标套餐资源。';
  submit.disabled=false;
 }).catch(function(e){if(revision===quoteRevision&&Number(select.value)===target)quote.textContent=error(e)})}
function showPayment(orderId){if(typeof Vue==='undefined'||typeof payDialog==='undefined'){pending('订单已创建，请到订单中心完成付款。');return}
 if(!payment){payment=new Vue({render:function(h){return h(payDialog,{ref:'pay',on:{payok:function(){pending('付款已完成，变配可能仍在执行，请刷新产品详情核对。')}}})}}).$mount();root.querySelector('[data-payment]').appendChild(payment.$el)}
 payment.$refs.pay.showPayDialog(orderId)}
function order(){if(busy||orderStarted||!price||Number(select.value)!==price.target)return;
 if(price.difference>0&&(typeof Vue==='undefined'||typeof payDialog==='undefined')){quote.textContent='支付组件暂不可用，请联系服务商。';return}
 busy=true;orderStarted=true;submit.disabled=true;select.disabled=true;quote.textContent='正在创建变配订单…';
 Axios.post('/host/'+id+'/product_upgrade/order',{product_id:price.target}).then(accepted).then(function(data){
  var orderId=Number(data.id),amount=readAmount(data.amount);
  if(!Number.isSafeInteger(orderId)||orderId<=0||!Number.isFinite(amount))throw Error('订单结果待核实，请勿重复下单');
  close();price=null;
  if(amount>0){message.textContent='订单已创建，请完成补差价 '+money(amount)+'。付款后刷新产品详情核对结果。';showPayment(orderId)}
  else message.textContent='变配订单已提交，请稍后刷新产品详情核对结果。降配不自动退差价，退款请联系服务商审核。';
 }).catch(function(e){quote.textContent=error(e)+'。订单结果待核实，请勿重复下单。请查看订单中心或联系服务商。'}).finally(function(){busy=false})}
root.querySelector('[data-open]').addEventListener('click',load);select.addEventListener('change',change);submit.addEventListener('click',order);root.querySelector('[data-cancel]').addEventListener('click',close);
})();</script>
HTML;
    }

    /** Uses the V10 refund addon's own eligibility, form and verification. */
    public static function unsubscribe($host)
    {
        $id=(int)($host['id'] ?? 0);
        if($id<=0 || ($host['status'] ?? '') !== 'Active' || !empty($host['change_billing_cycle_id'])) return '';
        $model=json_encode(['id'=>$id,'due_time'=>(int)($host['due_time'] ?? 0),'change_billing_cycle_id'=>0],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        return '<div class="kh-unsubscribe" data-id="'.$id.'"><p>整机退订可能停用主机并删除站点文件，请先备份。仅调整资源请使用升降配。</p><div data-native></div><span data-message role="status"></span></div>'
            .'<script>(function(hostData){'.<<<'JS'
var root=document.querySelector('.kh-unsubscribe:not([data-bound])');if(!root)return;root.dataset.bound='1';
if(typeof Vue==='undefined'||typeof unsubscribe==='undefined'||typeof securityVerification==='undefined'||typeof refundPage!=='function'||typeof refund!=='function'||typeof cancelRefund!=='function'||typeof havePlugin!=='function'||!havePlugin('IdcsmartRefund')){root.hidden=true;return}
var id=hostData.id,message=root.querySelector('[data-message]');
Axios.get('/refund/host/'+id+'/refund').then(function(res){var data=res&&res.data;if(!data||data.status!==200)throw Error(data&&data.msg||'退订状态读取失败');return data.data&&data.data.refund||null}).then(function(refundData){
 new Vue({render:function(h){return h(unsubscribe,{props:{id:id,hostData:hostData,extraCondition:true,refundData:refundData,appendToBody:true},on:{'refresh-refund-msg':function(){window.location.reload()}}})}}).$mount(root.querySelector('[data-native]'));
}).catch(function(e){message.textContent=e&&e.data&&e.data.msg||e&&e.message||'退订状态读取失败'});
JS
            .'})('.$model.');</script>';
    }

    public static function provisionNotice($notice)
    {
        $messages = [
            '未付款'=>'请在原订单完成付款。已付款请稍后刷新页面，请勿重复支付。',
            '开通中'=>'主机正在开通，请勿重复下单。稍后刷新页面查看进度，长时间未开通请联系服务商。',
            '开通待核实'=>'请联系服务商核对原订单，请勿重复下单。',
        ];
        $text = $messages[$notice];
        return '<div class="kh-provision"><p role="status">'.$text.'</p>'
            . '<button type="button" onclick="window.location.reload()">刷新页面</button></div>';
    }

    public static function renderClient(array $model)
    {
        $id=(int)$model['host_id'];$active=!empty($model['active']);
        $html='<div class="kh-controls" data-host-id="'.$id.'" data-active="'.($active?'1':'0').'"><style>.kh-controls{margin:0;padding:0;border:0;background:transparent}.kh-controls>div{display:flex;align-items:center;flex-wrap:wrap;gap:8px}.kh-controls button{min-height:36px;margin:0;padding:7px 14px;border:1px solid #e0e6f0;border-radius:6px;background:#fff;color:#405575;font:inherit;font-size:13px;line-height:20px;cursor:pointer}.kh-controls button:hover{background:#f3f6fc;border-color:#a8bee7}.kh-controls .kanglehost-panel-button{padding:7px 20px;border-color:#2563dc;background:#2563dc;color:#fff;font-weight:600}.kh-controls .kanglehost-panel-button:hover{background:#1d4fba;color:#fff}.kh-controls [data-action="status"]{border-color:transparent;color:#69788f}.kh-controls [data-action="off"]{color:#b44141}.kh-controls button:disabled{opacity:.45;cursor:not-allowed}.kh-controls button:focus-visible{outline:2px solid #2563dc;outline-offset:3px}.kh-controls [data-runtime]{display:none}.kh-controls [data-message]{display:block;min-height:18px;margin-top:8px;color:#69788f;font-size:12px}.kh-controls dialog{width:380px;max-width:calc(100vw - 32px);padding:24px;border:1px solid #edf0f5;border-radius:12px;color:#172b4d;box-shadow:0 18px 60px rgba(21,42,76,.18)}.kh-controls dialog::backdrop{background:rgba(15,30,54,.35)}.kh-controls dialog h3{margin:0 0 20px;font-size:18px}.kh-controls dialog label{display:block;margin:16px 0;color:#405575;font-size:13px}.kh-controls dialog input{box-sizing:border-box;width:100%;padding:9px 12px;border:1px solid #dbe2ec;border-radius:5px;display:block;margin-top:8px}.kh-controls [data-confirm]{background:#2563dc;color:white;border-color:#2563dc}.kh-controls [hidden]{display:none!important}@media(max-width:600px){.kh-controls button{min-height:38px;padding:8px 12px}}</style><strong data-runtime>状态待刷新</strong><div>';
        if (!empty($model['panel_available']) && $active) $html.='<button type="button" id="kangle-panel-login-'.$id.'" class="kanglehost-panel-button" data-v10-capability-action="panel_login" data-v10-capability-trigger="click">进入Kangle管理</button>';
        $html.='<button type="button" data-action="status">刷新状态</button>';
        foreach(['on'=>'开启','off'=>'关闭','reset_password'=>'重置密码'] as $action=>$label) $html.='<button type="button" data-action="'.$action.'"'.($active?'':' disabled').'>'.$label.'</button>';
        $html.='</div><span data-message role="status"></span><dialog><form method="dialog"><h3 data-title>确认操作</h3><label data-new-label hidden>新主机密码<input type="password" data-new minlength="8" maxlength="64" autocomplete="new-password"></label><label data-operate-label hidden>账户操作密码<input type="password" data-operate autocomplete="off"></label><button value="cancel">取消</button><button type="button" data-confirm>确认</button></form></dialog></div>';
        return $html.<<<'HTML'
<script>(function(){window.khRequestOperatePassword=function(){return new Promise(function(resolve,reject){var d=document.createElement('dialog');d.innerHTML='<form method="dialog"><label>账户操作密码<input type="password" autocomplete="off" required></label><button value="cancel">取消</button><button value="ok">确认</button></form>';document.body.appendChild(d);d.addEventListener('close',function(){var v=d.querySelector('input').value;d.querySelector('input').value='';d.remove();if(d.returnValue==='ok'&&v)resolve(v);else reject(Error('已取消验证'))},{once:true});d.showModal()})};var root=document.querySelector('.kh-controls:not([data-bound])');if(!root||root.dataset.bound)return;root.dataset.bound='1';var id=root.dataset.hostId,msg=root.querySelector('[data-message]'),runtime=root.querySelector('[data-runtime]'),dialog=root.querySelector('dialog'),busy=false,pending=null;function disabled(value){root.querySelectorAll('[data-action]').forEach(function(b){b.disabled=value||(root.dataset.active!=='1'&&b.dataset.action!=='status')})}function fail(e){return e&&e.data&&e.data.msg||e&&e.response&&e.response.data&&e.response.data.msg||e&&e.message||'请求失败'}function ask(action,body,operate){pending={action:action,body:body};root.querySelector('[data-title]').textContent=action==='reset_password'?'重置主机密码':action==='on'?'确认开启主机':'确认关闭主机';root.querySelector('[data-new-label]').hidden=action!=='reset_password'||operate;root.querySelector('[data-operate-label]').hidden=!operate;dialog.showModal()}
function showDomains(domains){
    var detail=root.closest('.kanglehost-client-detail');
    var el=detail && detail.querySelector('[data-kh-domain="bound"]');
    if(!el)return;
    var list=domains && domains.bound;
    el.textContent=Array.isArray(list) ? (list.join('、') || '暂未绑定') : '暂无法查询';
}
function showStatus(data){showDomains(data.domains);runtime.textContent=data.status_name||'状态未知';var badge=document.querySelector('.kh-detail-head .kh-status');if(badge){badge.textContent=runtime.textContent;badge.className='kh-status '+(data.status_class||'')}}
function run(action,body){if(busy)return;busy=true;disabled(true);msg.textContent='处理中…';var req=action==='status'?Axios.get('/kanglehost/'+id+'/status'):Axios.post('/kanglehost/'+id+'/'+action,body||{});return req.then(function(res){var b=res.data;if(!b||b.status!==200){if(b&&b.data&&b.data.operate_password){ask(action,body||{},true);return}throw Error(b&&b.msg||'操作失败')}if(action==='status'){showStatus(b.data)}else{msg.textContent=b.msg||'操作成功';Axios.get('/kanglehost/'+id+'/status').then(function(s){if(s.data.status===200)showStatus(s.data.data)})}msg.textContent=b.msg||'操作成功'}).catch(function(e){var b=e&&e.data||e&&e.response&&e.response.data;if(b&&b.data&&b.data.operate_password){ask(action,body||{},true);return}if(action==='status')showDomains(null);msg.textContent=fail(e)}).finally(function(){busy=false;disabled(false)})}
root.addEventListener('click',function(e){var a=e.target.dataset.action;if(!a)return;if(a==='status')run(a,{});else ask(a,{},false)});root.querySelector('[data-confirm]').onclick=function(){if(!pending)return;var body=pending.body;if(!root.querySelector('[data-new-label]').hidden){var p=root.querySelector('[data-new]').value;if(!/^[\x21-\x7e]{8,64}$/.test(p)){msg.textContent='密码须为8至64位，不能包含空格';return}body.password=p}if(!root.querySelector('[data-operate-label]').hidden)body.client_operate_password=root.querySelector('[data-operate]').value;var a=pending.action;dialog.close();root.querySelector('[data-new]').value='';root.querySelector('[data-operate]').value='';run(a,body)};run('status',{});
})();</script>
HTML;
    }
}
