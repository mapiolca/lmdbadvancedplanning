(() => {
    'use strict';
    function start() {
        const root = document.getElementById('lmdb-routes');
        if (!root) return;
        const cfg = JSON.parse(root.dataset.config);
        root.removeAttribute('data-config');
        const t = key => cfg.text[key] || key;
        const locale = document.documentElement.lang.replace('_','-') || undefined;
        const score = new Intl.NumberFormat(locale,{minimumFractionDigits:1,maximumFractionDigits:1});
        const dateLabel = iso => new Date(iso+'T12:00:00').toLocaleDateString(locale);
        function confirmReplace(apply, message=t('replace'), title=t('manual')) {
            const $ = window.jQuery;
            if (!$?.fn.dialog) {
                if (window.confirm(message)) apply();
                return;
            }
            const dialog = $(elem('div',message)).dialog({
                modal:true, title, close(){ dialog.dialog('destroy').remove(); },
                buttons:[
                    {text:t('no'),click(){ dialog.dialog('close'); }},
                    {text:t('yes'),click(){ dialog.dialog('close'); apply(); }}
                ]
            });
        }
        const clone = obj => JSON.parse(JSON.stringify(obj));
        const minute = n => String(Math.floor(n / 60)).padStart(2, '0') + ':' + String(n % 60).padStart(2, '0');
        const hours = n => Math.floor(n / 60) + ' h ' + String(n % 60).padStart(2, '0');
        const elem = (tag, text, cls) => {
            const node = document.createElement(tag);
            if (text != null) node.textContent = text;
            if (cls) node.className = cls;
            return node;
        };
        function button(label, click, icon = '') {
            const b = elem('button', icon ? '' : label, icon ? 'buttonlink inline-block valignmiddle' : 'button smallpaddingimp nomarginbottom');
            b.type = 'button';
            if (icon) {
                b.append(elem('span', '', 'fas fa-' + icon));
                b.title = label;
                b.setAttribute('aria-label', label);
            }
            b.onclick = click;
            return b;
        }
        function table(parent, labels) {
            const wrap = elem('div', null, 'div-table-responsive-no-min');
            const grid = elem('table', null, 'noborder centpercent');
            const tr = grid.createTHead().insertRow();
            tr.className = 'liste_titre';
            labels.forEach(label => tr.append(elem('th', label)));
            wrap.tabIndex=0;
            wrap.append(grid);
            parent.append(wrap);
            const body = grid.createTBody();
            return (...values) => {
                const row = body.insertRow();
                row.className = 'oddeven';
                values.forEach(value => row.insertCell().append(value ?? '—'));
                return row;
            };
        }
        function details(parent, label, open = false) {
            const box = elem('details');
            box.open = open;
            box.append(elem('summary', label));
            parent.append(box);
            return box;
        }
        let day = clone(cfg.draft || cfg.demo), demo = !cfg.draft, seq = 100, pending = false, revision = 0, queued = false;
        let manual = day.order ? {order:day.order,baseline:day.baseline} : null, timer, saveQueued=false;
        delete day.order;
        delete day.baseline;
        for (const row of [...day.jobs,...day.staff]) seq=Math.max(seq,(Number(row.id.slice(1))||0)+1);
        day.matrix=Object.fromEntries(Object.entries(day.matrix).map(([id,line])=>[id,{...line}]));
        let lastSaved={day:clone(day),manual};
        const editor = elem('div'), status = elem('div', null, 'lr-status'), results = elem('div');
        status.setAttribute('role', 'status');
        root.append(editor, status, results);
        // Keep the draft line form below all proposals, outside the recalculated results.
        const lineForm = cfg.draft ? elem('div') : editor;
        if (cfg.draft) root.append(lineForm);
        const modes = ['balanced', 'travel', 'due', 'custom'];
        function weatherText(entries) {
            return entries.map(([service,w,info])=>{
                const text=[service,t(w)];
                if (info) {
                    if (info.storm) text.push(t('storm'));
                    for (const [k,v] of Object.entries(info.peak)) {
                        const limit=info.limits[k];
                        const value=v.toLocaleString(locale);
                        text.push(t(k)+' '+value+(limit!=null && v>limit?' > '+limit.toLocaleString(locale):'')+(k==='rain'?' mm/h':' km/h'));
                    }
                    if (info.missing) text.push(t(info.reason));
                }
                return text.join(' · ');
            }).join(' / ')||t('unknown');
        }
        // The simulation Ajax response already contains the hours covered by each visit.
        const kinds=['','temperature','sunny','partly','cloud','fog','rain','snow','storm'];
        const icons=['','thermometer-half','sun','cloud-sun','cloud','smog','cloud-rain','snowflake','bolt'];
        function weatherTip(anchor,stops,jobs,detail=false) {
            const tip=elem('div'),labels=[];
            for (const stop of stops) {
                const f=stop.forecast;
                const period=stop.begin==null?'':minute(stop.begin)+' – '+minute(stop.time)+' · ';
                const title=period+jobs[stop.id].name;
                const temps=f?.temperatureC;
                const temp=temps?.length?' · '+Math.max(...temps).toLocaleString(locale)+' °C':'';
                const description=(f?t(kinds[f.kind])+temp+' · ':'')+weatherText(stop.weather);
                tip.append(elem('strong',title),elem('div',description));
                labels.push(title,description);
                if (!detail || !f) continue;
                const grid=elem('table',null,'nobordernopadding centpercent small');
                const head=elem('tr',null,'liste_titre');
                for (const h of ['', '°C', t('rain')+' (mm)',t('wind')+' (km/h)',t('gust')+' (km/h)']) head.append(elem('th',h,'right'));
                grid.append(head);
                for (const [hour,...values] of f.slots) {
                    const tr=elem('tr',null,'oddeven');
                    tr.append(elem('td',hour));
                    for (const v of values) tr.append(elem('td',v==null?'—':v.toLocaleString(locale),'right'));
                    grid.append(tr);
                }
                tip.append(grid);
            }
            anchor.tabIndex=0;
            anchor.classList.add('cursorhelp');
            anchor.title=labels.join(' · ') || t('unknownWeather');
            anchor.setAttribute('aria-label',anchor.title);
            if (typeof initTooltips==='function' && stops.length) {
                anchor.classList.add('classfortooltip');
                anchor.title=tip.innerHTML;
                initTooltips(anchor);
                // Dolibarr's Alt-freeze handler closes every .classfortooltip on
                // keyup, including Tab and Shift. Keep the initialized native
                // widget in charge of Escape and blur during keyboard navigation.
                anchor.addEventListener('focus',()=>anchor.classList.remove('classfortooltip'));
                anchor.addEventListener('blur',()=>anchor.classList.add('classfortooltip'));
            } else if (window.jQuery?.fn.tooltip && stops.length) {
                window.jQuery(anchor).tooltip({tooltipClass:'mytooltip',content:()=>tip.innerHTML});
            }
            return anchor;
        }
        function visitWeather(stop,jobs) {
            const f=stop.forecast,temps=f?.temperatureC;
            const states=stop.weather.map(entry=>entry[1]);
            const risk=states.includes('risk')||states.includes('blocked');
            const fallback=risk?'exclamation-triangle':states.includes('unknown')?'question-circle':states.includes('safe')?'check-circle':'home';
            const anchor=elem('span',null,'nowrap'+(risk?' warning':''));
            const icon=elem('span',null,'fas fa-'+(icons[f?.kind]||fallback));
            icon.setAttribute('aria-hidden','true');
            anchor.append(icon,temps?.length?' '+Math.round(Math.max(...temps))+'°':' —');
            return weatherTip(anchor,[stop],jobs,true);
        }
        function clearResults() {
            if (window.jQuery) window.jQuery(results).empty();
            else results.replaceChildren();
        }
        const weather = ['unknown', 'indoor', 'safe', 'risk', 'blocked'];
        let dirty=false, editing=null, backup=null, comparing=false, preview=0;
        const card=cfg.draft && cfg.view==='card';
        const compute=document.getElementById('routeCompute');
        const taskPicker=document.getElementById('routeTask');
        function controls() {
            if (!card) return;
            if (taskPicker) {
                taskPicker.hidden=!!editing || comparing || !!manual;
                taskPicker.style.display=taskPicker.hidden?'none':'';
            }
            compute.hidden=!!editing || !!manual || comparing;
            compute.style.display=compute.hidden?'none':'';
            compute.disabled=dirty || pending || !day.jobs.length;
            if (validation) {
                validation.hidden=!manual || !!editing || comparing;
                validation.style.display=validation.hidden?'none':'';
            }
        }
        const validation=document.getElementById('routeValidate');
        const validateButton=validation?.querySelector('button');
        if (validateButton) validateButton.onclick=()=>{
            const current=revision;
            confirmReplace(()=>{
                if (dirty || pending || current!==revision || validateButton.disabled) return;
                validateButton.disabled=true;
                validation.requestSubmit();
            },t('confirmPlan'),validateButton.textContent);
        };
        if (cfg.write) {
            window.addEventListener('beforeunload',event=>{
                if (editing || dirty) { event.preventDefault();event.returnValue=''; }
            });
            document.addEventListener('submit',event=>{
                if ((editing || dirty) && (event.target.id==='routeTask' || event.target.id==='routefield' || event.target.querySelector('input[name="action"][value="builddoc"]'))) {
                    event.preventDefault();
                    status.scrollIntoView({block:'center'});
                }
            },true);
        }
        const cloneDay = () => clone(day);
        function field(label, obj, key, kind = 'text', options = null, after = null) {
            const wrap = elem('label', label);
            const input = elem(options ? 'select' : 'input');
            if (options) {
                for (const [value, name] of Array.isArray(options) ? options.map(k => [k,t(k)]) : Object.entries(options)) {
                    input.add(new Option(name, value));
                }
            } else input.type = kind;
            input.setAttribute('aria-label',label);
            input.value = obj[key] ?? '';
            if (options && input.selectedIndex < 0) input.selectedIndex = 0;
            if (kind === 'number') { input.min = key==='latitude' ? -90 : key==='longitude' ? -180 : 0; input.step = 'any'; }
            if (kind === 'text') input.maxLength = 100;
            wrap.append(input);
            let selected;
            if (key==='place' && window.lmzAddress) {
                input.maxLength=180;
                window.lmzAddress(input,item=>{
                    selected=item;
                    input.value=item.label;
                    input.dispatchEvent(new Event('change'));
                });
            }
            input.onchange = () => {
                if (!input.isConnected) return;
                const v = input.value;
                obj[key] = v === '' ? null : kind === 'number' ? Number(v) : kind === 'bool' ? v === 'true' : v;
                if ((obj===day && key==='depot') || (obj.services && key==='place')) {
                    if (key==='place') {
                        delete obj.latitude;
                        delete obj.longitude;
                        if (selected && v===selected.label) {
                            obj.latitude=selected.latitude;
                            obj.longitude=selected.longitude;
                        }
                    }
                    const id = obj===day ? 'D' : obj.id;
                    for (const [from,line] of Object.entries(day.matrix)) {
                        for (const to of Object.keys(line)) {
                            if (from===id || to===id) delete line[to];
                        }
                    }
                    refreshRoads();
                }
                if (obj.services && ['place','duration'].includes(key)) {
                    input.closest('details').querySelector('summary').textContent = jobTitle(obj);
                } else if (obj.services && key==='name' && !cfg.draft) drawEditor('V'+obj.id);
                if (after) after();
                schedule();
            };
            return wrap;
        }
        function toggle(label, obj, key) {
            return field(label, obj, key, 'bool', {false:t('no'),true:t('yes')});
        }
        function group(parent, ...items) {
            const node = elem('div', null, 'lr-group');
            node.append(...items);
            parent.append(node);
            return node;
        }
        function ranges(parent, label, pairs, optional = true) {
            const box = elem('div',null,'lr-group lr-ranges');
            parent.append(box);
            function draw() {
                box.replaceChildren();
                pairs.forEach((range,i) => {
                    const line = group(box, field(label,range,0,'time'),field(t('until'),range,1,'time'));
                    if (optional || pairs.length > 1) line.append(button(t('remove'),()=>{pairs.splice(i,1);draw();schedule();},'minus'));
                });
                const add = button(t('add')+' · '+label,()=>{pairs.push(['13:00','14:00']);draw();schedule();},'plus-circle');
                if (!pairs.length) add.append(' '+label);
                (box.lastElementChild || box).append(add);
            }
            draw();
        }
        let refreshRoads;
        const jobTitle = job => job.name+' · '+(job.place||'—')+' · '+(job.duration ? job.duration+' min' : t('duration'));
        const options = () => Object.fromEntries(day.jobs.map(j=>[j.id,j.name]));
        function drawEditor(open = '') {
            const $ = window.jQuery;
            if ($?.fn.select2) $(editor).add(lineForm).find('select.select2-hidden-accessible').select2('destroy');
            editor.replaceChildren();
            if (cfg.draft) lineForm.replaceChildren();
            if (!cfg.draft) {
                const top = group(editor,elem('strong',demo ? t('demo') : t('manual'),'badge badge-status4'),
                    elem('span', t('notice')+' · '+day.timezone),
                    ...(cfg.draft ? [] : [button(t('reset'),()=>confirmReplace(()=>reset(true))), button(t('blank'),()=>confirmReplace(()=>reset(false)))]));
                top.classList.add('lr-top');
            }
            if (cfg.draft) {
                if (card) {
                    controls();
                    compute.onclick=()=>{
                        if (editing || dirty || pending) return;
                        comparing=true;
                        preview=0;
                        status.textContent=t('loading');
                        run(false,cfg.write && cfg.roadsAvailable && day.depotId!=null && missingRoads());
                    };
                }
            } else {
                const controls = group(editor,field(t('date'),day,'date','date'),field(t('depot'),day,'depot'),
                    field(t('start'),day,'start','time'),field(t('end'),day,'end','time'),
                    field(t('limit'),day,'tolerance','number',Object.fromEntries(Array.from({length:17},(_,i)=>[i*15,i ? '+'+i*15+' min' : t('strict')]))),
                    field(t('mode'),day,'mode','text',modes,()=>drawEditor(open)));
                if (day.mode === 'custom') ['travel','due','weather'].forEach((key,i)=>controls.append(field(t(key)+' %',day.weights,i,'number')));
                controls.append(button(t('calculate'),()=>{manual=null;schedule(0);}));
            }
            if (!cfg.draft || cfg.view==='team') {
                const team = details(editor,t('team')+' ('+day.staff.length+') · '+t('breaks'),cfg.draft || open==='team');
                ranges(team,t('breaks'),day.breaks);
                team.append(elem('p',t('calendar')+' '+(cfg.leave ? t('leave') : t('noLeave'))));
                day.staff.forEach((member,i)=>{
                    const line = group(team,field(t('origin'),member,'user','number',{'':t('manual'),...cfg.people},()=>drawEditor('team')));
                    line.classList.add('lr-member');
                    if (!member.user) line.append(field(t('member'),member,'name'));
                    ranges(line,t('free'),member.free,false);
                    ranges(line,t('busy'),member.busy);
                    line.append(button(t('remove'),()=>{day.staff.splice(i,1);drawEditor('team');schedule();},'trash'));
                });
                const addStaff=button(t('addStaff'),()=>{
                    day.staff.push({id:'T'+seq++,name:t('member')+' '+(day.staff.length+1),free:[[day.start,day.end]],busy:[]});
                    drawEditor('team');schedule();
                },'user-plus');
                addStaff.append(' '+t('addStaff'));
                (team.querySelector('.lr-member:last-child') || team).append(addStaff);
            }
            if (!cfg.draft || editing) {
                const jobs = cfg.draft ? lineForm : details(lineForm,t('jobs')+' ('+day.jobs.length+')',open==='jobs'||open.startsWith('V'));
                if (!cfg.draft) jobs.append(elem('p',t('durationHint')));

                day.jobs.forEach((job,i)=>{
                    if (cfg.draft && job.id!==editing) return;
                    const box = details(jobs,jobTitle(job),cfg.draft || open==='V'+job.id || open==='VW'+job.id);
                    if (!cfg.draft) box.id='visit-'+job.id;
                    const edit = ()=>drawEditor('V'+job.id);
                    if (job.taskId) {
                        const task=elem('a',job.name);
                        task.href=cfg.taskUrl+job.taskId;
                        box.append(task);
                        group(box,field(t('place'),job,'place','text',null,cfg.draft ? null : edit),field(t('fixed'),job,'lock','time'));
                    } else group(box,field(t('name'),job,'name'),field(t('place'),job,'place','text',null,cfg.draft ? null : edit),
                        field(t('status'),job,'status','text',{due:t('dueStatus'),urgent:t('urgent'),upcoming:t('upcoming'),ineligible:t('ineligible')}),
                        field(t('dateDue'),job,'due','date'),field(t('fixed'),job,'lock','time'),
                        field(t('minutes'),job,'duration','number'),field(t('prep'),job,'prep','number'),
                        field(t('confidence'),job,'confidence','text',['manual','low','medium','high']),toggle(t('isolated'),job,'isolated'));
                    ranges(box,t('windowTitle'),job.windows,false);
                    const rules=job.taskId ? details(box,t('rules')+' ('+job.services.length+')',open==='VW'+job.id) : box;
                    const editRules=job.taskId ? ()=>drawEditor('VW'+job.id) : edit;
                    if (job.services.some(s=>s.weather==='forecast')) {
                        if (window.lmzAddress) rules.append(elem('small',t('limitsHint'),'opacitymedium'));
                        else group(rules,field(t('latitude'),job,'latitude','number'),field(t('longitude'),job,'longitude','number'),
                            elem('span',t('forecastHint'),'opacitymedium'));
                    }
                    job.services.forEach((s,k)=>{
                        const line = job.taskId ? group(rules,elem('span',s.name+' · '+t('staffMin')+' '+s.staff),field(t('weather'),s,'weather','text',[...weather,'forecast'],editRules)) : group(rules,field(t('service'),s,'name'),field(t('staffMin'),s,'staff','number'),
                            field(t('serviceTime'),s,'minutes','number'),field(t('weather'),s,'weather','text',[...weather,'forecast'],editRules));
                        if (s.weather==='forecast') {
                            group(rules,...['rain','wind','gust'].map(key=>field(t(key)+' '+t('maximum')+(key==='rain'?' mm/h':' km/h'),s,key,'number')),
                                field(t('effect'),s,'effect','text',['blocked','risk']));
                        }
                        if (!job.taskId && job.services.length>1) line.append(button(t('remove'),()=>{job.services.splice(k,1);edit();schedule();},'trash'));
                    });
                    if (!job.taskId) box.append(button(t('addService'),()=>{job.services.push({name:t('service'),staff:1,weather:'unknown'});edit();schedule();}));
                    if (!job.taskId) group(box,field(t('price')+' '+cfg.currency,job,'amount','number'),field(t('package'),job,'package'),toggle(t('included'),job,'included'));
                    if (cfg.draft) {
                        group(box,button(t('save'),()=>{
                            if (Array.from(box.querySelectorAll('input')).some(input=>!input.reportValidity())) return;
                            editing=backup=manual=null;
                            drawEditor();
                            candidates();
                            schedule();
                        }),button(t('cancel'),()=>{
                            day=backup;
                            editing=backup=null;
                            drawEditor();
                            candidates();
                        }));
                    } else group(box,button(t('delete'),()=>{
                            if (manual?.order.includes(job.id)) manual=null;
                            day.alternatives=day.alternatives.filter(a=>a.id!==job.id);
                            day.jobs.splice(i,1);delete day.matrix[job.id];
                            Object.values(day.matrix).forEach(line=>delete line[job.id]);
                            drawEditor('jobs');schedule();
                        }));
                });
                if (!cfg.draft) jobs.append(button(t('addJob'),()=>{
                    const id = 'J'+seq++;
                    day.jobs.push({id,name:t('visit')+' '+(day.jobs.length+1),place:'',duration:null,status:'due',windows:[[day.start,day.end]],
                        services:[{name:t('service'),staff:1,weather:'unknown'}]});
                    day.matrix[id]={};drawEditor('V'+id);schedule();
                    document.getElementById('visit-'+id)?.querySelector('input')?.select();
                }));
            }
            refreshRoads=()=>{};
            if (!cfg.draft || cfg.view==='roads') {
                const roads = details(editor,t('matrix'),cfg.draft || open==='matrix');
                refreshRoads = () => {
                    while (roads.children.length > 1) roads.lastChild.remove();
                    roads.append(elem('p',t('roads')));
                    if (cfg.write && cfg.roadsAvailable && day.jobs.length) {
                        const calculate = button(t('roadLookup'), async () => {
                            if (pending || dirty) { message.textContent=t('roadWait'); return; }
                            calculate.disabled=true;
                            message.textContent=t('loading');
                            await run(false,true);
                            calculate.disabled=false;
                        });
                        const message = elem('span','','opacitymedium');
                        roads.append(calculate, message);
                    }
                    const places = {D:day.depot,...options()};
                    const matrixRow = table(roads,[t('fromTo'),...Object.values(places)]);
                    for (const [a,name] of Object.entries(places)) {
                        matrixRow(name,...Object.keys(places).map(b=>{
                            if (a===b) return '—';
                            const box = field(name+' → '+places[b],day.matrix[a],b,'number');
                            box.className='lr-road';
                            return box;
                        }));
                    }
                };
                refreshRoads();
            }
            if (!cfg.draft || cfg.view==='reports') {
                const later = details(editor,t('reports'),open==='reports');
                later.append(elem('p',t('reportHint')));
                day.alternatives = day.alternatives || [];
                day.alternatives.forEach((slot,i)=>{
                    const line = group(later,field(t('date'),slot,'date','date'),field(t('visit'),slot,'id','text',options()),
                        field(t('windowTitle'),slot,'a','time'),field(t('until'),slot,'b','time'),
                        field(t('weather'),slot,'weather','text',weather),button(t('remove'),()=>{day.alternatives.splice(i,1);drawEditor('reports');schedule();},'trash'));
                    line.append(elem('span',t('confirmFree')),toggle(t('verified'),slot,'verified'));
                });
                later.append(button(t('addSlot'),()=>{if(day.jobs.length){day.alternatives.push({id:day.jobs[0].id,a:day.start,b:day.end,weather:'unknown',verified:false});drawEditor('reports');schedule();}}));
            }
            if ($?.fn.select2) {
                $(editor).add(lineForm).find('select').each(function (index) {
                    this.id='lmdb-route-select-'+index;
                    $(this).select2({width:'11em',minimumResultsForSearch:8});
                });
            }
        }
        function reset(example) {
            const mode = day.mode;
            demo = example; manual = null;
            day = clone(cfg.demo);day.mode=mode;
            if (!example) { day.jobs=[];day.alternatives=[];day.staff=[];day.matrix={D:{}};day.depot=''; }
            drawEditor(example?'':'team');schedule();
        }
        function schedule(ms = 80) {
            if (editing) return;
            revision++;
            if (validateButton) validateButton.disabled=true;
            const watchButton=document.querySelector('#routeWatch button');
            if (watchButton) watchButton.disabled=true;
            clearTimeout(timer);
            status.classList.remove('error');
            status.textContent=t('loading');
            dirty=!!cfg.write;
            controls();
            timer=setTimeout(()=>run(dirty),ms);
        }
        async function run(save=false, routing=false,batch=0,roadsChanged=false) {
            if (pending) {queued=true;saveQueued ||= save;return;}
            pending=true;
            controls();
            const current=revision;
            try {
                const data = cloneDay();

                data.future={};
                for(const slot of data.alternatives) {
                    const job=data.jobs.find(j=>j.id===slot.id);
                    if (!slot.date || !slot.verified || !job) continue;
                    const next=data.future[slot.date] ||= {staff:data.staff,windows:{},weather:{}};
                    (next.windows[slot.id] ||= []).push([slot.a,slot.b]);
                    next.weather[slot.id]=job.services.map(()=>slot.weather);
                }
                if(!save) delete data.alternatives;
                if (manual) {data.order=manual.order;data.baseline=manual.baseline;}
                const body = new URLSearchParams({token:cfg.token,scenario:JSON.stringify(data)});
                if(save){body.set("action","savedraft");body.set("id",cfg.id);body.set("revision",cfg.revision);}
                if (save && card && !manual && !comparing) body.set('prepareOnly','1');
                if (routing) {
                    body.delete('scenario');
                    body.set('action','roadmatrix');
                    body.set('batch',batch);
                    body.set('id',cfg.id);
                    body.set('revision',cfg.revision);
                }
                const response=await fetch(location.pathname,{method:'POST',body});
                const payload=await response.json();
                if (payload.token) {
                    cfg.token=payload.token;
                    if (validation) validation.elements.namedItem("token").value=cfg.token;
                    const taskForm=document.getElementById('routeTask');
                    if(taskForm) taskForm.elements.namedItem('token').value=payload.token;
                    const token=document.querySelector('#routefield input[name="token"]');
                    if (token) token.value=payload.token;
                    const watchToken=document.querySelector('#routeWatch input[name="token"]');
                    if (watchToken) watchToken.value=payload.token;
                }
                if(payload.revision) {
                    if (card) lastSaved={day:clone(day),manual};
                    cfg.revision=payload.revision;
                    const taskForm=document.getElementById('routeTask');
                    if(taskForm) {
                        taskForm.elements.namedItem('revision').value=cfg.revision;
                        if(current===revision) {
                            const select=taskForm.elements.namedItem('taskid');
                            for(const job of cfg.draft.jobs) {
                                if(job.taskId && !day.jobs.some(j=>j.taskId===job.taskId) && !Array.from(select.options).some(o=>o.value===String(job.taskId))) {
                                    select.add(new Option(jobTitle(job),job.taskId));
                                    taskForm.querySelector('button').disabled=false;
                                    taskForm.querySelector('small')?.remove();
                                }
                            }
                        }
                    }
                    if(current===revision) dirty=false;
                    const heading=document.getElementById('routeHeading');
                    if(heading && payload.heading) heading.textContent=payload.heading;
                    const form=document.getElementById('routefield');
                    if (form) form.elements.namedItem('revision').value=cfg.revision;
                    const watch=document.getElementById('routeWatch');
                    if (watch && current===revision) {
                        watch.elements.namedItem('revision').value=cfg.revision;
                        watch.querySelector('button').disabled=false;
                        if (watch.dataset.active==='1') {
                            watch.querySelector('button').textContent=t('resumeWatch');
                            watch.elements.namedItem('action').value='watchroute';
                            document.getElementById('watchState').textContent=t('watchChanged');
                        }
                    }
                    if (data.date!==cfg.draft.date && current===revision) {
                        location.replace(location.pathname+'?id='+cfg.id);
                        return;
                    }
                }
                if(current!==revision) return;
                if (routing && payload.error && payload.error!=='conflict' && card) {
                    if (roadsChanged) schedule(0);
                    else queued=true;
                    return;
                }
                if(payload.error) throw Error(t('invalid')+' · '+t(payload.error));
                if (routing) {
                    let changed=false;
                    for (const [from,line] of Object.entries(payload.roads)) {
                        for (const [to,value] of Object.entries(line)) {
                            if (from===to || day.matrix[from][to]!=null || !Number.isInteger(value)) continue;
                            day.matrix[from][to]=value;
                            changed=true;
                        }
                    }
                    refreshRoads();
                    if ((batch+1)*11 < day.jobs.length) {
                        pending=false;
                        return await run(false,true,batch+1,roadsChanged || changed);
                    }
                    if (changed || roadsChanged) schedule(0);
                    else if (card) queued=true;
                    else status.textContent=t('roadUnchanged');
                    return;
                }
                if (payload.prepared) {
                    status.textContent=t('saved');
                    const badge=document.getElementById('routeExcluded');
                    if (badge) badge.textContent='';
                    return;
                }
                render(payload.result,payload.loaded);
                if (validation) {
                    validation.elements.namedItem('token').value=cfg.token;
                    validation.elements.namedItem('revision').value=cfg.revision;
                    validation.elements.namedItem('plan').value=payload.validationKey || '';
                    validateButton.disabled=!payload.validationKey || dirty;
                    validateButton.title=validateButton.disabled?t('incompletePlan'):t('confirmPlan');
                }
                if(payload.revision) status.textContent=[t('saved'),status.textContent].filter(Boolean).join(' · ');
            } catch(e) {
                if(current===revision){
                    status.classList.add('error');
                    status.textContent=(dirty?t('notSaved')+' · ':'')+(e.message.startsWith(t('invalid')) ? e.message : t('connection'));
                    if (card) {
                        if (save && e.message.startsWith(t('invalid'))) {
                            day=clone(lastSaved.day);
                            manual=lastSaved.manual;
                            dirty=false;
                        }
                        comparing=false;
                        if (manual) {
                            clearResults();
                            results.append(button(t('reviewJobs'),reviewJobs));
                        } else candidates();
                        if (dirty) results.append(button(t('save'),()=>schedule(0)));
                    } else clearResults();
                }
            } finally {
                pending=false;
                controls();
                if(queued){queued=false;const next=saveQueued;saveQueued=false;run(next);}
            }
        }
        const drag=cfg.ajax && typeof window.jQuery?.fn.sortable==='function';
        function movement(line,actions,jobs,order,pos,editOrder) {
            const id=order[pos],j=jobs[id];
            const shift=delta=>{
                const target=pos+delta;
                if (target<0 || target>=order.length || j.lock!==null || jobs[order[target]].lock!==null) return;
                const next=order.slice();
                [next[pos],next[target]]=[next[target],next[pos]];
                editOrder(next);
            };
            if (!drag) for (const delta of [-1,1]) {
                const target=pos+delta;
                const move=button(t(delta<0?'up':'down')+' · '+j.name,()=>shift(delta),delta<0?'arrow-up':'arrow-down');
                move.className='buttonlink lineupdown';
                move.replaceChildren(document.getElementById(delta<0?'routeUp':'routeDown').content.cloneNode(true));
                move.disabled=target<0||target>=order.length||j.lock!==null||jobs[order[target]].lock!==null;
                move.dataset.control=id+':'+delta;
                actions.append(move);
            }
            line.dataset.visit=id;
            line.cells[0].className='linecolmove tdlineupdown center';
            if (j.lock===null && order.length>1 && drag) {
                const handle=elem('span','','fas fa-grip-vertical opacitymedium cursor-move');
                handle.tabIndex=0;
                handle.dataset.control=id+':move';
                handle.title=t('up')+' ↑ / '+t('down')+' ↓ · '+j.name;
                handle.setAttribute('aria-label',handle.title);
                handle.setAttribute('aria-keyshortcuts','ArrowUp ArrowDown');
                handle.onkeydown=e=>{
                    if (e.key!=='ArrowUp' && e.key!=='ArrowDown') return;
                    e.preventDefault();
                    shift(e.key==='ArrowUp'?-1:1);
                };
                actions.append(handle);
            }
        }
        function sortable(box,jobs,order,editOrder) {
            if (order.length<2 || !drag) return;
            window.jQuery(box.querySelector('tbody')).sortable({
                axis:'y', handle:'.fa-grip-vertical',
                update() {
                    const next=Array.from(this.rows,line=>line.dataset.visit);
                    window.jQuery(this).sortable('cancel');
                    if(next.length===order.length && order.every((key,k)=>jobs[key].lock===null||next[k]===key)) editOrder(next);
                }
            });
        }
        function missingRoads() {
            const ids=['D',...day.jobs.map(j=>j.id)];
            return ids.some(a=>ids.some(b=>a!==b && day.matrix[a]?.[b]==null));
        }
        function candidates() {
            const focus=document.activeElement?.dataset.control;
            clearResults();
            controls();
            const jobs=Object.fromEntries(day.jobs.map(job=>[job.id,{...job,lock:job.lock??null}]));
            const order=day.jobs.map(job=>job.id);
            const move=next=>{
                if (editing || pending || dirty) return;
                day.jobs=next.map(id=>day.jobs.find(job=>job.id===id));
                manual=null;
                candidates();
                schedule();
            };
            const row=table(results,[t('order'),t('visit'),t('place'),t('site'),t('fixed'),'']);
            if (!order.length) row(elem('span',t('none'),'opacitymedium')).cells[0].colSpan=6;
            order.forEach((id,pos)=>{
                const job=jobs[id], actions=elem('span',null,'lr-nowrap'), commands=elem('span',null,'nowrap');
                const name=elem(job.taskId?'a':'span',job.name);
                if (job.taskId) name.href=cfg.taskUrl+job.taskId;
                const line=row(actions,name,job.place||'—',job.duration?hours(job.duration):'—',job.lock||'—',commands);
                line.id='visit-'+id;
                if (!cfg.write || editing) return;
                movement(line,actions,jobs,order,pos,move);
                const edit=button(t('pencil')+' · '+job.name,()=>{
                    if (pending || dirty) return;
                    backup=cloneDay();
                    editing=id;
                    candidates();
                    drawEditor('V'+id);
                    lineForm.scrollIntoView({block:'nearest'});
                    lineForm.querySelector('input')?.focus();
                },'edit');
                edit.replaceChildren(document.getElementById('routeEdit').content.cloneNode(true));
                const remove=button(t('delete')+' · '+job.name,()=>{
                    if (pending || dirty) return;
                    confirmReplace(()=>{
            if (editing || dirty || pending) return;
            day.jobs=day.jobs.filter(j=>j.id!==id);
            day.alternatives=day.alternatives.filter(a=>a.id!==id);
            delete day.matrix[id];
            Object.values(day.matrix).forEach(line=>delete line[id]);
            candidates();
            schedule();
                    },t('removeJob'),job.name);
                },'trash');
                commands.append(edit,remove);
            });
            if (cfg.write && !editing) sortable(results,jobs,order,move);
            if (focus) Array.from(results.querySelectorAll('[data-control]')).find(el=>el.dataset.control===focus)?.focus();
        }
        function reviewJobs() {
            if (pending || dirty) return;
            const resetOrder=!!manual;
            manual=null;
            comparing=false;
            status.textContent='';
            candidates();
            if (resetOrder) schedule();
        }
        function render(result,loaded) {
            const routes=result.routes, jobs=result.jobs;
            const focus = results.contains(document.activeElement) ? document.activeElement.dataset.control : null;
            clearResults();
            status.textContent=[routes.length+' '+t(routes.length===1?'single':'found'),t('matrix')+' · '+(demo?t('demo'):t('manual'))+' '+loaded,
                t('attempts')+' '+result.attempts,result.limited?t('limited'):'',!manual&&routes.length<3?t('few'):''].filter(Boolean).join(' · ');
            if (cfg.draft) {
                status.textContent='';
                if (cfg.view==='roads' || cfg.view==='team') return;
                const selected=routes[preview] || routes[0] || result.failure;
                const count=Object.keys(selected.excluded).length;
                const badge=document.getElementById('routeExcluded');
                if (badge) badge.textContent=count||'';
                if (card && !manual && !comparing) {
                    if (badge) badge.textContent='';
                    candidates();
                    return;
                }
                if (card) {
                    results.append(button(t('reviewJobs'),reviewJobs));
                    if (missingRoads()) results.append(elem('span',' '+t('missingRoads'),'warning'));
                    if (manual && routes.length) results.append(elem('strong',' · '+t('chosen')));
                } else if (!count) results.append(elem('p',t('none'),'opacitymedium'));
            }
            if (!cfg.draft && manual) {
                group(results,elem('strong',t('edit')),button(t('back'),()=>{manual=null;schedule(0);}));
            }
            if (routes.length && (!cfg.draft || (card && comparing))) {
                const compare=table(results,['#',t('visits'),t('team'),t('return'),t('total'),t('travel'),t('site'),t('weather'),t('price'),t('score')]);
                routes.forEach((r,i)=>{
                    const count=elem('span',Object.keys(r.team).length);
                    count.title=Object.values(r.team).join(', ');
                    const risk=r.stops.some(stop=>stop.risk>0);
                    const weatherLabel=elem('span');
                    if(risk) weatherLabel.append(elem('span',t('risk'),'badge badge-status1'));
                    if(r.unknown) weatherLabel.append(elem('span',t('unknownWeather'),'badge badge-status0'));
                    if(!risk&&!r.unknown) weatherLabel.append(elem('span',t('safe'),'badge badge-status4'));
                    weatherTip(weatherLabel,r.stops,jobs,r.stops.length===1);
                    const option=button('N° '+(i+1)+(i===0&&!manual?' ★':''),()=>{
                        if (!card) return document.getElementById('lr-'+i).scrollIntoView({block:'center'});
                        preview=i;
                        render(result,loaded);
                        results.querySelector('[aria-pressed="true"]')?.focus();
                    });
                    if (card) {
                        option.setAttribute('aria-pressed',String(i===preview));
                        if (i===preview) option.className='butAction';
                        if (!i) option.append(' '+t('recommended'));
                    }
                    const line=compare(option,
                        r.order.length,count,minute(r.return)+(r.overtime?' (+'+r.overtime+' min)':''),
                        hours(r.total),r.travel+' min',hours(r.site),
                        weatherLabel,r.price??t('unknown'),score.format(r.score));
                    if(i===0&&!manual) {
                        line.classList.add('bold');
                        line.querySelector('button').title=t('firstRank');
                    }
                    line.closest('table').classList.add('lr-compare');
                    if(r.overtime) line.cells[3].className='warning';
                });
                if (card) results.append(elem('small',t('rankReason'),'opacitymedium'));
                if (!card) results.append(elem('p',t('scoreHelp')+' · '+result.weights.join(' / ')+' % · '+t('caution'),'opacitymedium'));
            }
            if (result.failure) {
                const f=result.failure;
                results.append(elem('p',[t('impossible'),jobs[f.id]?.name,t(f.error==='weather'?'blocked':f.error),f.fixed!=null?t('fixed')+' '+minute(f.fixed):'',
                    f.arrival!=null?t('arrival')+' '+minute(f.arrival):'',f.overtime?'+'+f.overtime+' min':''].filter(Boolean).join(' · '),'warning'));
                results.lastChild.setAttribute('role','alert');
                for (const [id,at] of Object.entries(result.locks)) results.append(elem('p',jobs[id].name+' · '+t('fixed')+' '+minute(at)));
            }
            (routes.length?routes:[result.failure]).forEach((r,i)=>{
                if (cfg.draft && i!==preview) return;
                const box=elem('section',null,'lr-route');box.id='lr-'+i;results.append(box);
                const order=manual?.order || r.order || [];
                if (card && r.order) {
                    group(box,elem('strong',day.start+' → '+minute(r.return)+' · '+Object.values(r.team).join(', ')),
                        elem('span',t('travel')+' '+hours(r.travel)+' · '+t('site')+' '+hours(r.site)));
                    const add=table(box,[t('order'),t('visit'),t('place'),t('windowTitle'),t('dateDue'),t('weather')]);
                    r.stops.forEach((stop,n)=>{
                        const j=jobs[stop.id];
                        const tr=add(n+1,j.name,j.place||'—',minute(stop.begin)+' – '+minute(stop.time),j.due?dateLabel(j.due):'—',visitWeather(stop,jobs));
                        tr.id='visit-'+stop.id;
                    });
                    if (comparing && cfg.write) {
                        const choose=button(t('choose'),()=>{
                            if (pending || dirty) return;
                            manual={order:r.order,baseline:r.return};
                            preview=0;
                            comparing=false;
                            clearResults();
                            schedule(0);
                        });
                        choose.className='butAction';
                        box.append(choose);
                    }
                }
                if(!cfg.draft && r.order) {
                    const heading=group(box,elem('strong','N° '+(i+1)+' · '+day.depot+' '+day.start+' → '+minute(r.return)),
                        elem('span',Object.values(r.team).join(' + ')),elem('span',t('returnDrive')+' '+r.back+' min'));
                    box.append(elem('div',[t('load')+' '+hours(r.personMinutes),t('wait')+' '+r.wait+' min',
                        t('pause')+' '+r.pause+' min',t('unused')+' '+r.unused].join(' · ')));
                    if(manual) heading.append(elem('strong','Δ '+t('return')+' '+(r.return-manual.baseline)+' min'));
                    if(r.overtime) box.append(elem('strong',t('overtime')+' +'+r.overtime+' min','warning'));
                    box.append(elem('div',[t('travel'),t('due'),t('weather')].map((k,n)=>t(k)+' '+(r.parts[n]===null?t('unknown'):score.format(r.parts[n])+'/100')).join(' · '),'opacitymedium'));
                }
                if(!cfg.draft && order.length) {
                    const row=table(box,[t('order'),t('visit'),t('travel'),t('arrival'),t('windowTitle'),t('minutes'),t('staffMin'),t('dateDue'),t('weather'),t('fixed')]);

                    const editOrder=next=>{manual={order:next,baseline:manual?.baseline??r.return};schedule(0);};
                    order.forEach((id,pos)=>{
                        const j=jobs[id],s=r.stops?.[pos],job=day.jobs.find(x=>x.id===id);
                        if (!job) return;
                        const actions=elem('span',null,'lr-nowrap');
                        const name=elem('span',j.name+(j.isolated?' · '+t('isolated'):''));
                        name.append(elem('small',j.place+' · '+t(j.status==='due'?'dueStatus':j.status)));
                        const duration=elem('input');duration.type='number';duration.min=1;duration.max=1440;
                        duration.value=j.duration??'';duration.setAttribute('aria-label',t('minutes')+' · '+j.name);
                        duration.onchange=()=>{
                            job.duration=duration.value===''?null:Number(duration.value);
                            job.confidence='manual';drawEditor();editOrder(order);
                        };
                        const time=elem('span');time.append(duration,elem('small',t(j.confidence)));
                        const lock=button(j.lock!==null?t('unlock'):t('lock'),()=>{
                            job.lock=j.lock!==null?null:minute(s.begin);
                            drawEditor();editOrder(order);
                        },j.lock!==null?'lock':'unlock');
                        lock.dataset.control=id+':lock';
                        duration.dataset.control=id+':duration';
                        lock.disabled=!s&&j.lock===null;
                        const line=row(actions,name,s?s.drive+' min':'—',s?minute(s.arrive):'—',s?minute(s.begin)+' – '+minute(s.time):'—',
                            time,j.required,j.due?(dateLabel(j.due)+(j.late>0?' · +'+j.late+' '+t('days'):'')):'—',
                            visitWeather(s||{id,weather:r.excludedWeather?.[id]||j.weather},jobs),lock);
                        movement(line,actions,jobs,order,pos,editOrder);
                    });
                    sortable(box,jobs,order,editOrder);
                }
                if(Object.keys(r.excluded).length && (!card || comparing)) {
                    const list=details(box,t('excluded')+' ('+Object.keys(r.excluded).length+')',!card && i===0);
                    for (const [id,reason] of Object.entries(r.excluded)) {
                        const j=jobs[id],slot=result.reports[id];
                        const line=group(list,elem('strong',j.name),elem('span',reason.split(',').map(k=>t(k==='weather'?'blocked':k)).join(' / ')));
                        if (r.excludedWeather?.[id]) line.append(elem('span',weatherText(r.excludedWeather[id]),'warning'));
                        if(slot && !card) {
                            line.append(elem('span',t('suggest')+' '+dateLabel(slot.date)+' '+minute(slot.at)+' → '+minute(slot.return)+' · '+Object.values(slot.team).join(', ')),
                                button(t('accept'),()=>{
                                    const future=day.alternatives.find(a=>a.id===id&&a.date===slot.date&&a.verified&&a.a<=minute(slot.at)&&a.b>=minute(slot.at+j.duration));
                                    if(!future) return;
                                    confirmReplace(()=>{
                                        day.date=slot.date;
                                        day.jobs=day.jobs.filter(job=>job.id===id);
                                        day.jobs[0].windows=[[future.a,future.b]];
                                        day.jobs[0].services.forEach(s=>{if(!['indoor','forecast'].includes(s.weather))s.weather=future.weather;});
                                        day.alternatives=[];manual=null;drawEditor();schedule();
                                    });
                                }),
                                button(t('review'),()=>{drawEditor('reports');editor.lastChild.scrollIntoView();}),
                                button(t('ignore'),()=>line.replaceChildren(elem('span',j.name+' · '+t('excluded')))));
                        }
                    }
                }
            });
            if (focus) {
                const controls=Array.from(results.querySelectorAll('[data-control]:not(:disabled)'));
                const target=controls.find(el=>el.dataset.control===focus)
                    || controls.find(el=>el.dataset.control.split(':')[0]===focus.split(':')[0]);
                target?.focus();
            }
        }
        const form=document.getElementById('routefield');
        if (form) {
            const mode=form.querySelector('select[name="routemode"]');
            if (mode) {
                const toggleWeights=()=>form.querySelectorAll('label').forEach(label=>{
                    label.hidden=mode.value!=='custom';
                    label.querySelector('input').disabled=label.hidden;
                });
                toggleWeights();
                if (window.jQuery) window.jQuery(mode).on('change.lmdbRoute',toggleWeights);
                else mode.onchange=toggleWeights;
            }
        }
        function showVisit(hash) {
            if (!hash.startsWith('#visit-')) return;
            const visit=document.getElementById(hash.slice(1));
            if (!visit) return;
            if (!cfg.draft) visit.parentElement.open=visit.open=true;
            visit.scrollIntoView({block:'center'});
        }
        day.alternatives ||= [];
        drawEditor();
        if (card && !manual) candidates();
        document.querySelectorAll('#watchState a[href^="#visit-"]').forEach(link=>{
            link.addEventListener('click',event=>{
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                showVisit(link.hash);
            });
        });
        window.addEventListener('hashchange',()=>showVisit(location.hash));
        showVisit(location.hash);
        if (!cfg.draft || cfg.view==='reports' || (card && manual)) run(false);
    }
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',start,{once:true});
    else start();
})();
