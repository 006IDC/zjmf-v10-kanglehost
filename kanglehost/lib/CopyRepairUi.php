<?php
namespace server\kanglehost\lib;

/** Small native-admin product panel for a persisted failed Kangle copy. */
final class CopyRepairUi
{
    public static function render($productId)
    {
        try { $state=CopyRepair::state((int)$productId); }
        catch (\Throwable $ignored) { return ''; }
        if ($state['status']==='none') return '';
        $target=(int)$state['target_id'];
        $source=(int)$state['source_id'];
        if ($state['status']==='complete')
            return '<div class="kanglehost-config-panel" role="status">副本配置已补齐，请核对价格和库存后手工上架。</div>';
        if ($state['status']!=='failed') return '';
        $hidden=(int)$state['hidden']===1;
        $message='Kangle 副本 '.$target.' 的配置复制失败；来源商品 '.$source.'。副本'.($hidden?'已隐藏':'未隐藏且暂停购买').'。修复模块结构后可重试这份副本，成功后仍须核对价格和库存。';
        $action='var b=this,m=b.nextElementSibling;b.disabled=true;m.textContent="重试中...";Axios.post("/kanglehost/product/'.$target.'/copy_repair",{}).then(function(r){if(!r.data||r.data.status!==200)throw Error(r.data&&r.data.msg||"重试失败");m.textContent=r.data.msg;b.remove()}).catch(function(e){var d=e&&e.response&&e.response.data;m.textContent=d&&d.msg||e.message||"重试失败"}).finally(function(){if(b.isConnected)b.disabled=false})';
        $button='<button type="button" class="kanglehost-save" onclick="'.htmlspecialchars($action,ENT_QUOTES,'UTF-8').'">重试这份副本</button>';
        return '<div class="kanglehost-config-panel kh-copy-repair" role="alert" style="border:1px solid #f3b8b8;padding:16px;margin:16px 0;background:#fff7f7">'
            .'<p>'.htmlspecialchars($message,ENT_QUOTES,'UTF-8').'</p>'.$button.'<span class="kanglehost-msg"></span></div>';
    }
}
