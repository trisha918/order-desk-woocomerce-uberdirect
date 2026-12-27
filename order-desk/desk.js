'use strict';
const cfg = window.desk;
const app = document.querySelector('#app');
const dialog = document.querySelector('#detail');
const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const num = value => Number(value).toLocaleString('en-US');
const clock = time => time ? dateAt(time).toLocaleTimeString('en-US', {timeZone: zone,hour:'2-digit',minute:'2-digit'}) : '—';
const zone = /^[+-]/.test(cfg.zone) ? 'UTC' : cfg.zone;
const dateAt = time => {
    const offset = /^([+-])(\d\d):(\d\d)$/.exec(cfg.zone);
    const minutes = offset ? (Number(offset[2])*60+Number(offset[3]))*(offset[1]==='-'?-1:1) : 0;
    return new Date((time+minutes*60)*1000);
};
const localDate = time => {
    if (!Number.isFinite(dateAt(time).getTime())) return '—';
    const parts = new Intl.DateTimeFormat('en-CA',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(dateAt(time));
    const p = Object.fromEntries(parts.map(v=>[v.type,v.value]));
    return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
};
const eta = time => {
    const min = Math.ceil((time-Date.now()/1000)/60);
    return min > 0 ? `${num(min)} min from now` : min < 0 ? `${num(-min)} min ago` : 'Now';
};
const paths = {
    board:'M3 4h18v16H3z M9 4v16m6-16v16', list:'M8 6h13M8 12h13M8 18h13M3 6h1M3 12h1M3 18h1',
    alert:'M12 3 2 21h20z M12 9v5m0 3v.1', report:'M4 20V10m8 10V4m8 16v-7',
    settings:'M4 6h16M4 12h16M4 18h16M8 4v4m8 2v4m-5 2v4', search:'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0M15 15l6 6',
    refresh:'M20 9a8 8 0 1 0 0 6M20 3v6h-6', print:'M6 8V3h12v5M6 17H3V9h18v8h-3M6 14h12v7H6zM17 11h1',
    close:'M5 5l14 14M19 5 5 19', store:'M3 9l2-6h14l2 6M3 9q2 5 6 1 3 4 6 0 4 4 6-1M5 12v9h14v-9M10 21v-6h4v6',
    clock:'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M12 6v6l4 2',
    exit:'M10 3H3v18h7m5-14 5 5-5 5m5-5H8', save:'M6 3h12v18l-6-4-6 4z',
    box:'M3 7l9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M8 5l9 5',
    truck:'M3 17V5h11v12H3m11-8h4l3 4v4h-7M8 18a2 2 0 1 1-4 0 2 2 0 1 1 4 0M20 18a2 2 0 1 1-4 0 2 2 0 1 1 4 0'
};
const icon = name => `<svg aria-hidden="true" viewBox="0 0 24 24"><path d="${paths[name]}"/></svg>`;
const btn = (action, label, symbol='', style='') => `<button class="${style}" data-action="${action}">${symbol?icon(symbol):''}${label}</button>`;
const options = (map, selected, empty) => (empty ? `<option value="">${empty}</option>` : '') + Object.entries(map).map(([key,title])=>
    `<option value="${esc(key)}" ${key===selected?'selected':''}>${esc(title)}</option>`).join('');
const select = (name,map,value,empty) => `<select name="${name}" aria-label="${empty||name}">${options(map,value,empty)}</select>`;
const statuses = {pending:'Waiting for a driver',pickup:'Driver accepted',pickup_complete:'Picked up by driver',dropoff:'On the way',delivered:'Delivered',canceled:'Canceled',returned:'Returned to branch'};
const stageNames = Object.keys(cfg.stages);
const kinds = {pickup:'Pickup',uber:'Uber Direct',other:'Other methods'};
const sizes = {58:'58 mm',80:'80 mm',100:'100 mm',A4:'A4'};
const reportAccess = Object.values(cfg.roles).some(r=>['admin','manager'].includes(r));
let view = cfg.prefs.view;
let filter = {branch:cfg.prefs.branch,scope:view==='list'?'open':'today'};
let page = 1, current, detail, request = 0, busy = false, timer, toastTimer, searchTimer;
let lastIds = new Set();
const sound = window.AudioContext ? new AudioContext() : null;
function notify(message) {
    const toast = document.querySelector('#toast');
    (dialog.open ? dialog : document.body).append(toast);
    toast.textContent = message;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(()=>toast.classList.remove('show'),4500);
}
async function api(params) {
    const body = new URLSearchParams({action:'order_desk',nonce:cfg.nonce,data:JSON.stringify(params)});
    const response = await fetch(cfg.ajax,{method:'POST',body,credentials:'same-origin'});
    const result = await response.json();
    if (!result.success) throw new Error(result.data || 'Could not connect to the store.');
    return result.data;
}
function layout() {
    document.documentElement.style.setProperty('--accent', cfg.accent);
    document.body.className = [cfg.prefs.dark?'dark':'',cfg.prefs.compact?'compact':''].join(' ');
    app.innerHTML = `<aside>
        <div class="brand"><span>${cfg.logo?`<img src="${esc(cfg.logo)}" alt="">`:icon('box')}</span>${esc(cfg.name)}</div>
        <nav>${btn('board','Today’s board','board')}${btn('list','Open orders','list')}
        ${btn('history','Order history','clock')}
        ${btn('attention','Needs attention <b id="alerts"></b>','alert')}
        ${reportAccess?btn('report','Reports','report'):''}</nav>
        <div id="saved"></div>
        <footer>${btn('settings','My settings','settings')}
        ${cfg.admin?`<a href="${esc(cfg.adminUrl)}">${icon('store')} WordPress admin</a>`:''}
        <a href="${esc(cfg.logout)}">${icon('exit')} Sign out</a></footer></aside>
        <main><header><div><h1 id="title"></h1><small id="sync">Loading orders</small></div>
        <div class="user">${btn('reload','','refresh','square')}<button data-action="settings"><strong>${esc(cfg.user[0])}</strong>${esc(cfg.user)}</button></div></header>
        <div id="tools"></div><div id="content"></div></main>`;
    toolbar();
}
function toolbar() {
    const report = view==='report';
    const selected = filter.attention?'attention':filter.scope==='history'?'history':view;
    const headings = {board:'Today’s orders',list:'Open orders',history:'Order history',attention:'Needs attention',report:'Branch performance'};
    document.querySelector('#title').textContent = !report && !filter.attention && (filter.q||filter.status||filter.from||filter.to)?'Search results':headings[selected];
    document.querySelectorAll('nav button').forEach(el=>el.classList.toggle('active',el.dataset.action===selected));
    document.querySelector('#saved').innerHTML = cfg.prefs.saved.length ? '<small>Saved views</small>'+cfg.prefs.saved.map((v,i)=>btn('saved:'+i,esc(v.name),'save')).join('') : '';
    document.querySelector('#tools').innerHTML = `<section class="filters">
        ${report?'':`<label class="search">${icon('search')}<input name="q" autocomplete="off" placeholder="Name, order, phone, email or delivery ID" value="${esc(filter.q)}"></label>`}
        ${select('branch',cfg.branches,filter.branch,'All branches')}
        ${report?'':select('method',{...kinds,...current?.methods},filter.method,'All shipping')}
        ${report?'':select('status',cfg.status,filter.status,'All statuses')}
        ${btn('dates','Date','clock',filter.from||filter.to?'chosen':'')}
        ${report?'':btn('save','Save view','save')}
        ${btn('reset','Clear filters','','quiet')}</section>
        <section id="dates" ${report||filter.from||filter.to?'':'hidden'}>
        <label>From <input type="date" name="from" value="${esc(filter.from)}"></label>
        <label>To <input type="date" name="to" value="${esc(filter.to)}"></label>
        ${btn('today','Today')}</section>`;
}
function shipment(row) {
    if (row.draft) return 'Checkout draft';
    const d = row.delivery;
    if (row.kind!=='uber') return esc(row.method);
    const pickup = !['pickup_complete','dropoff','delivered','canceled','returned'].includes(d.status);
    const arrival = pickup ? d.pickup : d.dropoff;
    const label = statuses[d.status] || d.status || 'Awaiting dispatch';
    return esc(label)+(arrival && !['delivered','returned','canceled'].includes(d.status)?' · '+eta(arrival):'');
}
function orderCard(row) {
    const when = row.draft ? 'Created '+clock(row.created) : row.stage==='done' ? clock(row.delivery.delivered||row.created) : row.stage==='new' && row.start>Date.now()/1000 ? 'Start '+clock(row.start) : 'Ready by '+clock(row.ready);
    return `<button class="card ${row.warning?'warning':''}" data-action="open:${row.id}">
        <div><b dir="ltr">#${esc(row.number)}</b><span class="tag ${row.kind}">${esc(kinds[row.kind])}</span></div>
        <div><strong>${esc(row.name||cfg.branches[row.branch]||'Order')}</strong><small>${num(row.count)} ${row.count===1?'item':'items'}</small></div>
        <span class="location">${icon('store')}${esc(cfg.branches[row.branch]||row.branch)}</span>
        <span class="shipping">${icon(row.kind==='pickup'?'store':'truck')}${shipment(row)}</span>
        ${row.warning?`<span class="warn">${icon('alert')}${esc(row.warning)}</span>`:''}
        <div class="bottom"><span>${icon('clock')}${when}</span><b>${esc(row.total||'')}</b></div>
        <span class="details-link">View order →</span>
        </button>`;
}
function render() {
    const content = document.querySelector('#content');
    if (view==='report') {
        const avg = times => times.length ? num(Math.round(times.reduce((a,b)=>a+b,0)/times.length/60))+' minutes' : '—';
        content.innerHTML = `<div class="table"><table><thead><tr><th>Branch</th><th>Orders</th><th>Avg. preparation</th><th>Avg. driver wait</th><th>Avg. delivery delay</th></tr></thead>
        <tbody>${Object.entries(current).map(([id,r])=>`<tr><td>${esc(cfg.branches[id]||id)}</td><td>${num(r.orders)}</td><td>${avg(r.prep)}</td><td>${avg(r.wait)}</td><td>${avg(r.delay)}</td></tr>`).join('')}</tbody></table></div>
        <p>Averages include orders with recorded start and end times for each stage.</p>`;
        return;
    }
    document.querySelector('#alerts').textContent = num(current.alerts);
    const rows = current.rows;
    const counts = stageNames.map((stage,i)=>btn('stage:'+stage,`<i></i>${cfg.stages[stage]}<b>${num(current.counts[stage])}</b>`,'',stage+' '+(filter.stage===stage?'chosen':''))).join('');
    const board = stageNames.filter(s=>!filter.stage||s===filter.stage).map(stage=>`<section class="lane ${stage}">
        <h2><i></i>${cfg.stages[stage]} <small>${num(current.counts[stage])}</small></h2>
        ${rows.filter(r=>r.stage===stage).map(orderCard).join('')||'<div class="empty">No orders at this stage</div>'}</section>`).join('');
    const list = `<div class="table"><table><thead><tr><th>Order</th><th>Placed</th><th>Customer</th><th>Branch</th><th>Status</th><th>Shipping</th><th>Ready by</th><th>Total</th></tr></thead>
        <tbody>${rows.map(r=>`<tr><td>${btn('open:'+r.id,'#'+esc(r.number))}</td><td>${localDate(r.created).replace('T',' ')}</td><td>${esc(r.name)}</td><td>${esc(cfg.branches[r.branch]||r.branch)}</td>
        <td>${esc(cfg.status['wc-'+r.status])}<br><small>${cfg.stages[r.stage]}</small></td>
        <td>${shipment(r)}<br><small class="warn">${esc(r.warning)}</small></td><td>${r.draft?'—':clock(r.ready)}</td><td>${esc(r.total)}</td></tr>`).join('')}</tbody></table></div>`;
    content.innerHTML = (view==='list'?`<section class="counts">${counts}</section>`:'')+
        (view==='board'?`<div class="board">${board}</div>`:list)+
        (!rows.length?'<p class="empty">'+(filter.scope==='open'&&!filter.q&&!filter.status&&!filter.method&&!filter.attention?'No unfinished orders or active deliveries. ':'No matching orders. ')+(filter.scope!=='history'?btn('history','View order history'):'')+'</p>':'')+
        `<div class="pages">${page>1?btn('prev','Previous'):''}<span>${num(current.total)} ${current.total===1?'order':'orders'} · Page ${num(page)}</span>${page*32<current.total?btn('next','Next'):''}</div>`;
}
async function load(silent=false) {
    const id = ++request;
    if (!silent) document.querySelector('#sync').textContent='Updating…';
    try {
        const data = await api({op:view==='report'?'report':'list',...filter,page});
        if (id!==request) return;
        if (view!=='report') {
            if (silent && sound && cfg.prefs.sound && data.rows.some(r=>!lastIds.has(r.id))) {
                const tone = sound.createOscillator();
                tone.frequency.value=660;
                tone.connect(sound.destination);
                tone.start();
                tone.stop(sound.currentTime+.18);
            }
            lastIds = new Set(data.rows.map(r=>r.id));
            const methods = document.querySelector('select[name=method]');
            if (methods && document.activeElement!==methods) methods.innerHTML=options({...kinds,...data.methods},filter.method,'All shipping');
        }
        current = data;
        render();
        document.querySelector('#sync').innerHTML = '<i></i> Last updated '+clock(Date.now()/1000);
        if (silent && detail && dialog.open && !busy) {
            const track = detail.delivery.active && !['view','kitchen'].includes(detail.role);
            const updated = await api({op:track?'track':'detail',id:detail.id});
            if (dialog.open && detail?.id===updated.id && !busy) {
                if (updated.version!==detail.version) {
                    if (updated.status===detail.status && updated.branch===detail.branch && updated.delivery.status!==detail.delivery.status) {
                        showOrder(updated);
                    } else {
                        notify('The order has changed. Reopen the order to edit it.');
                    }
                } else {
                    detail = updated;
                    const live = dialog.querySelector('#live');
                    if (live) live.innerHTML=tracking(updated);
                }
            }
        }
    } catch (e) {
        if (id!==request) return;
        document.querySelector('#sync').textContent='Unable to load orders';
        notify(e.message);
    }
}

function modal(title, html) {
    document.body.append(document.querySelector('#toast'));
    dialog.innerHTML = `<header><h2>${title}</h2>${btn('close','','close','square')}</header>${html}`;
    if (!dialog.open) dialog.showModal();
}
function tracking(row) {
    const d = row.delivery;
    const c = d.courier || {};
    const link = (url,label) => /^https:\/\//i.test(url||'') ? `<a href="${esc(url)}" target="_blank" rel="noopener noreferrer">${label}</a>` : '';
    return `<h3>Uber Direct delivery${d.sandbox?' · Sandbox':''}</h3><p><strong>${shipment(row)}</strong> · Last update ${clock(d.at)}</p>
        ${d.destination?'<p>Test destination · '+esc(d.destination)+'</p>':''}
        ${d.stale?'<p class="warn">Tracking data is stale</p>':''}
        <p>${[c.name,c.phone_number,c.pin?'PIN '+c.pin:'',c.vehicle_type,c.vehicle_make,c.vehicle_model,c.license_plate].filter(Boolean).map(esc).join(' · ')}</p>
        <p>${d.status==='delivered'?'Delivered '+localDate(d.delivered).replace('T',' '):'Pickup ETA '+clock(d.pickup)+' · Delivery ETA '+clock(d.dropoff)}</p>
        ${d.position?link('https://www.google.com/maps?q='+d.position.join(','),'Driver location'):''}
        ${link(d.tracking,'Track delivery')} ${link(d.proof?.picture,'Delivery photo')} ${link(d.proof?.signature,'Delivery signature')}
        <div class="actions">${row.role!=='view'&&d.id?btn('refresh','Refresh driver status','refresh'):''}
        ${row.role!=='view'&&d.canCancel?btn('cancelDelivery','Cancel delivery','','danger'):''}</div>`;
}
function showOrder(row) {
    detail = row;
    const edit = row.role!=='view' && !row.draft;
    const kitchen = row.role==='kitchen';
    const canPrep = edit && !row.closed && row.stage!=='done';
    const canCancel = edit && !kitchen && !row.closed && row.status!=='completed' && row.delivery.status!=='delivered';
    const field = (key, control) => `<div class="change">${control}${btn('change:'+key,'Apply')}</div>`;
    const job = {pending:'Queued for printing',claimed:'Sending to printer',failed:'Print error · Check manually',printed:'Sent to printer'};
    modal('Order #'+esc(row.number),`
        <section class="detail">
        <p>${esc(cfg.branches[row.branch]||row.branch)} · ${esc(cfg.status['wc-'+row.status])} · ${cfg.stages[row.stage]}</p>
        <p>Placed ${localDate(row.created).replace('T',' ')} · ${esc(row.method)} ${row.target?' · Delivery '+localDate(row.target).replace('T',' '):''}</p>
        ${row.warning?'<p class="warn">'+esc(row.warning)+'</p>':''}
        ${edit?`<div class="actions">
            ${canPrep&&row.stage==='new'?btn('stageNow:prep','Start preparing'):''}
            ${canPrep&&row.stage!=='ready'?btn('stageNow:ready','Mark ready','','primary'):''}
            ${canPrep&&!kitchen&&row.stage==='ready'?btn('stageNow:done','Mark handed off','','primary'):''}
            ${canCancel?btn('cancelOrder','Cancel order','','danger'):''}
        </div>`:''}
        ${row.kind==='uber'&&!kitchen&&!row.draft?`<div id="live">${tracking(row)}</div>`:''}
        ${kitchen?'':`<h3>Customer</h3><p>${esc(row.name)} · <bdi>${esc(row.phone)}</bdi> · ${esc(row.email)}</p>
            <p>${esc(row.address)}</p><p>${esc(row.payment)} · ${row.paid?'Paid':'Unpaid'} · ${esc(row.total)}</p>`}
        <h3>Order items</h3>
        ${row.items.map(item=>`<div class="item"><strong>${num(item.qty)} × ${esc(item.name)}</strong><span>${esc(item.price)}</span></div>
            ${item.options.map(option=>`<p class="option">${esc(option)}</p>`).join('')}`).join('')}
        ${row.note?`<p class="note">${esc(row.note)}</p>`:''}
        ${row.totals?.map(line=>'<p>'+esc(line)+'</p>').join('')||''}
        ${edit?`<h3>Order settings</h3>
            ${canPrep?field('ready',`<label>Ready by <input name="ready" type="datetime-local" value="${localDate(row.ready)}"></label>`):''}
            ${kitchen?'':field('status',select('status',Object.fromEntries(Object.entries(cfg.status).filter(([id])=>id!=='wc-checkout-draft'&&(id!=='wc-cancelled'||canCancel||row.status==='cancelled'))),'wc-'+row.status,'WooCommerce status'))}
            ${row.role==='admin'?field('branch',select('branch',cfg.branches,row.branch,'Transfer branch')+'<input name="reason" placeholder="Transfer reason">'):''}
            <h3>Printing</h3><p>${job[row.job]||''}</p>
            <div class="print-buttons">${Object.entries(cfg.prints).filter(([type])=>!kitchen||type==='kitchen').map(([type,name])=>btn('print:'+type,name,'print',type===cfg.prefs.printer?'chosen':'')).join('')}</div>`:''}
        ${row.history?.length?`<h3>History</h3>${row.history.map(event=>`<p><small>${localDate(event.at).replace('T',' ')} · ${esc(event.by)}</small> ${esc(event.text)}</p>`).join('')}`:''}
        </section>`);
}
function settings() {
    const p = cfg.prefs;
    modal('My settings',`<form id="preferences">
        <label>Default view ${select('view',{board:'Board',list:'List'},p.view)}</label>
        <label>Default branch ${select('branch',cfg.branches,p.branch,'All branches')}</label>
        <label>Manual print size ${select('paper',sizes,p.paper,'Branch defaults')}</label>
        <label>Preferred printout ${select('printer',cfg.prints,p.printer)}</label>
        ${Object.entries({dark:'Dark mode',compact:'Compact view',sound:'New order sound'}).map(([key,label])=>`<label>${label}<input type="checkbox" name="${key}" ${p[key]?'checked':''}></label>`).join('')}
        ${btn('prefs','Save settings','','primary')}</form>
        ${p.saved.map((v,i)=>`<p class="item">${esc(v.name)}${btn('delete:'+i,'Remove')}</p>`).join('')}`);
}
function printPage(data) {
    const size = data.paper==='A4'?'210mm':data.paper+'mm';
    const target = document.querySelector('#print');
    target.innerHTML = `<style>@page {size:${data.paper==='A4'?'A4':'auto'};margin:3mm}</style>
        <article class="${data.type}" style="width:calc(${size} - 6mm)">${cfg.logo&&data.type==='customer'?`<img src="${esc(cfg.logo)}" width="70" alt="">`:''}
        ${data.lines.map(line=>`<p>${esc(line)}</p>`).join('')}</article>`;
    window.print();
}
async function action(key) {
    const [op,value] = key.split(':');
    if (op==='settings') return settings();
    if (op==='close') return dialog.close();
    if (op==='dates') {
        const dates=document.querySelector('#dates');
        dates.hidden=!dates.hidden;
        return;
    }
    if (op==='save') return modal('Save filters','<input name="name" placeholder="View name">'+btn('saveView','Save','','primary'));
    if (op==='open') return showOrder(await api({op:'detail',id:value}));
    if (op==='print') return printPage(await api({op:'print',id:detail.id,type:value}));
    if (['change','refresh','stageNow','cancelOrder','cancelDelivery'].includes(op)) {
        const params = {op:'refresh',id:detail.id};
        if (op==='stageNow') Object.assign(params,{op:'update',field:'stage',value,version:detail.version});
        if (op==='cancelOrder') {
            if (!confirm('Cancel WooCommerce order #'+detail.number+'? The Uber delivery will remain separate.')) return;
            Object.assign(params,{op:'update',field:'status',value:'wc-cancelled',version:detail.version});
        }
        if (op==='cancelDelivery') {
            if (!confirm('Cancel the Uber delivery for #'+detail.number+'? WooCommerce status will remain '+cfg.status['wc-'+detail.status]+'.'+(detail.delivery.sandbox?'':' Uber may charge a cancellation fee.'))) return;
            Object.assign(params,{op:'cancelDelivery',version:detail.version});
        }
        if (op==='change') {
            const next = dialog.querySelector('[name='+value+']').value;
            if (!next) return notify('Select a value.');
            if (value==='status'&&!confirm('Change order status to “'+cfg.status[next]+'”?'+(next==='wc-cancelled'?' This will not cancel an Uber delivery.':''))) return;
            Object.assign(params,{op:'update',field:value,value:next,version:detail.version,reason:dialog.querySelector('[name=reason]')?.value});
        }
        try {
            showOrder(await api(params));
            notify(op==='cancelDelivery'?'Uber delivery canceled.':op==='refresh'?'Driver status refreshed.':'Order updated.');
        } catch (e) {
            showOrder(await api({op:'detail',id:detail.id}));
            notify(e.message);
        }
        load();
        return;
    }
    if (['prefs','saveView','delete'].includes(op)) {
        const params = {op:'settings'};
        if (op==='prefs') Object.assign(params,Object.fromEntries(new FormData(dialog.querySelector('form'))));
        if (op==='saveView') Object.assign(params,{saveView:dialog.querySelector('input').value,filter});
        if (op==='delete') params.deleteView=value;
        cfg.prefs = await api(params);
        dialog.close();
        if (op==='prefs') {
            view=cfg.prefs.view;
            filter={branch:cfg.prefs.branch,scope:view==='list'?'open':'today'};
            page=1;
            layout();
        } else toolbar();
        notify('Settings saved.');
        return load();
    }
    if (op==='prev'||op==='next') page+=op==='prev'?-1:1;
    else if (op!=='reload') page=1;
    if (['board','list','history'].includes(op)) {
        view=op==='board'?'board':'list';
        filter={branch:filter.branch,scope:op==='board'?'today':op==='list'?'open':'history'};
    }
    if (op==='attention') {
        view='list';
        filter={branch:filter.branch,attention:'1',scope:'open'};
    }
    if (op==='report') {
        view=op;
        filter={report:true,branch:filter.branch,from:cfg.today,to:cfg.today};
    }
    if (op==='saved') {
        view=cfg.prefs.view;
        filter={...cfg.prefs.saved[value].filter};
    }
    if (op==='stage') filter.stage=filter.stage===value?'':value;
    if (op==='reset') filter=view==='report'?{report:true,from:cfg.today,to:cfg.today}:{scope:filter.scope,attention:filter.attention};
    if (op==='today') filter.from=filter.to=cfg.today;
    if (op!=='reload') toolbar();
    load();
}
document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-action]');
    if (!button || busy) return;
    event.preventDefault();
    if (sound?.state==='suspended') sound.resume();
    busy=true;
    button.disabled=true;
    try { await action(button.dataset.action); }
    catch (e) { notify(e.message); }
    finally { busy=false; button.disabled=false; }
});
document.addEventListener('submit',event=>event.preventDefault());
document.querySelector('#app').addEventListener('input',event=>{
    if (!event.target.name) return;
    filter[event.target.name]=event.target.value;
    if (view!=='report' && ['from','to','q','status'].includes(event.target.name)) {
        const searching = filter.q || filter.from || filter.to || filter.status;
        if (searching && !filter.attention) document.querySelector('#title').textContent='Search results';
        else if (!filter.attention) document.querySelector('#title').textContent=filter.scope==='history'?'Order history':view==='board'?'Today’s orders':'Open orders';
    }
    page=1;
    clearTimeout(searchTimer);
    searchTimer=setTimeout(()=>load(),event.target.name==='q'?350:0);
});
dialog.addEventListener('close',()=>{detail=null;});
window.addEventListener('afterprint',()=>document.querySelector('#print').replaceChildren());
layout();
load();
const requestedOrder = new URLSearchParams(location.search).get('order');
if (/^[1-9]\d*$/.test(requestedOrder)) action('open:'+requestedOrder).catch(error=>notify(error.message));
timer=setInterval(()=>{if (!busy && !document.hidden && view!=='report') load(true);},cfg.interval*1000);
