'use strict';
window.OrderDeskPrint = (() => {
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c =>
        ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const text = (value, css='') => value ? '<div class="'+css+'">'+escape(value)+'</div>' : '';
    const line = (label, value, css='') => value ? '<div class="od-line '+css+'"><span>'+escape(label)+'</span><strong>'+escape(value)+'</strong></div>' : '';

    // Code 128 set B. Each digit is the width of a bar or space in modules.
    const patterns = [
        '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213','221312','231212',
        '112232','122132','122231','113222','123122','123221','223211','221132','221231','213212','223112','312131',
        '311222','321122','321221','312212','322112','322211','212123','212321','232121','111323','131123','131321',
        '112313','132113','132311','211313','231113','231311','112133','112331','132131','113123','113321','133121',
        '313121','211331','231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214','112412','122114',
        '122411','142112','142211','241211','221114','413111','241112','134111','111242','121142','121241','114212',
        '124112','124211','411212','421112','421211','212141','214121','412121','111143','111341','131141','114113',
        '114311','411113','411311','113141','114131','311141','411131','211412','211214','211232','2331112'
    ];
    function barcode(number) {
        const value = String(number);
        if (!/^[\x20-\x7e]{1,24}$/.test(value)) return '';
        const codes = [104, ...Array.from(value, c=>c.charCodeAt(0)-32)];
        const checksum = codes.reduce((total, code, index)=>total+code*(index || 1),0) % 103;
        codes.push(checksum,106);
        let x=10, bars='';
        for (const code of codes) {
            Array.from(patterns[code]).forEach((width,index)=>{
                if (index%2===0) bars+='<rect x="'+x+'" width="'+width+'" height="48"/>';
                x+=Number(width);
            });
        }
        return '<svg class="od-barcode" viewBox="0 0 '+(x+10)+' 48" preserveAspectRatio="none" role="img" aria-label="Order barcode">'+bars+'</svg>';
    }

    function render(data) {
        const {row,template:t,type,paper} = data;
        const logo = t.logo && data.logo ? '<img class="od-logo" src="'+escape(data.logo)+'" alt="">' : '';
        const brand = '<div class="od-brand">'+logo+text(data.name,'od-name')+text(t.header,'od-custom')+'</div>';
        const title = '<div class="od-heading">'+text(t.title,'od-title')+text('#'+row.number,'od-number')+'</div>';
        const reprint = row.copy>1 ? text('REPRINT · '+row.copy,'od-reprint') : '';
        const meta = [row.branch,row.method,row.placed].filter(Boolean).map(escape).join(' · ');
        const timing = line('Scheduled',row.target)+line('Ready by',row.ready,'od-ready');
        let body = '';
        if (type==='label') {
            body = '<div class="od-address"><b>Deliver to</b>'+text(row.recipient,'od-recipient')+
                text(row.address,'od-street')+text(row.phone,'od-phone')+'</div>'+
                line('Items',row.count)+line('Uber ID',row.delivery)+text(row.note,'od-note')+
                (t.sections.includes('barcode')?barcode(row.number):'');
        } else {
            const items = row.items.map(item=>{
                const options = t.sections.includes('options') ? item.options.map(option=>text(option,'od-option')).join('') : '';
                const price = type==='customer' ? text(item.price,'od-price') : '';
                return '<div class="od-item"><strong class="od-qty">'+escape(item.qty)+'×</strong><div>'+
                    text(item.name,'od-product')+options+'</div>'+price+'</div>';
            }).join('');
            body = text(row.name,'od-customer')+'<div class="od-items">'+items+'</div>'+
                (row.note?'<div class="od-note"><b>Order notes</b>'+text(row.note)+'</div>':'');
            if (type==='customer') {
                body += '<div class="od-totals">'+row.totals.map(([key,value],i)=>
                    line(key,value,i===row.totals.length-1?'od-total':'')).join('')+'</div>';
                if (t.sections.includes('payment')) body+=line(row.payment||'Payment',row.paid?'Paid':'Unpaid','od-payment');
            }
        }
        const width = paper==='A4'?210:Number(paper);
        return '<article class="od-sheet od-'+type+' od-'+t.spacing+'" style="--width:'+width+'mm;--margin:'+t.margin+'mm;--size:'+t.size+'pt">'+
            brand+title+reprint+text(meta,'od-meta')+timing+body+text(t.footer,'od-footer')+'</article>';
    }

    async function print(data) {
        let target = document.querySelector('#print');
        if (!target) {
            target = document.createElement('div');
            target.id = 'print';
            document.body.append(target);
        }
        const width = data.paper==='A4'?210:Number(data.paper);
        const size = data.paper==='A4'?'A4':data.type==='label'&&width===100?'100mm 150mm':'auto';
        target.innerHTML = '<style>@page {size:'+size+';margin:'+data.template.margin+'mm}</style>'+render(data);
        const logo = target.querySelector('img');
        if (logo) await logo.decode().catch(()=>logo.remove());
        window.print();
    }

    window.addEventListener('afterprint',()=>document.querySelector('#print')?.remove());
    const editor = document.querySelector('#od-editor');
    if (editor) {
        const data = JSON.parse(editor.dataset.preview);
        const form = editor.closest('form');
        const preview = editor.querySelector('#od-paper');
        const sample = data.row;
        const refresh = () => {
            const fields = new FormData(form);
            const number = (key,min,max) => Math.min(max,Math.max(min,Number(fields.get(key))));
            data.paper = fields.get('paper');
            data.template = {
                title:fields.get('title')||data.defaults.title, header:fields.get('header'), footer:fields.get('footer'),
                size:number('size',8,16), margin:number('margin',2,8), spacing:fields.get('spacing'),
                sections:fields.getAll('sections[]'), logo:fields.has('logo')
            };
            const row = {...sample};
            for (const key of ['branch','placed','method','target','ready','note','phone','delivery']) {
                if (!data.template.sections.includes(key)) row[key]='';
            }
            if (!data.template.sections.includes('customer')) row.name='';
            data.row = row;
            preview.innerHTML = render(data);
        };
        form.addEventListener('input',refresh);
        form.addEventListener('change',refresh);
        editor.querySelector('#od-reset').addEventListener('click',()=>{
            for (const [key,value] of Object.entries(data.defaults)) {
                if (key==='sections') {
                    editor.querySelectorAll('[name="sections[]"]').forEach(el=>el.checked=value.includes(el.value));
                } else if (key==='logo') {
                    if (form.elements.logo) form.elements.logo.checked=value;
                } else form.elements[key].value=value;
            }
            form.elements.paper.value=data.type==='label'?'100':'80';
            refresh();
        });
        editor.querySelector('#od-test').addEventListener('click',()=>print(data));
        refresh();
    }
    return {render,print};
})();
