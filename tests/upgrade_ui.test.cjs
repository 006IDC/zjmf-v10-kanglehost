const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {readFileSync} = require('node:fs');
const {JSDOM} = require('jsdom');
const source = readFileSync(__dirname+'/../kanglehost/lib/KanglehostUi.php','utf8');
const begin = source.indexOf('<script>(function(){\nvar root=document.querySelector(\'.kh-upgrade');
assert.ok(begin>0);
const script = source.slice(begin+8,source.indexOf('</script>',begin));
const settle = async () => {for(let i=0;i<8;i++)await new Promise(resolve=>setImmediate(resolve));};
function mount(offers, quote, order, payment = true) {
  const dom = new JSDOM('<div class="kh-upgrade" data-id="230" data-prefix="¥" data-suffix="元"><button data-open>升降配</button><span data-message></span><dialog><select data-target></select><p data-quote></p><ul data-spec></ul><button data-cancel>取消</button><button data-submit disabled>确认下单</button></dialog><div data-payment></div></div>');
  const root = dom.window.document.querySelector('.kh-upgrade');
  const calls=[];
  const context={document:dom.window.document, Number, Array, Error, Promise,
    Axios:{get:async url=>{calls.push(['get',url]);return {data:{status:200,data:{list:offers}}}},
      post:async(url,data)=>{calls.push(['post',url,data.product_id]);return {data:{status:200,data:url.endsWith('/price')?quote:order}}}},
    Vue:payment?function(opts){this.$refs={pay:{showPayDialog:id=>calls.push(['payment',id])}};this.$el=dom.window.document.createElement('div');this.$mount=()=>this;}:undefined,
    payDialog:payment?{}:undefined};
  vm.runInNewContext(script,context);
  const click=key=>root.querySelector(key).click();
  return {root,calls,click};
}
test('customer sees native quote, creates one paid order, opens payment dialog',async()=>{
  const {root,calls,click}=mount([{id:24,name:'高级套餐'}],{price_difference:'6.50',renew_price:'16.40'},{id:555,amount:'6.50'});
  click('[data-open]');await settle();
  assert.equal(root.querySelector('[data-target]').value,'24');
  assert.match(root.querySelector('[data-quote]').textContent,/¥6\.50元.*¥16\.40元/);
  click('[data-submit]');click('[data-submit]');await settle();
  assert.deepEqual(calls,[['get','/host/230/product_upgrade'],['post','/host/230/product_upgrade/price',24],['post','/host/230/product_upgrade/order',24],['payment',555]]);
  assert.match(root.querySelector('[data-message]').textContent,/完成补差价/);
});
test('zero amount order reports pending and no automatic refund',async()=>{
  const {root,calls,click}=mount([{id:22,name:'低档'}],{price_difference:0,renew_price:'6.00'},{id:556,amount:0});
  click('[data-open]');await settle();click('[data-submit]');await settle();
  assert.equal(calls.filter(row=>row[0]==='payment').length,0);
  assert.match(root.querySelector('[data-message]').textContent,/待.*核对|稍后刷新/);
  assert.match(root.querySelector('[data-message]').textContent,/不自动退差价/);
});
test('missing payment component keeps paid order unsubmitted',async()=>{
  const {root,calls,click}=mount([{id:24,name:'高级套餐'}],{price_difference:6.5,renew_price:16.4},{id:557,amount:6.5},false);
  click('[data-open]');await settle();click('[data-submit]');await settle();
  assert.equal(calls.filter(row=>row[0]==='post'&&row[1].endsWith('/order')).length,0);
  assert.match(root.querySelector('[data-quote]').textContent,/支付组件暂不可用/);
});

test('negative native order amount is a submitted downgrade with no payment',async()=>{
  const {root,calls,click}=mount([{id:22,name:'低档'}],{price_difference:0,renew_price:'6.00',preview:[{name:'网页空间',value:'7 MB'}]},{id:558,amount:'-3.90'});
  click('[data-open]');await settle();
  assert.match(root.querySelector('[data-spec]').textContent,/网页空间：7 MB/);
  click('[data-submit]');await settle();
  assert.equal(calls.filter(row=>row[0]==='payment').length,0);
  assert.match(root.querySelector('[data-message]').textContent,/退款请联系服务商审核/);
});

