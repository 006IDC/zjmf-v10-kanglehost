const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {JSDOM} = require('jsdom');
const source = readFileSync(__dirname+'/../kanglehost/lib/KanglehostOrderUi.php','utf8');
const start=source.indexOf('<script>(function(){');
assert.ok(start>0);
const script=source.slice(start+8,source.indexOf('</script>',start));
async function quote(data) {
  const dom=new JSDOM('<div class="kh-order" data-product-id="1"><select data-cycle><option value="monthly">月付</option></select><p data-price></p><p data-error></p><div data-summary></div><button data-buy disabled></button><button data-add disabled></button></div>',{runScripts:'outside-only',url:'https://fixture.invalid'});
  const w=dom.window;
  w.Axios={post:async()=>({data:{status:200,data:{billing_cycle:'月付',...data}}})};
  w.eval(script);await new Promise(resolve=>setImmediate(resolve));
  const result=[...w.document.querySelectorAll('button')].map(b=>b.disabled);
  result.push(w.document.querySelector('[data-price]').textContent);
  w.close();return result;
}
test('new purchase blocks both buttons for an invalid unit price or total',async()=>{
  for (const invalid of [null,'',' ',true,false,[],{},'-2','1e2','1.111']){
    for (const data of [{price:invalid},{price:'10',price_total:invalid}]){
      assert.deepEqual(await quote(data),[true,true,'暂时无法报价'],JSON.stringify(data));
    }
  }
});
test('zero price and explicit discounted total are valid',async()=>{
  assert.deepEqual(await quote({price:0}),[false,false,'0.00 / 月付']);
  assert.deepEqual(await quote({price:'10.00',price_total:'8.90'}),[false,false,'8.90 / 月付']);
});
