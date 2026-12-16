<?php
namespace server\kanglehost\lib;

use think\facade\Db;
use think\facade\Cache;

/** Authenticated client request budget; shared DB lock makes cache accounting atomic. */
class ClientRequestGuard
{
    public function handle($request, \Closure $next)
    {
        $id=(int)get_client_id();
        if ($id <= 0) return json(['status'=>401,'msg'=>'请先登录']);
        $ok=self::consume($id,'all',60);
        if ($ok && strtoupper($request->method()) !== 'GET') $ok=self::consume($id,'write',20);
        if (!$ok) return json(['status'=>429,'msg'=>'操作过于频繁，请稍后重试'],429)->header(['Retry-After'=>'60']);
        return $next($request);
    }

    public static function consume($clientId,$scope,$limit)
    {
        $key='kh:rate:'.hash('sha256',(string)config('database.connections.mysql.prefix','idcsmart_').':'.$clientId.':'.$scope.':'.intdiv(time(),60));
        $lock=substr($key,0,64);
        try {
            $r=Db::query('SELECT GET_LOCK(?, 0) AS acquired',[$lock]);
            if (empty($r[0]['acquired'])) return false;
            try {
                $count=(int)Cache::get($key,0);
                if ($count >= $limit) return false;
                return Cache::set($key,$count+1,120) !== false;
            } finally { Db::query('SELECT RELEASE_LOCK(?)',[$lock]); }
        } catch (\Throwable $e) { return false; }
    }
}
