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
        $html .= '</dl>';
        if (!$eligible) return $html.'</section>';
        $html .= '<div class="kh-bill-mount" data-id="'.$id.'" data-product="'.$product.'" data-due="'.$due
            .'" data-name="'.$escape($host['name'] ?? '').'"></div></section>';
        return $html.<<<'HTML'
<script>
(function () {
    const slot = document.querySelector('.kh-bill-mount:not([data-bound])');
    if (!slot || typeof Vue === 'undefined' || typeof renewDialog === 'undefined' ||
        typeof payDialog === 'undefined' || typeof havePlugin !== 'function' || !havePlugin('IdcsmartRenew')) return;
    slot.dataset.bound = '1';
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
                on:{click:()=>this.$refs.quote.showRenew(false)}}, '续费')];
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
