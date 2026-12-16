const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const theme = path.join(__dirname, '../kanglehost/template/clientarea/pc/default');
const source = fs.readFileSync(path.join(theme, 'js/host_list.v1_0_0.js'), 'utf8');

test('stock host list loads after invalid storage and renders native states', async () => {
  const document = { getElementById() { return {}; } };
  const lang = { product_status7: '宽限期', product_status8: '保留期', common_cloud_text90: '正常' };
  let instance;
  let calls = 0;
  function Vue(options) {
    instance = { ...options.data(), ...options.methods };
    options.created.call(instance);
    this.$mount = () => {};
  }
  vm.runInNewContext(source, {
    document, lang, Vue, URLSearchParams, window: { lang, location: { search: '?m=kanglehost' } },
    asideMenu: {}, topMenu: {}, pagination: {}, productFilter: {}, batchRenewpage: {},
    localStorage: { getItem() { return '{invalid'; } },
    kangleHostList: async () => {
      calls++;
      return { data: { status: 200, data: { count: 2, list: [{ status: 'Grace' }, { status: 'Keep' }] } } };
    },
  });
  await new Promise(setImmediate);
  assert.equal(calls, 1);
  assert.equal(document.title, '虚拟主机');
  assert.equal(instance.params.m, 'kanglehost');
  assert.equal(instance.params.total, 2);
  assert.equal(instance.statusBadge(instance.hostList[0].status).text, '宽限期');
  assert.equal(instance.statusBadge(instance.hostList[1].status).text, '保留期');
  assert.equal(instance.statusBadge('Active').text, '正常');
  assert.equal(instance.statusBadge('Unknown').text, 'Unknown');
  assert.equal(instance.statusBadge('constructor').text, 'constructor');
  assert.equal(instance.statusBadge(null).text, '--');
  const page = fs.readFileSync(path.join(theme, 'product_list.html'), 'utf8');
  assert.match(page, /\{\{statusBadge\(row\.status\)\.text\}\}/);
});
