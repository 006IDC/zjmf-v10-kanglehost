const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {JSDOM} = require('jsdom');

test('mobile plans delegate pricing to the selected product', () => {
    const template = readFileSync(__dirname + '/../kanglehost/template/clientarea/mobile/default/product_list.html', 'utf8');
    const {window} = new JSDOM(template);
    const plan = window.document.querySelector('.kanglehost-mobile-list__plan');
    assert.equal(plan.getAttribute('href'), '/cart/goods.htm?id={$product.id}');
    assert.match(plan.textContent, /查看价格/);
    assert.doesNotMatch(plan.textContent, /\$product\.price|0\.00|元/);
    window.close();
});
