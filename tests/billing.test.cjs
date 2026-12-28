const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {readFileSync} = require('node:fs');
const source = readFileSync(__dirname+'/../kanglehost/lib/KanglehostUi.php','utf8')
  .split('<script>')[1].split('</script>')[0];
function render(enabled, status, missing) {
  const slot = {dataset:{id:'230',product:'23',name:'demo',due:'1799952078'}};
  const calls = [];
  let root;
  const ctx = {
    document:{querySelector:()=>slot}, havePlugin:key=>key==='IdcsmartRenew'&&enabled,
    renewDialog:{}, payDialog:{}, autoRenew:{},
    Axios:{get:async url=>{calls.push(url);return {data:{status:200,data:{status}}};}},
    Vue:function(options){this.$mount=()=>{root={...options.data(),...options.methods,render:options.render};};}
  };
  if (missing) delete ctx[missing];
  vm.runInNewContext(source,ctx);
  return {root,calls,slot};
}
test('no renewal addon, no actions or status requests',()=>{
  for (const missing of [null,'Vue','renewDialog','payDialog','havePlugin']) {
    const {root,calls,slot}=render(Boolean(missing),1,missing);
    assert.equal(root,undefined);
    assert.deepEqual(calls,[]);
    assert.equal(slot.textContent,'在线续费暂不可用，请联系服务商。');
  }
});
test('reads native switch state, never assumes off for a failed result',async()=>{
  for (const value of [0,1,null]){
    const {root,calls}=render(true,value);
    await root.readAuto();
    assert.equal(root.auto,value);assert.equal(root.failed,value===null);
    assert.deepEqual(calls,['/host/230/renew/auto']);
  }
});
test('native quote carries a local title and total without changing the shared language pack',()=>{
  const {root}=render(true,0);
  for (const translated of [false,true]){
    const shared=Object.freeze(translated?{common_cloud_label11:'合計',other:'keep'}:{other:'keep'});
    const quote={lang:shared,renewTitle:'',showRenew(demand){
      assert.equal(demand,false);
      this.renewTitle=translated?'續費':undefined;
    }};
    root.$refs={quote};
    const h=(tag,attrs,children)=>({tag,attrs,children});
    root.render(h).children[0].attrs.on.click();
    assert.equal(quote.renewTitle,translated?'續費':'续费');
    assert.equal(quote.lang.common_cloud_label11,translated?'合計':'合计');
    assert.equal(quote.lang.other,'keep');
    if(!translated)assert.equal(shared.common_cloud_label11,undefined);
  }
});
