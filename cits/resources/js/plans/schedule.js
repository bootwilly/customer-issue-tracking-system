import { scheduleEditor } from './schedule-editor';

const DAY = 86400000;
const ROW = 38;
const dayNumber = (iso) => Date.parse(iso + 'T00:00:00Z') / DAY;
const dateLabel = (day) => new Date(day * DAY).toISOString().slice(0, 10);

function node(tag, text, className) {
    const el = document.createElement(tag);
    if (text != null) el.textContent = text;
    if (className) el.className = className;
    return el;
}

function svg(tag, attrs) {
    const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const [key, value] of Object.entries(attrs)) el.setAttribute(key, value);
    return el;
}

export function mountSchedule(root) {
    const data = JSON.parse(root.querySelector('[data-schedule-data]').textContent);
    const get = (key) => root.querySelector('[data-' + key + ']');
    const tasks = new Map();
    let first = Infinity, last = -Infinity;
    for (const group of data.groups) {
        for (const item of group.items) {
            tasks.set(String(item.id), item);
            first = Math.min(first, dayNumber(item.start), dayNumber(item.baselineStart || item.start));
            last = Math.max(last, dayNumber(item.end), dayNumber(item.baselineEnd || item.end));
        }
    }
    if (!tasks.size) return;
    const edit = scheduleEditor(root,tasks);
    const folded = new Set();
    const today = dayNumber(data.today);
    let cursor = first;

    const grid = get('grid');
    const describe = (item) => {

        const detail = get('detail');
        detail.replaceChildren(node('strong', item.title));
        const parents = data.edges.filter(([, to]) => String(to) === String(item.id))
            .map(([from]) => tasks.get(String(from))?.title).filter(Boolean);
        const lines = [
            '前置項目：' + (parents.join('、') || '無'),
            '完成條件：' + item.criterion,
            '已發布 issue：' + item.released + '/' + item.total + '　主責確認完成日：' + (item.actual || '尚未確認'),
            '目前排程：' + item.start + ' ～ ' + item.end,
        ];
        if (item.baselineEnd) {
            const diff = dayNumber(item.end) - dayNumber(item.baselineEnd);
            lines.push('最新核定：' + (item.baselineStart || '—') + ' ～ ' + item.baselineEnd + '（' +
                (diff === 0 ? '同日' : (diff > 0 ? '晚 ' : '早 ') + Math.abs(diff) + ' 個日曆天') + '）');
        } else lines.push('此項目尚無核定基準');
        for (const block of item.blocks) lines.push('阻塞：' + block);
        detail.append(...lines.map((line) => node('p', line)));
        if (edit && !item.actual) {
            const button=node('button','預覽改期');
            button.type='button';
            button.onclick=()=>edit(item,item.start);
            detail.append(button);
        }
    };

    function render() {
        const weekly = get('scale').value === 'week';
        const length = weekly ? 84 : 21;
        const monday = (day) => day - (new Date(day * DAY).getUTCDay() + 6) % 7;
        const min = weekly ? monday(first) : first;
        const max = Math.max(min, weekly ? monday(last) - length + 7 : last - length + 1);
        cursor = Math.min(max, Math.max(min, weekly ? monday(cursor) : cursor));
        get('period').textContent = dateLabel(cursor) + ' ～ ' + dateLabel(cursor + length - 1);
        get('prev').disabled = cursor <= min;
        get('next').disabled = cursor >= max;
        get('today').disabled = today < first || today > last;
        const x = (day) => (day - cursor) / length * 100;
        grid.replaceChildren();
        const left = (values, className) => {
            const cell = node('div', null, 'schedule-left ' + className);
            for (const value of values) cell.append(value instanceof Node ? value : node('span', value));
            grid.append(cell);
            return cell;
        };
        left(['任務名稱','主責','工期','開始','完成'],'schedule-heading');
        const axis = node('div',null,'schedule-axis');
        grid.append(axis);
        for (let n = 0; n < length; n += weekly ? 7 : 1) {
            const label = node('span',dateLabel(cursor+n).slice(5));
            label.style.left = x(cursor+n) + '%';
            axis.append(label);
        }
        const rows = new Map();
        let row = 0;
        function track(start,end,kind,item) {
            const cell = node('div',null,'schedule-track');
            grid.append(cell);
            const bar = (begin,finish,cls) => {
                const a = x(dayNumber(begin)), b = x(dayNumber(finish)+1);
                if (b <= 0 || a >= 100) return;
                const el = node(item ? 'button' : 'span',null,'schedule-bar ' + cls);
                if (item) {
                    el.type = 'button';
                    el.setAttribute('aria-label', item.title + ' ' + begin + ' ～ ' + finish);
                    el.onclick = () => describe(item);
                    if (edit && !item.actual && cls !== 'baseline') {
                        el.classList.add('movable');
                        el.onpointerdown = event => {
                            if(event.button !== 0) return;
                            const x0=event.clientX;
                            el.setPointerCapture(event.pointerId);
                            el.onpointerup = end => {
                                el.onpointerup=null;
                                const delta=Math.round((end.clientX-x0)*length/cell.getBoundingClientRect().width);
                                if(delta) edit(item,dateLabel(dayNumber(item.start)+delta));
                            };
                        };
                    }
                }
                el.style.left = Math.max(0,a) + '%';
                el.style.width = (Math.min(100,b)-Math.max(0,a)) + '%';
                el.title = begin + ' ～ ' + finish;
                cell.append(el);
            };
            if (start) bar(start,end,kind);
            if (item?.baselineEnd && get('baseline').checked) {
                bar(item.baselineStart || item.baselineEnd,item.baselineEnd,'baseline');
            }
            if (item) rows.set(String(item.id),row);
            row++;
        }
        data.groups.forEach((group,index) => {
            const toggle = node('button',(folded.has(index) ? '▸ ' : '▾ ') + group.plan + ' / ' + group.name);
            toggle.type = 'button';
            toggle.dataset.phase = index;
            toggle.setAttribute('aria-expanded',String(!folded.has(index)));
            toggle.onclick = () => {
                if (folded.has(index)) folded.delete(index); else folded.add(index);
                render();
                grid.querySelector('[data-phase="'+index+'"]').focus();
            };
            const starts = group.items.map(i => i.start).sort();
            const ends = group.items.map(i => i.end).sort();
            const start = starts[0], end = ends.at(-1);
            left([toggle,'',group.items.filter(i=>i.actual).length+'/'+group.items.length+' 項',start,end],'schedule-group');
            track(start,end,'summary');
            if (folded.has(index)) return;
            for (const item of group.items) {
                const title = node('button',item.title + (item.blocks.length ? ' · 阻塞 '+item.blocks.length : ''));
                title.type = 'button';
                title.title = title.textContent;
                title.onclick = () => describe(item);
                left([title,item.owner || '未指派',item.days+' 天',item.start,item.end],'');
                track(item.start,item.end,item.kind,item);
            }
        });
        const layer = svg('svg',{class:'schedule-overlay',viewBox:'0 0 1000 '+(row*ROW),preserveAspectRatio:'none','aria-hidden':'true'});
        for (let n=0;n<length;n++) {
            const day=cursor+n, date=dateLabel(day), weekday=new Date(day*DAY).getUTCDay() || 7;
            const working=data.calendar[date] ?? data.weekdays.includes(weekday);
            if (!working) layer.append(svg('rect',{x:x(day)*10,y:0,width:1000/length,height:row*ROW,fill:'#64748b',opacity:0.09}));
            if (day===today) layer.append(svg('line',{x1:x(day)*10,x2:x(day)*10,y1:0,y2:row*ROW,stroke:'#dc2626'}));
        }
        for (const [from,to] of data.edges) {
            const a=String(from), b=String(to);
            if (!rows.has(a) || !rows.has(b)) continue;
            const source=tasks.get(a), target=tasks.get(b);
            const sx=x(dayNumber(source.end)+(source.kind==='milestone'?0.5:1))*10;
            const tx=x(dayNumber(target.start)+(target.kind==='milestone'?0.5:0))*10;
            if (Math.max(sx,tx)<0 || Math.min(sx,tx)>1000) continue;
            const sy=rows.get(a)*ROW+ROW/2, ty=rows.get(b)*ROW+ROW/2;
            const mid=sy+(ty>sy?1:-1)*ROW/2;
            const path='M '+sx+' '+sy+' h 6 V '+mid+' H '+(tx-8)+' V '+ty+' H '+tx;
            layer.append(svg('path',{d:path,fill:'none',stroke:'#475569','vector-effect':'non-scaling-stroke'}));
            layer.append(svg('path',{d:'M '+tx+' '+ty+' l -6 -4 v 8 z',fill:'#475569'}));
        }
        grid.append(layer);
    }
    get('prev').onclick=()=>{cursor-=get('scale').value==='week'?84:21;render();};
    get('next').onclick=()=>{cursor+=get('scale').value==='week'?84:21;render();};
    get('today').onclick=()=>{cursor=today;render();};
    get('scale').onchange=render;
    get('baseline').onchange=render;
    render();
    describe(tasks.values().next().value);
}

document.querySelectorAll('[data-plan-schedule]').forEach(mountSchedule);
