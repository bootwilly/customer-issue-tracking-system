export function scheduleEditor(root, tasks) {
    const panel = root.querySelector('[data-editor]');
    if (!panel) return null;
    const field = name => panel.querySelector('[data-'+name+']');
    const date = field('date'), rows = field('rows'), save = field('save');
    const reason = field('reason'), retain = field('retain'), status = field('message');
    let task, result, version = 0, selected = new Set(), saving = false;
    const payload = () => ({task_id:task.id,date:date.value,selected:[...selected],revision:panel.dataset.revision});
    async function request(url, data) {
        const response = await fetch(url, {method:'POST', headers:{
            'Content-Type':'application/json', Accept:'application/json',
            'X-CSRF-TOKEN':panel.querySelector('[name=_token]').value
        }, body:JSON.stringify(data)});
        const json = await response.json();
        if (!response.ok) throw Error(Object.values(json.errors || {}).flat()[0] || json.message || '操作失敗，請重新整理。');
        return json;
    }
    async function preview() {
        const current = ++version;
        result = null;
        save.disabled = true;
        retain.checked = false;
        rows.replaceChildren();
        status.textContent = '正在重算排程…';
        try {
            const data = await request(panel.dataset.preview,payload());
            if (current !== version) return;
            for (const row of data.rows) {
                const tr = rows.insertRow();
                const choice = tr.insertCell();
                if (row.depth && !row.completed) {
                    const input = document.createElement('input');
                    input.type='checkbox'; input.checked=selected.has(row.id);
                    input.setAttribute('aria-label','連動 '+row.title);
                    input.onchange=()=>{
                        if(input.checked) selected.add(row.id); else selected.delete(row.id);
                        preview();
                    };
                    choice.append(input);
                }
                const owner = tasks.get(String(row.id))?.owner || '未指派';
                const state = row.completed ? '已完成・鎖定' : row.conflict ? '撞期' : row.changed ? '改期' : '維持原日';
                for(const text of [row.title,owner,['本項','直接'][row.depth] || '間接',
                    row.old_start+' ～ '+row.old_end,row.start+' ～ '+row.end,
                    row.buffer===null?'—':row.old_buffer+' → '+row.buffer,state]){
                    tr.insertCell().textContent=text;
                }
            }
            const origin = data.rows.find(r=>r.id==task.id);
            status.textContent = origin.start !== date.value ? date.value+' 為非工作日，順延至 '+origin.start : '預覽完成';
            field('conflict').hidden=!data.conflict;
            field('required').textContent=data.reason_required?'（必填）':'（選填）';
            result=data;
            save.disabled=!data.rows.some(r=>r.changed);
        } catch(error) {
            if(current===version) status.textContent=error.message;
        }
    }
    field('cancel').onclick=()=>{version++; result=null; panel.hidden=true;};
    date.onchange=preview;
    save.onclick=async()=>{
        if(!result || saving) return;
        if(result.conflict && !retain.checked){status.textContent='請先確認保留撞期。';retain.focus();return;}
        if(result.reason_required && !reason.value.trim()){status.textContent='請填寫本批改期原因。';reason.focus();return;}
        saving=true; panel.querySelector('fieldset').disabled=true;
        try {
            await request(panel.dataset.saveUrl,{...payload(),confirm:result.confirm,reason:reason.value,retain:retain.checked});
            location.reload();
        } catch(error){status.textContent=error.message;panel.querySelector('fieldset').disabled=false;saving=false;}
    };
    return (item, value)=>{
        if(saving) return;
        task=item; selected=new Set(); reason.value=''; date.value=value; panel.hidden=false;
        field('title').textContent=item.title; preview(); panel.scrollIntoView({block:'nearest'});
    };
}
