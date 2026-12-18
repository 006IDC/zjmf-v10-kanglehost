const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const {JSDOM} = require('jsdom');
const read = name => readFileSync(__dirname + '/../kanglehost/' + name, 'utf8');
const handler = read('template/admin/host_detail.html').match(/onclick="([^"]+)"[^>]*>进入 Kangle 管理/)[1];
const client = read('Kanglehost.php').split("<<<'JS'\nfunction credentials(password){")[1].split('var button=document.getElementById')[0];
for (const scheme of ['http','https']) {
    const url = scheme + '://panel.example.test/vhost/index.php?c=session&a=login';
    test('panel login form policy for '+scheme, async () => {
        const {window} = new JSDOM('<div><input name="passwd"><button></button></div>');
        const {document} = window;
        const sent = [];
        window.HTMLFormElement.prototype.submit = function(){sent.push([this.method,this.action])};
        window.open = () => ({close(){}});
        const ctx = {window,document,alert(){},setTimeout(fn){fn()},model:{id:7,token:'fixture'},
            Axios:{post:async()=>({data:{status:200,data:{url,username:'test',password:'fixture'}}})}};
        const button = document.querySelector('button');
        button.parentNode.setAttribute('data-panel-url',url);
        vm.runInNewContext('(function(){'+handler+'})',ctx).call(button);
        const login = vm.runInNewContext('function credentials(password){'+client+'\npanelLogin()',ctx);
        if (scheme === 'http') await assert.rejects(login);
        else await login;
        assert.deepEqual(sent,scheme === 'http' ? [] : [['post',url],['post',url]]);
        window.close();
    });
}
