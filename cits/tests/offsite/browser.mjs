// Exercise recovered assets in an isolated Chromium profile. All HTTP endpoints bind to loopback.
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile, stat } from 'node:fs/promises';
import { createReadStream } from 'node:fs';
import { resolve, relative, isAbsolute, extname, join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const [root, work, browser] = process.argv.slice(2);
const publicRoot = resolve(root, 'public');
const meeting = await readFile(join(work, 'meeting.html'), 'utf8');
const xml = await readFile(join(root, 'storage/app/private/workflow.drawio'), 'utf8');
const manifest = JSON.parse(await readFile(join(publicRoot, 'build/manifest.json'), 'utf8'));
const asset = Object.values(manifest).find(x => x.isEntry).file;
const page = `<!doctype html><meta charset="utf-8"><main>${meeting}</main><iframe></iframe><script>
const frame = document.querySelector('iframe');
const model = ${JSON.stringify(xml).replaceAll('<','\\u003c')};
window.steps = [];
window.addEventListener('message', e => {
  if (e.origin !== location.origin || e.source !== frame.contentWindow || typeof e.data !== 'string') return;
  let m; try { m = JSON.parse(e.data); } catch { return; }
  steps.push(m.event);
  const post = o => frame.contentWindow.postMessage(JSON.stringify(o), location.origin);
  if (m.event === 'init') post({action:'load',xml:model});
  if (m.event === 'load') post({action:'export',format:'svg',xml:model});
  if (m.event === 'export') {
    const svg = m.data.includes(';base64,') ? atob(m.data.split(',')[1]) : decodeURIComponent(m.data.slice(m.data.indexOf(',')+1));
    window.diagramOK = svg.includes('Drill Start') && svg.includes('<svg');
  }
});
frame.src='/mescits/drawio/index.html?embed=1&proto=json&offline=1&local=1&spin=1';
fetch('/mescits/build/' + ${JSON.stringify(asset)}).then(r=>window.assetOK=r.ok);
</script>`;
const types = {'.html':'text/html','.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml',
    '.png':'image/png','.json':'application/json','.xml':'application/xml'};
const server = createServer(async (request, response) => {
    try {
        const url = new URL(request.url, 'http://localhost');
        if (request.method !== 'GET' || !url.pathname.startsWith('/mescits/')) throw Error();
        if (url.pathname === '/mescits/check') {
            response.writeHead(200, {'Content-Type':'text/html; charset=utf-8'}).end(page);
            return;
        }
        const file = resolve(publicRoot, decodeURIComponent(url.pathname.slice('/mescits/'.length)));
        const inside = relative(publicRoot,file);
        if (inside.startsWith('..') || isAbsolute(inside) || !(await stat(file)).isFile()) throw Error();
        response.writeHead(200, {'Content-Type':types[extname(file)] || 'application/octet-stream'});
        createReadStream(file).pipe(response);
    } catch {
        response.writeHead(404).end();
    }
});
await new Promise(resolve => server.listen(0,'127.0.0.1',resolve));
const origin = 'http://127.0.0.1:'+server.address().port;
const profile = join(work,'chromium');
const chrome = spawn(browser, ['--headless=new','--disable-gpu','--disable-background-networking',
    '--disable-extensions','--no-first-run','--no-default-browser-check','--remote-debugging-port=0',
    '--proxy-server=http://127.0.0.1:9','--proxy-bypass-list=127.0.0.1;localhost',
    '--user-data-dir='+profile,origin+'/mescits/check'], {windowsHide:true,stdio:'ignore'});
let socket;
try {
    let target;
    for (let n=0;n<300 && !target;n++) {
        await delay(100);
        try {
            const port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split(/\r?\n/)[0];
            target=(await (await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(t=>t.url===origin+'/mescits/check');
        } catch {}
    }
    if (!target) throw Error('Isolated Chromium page did not start');
    socket=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{socket.onopen=ok;socket.onerror=fail;});
    let id=0;
    const evaluate = () => new Promise((ok,fail)=>{
        socket.onmessage=e=>{
            const r=JSON.parse(e.data);
            if (r.id===id) r.error ? fail(Error(r.error.message)) : ok(r.result.result.value);
        };
        socket.send(JSON.stringify({id:++id,method:'Runtime.evaluate',params:{returnByValue:true,
            expression:"({diagram:!!window.diagramOK,markdown:document.querySelector('main')?.innerText.includes('Recovery meeting'),asset:!!window.assetOK,steps:window.steps})"}}));
    });
    let observed;
    for(let n=0;n<240;n++){
        observed=await evaluate();
        if(observed?.diagram && observed.markdown && observed.asset) break;
        await delay(250);
    }
    if(!observed?.diagram || !observed.markdown || !observed.asset) throw Error(JSON.stringify(observed));
    console.log(JSON.stringify(observed));
} finally {
    socket?.close();
    chrome.kill();
    server.closeAllConnections();
    server.close();
}
