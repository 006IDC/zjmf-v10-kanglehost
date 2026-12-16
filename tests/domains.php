<?php
require __DIR__.'/../kanglehost/lib/KanglehostApi.php';
use server\kanglehost\lib\KanglehostApi;
class DomainTestApi extends KanglehostApi {
    public $binding = [];
    public static $calls = [];
    protected function request($action,$params=[]) {
        self::$calls[]=[$action,$params];
        if ($action==='info_vh' && $params===['name'=>'demo']) return $this->interpretResponse($action,$this->binding+['result'=>200]);
        throw new RuntimeException('Unexpected API call');
    }
    function test($raw=[]) {
        $clean=$this->interpretResponse('getvh',['result'=>200,'name'=>'demo','status'=>0,'domain'=>3]+$raw);
        foreach ($raw as $key=>$value) if (isset($clean['data'][$key])) throw new RuntimeException('unwanted field');
        return $this->boundDomains($clean['data']['name']);
    }
}
function sameDomain($actual,$want,$label) {
    if ($actual!==$want) throw new RuntimeException($label.' '.json_encode($actual));
    echo "PASS $label\n";
}
$a=new DomainTestApi([]);
$a->binding=['name'=>[['demo']],'host'=>[[]]];
sameDomain($a->test(),[],'empty binding list is distinct from a failed request');
sameDomain(DomainTestApi::$calls,[['info_vh',['name'=>'demo']]],'only the verified account is queried');
$a->binding=['name'=>[['demo']],'host'=>[["demo.free.example.org\nwww.example.org|/wwwroot/sub\r\nwww.example.org\n"],['192.0.2.4'],['<img>']]];
sameDomain($a->test(['cname'=>'edge.example.org','gift_domain'=>'demo.free.example.org','cname_host'=>'*.edge.example.org','vhost_domain'=>'free.example.org']),['demo.free.example.org','www.example.org'],'all actual bindings are kept without classifying or exposing directories');
$a->binding['name']=[['another']];
sameDomain($a->test(),null,'wrong account');
$a->binding=['result'=>500];
sameDomain($a->test(),null,'failed lookup');
$a->binding=['name'=>[['demo']]];
sameDomain($a->test(),null,'missing bindings');