test('ambiguous order response stays locked to avoid duplicate charge',async()=>{
  const {root,calls,click}=mount([{id:24,name:'高级套餐'}],{price_difference:6.5,renew_price:16.4},{},true);
  click('[data-open]');await settle();click('[data-submit]');await settle();click('[data-submit]');await settle();
  assert.equal(calls.filter(row=>row[1]?.endsWith('/order')).length,1);
  assert.equal(root.querySelector('[data-target]').disabled,true);
  assert.match(root.querySelector('[data-quote]').textContent,/订单结果待核实，请勿重复下单/);
});
const unsubscribeStart=source.indexOf('<script>(function(hostData){');
assert.ok(unsubscribeStart>0);
const unsubscribeScript='(function(hostData){'+source.slice(source.indexOf('\n',unsubscribeStart)+1,source.indexOf('\nJS\n',unsubscribeStart))+'})(hostData);';
test('native unsubscribe mounts only with addon and dependencies, preserving null refund',async()=>{
  const dom=new JSDOM('<div class="kh-unsubscribe"><p>整机退订可能删除文件，请先备份</p><div data-native></div><span data-message></span></div>');
  const root=dom.window.document.querySelector('.kh-unsubscribe');
  const hostData={id:230,due_time:1800000000,change_billing_cycle_id:0};
  const calls=[];
  const context={document:dom.window.document,hostData,window:{location:{reload:()=>calls.push('refresh')}},
    Vue:function(opts){this.$mount=()=>{const vnode=opts.render((tag,options)=>({tag,options}));calls.push(vnode.options.props);return this}},
    unsubscribe:{},securityVerification:{},refundPage:()=>{},refund:()=>{},cancelRefund:()=>{},havePlugin:()=>true,
    Axios:{get:async url=>{calls.push(url);return {data:{status:200,data:{refund:null}}}}}};
  vm.runInNewContext(unsubscribeScript,context);await settle();
  assert.equal(calls[0],'/refund/host/230/refund');
  assert.equal(calls[1].refundData,null);assert.equal(calls[1].appendToBody,true);
  assert.equal(root.hidden,false);
  calls.length=0;delete context.refundPage;
  const second=new JSDOM('<div class="kh-unsubscribe"><div data-native></div><span data-message></span></div>');
  context.document=second.window.document;vm.runInNewContext(unsubscribeScript,context);await settle();
  assert.equal(second.window.document.querySelector('.kh-unsubscribe').hidden,true);
  assert.deepEqual(calls,[]);
});

test('empty or invalid monetary fields never enable confirmation',async()=>{
  for(const bad of [null,'',' ',false,[],{},'1e2','1.234','-1.00']){
    for(const q of [{amount:bad,renew_price:9.9},{amount:10,renew_price:bad}]){
      const {root,click,calls}=mount([{id:11,name:'B'}],q,{id:8,amount:0});
      click('[data-open]');await settle();
      assert.equal(root.querySelector('[data-submit]').disabled,true,JSON.stringify(q));
      assert.match(root.querySelector('[data-quote]').textContent,/报价数据不完整/);
      click('[data-submit]');await settle();
      assert.equal(calls.some(x=>x[1]?.endsWith('/order')),false);
    }
  }
});
test('unknown order amount is not a free downgrade or a reason to resubmit',async()=>{
  for(const amount of [null,' ',false,[],undefined]){
    const {root,click,calls}=mount([{id:11,name:'B'}],{amount:'10.00',renew_price:'19.90'},{id:41,amount});
    click('[data-open]');await settle();click('[data-submit]');await settle();
    assert.match(root.querySelector('[data-quote]').textContent,/订单结果待核实/);
    assert.equal(calls.some(x=>x[0]==='payment'),false);
    assert.equal(root.querySelector('[data-submit]').disabled,true);
    assert.doesNotMatch(root.querySelector('[data-message]').textContent,/订单已提交/);
  }
});
