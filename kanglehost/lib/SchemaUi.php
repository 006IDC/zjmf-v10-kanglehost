<?php
namespace server\kanglehost\lib;

class SchemaUi
{
    public static function render($productId, array $report)
    {
        $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        $ready = !empty($report['ready']);
        $message = $ready ? '结构完整，可保存套餐和接受订单。' : '结构未就绪，请先完成升级再开放购买。';
        $details = array_merge($report['missing'] ?? [], $report['conflicts'] ?? []);
        if (!empty($report['error'])) $details[] = $report['error'];
        $html = '<section class="kh-schema" style="margin:24px;padding:20px;border:1px solid '.($ready ? '#d8e8ff' : '#e9c68d').';border-radius:6px;background:#fff;color:#1f2329;line-height:1.8">';
        $html .= '<strong>Kangle '.$e($report['version'] ?? '').' · '.($ready ? '结构检查通过' : '需要升级数据库结构').'</strong><p>'.$message.'</p>';
        if ($details) $html .= '<p style="overflow-wrap:anywhere">'.$e(implode('；', $details)).'</p>';
        $html .= '<p>页面上方的“保存”只保存接口绑定。请使用这里的“升级模块结构”；套餐参数使用下方“保存销售套餐”。覆盖模块文件后，还需在 V10 应用列表完成本地升级登记。</p>';
        $html .= '<button type="button" data-kh-upgrade style="padding:6px 16px;border:1px solid #0052d9;border-radius:4px;background:#0052d9;color:white;cursor:pointer">'.($ready ? '重新检查并升级' : '升级模块结构').'</button><span role="status" aria-live="polite" data-kh-schema-msg style="margin-left:12px;overflow-wrap:anywhere"></span>';
        $html .= '<script>(function(){var r=document.querySelector(".kh-schema"),b=r.querySelector("[data-kh-upgrade]"),m=r.querySelector("[data-kh-schema-msg]");b.onclick=function(){b.disabled=true;m.textContent="正在升级，请勿重复提交…";Axios.post("/kanglehost/product/'.(int)$productId.'/upgrade",{}).then(function(res){var body=res.data;if(!body||body.status!==200||!body.data||!body.data.ready)throw Error(body&&body.msg||"结构核验未通过");m.textContent=body.msg;location.reload()}).catch(function(e){m.textContent=e&&e.response&&e.response.data&&e.response.data.msg||e&&e.data&&e.data.msg||e&&e.message||"升级失败，请重试"}).finally(function(){b.disabled=false})}})();</script></section>';
        return $html;
    }
}
