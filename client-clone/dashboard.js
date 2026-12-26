(() => {
    const form = document.querySelector('#cc-job');
    if (!form) return;
    document.querySelectorAll('#cc [name=delete]').forEach(button => {
        button.onclick = () => confirm('Permanently delete this saved archive?');
    });
    const bar = form.querySelector('progress'), status = form.querySelector('output');
    async function request(op, fields) {
        const data = new FormData();
        for (const [k,v] of Object.entries({action:'cc_job',_ajax_nonce:form.dataset.nonce,op,...fields})) data.append(k,v);
        const response = await fetch(window.ajaxurl,{method:'POST',body:data});
        const result = await response.json();
        if (!result.success) throw Error(result.data || 'Session expired. Reload the page.');
        return result.data;
    }
    form.onsubmit = async event => {
        event.preventDefault();
        const buttons = form.querySelectorAll('button');
        buttons.forEach(b => b.disabled=true);
        const key = form.elements.key.value;
        bar.hidden=false;
        bar.removeAttribute('value');
        try {
            if(event.submitter.value==='export'){
                status.value='Encrypting files and database…';
                await request('export',{key});
                location.reload();
                return;
            }
            const file=form.elements.archive.files[0];
            if(!file || !form.elements.isolated.checked) throw Error('Choose an archive and confirm isolation.');
            if(!confirm('Replace the staging site and its accounts now?')) return;
            const size=file.size;
            const seed=new Blob([file.name,String(size),String(file.lastModified),file.slice(0,65536),file.slice(-65536)]);
            const id=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await seed.arrayBuffer())),n=>n.toString(16).padStart(2,'0')).join('');
            let offset=await request('offset',{id});
            bar.max=size;
            while(offset<size){
                bar.value=offset;
                status.value='Uploading '+Math.floor(offset/size*100)+'% · Reselect the same file to resume';
                const next=await request('chunk',{id,offset,chunk:file.slice(offset,offset+1048576)});
                if(next<=offset) throw Error('Upload stalled. Check free space.');
                offset=next;
            }
            bar.removeAttribute('value');
            status.value='Verifying archive and restoring staging…';
            status.value=await request('restore',{id,size,key,confirm:'yes'});
            form.reset();
        } catch(e) {
            status.value=e instanceof SyntaxError?'Unexpected response. Check server logs and site state before retrying.':e.message;
        } finally {
            bar.hidden=true;
            buttons.forEach(b => b.disabled=false);
        }
    };
})();
