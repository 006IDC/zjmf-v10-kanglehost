const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {readFileSync} = require('node:fs');
const source = readFileSync(__dirname+'/../kanglehost/lib/KanglehostUi.php','utf8')
  .split('<script>')[1].split('</script>')[0];
function render(enabled, status) {
  const slot = {dataset:{id:'230',product:'23',name:'demo',due:'1799952078'}};
  const calls = [];
  let root;
  const ctx = {
    document:{querySelector:()=>slot}, havePlugin:key=>key==='IdcsmartRenew'&&enabled,
    renewDialog:{}, payDialog:{}, autoRenew:{},
    Axios:{get:async url=>{calls.push(url);return {data:{status:200,data:{status}}};}},
    Vue:function(options){this.$mount=()=>{root={...options.data(),...options.methods,render:options.render};};}
  };
  vm.runInNewContext(source,ctx);
  return {root,calls};
}
test('no renewal addon, no actions or status requests',()=>{
  const {root,calls}=render(false,1);
  assert.equal(root,undefined);assert.deepEqual(calls,[]);
});
test('reads native switch state, never assumes off for a failed result',async()=>{
  for (const value of [0,1,null]){
    const {root,calls}=render(true,value);
    await root.readAuto();
    assert.equal(root.auto,value);assert.equal(root.failed,value===null);
    assert.deepEqual(calls,['/host/230/renew/auto']);
  }
});
