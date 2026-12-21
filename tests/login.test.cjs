const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const {JSDOM} = require('jsdom');
const read = name => readFileSync(__dirname + '/../kanglehost/' + name, 'utf8');
const client = read('Kanglehost.php').split("<<<'JS'\nfunction credentials(password){")[1].split('var button=document.getElementById')[0];
for (const scheme of ['http','https']) {
    const url = scheme + '://panel.example.test/vhost/index.php?c=session&a=login';
    test('client panel login form policy for '+scheme, async () => {
        const {window} = new JSDOM('<div><input name="passwd"><button></button></div>');
        const {document} = window;
        const sent = [];
        window.HTMLFormElement.prototype.submit = function(){sent.push([this.method,this.action])};
        window.open = () => ({close(){}});
        const ctx = {window,document,alert(){},setTimeout(fn){fn()},model:{id:7,token:'fixture'},
            Axios:{post:async()=>({data:{status:200,data:{url,username:'test',password:'fixture'}}})}};
        const login = vm.runInNewContext('function credentials(password){'+client+'\npanelLogin()',ctx);
        if (scheme === 'http') await assert.rejects(login);
        else await login;
        assert.deepEqual(sent,scheme === 'http' ? [] : [['post',url]]);
        window.close();
    });
}

const admin = process.env.KH_RENDERED_HTML ? readFileSync(process.env.KH_RENDERED_HTML,'utf8')
    : read('template/admin/host_detail.html').replace('{$host_id}','7');
const tick = () => new Promise(resolve => setImmediate(resolve));
for (const mode of ['login','reveal','http','denied','challenge','cancel','blocked']) {
    test('admin explicit action: '+mode, async () => {
        assert.doesNotMatch(admin,/\$link\.password|name="passwd"/);
        const {window:w} = new JSDOM(admin,{runScripts:'outside-only'});
        const panel = new JSDOM('').window;
        const sent=[], calls=[], alerts=[];
        const url = (mode==='http'?'http':'https')+'://panel.example.test/vhost/index.php?c=session&a=login';
        const password = 'only-after-click<&"';
        w.alert = value => alerts.push(value);
        w.open = () => mode==='blocked' ? null : panel;
        panel.HTMLFormElement.prototype.submit = function(){
            sent.push([this.method,this.action,this.elements.passwd.value,this.elements.username.value]);
        };
        w.HTMLDialogElement.prototype.showModal = function(){
            this.returnValue=mode==='cancel'?'cancel':'ok';
            this.querySelector('input').value='test-operation';
            this.onclose();
        };
        w.Axios={post:async (path,body)=>{
            calls.push([path,body.action]);
            if (mode==='denied') throw {data:{status:403}};
            if (['challenge','cancel'].includes(mode) && body.admin_operate_password!=='test-operation')
                throw {data:{status:400,data:{operate_password:1}}};
            return {data:{status:200,data:{url,username:'demo',password}}};
        }};
        w.eval(w.document.querySelector('script').textContent);
        assert.deepEqual(calls,[]);
        const action = ['reveal','challenge','cancel','denied'].includes(mode)?'reveal':'login';
        const button=w.document.querySelector('[data-kh-action="'+action+'"]');
        button.click();
        await tick();
        assert.equal(calls.length,mode==='blocked'?0:mode==='challenge'?2:1);
        for (const call of calls) assert.deepEqual(call,['/kanglehost/host/7/credentials',action]);
        assert.deepEqual(sent,mode==='login'?[['post',url,password,'demo']]:[]);
        assert.equal(alerts.some(x=>x.includes(password)),mode==='reveal'||mode==='challenge');
        assert.equal(w.document.documentElement.outerHTML.includes(password),false);
        assert.equal(w.document.querySelector('dialog'),null);
        assert.equal(button.disabled,false);
        if(mode==='login') assert.equal(panel.document.querySelector('form'),null);
        w.close();panel.close();
    });
}
